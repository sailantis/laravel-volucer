# laravel-volucer

Run a Laravel application on [volucer](https://github.com/sailantis/volucer)'s persistent worker
protocol.

## Why a standalone bridge and not an Octane driver

Octane's engine list is **hardcoded** in `StartCommand`:

```php
match ($server) {
    'swoole' => …, 'roadrunner' => …, 'frankenphp' => …, default => invalidServer(…)
}
```

So `octane:start --server=volucer` is an upstream pull request rather than something a package can
add. What a package *can* do is what `baldinof/roadrunner-bundle` did for Symfony: boot the
framework itself and call into it in a loop. That is this package.

The alternative is the server's `upstream` backend, which supervises `php artisan serve` or
FrankenPHP over HTTP and needs no package. This one exists for the case where the worker channel
itself is what you want: `kv`, `lock`, `jobs` and `metrics`, recycling on RSS, and no HTTP framing
on the hot path.

## Install

```console
composer require sailantis/laravel-volucer
```

Register the provider in `bootstrap/providers.php`:

```php
return [
    // …
    Sailantis\LaravelVolucer\LaravelVolucerServiceProvider::class,
];
```

## Use

```php
<?php
// volucer-worker.php — the entry point

use Illuminate\Contracts\Http\Kernel;
use Sailantis\LaravelVolucer\WorkerRunner;

define('LARAVEL_START', microtime(true));

require __DIR__ . '/vendor/autoload.php';

$app = require_once __DIR__ . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$app->make(WorkerRunner::class)->run();
```

`run()` calls `Worker::connect()`, so `VOLUCER_WORKER_SOCKET` is honoured and stdio is the
fallback — the call a worker entry point must make, because `Worker::create()` would hang on the
socket transport.

Point a backend at it:

```toml
[backends.laravel]
kind    = "worker"
command = "php volucer-worker.php"
workers = 8
# memory_limit_mb = 256
```

## The reset, which is the acceptance criterion

"It serves a request" is not the bar; **two consecutive requests that must not see each other's
state** is. Laravel's own answer to this is Octane's, and the half that matters lives in the
container rather than in Octane — so it is available here:

| What | How |
| --- | --- |
| Request-scoped services | **`forgetScopedInstances()`** drops every `scoped()` binding. This *is* Octane's per-request flush, and it is the reason `scoped()` means "per request" rather than "per process". |
| Facades | `Facade::clearResolvedInstances()`, because a facade resolved during request 1 would otherwise answer for request 2. |
| The `request` binding | forgotten explicitly — it is not a `scoped()` binding in every Laravel version, and a stale one is how a controller reads the previous client's input. |
| `terminable` middleware | `$kernel->terminate()`, called **after** the response is read — the protocol declares `body_len` before the body, so a middleware must not be able to change it afterwards. |
| `$_SERVER`, `$_GET`, `$_POST`, `$_COOKIE`, `$_FILES`, `$_REQUEST` | cleared, because some packages read them directly and PHP leaves them behind in a long-lived process. |

What is deliberately **not** done is re-running the bootstrap. A warm container is the whole point:
a Laravel boot is milliseconds, and redoing it per request is the deployment model this replaces.

## The two things a worker cannot copy

Both live in `RequestFactory` and both fail silently:

**`$request->request` is empty unless the form body is carried across.** `Request::createFromBase()`
copies `$request->content` and re-parses **only JSON**, because under a SAPI `$_POST` is already
populated by PHP. A worker has no `$_POST`, so `application/x-www-form-urlencoded` is parsed and
replaced explicitly. Without it every controller reads "the client sent nothing".

**`$request->cookies` is empty unless the `Cookie` header is parsed.** `Request::create()` does not
do it, and without it every session looks new and every request starts one.

`multipart/form-data` is deliberately **not** parsed: the server has consumed the request, so the
boundary is the only thing left, and a truncated set of files is worse than none. Uploads want the
`upstream` backend.

## Configuration

```php
// config/volucer.php
return [
    'trusted_proxies' => ['10.0.0.0/8'],
];
```

**Empty by default, and the header is ignored when it is.** A worker has no socket, so it cannot
tell a proxy from a client; the server has already resolved the forwarded address where it was
configured to, and believing a header by default is how a client chooses its own `ip()`.

## gRPC

The same worker serves HTTP and gRPC requests. It identifies gRPC calls by content type and
dispatches them through the existing worker loop.

Create `grpc-services.php` in the project root, beside `artisan`:

```php
<?php
// grpc-services.php

use Volucer\Grpc\ServiceDispatcher;

return static function (ServiceDispatcher $rpc): void {
    $rpc->service('greeter.v1.Greeter', \App\Grpc\GreeterService::class);
};
```

The service name is the first path segment, formed from the `.proto` package and service. The
handler class is resolved through Laravel's container, like a controller.

Implement the handler as a class with a public method whose first parameter is the call's
`Volucer\Grpc\Context`. The dispatcher processes the gRPC framing and request message before
calling the method:

```php
<?php
namespace App\Grpc;

use Volucer\Grpc\Context;
use Volucer\Grpc\GrpcStatusException;
use Greeter\V1\HelloReply;
use Greeter\V1\HelloRequest;

final class GreeterService
{
    public function SayHello(Context $ctx, HelloRequest $in): HelloReply
    {
        if ($in->getName() === '') {
            // This status is returned to the client. Other exceptions are logged and mapped to INTERNAL.
            throw GrpcStatusException::invalidArgument('name must not be empty');
        }

        return new HelloReply(['message' => 'Hello ' . $in->getName()]);
    }
}
```

`HelloRequest` and `HelloReply` are `protoc` output:

```console
protoc --php_out=app/Grpc/gen greeter.proto
```

Generated message classes require a protobuf runtime, provided by the Composer package
`google/protobuf` or `ext-protobuf`. This package lists the runtime as a suggestion rather than a
requirement, so applications serving only HTTP pages do not need to install it. `protoc` writes a
`GPBMetadata\` descriptor class beside each message class, so map both namespaces in
`composer.json`:

```json
"autoload": {
    "psr-4": {
        "App\\": "app/",
        "Greeter\\": "app/Grpc/gen/Greeter/",
        "GPBMetadata\\": "app/Grpc/gen/GPBMetadata/"
    }
}
```

Configure the backend to allow each gRPC service it serves. Use `grpc_services` to list service
names, or configure `grpc_proto` or `grpc_serve_any` instead:

```toml
[backends.laravel]
kind = "worker"
command = "php volucer-worker.php"
workers = 8
grpc_services = ["greeter.v1.Greeter"]
# Alternatively: grpc_proto = ["greeter.proto"]   /   grpc_serve_any = true
```

**Request lifecycle.** A gRPC call runs in the same booted application as an HTTP request. After
each call, the bridge clears per-request state: `forgetScopedInstances()`,
`Facade::clearResolvedInstances()`, the `request` binding, and the superglobals. The container
resolves a handler once during registration, so services that need per-call dependencies should
resolve them from the container while handling each call rather than in the constructor.

The call's `Context` exposes its metadata (`$ctx->metadataValue('authorization')`), peer address,
cookies, and TLS state. Browser sessions are not initialized for gRPC calls; use
`$ctx->cookies()` to access cookie values supplied with the call.

## Tests

```console
composer test
```

The suite includes 29 tests. Two integration tests launch a `volucer` binary and a worker process
to verify request-state reset and form-body delivery.

The integration tests use the executable specified by `VOLUCER_BIN`, or default to
`../volucer/target/debug/volucer`; they are skipped if it is unavailable. Set `VOLUCER_E2E=1` to
fail when these tests are skipped; CI enables this setting.

## What this package does not do

- **Multiplexed or async requests.** The channel carries one request at a time, so concurrency is
  `workers` — one process per worker. A protocol property, not an adapter gap.
- **Streamed responses.** `RESPONSE` declares `body_len` before the body. A `StreamedResponse` is
  read into memory and sent whole.
- **`octane:start --server=volucer`.** That needs the upstream change described above; until then a
  deployment runs the entry point directly under `[backends.…]`.
- **`multipart/form-data` uploads.**
- **Server-streaming gRPC.** Each call is one message in and one out. `RESPONSE` declares `body_len`
  before the body, so a stream cannot be sent at all.
