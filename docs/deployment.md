# Deployment

noerd is deployed like any other Laravel application. This page lists what it needs on top of that: a build of its frontend,
a cache of its YAML files, a worker, the scheduler and, with several servers, shared files.

## Build and Caches

```bash
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan migrate --force
php artisan optimize
```

`php artisan optimize` also runs `noerd:cache`, which stores the parsed YAML files and the list of all resources. A changed
YAML file takes effect once the cache is written again. You can build a container image in one folder and run it in another.

> **Note:** Run `noerd:update` and `noerd:update-all` on your own machine, never during a deployment. They change files in your
> project that you review and commit. `php artisan noerd:update --dry-run` shows beforehand what would change.

## Files Shared Between Servers

An uploaded file waits on the server until the person saves the form, and a file a job wrote waits until it is downloaded.
Both lie in `storage/app/private`. If you run several servers or containers, name a private disk they all reach:

```env
NOERD_TEMPORARY_DISK=s3
```

noerd checks the person and the tenant before it sends such a file.

> **Warning:** Do not name a public disk. Its files could be read without a sign-in.

## The Queue

The mails, imports and [long steps](actions.md#steps-that-take-long) of many modules need a worker:

```bash
php artisan queue:work --timeout=900
```

- Set `retry_after` of the queue connection higher than the longest `$timeout` of a job. Otherwise a long job starts twice.
- Use a cache store that all servers share, such as `redis` or `database`. It holds the locks and the rate limits.

## The Scheduler

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('noerd:prune')->daily();
Schedule::command('noerd-mcp:prune-requests')->daily(); // with noerd/mcp-php
Schedule::command('passport:purge')->daily();           // with noerd/mcp-php
```

`noerd:prune` deletes sign-ins older than a year and forgotten temporary files (see
[Commands](commands.md#noerdprune)). `passport:purge` deletes expired and revoked tokens. Modules schedule their own
commands; `php artisan schedule:list` shows them.

## Keys of the MCP Endpoint

With `noerd/mcp-php` the servers sign their tokens with one key pair. Create it once with `php artisan passport:keys` and
keep `storage/oauth-*.key` in the shared storage, or set `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY`. A new pair
ends every connection, so `noerd:update-mcp` only reports a missing one.

## Trusted Hosts and Proxies

Links in mails, such as the one to reset a password, use the host name of the request. Let the application answer only to its
own names. If a proxy or load balancer stands in front of it, trust that one, so that HTTPS and the address of the visitor
are read correctly:

```php
->withMiddleware(function (Middleware $middleware): void {
    $middleware->trustHosts(at: ['^app\.example\.com$']);
    $middleware->trustProxies(at: '10.0.0.0/8');
})
```
