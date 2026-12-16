<?php

declare(strict_types=1);

use App\Facades\SSH;
use App\Models\Deployment;
use App\Models\Site;
use Composer\Autoload\ClassLoader;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use ShipperCli\VitoDeploy\Provider;

uses(RefreshDatabase::class);

// Use Vito's Pest, PHPUnit and Guzzle. Only load the plugin and its contracts.
$root = getenv('SHIPPER_PROVIDER_ROOT');
$loader = new ClassLoader;
$loader->addPsr4('ShipperCli\\VitoDeploy\\', $root.'/src');
$loader->addPsr4('ShipperCli\\Contracts\\', $root.'/vendor/shippercli/contracts/src');
$loader->register();

test('Shipper deployment through the Vito API', function (string $scenario) {
    SSH::fake();
    Http::preventStrayRequests();
    $site = Site::factory()->create([
        'server_id' => $this->server->id,
        'domain' => 'api.example.com',
        'branch' => 'main',
    ]);
    $site->deploymentScript->update(['content' => $scenario === 'empty' ? '' : 'echo local']);
    $projectId = $this->server->project_id;
    $abilities = $scenario === 'readonly' ? ['read'] : ['read', 'write'];
    $abilities[] = 'project:'.($scenario === 'scope' ? $projectId + 1 : $projectId);
    $token = $this->user->createToken('fixture', $abilities)->plainTextToken;

    $trace = [];
    $handler = function (RequestInterface $request) use (&$trace) {
        auth()->forgetGuards();
        $server = ['HTTPS' => 'on'];
        foreach ($request->getHeaders() as $name => $values) {
            $key = strtoupper(str_replace('-', '_', $name));
            $server[in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $key : 'HTTP_'.$key] = implode(', ', $values);
        }
        $response = $this->call($request->getMethod(), (string) $request->getUri(), [], [], [], $server, (string) $request->getBody());
        $trace[] = [$request->getMethod(), $request->getUri()->getPath(), $response->status()];

        return Create::promiseFor(new Response($response->status(), [], $response->getContent()));
    };
    $provider = new Provider(['url' => 'https://vito.test', 'api_key' => $token], new Client(['handler' => $handler]));
    $context = new class([
        'site_id' => $site->id,
        'server_id' => $site->server_id,
        'project_id' => $projectId,
        'domain' => $site->domain,
        'branch' => $scenario === 'mismatch' ? 'develop' : 'main',
    ]) {
        public function __construct(private array $settings) {}
        public function get(string $key): mixed { return $this->settings[$key]; }
        public function branch(): string { return $this->get('branch'); }
        public function name(): string { return 'api'; }
        public function path(): string { return '.'; }
    };

    $path = "/api/projects/$projectId/servers/$site->server_id/sites/$site->id";
    $deployments = "$path/deployments";
    $lookup = ['GET', $path, 200];
    $list = ['GET', $deployments, 200];
    expect($provider->validate($context, $context))->toBe([]);
    if ($scenario === 'success') {
        expect($provider->plan($context, $context)['domain'])->toBe($site->domain);
        expect($provider->status($context, $context))->toBe(['status' => 'none']);
        expect(Deployment::count())->toBe(0);
    }

    expect($provider->apply($context, $context))->toBe($scenario === 'success');
    if ($scenario === 'success') {
        $deployment = Deployment::sole();
        expect($deployment->site_id)->toBe($site->id);
        expect($provider->status($context, $context))->toBe(['deployment_id' => $deployment->id, 'status' => 'finished']);
        expect($trace)->toBe([
            $lookup, $lookup, $list, $lookup, ['POST', $deployments, 201],
            ['GET', "$deployments/$deployment->id", 200], $lookup, $list,
        ]);
    } else {
        expect(Deployment::count())->toBe(0);
        expect($trace)->toBe(match ($scenario) {
            'readonly' => [$lookup, ['POST', $deployments, 403]],
            'scope' => [['GET', $path, 403]],
            'empty' => [$lookup, ['POST', $deployments, 422]],
            'mismatch' => [$lookup],
        });
        expect($provider->getLastError())->toContain(match ($scenario) {
            'readonly', 'scope' => '403',
            'empty' => '422',
            'mismatch' => 'branch',
        });
    }
    expect($provider->destroy($context, $context))->toBeFalse();
    expect($site->fresh())->not->toBeNull();
})->with(['success', 'readonly', 'scope', 'empty', 'mismatch']);
