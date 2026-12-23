<?php

declare(strict_types=1);

namespace DealNews\Inngest\Http;

use DealNews\Inngest\Client\Inngest;
use DealNews\Inngest\Error\ErrorFormatter;
use DealNews\Inngest\Error\InngestException;
use DealNews\Inngest\Error\NonRetriableError;
use DealNews\Inngest\Error\RetryAfterError;
use DealNews\Inngest\Error\StepError;
use DealNews\Inngest\Event\Event;
use DealNews\Inngest\Function\FunctionContext;
use DealNews\Inngest\Function\InngestFunction;
use DealNews\Inngest\Step\Step;
use DealNews\Inngest\Step\StepContext;

/**
 * Handles incoming HTTP requests from Inngest
 */
class ServeHandler
{
    protected SignatureVerifier $verifier;

    public function __construct(
        protected Inngest $client,
        protected string $serve_path = '/api/inngest'
    ) {
        $this->verifier = new SignatureVerifier($client->getConfig());
    }

    /**
     * Handle an incoming HTTP request
     *
     * @param string $method HTTP method
     * @param string $path Request path
     * @param array<string, string> $headers Request headers
     * @param string $body Request body
     * @param array<string, string> $query Query parameters
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public function handle(
        string $method,
        string $path,
        array $headers,
        string $body = '',
        array $query = []
    ): array {
        if ($method === 'GET') {
            return $this->handleIntrospection($headers);
        }

        if ($method === 'PUT') {
            return $this->handleSync($headers, $body, $query);
        }

        if ($method === 'POST') {
            return $this->handleCall($headers, $body, $query);
        }

        return $this->jsonResponse(['error' => 'Method not allowed'], 405);
    }

    /**
     * Handle introspection request (app details)
     *
     * The SDK spec allows a short answer to unsigned requests. This does not
     * give one, so that the endpoint tells nothing to anyone but Inngest.
     *
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    protected function handleIntrospection(array $headers): array
    {
        if (!$this->isSigned($headers, '')) {
            return $this->unauthorizedResponse();
        }

        $config = $this->client->getConfig();
        $signing_key = $config->getSigningKey();
        $event_key = $config->getEventKey();

        $response_data = [
            'authentication_succeeded' => true,
            'capabilities' => ['connect' => 'v1', 'in_band_sync' => 'v1'],
            'extra' => (object)[],
            'function_count' => count($this->client->getFunctions()),
            'has_event_key' => $event_key !== null,
            'has_signing_key' => $signing_key !== null,
            'has_signing_key_fallback' => $config->getSigningKeyFallback() !== null,
            'mode' => $config->isDev() ? 'dev' : 'cloud',
            'schema_version' => '2024-05-24',
            'api_origin' => $config->getApiBaseUrl(),
            'app_id' => $this->client->getAppId(),
            'env' => $config->getEnv(),
            'event_api_origin' => $config->getEventApiBaseUrl(),
            'event_key_hash' => $event_key ? hash('sha256', $event_key) : null,
            'framework' => 'php',
            'sdk_language' => 'php',
            'sdk_version' => Headers::SDK_VERSION,
            'serve_origin' => $config->getServeOrigin(),
            'serve_path' => $config->getServePath() ?? $this->serve_path,
            'signing_key_hash' => $signing_key ? hash('sha256', $signing_key) : null,
            'signing_key_fallback_hash' => $config->getSigningKeyFallback()
                ? hash('sha256', $config->getSigningKeyFallback())
                : null,
        ];

        return $this->jsonResponse($response_data, 200, [
            Headers::SDK => $this->client->getSdkIdentifier(),
        ]);
    }

    /**
     * Handle sync request (function registration)
     *
     * An in-band sync answers with every function and its settings, so it must
     * be signed. An out-of-band sync may come from anyone, as the SDK spec says:
     * the details only go to Inngest, and the answer has none of them.
     *
     * @param array<string, string> $headers
     * @param array<string, string> $query
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    protected function handleSync(array $headers, string $body, array $query): array
    {
        $sync_kind = $headers[Headers::SYNC_KIND] ?? $headers['x-inngest-sync-kind'] ?? null;

        if ($sync_kind === 'in-band') {
            if (!$this->isSigned($headers, $body)) {
                return $this->unauthorizedResponse();
            }

            return $this->handleInBandSync($headers, $query);
        }

        return $this->handleOutOfBandSync($headers, $query);
    }

    /**
     * Handle in-band sync (registration data returned in response)
     *
     * @param array<string, string> $headers
     * @param array<string, string> $query
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    protected function handleInBandSync(array $headers, array $query): array
    {
        try {
            $config = $this->client->getConfig();
            $url = $this->buildServeUrl();

            $functions = [];
            foreach ($this->client->getFunctions() as $function) {
                $function_data = $function->toArray();
                $function_url = $url . '?fnId=' . urlencode($this->getCompositeId($function->getId())) . '&stepId=step';
                $function_data['steps']['step']['runtime']['url'] = $function_url;
                $function_data['id'] = $this->getCompositeId($function->getId());
                $functions[] = $function_data;
            }

            $platform = $this->detectPlatform();

            $payload = [
                'app_id' => $this->client->getAppId(),
                'capabilities' => [
                    'trust_probe' => 'v1',
                    'connect' => 'v1',
                    'in_band_sync' => 'v1',
                ],
                'env' => $config->getEnv(),
                'framework' => 'php',
                'functions' => $functions,
                'inspection' => $this->buildIntrospectionData(),
                'sdk' => $this->client->getSdkIdentifier(),
                'sdk_author' => 'inngest',
                'sdk_language' => 'php',
                'sdk_version' => Headers::SDK_VERSION,
                'url' => $url,
                'v' => '0.1',
            ];

            $app_version = $config->getAppVersion();
            if ($app_version !== null) {
                $payload['appVersion'] = $app_version;
            }

            if ($platform !== null) {
                $payload['platform'] = $platform;
            }

            return $this->jsonResponse($payload, 200, [
                Headers::SDK => $this->client->getSdkIdentifier(),
                Headers::SYNC_KIND => 'in-band',
            ]);
        } catch (\Exception $e) {
            return $this->jsonResponse([
                'message' => $e->getMessage(),
                'modified' => false,
            ], 500);
        }
    }

    /**
     * Handle out-of-band sync (external API call to Inngest)
     *
     * @param array<string, string> $headers
     * @param array<string, string> $query
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    protected function handleOutOfBandSync(array $headers, array $query): array
    {
        try {
            $config = $this->client->getConfig();
            $url = $this->buildServeUrl();

            $deploy_id = $query['deployId'] ?? null;
            $sync_url = $config->getApiBaseUrl() . '/fn/register';

            if ($deploy_id !== null) {
                $sync_url .= '?deployId=' . urlencode($deploy_id);
            }

            $functions = [];
            foreach ($this->client->getFunctions() as $function) {
                $function_data = $function->toArray();
                $function_url = $url . '?fnId=' . urlencode($this->getCompositeId($function->getId())) . '&stepId=step';
                $function_data['steps']['step']['runtime']['url'] = $function_url;
                $function_data['id'] = $this->getCompositeId($function->getId());
                $functions[] = $function_data;
            }

            $payload = [
                'url' => $url,
                'deployType' => 'ping',
                'appName' => $this->client->getAppId(),
                'sdk' => $this->client->getSdkIdentifier(),
                'v' => '0.1',
                'framework' => 'php',
                'functions' => $functions,
                'capabilities' => [
                    'trust_probe' => 'v1',
                    'connect' => 'v1',
                    'in_band_sync' => 'v1',
                ],
            ];

            if ($deploy_id !== null) {
                $payload['deployId'] = $deploy_id;
            }

            $response = $this->sendToInngest($sync_url, $payload);

            if ($response['status'] === 200) {
                $data = json_decode($response['body'], true);
                return $this->jsonResponse([
                    'message' => 'Successfully synced',
                    'modified' => $data['modified'] ?? false,
                ], 200);
            }

            $error_data = json_decode($response['body'], true);
            return $this->jsonResponse([
                'message' => $error_data['error'] ?? 'Sync failed',
                'modified' => false,
            ], 500);
        } catch (\Exception $e) {
            return $this->jsonResponse([
                'message' => $e->getMessage(),
                'modified' => false,
            ], 500);
        }
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, string> $query
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    protected function handleCall(array $headers, string $body, array $query): array
    {
        try {
            $signature = $headers[Headers::SIGNATURE] ?? $headers['x-inngest-signature'] ?? null;
            $server_kind = $headers[Headers::SERVER_KIND] ?? $headers['x-inngest-server-kind'] ?? null;

            try {
                $this->verifier->verify($body, $signature, $server_kind);
            } catch (InngestException $e) {
                // Still retried, in case a new key is not everywhere yet, but
                // without a stack trace, because this may not be Inngest
                return $this->jsonResponse([
                    'name' => get_class($e),
                    'message' => $e->getMessage(),
                ], 500, [
                    Headers::SDK => $this->client->getSdkIdentifier(),
                    Headers::REQ_VERSION => Headers::REQ_VERSION_CURRENT,
                    Headers::NO_RETRY => 'false',
                ]);
            }

            $fn_id = $query['fnId'] ?? null;
            if ($fn_id === null) {
                return $this->jsonResponse(['error' => 'Missing fnId'], 400);
            }

            $function = $this->findFunction($fn_id);
            if ($function === null) {
                return $this->jsonResponse(['error' => 'Function not found'], 500);
            }

            $payload = json_decode($body, true);
            if (!is_array($payload)) {
                return $this->jsonResponse(['error' => 'Invalid payload'], 400);
            }

            $step_id = $query['stepId'] ?? null;

            return $this->executeFunction($function, $payload, $query, $step_id);
        } catch (\Exception $e) {
            return $this->errorResponse($e);
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $query
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    protected function executeFunction(InngestFunction $function, array $payload, array $query, ?string $step_id = null): array
    {
        $ctx_data = $payload['ctx'] ?? [];
        $run_id = $ctx_data['run_id'] ?? '';
        $qi_id = $ctx_data['qi_id'] ?? null;
        $fn_id = $query['fnId'] ?? '';

        if (!empty($ctx_data['use_api']) && $ctx_data['use_api'] === true) {
            $api_payload = $this->fetchPayloadFromApi($run_id);
            $events_data = $api_payload['events'];
            $steps_data = $api_payload['steps'];
        } else {
            $event_data = $payload['event'] ?? [];
            $events_data = $payload['events'] ?? [$event_data];
            $steps_data = $payload['steps'] ?? [];
        }

        $event = $this->hydrateEvent($events_data[0] ?? []);
        $events = array_map(fn($e) => $this->hydrateEvent($e), $events_data);

        $step_context = new StepContext(
            $run_id,
            $ctx_data['attempt'] ?? 0,
            $ctx_data['disable_immediate_execution'] ?? false,
            $ctx_data['use_api'] ?? false,
            $ctx_data['stack'] ?? [],
            $steps_data
        );

        $step = new Step($step_context);

        if ($step_id !== null && $step_id !== 'step') {
            $step->setTargetStepId($step_id);
        }

        $function_context = new FunctionContext(
            $event,
            $events,
            $step_context->getRunId(),
            $step_context->getAttempt(),
            $step
        );

        $middleware = array_merge(
            $this->client->getMiddleware(),
            $function->getMiddleware()
        );

        $step->setSendCallback(function (array $events) use ($function) {
            $events_payload = array_map(fn($e) => $e->toArray(), $events);
            foreach ($function->getMiddleware() as $mw) {
                $mw->beforeSendEvents($events_payload);
            }
            $send_error = null;
            $result = [];
            try {
                $result = $this->client->send($events);
            } catch (\Throwable $e) {
                $send_error = $e;
            }
            $event_ids = $result['ids'] ?? [];
            foreach ($function->getMiddleware() as $mw) {
                $mw->afterSendEvents($event_ids, $send_error);
            }
            if ($send_error !== null) {
                throw $send_error;
            }
            return $result;
        });

        // afterMemoization + beforeExecution fire together when the first unmemoized step is
        // encountered, which is the correct point per spec: after all memoized steps have been
        // replayed and before any new code executes.
        $step->setAfterMemoizationCallback(function () use ($middleware, $function_context) {
            foreach ($middleware as $mw) {
                $mw->afterMemoization($function_context);
            }
            foreach ($middleware as $mw) {
                $mw->beforeExecution($function_context);
            }
        });

        // transformInput — allows mutating memoized step data before execution
        foreach ($middleware as $mw) {
            $mw->transformInput($function_context, $steps_data);
        }
        $step_context->setSteps($steps_data);

        $result = null;
        $exec_error = null;

        $fiber = new \Fiber(function () use ($function, $function_context): mixed {
            return $function->execute($function_context);
        });

        $step_suspension = null;

        try {
            $step_suspension = $fiber->start();
        } catch (NonRetriableError $e) {
            $exec_error = $e;
        } catch (RetryAfterError $e) {
            $exec_error = $e;
        } catch (StepError $e) {
            $exec_error = $e;
        } catch (\Throwable $e) {
            $exec_error = $e;
        }

        // Checkpointing: for sync opcodes (StepRun only), POST results to the checkpoint API
        // and resume the fiber with the actual step data so the next step gets the real value.
        // On async opcode (Sleep, WaitForEvent, etc.) or checkpoint failure, fall back to 206.
        if ($fiber->isSuspended() && $function->isCheckpointing() && $run_id !== '') {
            while ($fiber->isSuspended() && $exec_error === null) {
                if (($step_suspension['op'] ?? null) !== 'StepRun') {
                    break; // async opcode — yield with 206 below
                }

                if (!$this->checkpointSteps($run_id, $fn_id, $qi_id, [$step_suspension])) {
                    break; // checkpoint failed — fall back to 206 below
                }

                $resume_value = $step_suspension['data'] ?? null;
                $step_suspension = null;
                try {
                    $step_suspension = $fiber->resume($resume_value);
                } catch (NonRetriableError $e) {
                    $exec_error = $e;
                } catch (RetryAfterError $e) {
                    $exec_error = $e;
                } catch (StepError $e) {
                    $exec_error = $e;
                } catch (\Throwable $e) {
                    $exec_error = $e;
                }
            }
        }

        if ($fiber->isSuspended()) {
            $step_data = [$step_suspension];
            foreach ($middleware as $mw) {
                $mw->transformOutput($function_context, $result, $exec_error, $step_data);
            }
            $response = $step_data;
            foreach ($middleware as $mw) {
                $mw->beforeResponse($response);
            }
            return $this->jsonResponse($response, 206, [
                Headers::SDK => $this->client->getSdkIdentifier(),
                Headers::REQ_VERSION => Headers::REQ_VERSION_CURRENT,
            ]);
        }

        // Fiber terminated — get return value if no error
        if ($exec_error === null) {
            $result = $fiber->getReturn();
        }

        // Fallback: if all steps were memoized and the function ran to completion, the callback
        // never fired. Call afterMemoization + beforeExecution now to preserve lifecycle order.
        if (!$step->wasAfterMemoizationCalled()) {
            foreach ($middleware as $mw) {
                $mw->afterMemoization($function_context);
            }
            foreach ($middleware as $mw) {
                $mw->beforeExecution($function_context);
            }
        }

        // afterExecution always runs
        foreach ($middleware as $mw) {
            $mw->afterExecution($function_context);
        }

        // Handle StepNotFound: target was set but step was not found
        if ($step_id !== null && $step_id !== 'step' && !$step->wasTargetStepFound()) {
            $step_data = [['id' => $step_id, 'op' => 'StepNotFound']];
            foreach ($middleware as $mw) {
                $mw->transformOutput($function_context, $result, $exec_error, $step_data);
            }
            $response = $step_data;
            foreach ($middleware as $mw) {
                $mw->beforeResponse($response);
            }
            return $this->jsonResponse($response, 206, [
                Headers::SDK => $this->client->getSdkIdentifier(),
                Headers::REQ_VERSION => Headers::REQ_VERSION_CURRENT,
            ]);
        }

        // Handle errors
        if ($exec_error !== null) {
            $error_mw = $exec_error;
            $no_step = null;
            foreach ($middleware as $mw) {
                $mw->transformOutput($function_context, $result, $error_mw, $no_step);
            }
            if ($exec_error instanceof NonRetriableError) {
                return $this->errorResponse($exec_error, false);
            }
            if ($exec_error instanceof RetryAfterError) {
                return $this->errorResponse($exec_error, true, $exec_error->getRetryAfterHeader());
            }
            if ($exec_error instanceof StepError) {
                return $this->errorResponse($exec_error, false);
            }
            return $this->errorResponse($exec_error, true);
        }

        $no_step = null;
        foreach ($middleware as $mw) {
            $mw->transformOutput($function_context, $result, $exec_error, $no_step);
        }

        if (is_array($result)) {
            $response = $result;
            foreach ($middleware as $mw) {
                $mw->beforeResponse($response);
            }
            return $this->jsonResponse($response, 200, [
                Headers::SDK => $this->client->getSdkIdentifier(),
                Headers::REQ_VERSION => Headers::REQ_VERSION_CURRENT,
            ]);
        }

        return $this->jsonResponse($result, 200, [
            Headers::SDK => $this->client->getSdkIdentifier(),
            Headers::REQ_VERSION => Headers::REQ_VERSION_CURRENT,
        ]);
    }

    protected function errorResponse(\Throwable $e, bool $retriable = true, ?string $retry_after = null): array
    {
        $error_data = ErrorFormatter::format($e);

        $headers = [
            Headers::SDK => $this->client->getSdkIdentifier(),
            Headers::REQ_VERSION => Headers::REQ_VERSION_CURRENT,
            Headers::NO_RETRY => $retriable ? 'false' : 'true',
        ];

        if ($retry_after !== null) {
            $headers[Headers::RETRY_AFTER] = $retry_after;
        }

        $status = $retriable ? 500 : 400;

        return $this->jsonResponse($error_data, $status, $headers);
    }

    /**
     * @param array<string, mixed> $event_data
     */
    protected function hydrateEvent(array $event_data): Event
    {
        return new Event(
            $event_data['name'] ?? '',
            $event_data['data'] ?? [],
            $event_data['id'] ?? null,
            $event_data['user'] ?? null,
            $event_data['ts'] ?? null
        );
    }

    protected function findFunction(string $composite_id): ?InngestFunction
    {
        // trim app name plus a '-' off the composite id
        $function_id = substr($composite_id, strlen($this->client->getAppId()) + 1);
        return $this->client->getFunction($function_id);
    }

    protected function getCompositeId(string $function_id): string
    {
        return $this->client->getAppId() . '-' . $function_id;
    }

    protected function buildServeUrl(): string
    {
        $config = $this->client->getConfig();
        $origin = $config->getServeOrigin();
        $path = $config->getServePath() ?? $this->serve_path;

        if ($origin !== null) {
            return rtrim($origin, '/') . '/' . ltrim($path, '/');
        }

        if (isset($_SERVER['HTTP_HOST'])) {
            $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            return $protocol . '://' . $_SERVER['HTTP_HOST'] . $path;
        }

        throw new \RuntimeException('Cannot determine serve URL');
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{status: int, body: string}
     */
    protected function sendToInngest(string $url, array $payload): array
    {
        $signing_key = $this->client->getConfig()->getSigningKey();
        if ($signing_key === null) {
            throw new \Exception('No signing key configured');
        }

        $body = json_encode($payload);
        $hashed_key = $this->verifier->hashSigningKey($signing_key);

        $headers = [
            'Content-Type: application/json',
            Headers::SDK . ': ' . $this->client->getSdkIdentifier(),
            Headers::AUTHORIZATION . ': Bearer ' . $hashed_key,
        ];

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
        ]);

        $response_body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return [
            'status' => $status,
            'body' => $response_body ?: '',
        ];
    }

    /**
     * Whether a request was signed by Inngest
     *
     * Always true in dev mode, where requests are not signed.
     *
     * @param array<string, string> $headers
     */
    protected function isSigned(array $headers, string $body): bool
    {
        try {
            $this->verifier->verify(
                $body,
                $headers[Headers::SIGNATURE] ?? $headers['x-inngest-signature'] ?? null,
                $headers[Headers::SERVER_KIND] ?? $headers['x-inngest-server-kind'] ?? null
            );
        } catch (\Throwable $e) {
            return false;
        }

        return true;
    }

    /**
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    protected function unauthorizedResponse(): array
    {
        return $this->jsonResponse(['message' => 'Unauthorized'], 401);
    }

    /**
     * @param mixed $data
     * @param array<string, string> $extra_headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    protected function jsonResponse(mixed $data, int $status = 200, array $extra_headers = []): array
    {
        $headers = array_merge([
            'Content-Type' => 'application/json',
        ], $extra_headers);

        return [
            'status' => $status,
            'headers' => $headers,
            'body' => json_encode($data),
        ];
    }

    /**
     * Build introspection data for sync payload
     *
     * @return array<string, mixed>
     */
    protected function buildIntrospectionData(): array
    {
        $config = $this->client->getConfig();
        $signing_key = $config->getSigningKey();
        $event_key = $config->getEventKey();

        return [
            'authentication_succeeded' => null,
            'capabilities' => ['connect' => 'v1', 'in_band_sync' => 'v1'],
            'extra' => (object)[],
            'function_count' => count($this->client->getFunctions()),
            'has_event_key' => $event_key !== null,
            'has_signing_key' => $signing_key !== null,
            'has_signing_key_fallback' => $config->getSigningKeyFallback() !== null,
            'mode' => $config->isDev() ? 'dev' : 'cloud',
            'schema_version' => '2024-05-24',
            'api_origin' => $config->getApiBaseUrl(),
            'app_id' => $this->client->getAppId(),
            'env' => $config->getEnv(),
            'event_api_origin' => $config->getEventApiBaseUrl(),
            'event_key_hash' => $event_key ? hash('sha256', $event_key) : null,
            'framework' => 'php',
            'sdk_language' => 'php',
            'sdk_version' => Headers::SDK_VERSION,
            'serve_origin' => $config->getServeOrigin(),
            'serve_path' => $config->getServePath() ?? $this->serve_path,
            'signing_key_hash' => $signing_key ? hash('sha256', $signing_key) : null,
            'signing_key_fallback_hash' => $config->getSigningKeyFallback()
                ? hash('sha256', $config->getSigningKeyFallback())
                : null,
        ];
    }

    /**
     * Fetch payload (events and steps) from the Inngest API for use_api mode
     *
     * @return array{events: array<mixed>, steps: array<mixed>}
     */
    private function fetchPayloadFromApi(string $run_id): array
    {
        $config = $this->client->getConfig();
        $api_origin = $config->getApiBaseUrl();
        $signing_key = $config->getSigningKey();

        if ($signing_key === null) {
            throw new \Exception('No signing key configured for API fetch');
        }

        $hashed_key = $this->verifier->hashSigningKey($signing_key);
        $auth_header = 'Authorization: Bearer ' . $hashed_key;

        $events_url = $api_origin . '/v0/runs/' . $run_id . '/batch';
        $steps_url = $api_origin . '/v0/runs/' . $run_id . '/actions';

        $events_ch = curl_init($events_url);
        curl_setopt_array($events_ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [$auth_header],
        ]);
        $events_response = curl_exec($events_ch);
        $events_status = curl_getinfo($events_ch, CURLINFO_HTTP_CODE);
        curl_close($events_ch);

        if ($events_status !== 200) {
            throw new \Exception("Failed to fetch events from API: HTTP {$events_status}");
        }

        $steps_ch = curl_init($steps_url);
        curl_setopt_array($steps_ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [$auth_header],
        ]);
        $steps_response = curl_exec($steps_ch);
        $steps_status = curl_getinfo($steps_ch, CURLINFO_HTTP_CODE);
        curl_close($steps_ch);

        if ($steps_status !== 200) {
            throw new \Exception("Failed to fetch steps from API: HTTP {$steps_status}");
        }

        return [
            'events' => json_decode($events_response, true) ?? [],
            'steps' => json_decode($steps_response, true) ?? [],
        ];
    }

    /**
     * @param array<mixed> $steps
     */
    private function checkpointSteps(string $run_id, string $fn_id, ?string $qi_id, array $steps): bool
    {
        $config = $this->client->getConfig();
        $api_origin = $config->getApiBaseUrl();
        $signing_key = $config->getSigningKey();

        if ($signing_key === null) {
            return false;
        }

        $url = $api_origin . '/v1/checkpoint/' . $run_id . '/async';
        $body = json_encode([
            'run_id' => $run_id,
            'fn_id' => $fn_id,
            'qi_id' => $qi_id,
            'steps' => $steps,
        ]);

        $delays = [100000, 200000, 400000]; // microseconds: 100ms, 200ms, 400ms

        for ($attempt = 0; $attempt <= 3; $attempt++) {
            $hashed_key = $this->verifier->hashSigningKey($signing_key);
            $headers = [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $hashed_key,
                Headers::SDK . ': ' . $this->client->getSdkIdentifier(),
            ];

            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => $headers,
            ]);
            $curl_response = curl_exec($ch);
            $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($status === 200 || $status === 204) {
                return true;
            }

            // On 401, try fallback signing key
            if ($status === 401) {
                $fallback_key = $config->getSigningKeyFallback();
                if ($fallback_key !== null) {
                    $hashed_fallback = $this->verifier->hashSigningKey($fallback_key);
                    $fallback_headers = [
                        'Content-Type: application/json',
                        'Authorization: Bearer ' . $hashed_fallback,
                        Headers::SDK . ': ' . $this->client->getSdkIdentifier(),
                    ];
                    $ch2 = curl_init($url);
                    curl_setopt_array($ch2, [
                        CURLOPT_POST => true,
                        CURLOPT_POSTFIELDS => $body,
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_HTTPHEADER => $fallback_headers,
                    ]);
                    curl_exec($ch2);
                    $fallback_status = curl_getinfo($ch2, CURLINFO_HTTP_CODE);
                    curl_close($ch2);
                    if ($fallback_status === 200 || $fallback_status === 204) {
                        return true;
                    }
                }
            }

            if ($attempt < 3 && isset($delays[$attempt])) {
                usleep($delays[$attempt]);
            }
        }

        return false;
    }

    /**
     * Detect deployment platform from environment variables
     *
     * @return string|null
     */
    protected function detectPlatform(): ?string
    {
        $platform_checks = [
            'vercel' => 'VERCEL',
            'aws-lambda' => 'AWS_LAMBDA_FUNCTION_NAME',
            'cloudflare-workers' => 'CLOUDFLARE_WORKERS',
            'cloudflare-pages' => 'CF_PAGES',
            'netlify' => 'NETLIFY',
            'render' => 'RENDER',
            'fly' => 'FLY_APP_NAME',
            'railway' => 'RAILWAY_ENVIRONMENT',
        ];

        foreach ($platform_checks as $platform => $env_var) {
            $value = getenv($env_var);
            if ($value !== false && $value !== '') {
                return $platform;
            }
        }

        return null;
    }
}
