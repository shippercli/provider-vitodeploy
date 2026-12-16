# VitoDeploy for Shipper

Deploy a Git-backed site that already exists in VitoDeploy. The provider checks the target before running the site's deployment script. It does not upload local changes.

**Beta.** Integration tests run against VitoDeploy 4.3.0’s API in-process with SQLite. They cover planning, deployment, polling and status, plus read-only access, project scope, empty scripts and branch mismatches. SSH is simulated. Network transport and deployment to a live server remain unverified.

## Install the beta

Use PHP 8.3 or later and Composer. Run these commands in your application directory to install the [provider](https://github.com/shippercli/provider-vitodeploy) from Git.

```bash
composer config repositories.vitodeploy git https://github.com/shippercli/provider-vitodeploy.git
composer require 'shippercli/cli:^1.0.10' 'shippercli/provider-vitodeploy:0.1.0-beta.1'
```

Install both packages in the same Composer project so Shipper can discover the plugin.

## Configure a site

1. In VitoDeploy, confirm that the site has a working deployment script and tracks the intended branch. Find the project, server and site IDs in your instance's API explorer at `/api/docs`.
2. Under Settings → API Keys, create a project-scoped key. Read access is enough for plan and status. Apply requires read and write access. Supply the key through the `VITO_API_KEY` environment variable.
3. Save this example as `shipper.yml`. Replace the HTTPS origin, numeric IDs, domain and branch. Use a separate profile with its own IDs for each target.

```yaml
providers:
  vitodeploy:
    url: https://vito.example.com
    api_key: "${VITO_API_KEY}"
projects:
  api:
    provider: vitodeploy
    profiles:
      production:
        project_id: 1
        server_id: 2
        site_id: 3
        domain: api.example.com
        branch: main
```

## Preview and deploy

```bash
vendor/bin/shipper validate
vendor/bin/shipper plan api --profile=production
vendor/bin/shipper status api --profile=production
vendor/bin/shipper apply api --profile=production
```

Validate checks local configuration. Plan reads the site and checks its server, ID, domain and branch. Review the target before confirming apply. Apply checks the site again, requests one deployment and polls its ID every three seconds for about ten minutes. Only `finished` counts as success. The configured script controls what actually runs. Shipper does not pin a commit or change the remote branch.

Status reports the latest deployment on the site, including deployments started elsewhere. An empty history returns `none`. For a timeout or interrupted request, check VitoDeploy before retrying. The deployment may still be running. A 403 can indicate insufficient project access. For a 422, check the deployment script. Review failure logs in VitoDeploy.

This plugin does not provision infrastructure, manage databases or environment variables, roll back releases, or delete sites. Destroy always refuses.

## Test the provider

Run `composer install` and `composer test` from this checkout. The unit suite uses a mock HTTP handler.

Run `bash integration/run.sh` with PHP 8.5, Composer, Git and the PHP extensions FTP, Intl, ZIP and PDO SQLite. The runner downloads a pinned VitoDeploy checkout and its locked dependencies, runs the upstream deployment tests and Shipper integration tests, then removes the checkout. The tests use temporary local fixtures and require no account credentials.

For live verification use a disposable staging site, run the four commands above with its profile, then run `status` again. Match the ID and branch in VitoDeploy and check the application response. If another deployment started, use the deployment history to identify your run.
