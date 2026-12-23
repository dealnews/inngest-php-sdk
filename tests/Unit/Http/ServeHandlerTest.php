<?php

declare(strict_types=1);

namespace DealNews\Inngest\Tests\Unit\Http;

use DealNews\Inngest\Client\Inngest;
use DealNews\Inngest\Config\Config;
use DealNews\Inngest\Function\InngestFunction;
use DealNews\Inngest\Function\TriggerEvent;
use DealNews\Inngest\Http\ServeHandler;
use DealNews\Inngest\Http\SignatureVerifier;
use PHPUnit\Framework\TestCase;

/**
 * Tests for ServeHandler class
 *
 * Verifies that only Inngest gets details about an app:
 * - Introspection and in-band sync need a valid signature
 * - Out-of-band sync works unsigned, and its answer has no details
 * - Refused calls do not include a stack trace
 * - Dev mode does not need signatures
 */
class ServeHandlerTest extends TestCase
{
    protected const SIGNING_KEY = 'signkey-test-0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
    protected const OTHER_KEY = 'signkey-test-fedcba9876543210fedcba9876543210fedcba9876543210fedcba9876543210';
    protected const PATH = '/api/inngest';

    protected function handler(bool $is_dev = false, ?string $api_base_url = null): ServeHandler
    {
        $client = new Inngest('test-app', new Config(
            event_key: 'test-event-key',
            signing_key: self::SIGNING_KEY,
            api_base_url: $api_base_url,
            is_dev: $is_dev,
            serve_origin: 'https://example.com'
        ));

        $client->registerFunction(new InngestFunction(
            id: 'private-job',
            handler: fn ($ctx) => 'job ran',
            triggers: [new TriggerEvent('test/event')]
        ));

        return new ServeHandler($client, self::PATH);
    }

    /**
     * @return array<string, string>
     */
    protected function sign(string $body, string $key = self::SIGNING_KEY): array
    {
        $verifier = new SignatureVerifier(new Config(signing_key: $key));

        return ['X-Inngest-Signature' => $verifier->signRequest($body, $key)];
    }

    /**
     * @param array<string, mixed> $response
     */
    protected function assertRefused(array $response): void
    {
        $this->assertSame(401, $response['status']);
        $this->assertSame('{"message":"Unauthorized"}', $response['body']);
        $this->assertSame(['Content-Type' => 'application/json'], $response['headers']);
    }

    public function testIntrospectionIsRefusedWithoutAValidSignature(): void
    {
        $this->assertRefused($this->handler()->handle('GET', self::PATH, []));
        $this->assertRefused($this->handler()->handle('GET', self::PATH, ['X-Inngest-Signature' => 'nonsense']));
        $this->assertRefused($this->handler()->handle('GET', self::PATH, ['X-Inngest-Signature' => 't[]=1&s[]=1']));
        $this->assertRefused($this->handler()->handle('GET', self::PATH, $this->sign('', self::OTHER_KEY)));
        $this->assertRefused($this->handler()->handle('GET', self::PATH, ['X-Inngest-Server-Kind' => 'dev']));
    }

    public function testIntrospectionAnswersInngest(): void
    {
        $response = $this->handler()->handle('GET', self::PATH, $this->sign(''));
        $data     = json_decode($response['body'], true);

        $this->assertSame(200, $response['status']);
        $this->assertTrue($data['authentication_succeeded']);
        $this->assertSame('test-app', $data['app_id']);
        $this->assertSame(1, $data['function_count']);
    }

    public function testInBandSyncIsRefusedWithoutAValidSignature(): void
    {
        $kind = ['X-Inngest-Sync-Kind' => 'in-band'];

        $this->assertRefused($this->handler()->handle('PUT', self::PATH, $kind));
        $this->assertRefused($this->handler()->handle('PUT', self::PATH, ['x-inngest-sync-kind' => 'in-band']));
        $this->assertRefused($this->handler()->handle('PUT', self::PATH, $kind + $this->sign('{}', self::OTHER_KEY), '{}'));

        // signed, but for a different body
        $this->assertRefused($this->handler()->handle('PUT', self::PATH, $kind + $this->sign('{}'), '{"url":"x"}'));
    }

    public function testInBandSyncAnswersInngest(): void
    {
        $body     = '{"url":"https://example.com/api/inngest"}';
        $headers  = ['X-Inngest-Sync-Kind' => 'in-band'] + $this->sign($body);
        $response = $this->handler()->handle('PUT', self::PATH, $headers, $body);
        $data     = json_decode($response['body'], true);

        $this->assertSame(200, $response['status']);
        $this->assertSame('test-app-private-job', $data['functions'][0]['id']);
    }

    /**
     * Inngest and deploy scripts may start one unsigned. This one can not reach
     * Inngest, which is enough to see that it was tried and what it answers.
     */
    public function testOutOfBandSyncIsTriedUnsignedAndHasNoDetails(): void
    {
        $response = $this->handler(api_base_url: 'http://127.0.0.1:1')->handle('PUT', self::PATH, []);

        $this->assertSame(500, $response['status']);
        $this->assertSame('{"message":"Sync failed","modified":false}', $response['body']);
    }

    public function testUnsignedCallIsRefusedWithoutAStackTrace(): void
    {
        $response = $this->handler()->handle('POST', self::PATH, [], '{}', ['fnId' => 'test-app-private-job']);
        $data     = json_decode($response['body'], true);

        $this->assertSame(500, $response['status']);
        $this->assertSame('false', $response['headers']['X-Inngest-No-Retry']);
        $this->assertSame(['name', 'message'], array_keys($data));
    }

    public function testSignedCallRunsTheFunction(): void
    {
        $body     = '{"ctx":{"run_id":"1"},"event":{"name":"test/event","data":{}},"steps":{}}';
        $response = $this->handler()->handle('POST', self::PATH, $this->sign($body), $body, ['fnId' => 'test-app-private-job']);

        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('job ran', $response['body']);
    }

    public function testDevModeDoesNotNeedSignatures(): void
    {
        $dev      = ['X-Inngest-Server-Kind' => 'dev'];
        $response = $this->handler(is_dev: true)->handle('GET', self::PATH, $dev);

        $this->assertSame(200, $response['status']);

        $response = $this->handler(is_dev: true)->handle('PUT', self::PATH, $dev + ['X-Inngest-Sync-Kind' => 'in-band']);

        $this->assertSame(200, $response['status']);
    }
}
