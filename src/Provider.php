<?php

declare(strict_types=1);

namespace ShipperCli\VitoDeploy;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;
use ShipperCli\Contracts\CapabilityManifest;
use ShipperCli\Contracts\DeploymentProviderInterface;
use ShipperCli\Contracts\DeploymentStatusProviderInterface;
use ShipperCli\Contracts\ProviderCapabilitiesInterface;

final class Provider implements DeploymentProviderInterface, DeploymentStatusProviderInterface, ProviderCapabilitiesInterface
{
    private string $error = '';

    public function __construct(private readonly array $config = [], private readonly ClientInterface $http = new Client, private readonly int $pollSeconds = 600) {}

    public function getName(): string
    {
        return 'vitodeploy';
    }

    public function getLastError(): string
    {
        return $this->error;
    }

    public function capabilities(): array
    {
        return array_replace(array_fill_keys(CapabilityManifest::CAPABILITIES, ['state' => 'unsupported']), [
            'app_deploy' => ['state' => 'partial', 'notes' => 'Runs an existing Git site deployment script.'],
            'profiles' => ['state' => 'supported'],
            'observability' => ['state' => 'partial', 'notes' => 'Latest deployment status only.'],
        ]);
    }

    private static function id(mixed $value): bool
    {
        return (is_int($value) || is_string($value)) && filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false;
    }

    public function validate(object $project, object $profile): array
    {
        $errors = [];
        $url = $this->config['url'] ?? '';
        if (! is_string($url) || ! filter_var($url, FILTER_VALIDATE_URL) || ! preg_match('~^https://[a-zA-Z0-9.-]+(:[0-9]+)?/?$~D', $url)) {
            $errors[] = 'Set url to the HTTPS origin of your VitoDeploy instance.';
        }
        $token = $this->config['api_key'] ?? '';
        if (! is_string($token) || ! preg_match('/^[!-~]+$/D', $token) || str_contains($token, '$')) {
            $errors[] = 'Set a VitoDeploy api_key via an environment variable.';
        }
        foreach (['project_id', 'server_id', 'site_id'] as $key) {
            if (! self::id($profile->get($key))) {
                $errors[] = "Set a positive integer $key on the profile.";
            }
        }
        foreach (['branch' => $profile->branch(), 'domain' => $profile->get('domain')] as $key => $value) {
            if (! is_string($value) || trim($value) === '' || str_contains($value, '$')) {
                $errors[] = "Set a valid $key on the profile.";
            }
        }

        return $errors;
    }

    private function request(string $url, string $method = 'GET', float $timeout = 20): array
    {
        try {
            $response = $this->http->request($method, $url, [
                'headers' => ['Authorization' => 'Bearer '.$this->config['api_key'], 'Accept' => 'application/json'],
                'allow_redirects' => false, 'http_errors' => false, 'connect_timeout' => min(5, $timeout), 'timeout' => $timeout,
            ]);
        } catch (GuzzleException $e) {
            throw new RuntimeException('VitoDeploy connection failed. Check status before retrying.');
        }
        $code = $response->getStatusCode();
        if ($code < 200 || $code >= 300) {
            throw new RuntimeException("VitoDeploy $method returned HTTP $code.");
        }
        $data = json_decode((string) $response->getBody(), true);
        if (! is_array($data)) {
            throw new RuntimeException('Invalid VitoDeploy response.');
        }

        return $data;
    }

    private function target(object $project, object $profile): string
    {
        $errors = $this->validate($project, $profile);
        if ($errors) {
            throw new RuntimeException(implode(' ', $errors));
        }
        $url = sprintf('%s/api/projects/%d/servers/%d/sites/%d', rtrim($this->config['url'], '/'),
            $profile->get('project_id'), $profile->get('server_id'), $profile->get('site_id'));
        $site = $this->request($url);
        foreach (['id' => (int) $profile->get('site_id'), 'server_id' => (int) $profile->get('server_id'),
            'domain' => $profile->get('domain'), 'branch' => $profile->branch()] as $key => $expected) {
            if (($site[$key] ?? null) !== $expected) {
                throw new RuntimeException("VitoDeploy site $key does not match the profile.");
            }
        }

        return $url.'/deployments';
    }

    public function plan(object $project, object $profile): array
    {
        $this->target($project, $profile);

        return ['provider' => $this->getName(), 'project' => $project->name(), 'profile' => $profile->name(),
            'branch' => $profile->branch(), 'path' => $project->path(), 'domain' => $profile->get('domain'),
            'server_id' => $profile->get('server_id'), 'actions' => [
                sprintf('Run VitoDeploy script for project %d, site %d.', $profile->get('project_id'), $profile->get('site_id')),
                'Wait for deployment to finish.',
            ]];
    }

    private function deployment(mixed $data, object $profile, ?int $id = null): array
    {
        if (! is_array($data) || ! is_int($data['id'] ?? null) || $data['id'] < 1 ||
            ($id !== null && $id !== $data['id']) || ($data['site_id'] ?? null) !== (int) $profile->get('site_id') ||
            ! in_array($data['status'] ?? null, ['deploying', 'finished', 'failed'], true)) {
            throw new RuntimeException('Unexpected VitoDeploy deployment response.');
        }

        return ['deployment_id' => $data['id'], 'status' => $data['status']];
    }

    public function status(object $project, object $profile): array
    {
        $list = $this->request($this->target($project, $profile));
        if (! is_array($list['data'] ?? null) || ! array_is_list($list['data'])) {
            throw new RuntimeException('Invalid deployment list.');
        }

        return $list['data'] === [] ? ['status' => 'none'] : $this->deployment($list['data'][0], $profile);
    }

    public function apply(object $project, object $profile): bool
    {
        $this->error = '';
        try {
            $url = $this->target($project, $profile);
            $result = $this->deployment($this->request($url, 'POST'), $profile);
            $id = $result['deployment_id'];
            $deadline = hrtime(true) + $this->pollSeconds * 1_000_000_000;
            while ($result['status'] === 'deploying') {
                if ($deadline - hrtime(true) <= 3_000_000_000) {
                    throw new RuntimeException("Deployment $id timed out.");
                }
                sleep(3);
                $remaining = ($deadline - hrtime(true)) / 1_000_000_000;
                if ($remaining < 0.1) {
                    throw new RuntimeException("Deployment $id timed out.");
                }
                $result = $this->deployment($this->request("$url/$id", timeout: min(20, $remaining)), $profile, $id);
            }
            if ($result['status'] !== 'finished') {
                throw new RuntimeException("Deployment $id failed.");
            }

            return true;
        } catch (RuntimeException $e) {
            $this->error = $e->getMessage().' Check VitoDeploy before retrying.';

            return false;
        }
    }

    public function destroy(object $project, object $profile): bool
    {
        $this->error = 'VitoDeploy sites are externally managed. Destroy is unsupported.';

        return false;
    }
}
