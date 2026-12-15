# Push notifications: operations

## VAPID configuration

The application reads `WEB_PUSH_PUBLIC_KEY`, `WEB_PUSH_PRIVATE_KEY`, and
`WEB_PUSH_SUBJECT` from `backend/.env`, matching `config/services.php`. The
example file keeps all three values empty. Generate a key pair from the backend
directory after Composer dependencies are installed:

```sh
php -r 'require "vendor/autoload.php"; echo json_encode(\Minishlink\WebPush\VAPID::createVapidKeys(), JSON_PRETTY_PRINT), PHP_EOL;'
```

Copy the generated public and private values into the local, untracked
`backend/.env`; set the subject to an application URL or a `mailto:` address.
Keep the private key out of source control, issue reports, CI logs, and shared
screenshots. Reuse the same pair across deployments so existing subscriptions
remain valid. Never generate a new pair at application startup.

## Queue worker and scheduler

The Compose `queue-worker` runs `php artisan queue:work database --sleep=3 --tries=100 --timeout=60`.
The connection is `database`, matching
`QUEUE_CONNECTION=database`; `SendPushNotification` sets its job timeout to 30
seconds, which takes precedence over the worker's `--timeout=60`. The high tries
limit leaves attempt decisions to the job. The
`scheduler` runs `php artisan schedule:work`. Both use the PHP image and
application mount, wait for MySQL health, and restart with `unless-stopped`.

Start or rebuild them with `docker compose up -d --build queue-worker scheduler`.
After deploying application code, use the following command to let active jobs
finish before workers restart:

```sh
docker compose exec queue-worker php artisan queue:restart
```

Check their state and logs with `docker compose ps queue-worker scheduler` and
`docker compose logs --tail=100 queue-worker scheduler`.

The shared checkout may not have `backend/vendor/minishlink/web-push`. Install
the locked dependencies before running the application or generating keys:

```sh
cd backend
composer install --no-interaction --no-progress --prefer-dist
```

CI also installs with `--no-dev` and checks that `Minishlink\WebPush\WebPush`
autoloads, so the package must remain in Composer `require`.

## HTTPS and trusted proxies

Browsers require HTTPS for Web Push except on `localhost`. In production,
terminate TLS at the reverse proxy or load balancer and keep the application
nginx endpoint reachable only through that proxy. Nginx forwards
`X-Forwarded-Proto` to PHP-FPM. Laravel accepts forwarded headers only from the
immediate proxy IPs or CIDRs listed in `TRUSTED_PROXIES` in `backend/.env`.
Separate entries with commas. An unset or empty value trusts no proxy, so a
client-supplied `X-Forwarded-Proto: https` does not make the request secure.

Use the address or CIDR that PHP-FPM sees as the nginx peer; configure a stable
private address or subnet where possible. Ensure the nginx endpoint cannot be
reached directly by untrusted clients when it forwards a header from an
upstream load balancer. `*` trusts the calling address for every request and
can let a client spoof HTTPS; do not use it as the default. The application
trusts only `X-Forwarded-For`, `X-Forwarded-Host`, `X-Forwarded-Port`, and
`X-Forwarded-Proto` from configured proxies.

For local Docker verification after building the PHP image, run:

```sh
docker compose exec php php -i | grep -F 'zend.exception_ignore_args => On => On'
```

This confirms the PHP setting that prevents exception traces from retaining
string arguments such as push endpoint and key material. The CI runtime job
builds the image and checks the same directive.
