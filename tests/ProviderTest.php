<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShipperCli\Contracts\CapabilityManifest;
use ShipperCli\VitoDeploy\Plugin;
use ShipperCli\VitoDeploy\Provider;

final class ProviderTest extends TestCase
{
    private const SITE = ['id' => 3, 'server_id' => 2, 'domain' => 'api.example.com', 'branch' => 'main'];

    private const DONE = ['site_id' => 3, 'id' => 10, 'status' => 'finished'];

    private const CONFIG = ['url' => 'https://vito.example.com/', 'api_key' => 'fake-token'];

    private array $history = [];

    public array $settings = ['project_id' => 1, 'server_id' => 2, 'site_id' => 3, 'domain' => 'api.example.com'];

    public function path(): string
    {
        return '.';
    }

    public function branch(): string
    {
        return 'main';
    }

    public function get(string $key): mixed
    {
        return $this->settings[$key] ?? null;
    }

    private function provider(mixed ...$responses): Provider
    {
        $stack = HandlerStack::create(new MockHandler(array_map(fn ($r) => is_array($r) ? new Response(200, [], json_encode($r, JSON_THROW_ON_ERROR)) : $r, $responses)));
        $stack->push(Middleware::history($this->history));

        return new Provider(self::CONFIG, new Client(['handler' => $stack]));
    }

    public function test_discovery_and_plan(): void
    {
        $provider = $this->provider(self::SITE);
        self::assertSame(['vitodeploy' => Provider::class], (new Plugin)->providers());
        CapabilityManifest::from($provider->capabilities());
        $plan = $provider->plan($this, $this);
        self::assertSame('api.example.com', $plan['domain']);
        self::assertFalse($provider->destroy($this, $this));
        self::assertCount(1, $this->history);
        $request = $this->history[0]['request'];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('Bearer fake-token', $request->getHeaderLine('Authorization'));
        self::assertSame('https://vito.example.com/api/projects/1/servers/2/sites/3', (string) $request->getUri());
    }

    public function test_polls_only_created_deployment(): void
    {
        $provider = $this->provider(self::SITE, ['status' => 'deploying'] + self::DONE, self::DONE);
        self::assertTrue($provider->apply($this, $this));
        self::assertSame(['GET', 'POST', 'GET'], array_map(fn ($r) => $r['request']->getMethod(), $this->history));
        $path = '/api/projects/1/servers/2/sites/3/deployments';
        self::assertSame($path, $this->history[1]['request']->getUri()->getPath());
        self::assertSame($path.'/10', $this->history[2]['request']->getUri()->getPath());
    }

    public function test_expired_poll_budget_does_not_repeat_the_request(): void
    {
        $handler = new MockHandler([
            new Response(200, [], json_encode(self::SITE, JSON_THROW_ON_ERROR)),
            new Response(200, [], json_encode(['status' => 'deploying'] + self::DONE, JSON_THROW_ON_ERROR)),
        ]);
        $provider = new Provider(self::CONFIG, new Client(['handler' => $handler]), pollSeconds: 0);
        self::assertFalse($provider->apply($this, $this));
        self::assertStringContainsString('Deployment 10 timed out', $provider->getLastError());
    }

    public static function failures(): iterable
    {
        foreach (['branch' => 'other', 'server_id' => 4, 'domain' => 'other.example.com', 'id' => 9] as $k => $v) {
            yield $k => [[$k => $v] + self::SITE];
        }
        foreach ([401, 403, 404, 422, 429, 500] as $code) {
            yield "HTTP $code" => [self::SITE, new Response($code, [], 'fake-token')];
        }
        yield 'redirect' => [new Response(302, ['Location' => 'https://other.example.com'])];
        yield 'malformed' => [new Response(200, [], 'bad')];
        yield 'failed' => [self::SITE, ['status' => 'failed'] + self::DONE];
        yield 'unknown' => [self::SITE, ['status' => 'queued'] + self::DONE];
        yield 'wrong site' => [self::SITE, ['site_id' => 9] + self::DONE];
        yield 'wrong deployment' => [self::SITE, ['status' => 'deploying'] + self::DONE, ['id' => 11] + self::DONE];
    }

    #[DataProvider('failures')]
    public function test_stops_on_failure(mixed ...$responses): void
    {
        $provider = $this->provider(...$responses);
        self::assertFalse($provider->apply($this, $this));
        self::assertNotSame('', $provider->getLastError());
        self::assertStringNotContainsString('fake-token', $provider->getLastError());
        self::assertCount(count($responses), $this->history);
    }

    public function test_validation_before_network(): void
    {
        foreach (['url' => 'http://example.org', 'api_key' => '$'.'{TOKEN}'] as $k => $v) {
            self::assertNotEmpty((new Provider([$k => $v] + self::CONFIG))->validate($this, $this));
        }
        $this->settings['site_id'] = '../4';
        self::assertFalse($this->provider()->apply($this, $this));
        self::assertSame([], $this->history);
    }

    public function test_status_omits_private_log(): void
    {
        $provider = $this->provider(self::SITE, ['data' => []], self::SITE, ['data' => [self::DONE + ['log' => 'private']]]);
        self::assertSame(['status' => 'none'], $provider->status($this, $this));
        self::assertSame(['deployment_id' => 10, 'status' => 'finished'], $provider->status($this, $this));
    }
}
