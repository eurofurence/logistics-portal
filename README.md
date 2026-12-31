# Eurofurence Logistics Portal

[![Docker release](https://github.com/eurofurence/logistics-portal/actions/workflows/docker-release.yml/badge.svg)](https://github.com/eurofurence/logistics-portal/actions/workflows/docker-release.yml)

The Logistics Portal supports Eurofurence teams with material orders, inventory, and invoice management. It also includes a self-service portal for club members.

## What the portal covers

- **Logistics and finance (`/app`)** — Organize material orders by event, manage order requests and approvals, track inventory and storage locations, and archive invoices.
- **Administration (`/admin`)** — Manage users, roles, departments, allowlists, and mappings between Eurofurence Identity groups and local roles.
- **Member portal (`/members`)** — Activate membership accounts, update profile details, and manage sign-in methods, including passkeys and authenticator apps.

The application runs on Laravel 12 with Octane and Swoole. The staff panels use Filament 4. Frontend assets are built with Vite using Vue 3, Inertia, and Tailwind CSS 4. The local Sail stack provides PHP 8.5, Node.js 24, MySQL 8.0, and Redis.

## Local development

Use Docker with Compose v2 and run the commands from the repository root in Bash. On Windows, use WSL 2 with Docker integration enabled.

1. Copy the environment template.

   ```bash
   cp .env.example .env
   ```

   Set `DB_HOST=mysql` in `.env` so the application connects to the Compose database. Set `WWWUSER` and `WWWGROUP` to the values reported by `id -u` and `id -g`. If the default ports are occupied, set `APP_PORT`, `FORWARD_DB_PORT`, or `FORWARD_REDIS_PORT` as needed. Keep `APP_URL` aligned with the address you use in the browser, including any custom port.

2. On a fresh checkout, install the dependencies that provide Sail and its Docker build files. The lockfile includes the licensed `filament/blueprint` development package. Configure authorized access to `packages.filamentphp.com` through Composer's project-local `auth.json` or `COMPOSER_AUTH` before installing.

   ```bash
   docker run --rm --user "$(id -u):$(id -g)" \
     --env COMPOSER_HOME=/tmp/composer --env COMPOSER_AUTH \
     --volume "$PWD:/app" --workdir /app composer:2 \
     install --ignore-platform-reqs --no-scripts --no-interaction
   ```

3. Start Sail and finish setting up the application in the project runtime. Wait for the first MySQL initialization to complete before running migrations.

   ```bash
   vendor/bin/sail up -d
   vendor/bin/sail composer install --no-interaction
   vendor/bin/sail artisan key:generate --no-interaction
   vendor/bin/sail artisan migrate --no-interaction
   vendor/bin/sail npm ci
   vendor/bin/sail npm run build
   vendor/bin/sail restart laravel.test
   ```

4. Open the address configured in `APP_URL`. The example environment uses `IDENTITY_MODE=false` for local sign-in via `/app/login`. To create a local account, enter a development password when prompted by Bash.

   ```bash
   read -rsp 'Local portal password: ' portal_password; printf '\n'
   vendor/bin/sail artisan make:filament-user --panel=app \
     --name='Local Developer' --email=developer@example.test \
     --password="$portal_password" --no-interaction
   unset portal_password
   vendor/bin/sail artisan whitelist:add developer@example.test --no-interaction
   ```

   The allowlist is enabled by default. To use `/admin` on a fresh local database, seed the initial roles with `vendor/bin/sail artisan db:seed --class=RoleSeeder --no-interaction`, then use `user:add_role` with the local user's ID and the `Master` role.

Run `vendor/bin/sail npm run dev` in a separate terminal while working on frontend assets. Stop the local stack with `vendor/bin/sail stop`.

### Integrations

Use [.env.example](.env.example) for the available settings. Enable `IDENTITY_MODE=true` and configure the `IDENTITY_*` settings to use Eurofurence Identity. Set up an SMTP service to exercise email flows locally, since the example mail settings refer to Mailpit and the Compose stack provides only the application, MySQL, and Redis. S3-compatible storage, SFTP backups, Sentry, and Web Push have their own settings in the same template.

## Tests

Run Pest against the dedicated `testing` database created during the first MySQL container initialization. The environment override selects it explicitly because [phpunit.xml](phpunit.xml) defaults to the `mysql` schema and feature tests refresh the database.

```bash
vendor/bin/sail exec -e DB_DATABASE=testing laravel.test php artisan test --compact --no-interaction
```

Append a test file path or `--filter=TestName` to run a subset.

## Releases and contributions

Publishing a GitHub release with a `vMAJOR.MINOR.PATCH-dev` or `vMAJOR.MINOR.PATCH-live` tag triggers the Docker Hub build and publish workflow. Development images use a repository name with a `-dev` suffix. [Docker release workflow](.github/workflows/docker-release.yml)

- [Custom Artisan commands](COMMANDS.md)
- [Contributing guidelines](CONTRIBUTING.md)
- [Code of conduct](code_of_conduct.md)
- [MIT license](licence.md)
