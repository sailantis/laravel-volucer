<?php

declare(strict_types=1);

namespace Sailantis\LaravelVolucer\Grpc;

use Illuminate\Container\Container;
use Psr\Log\LoggerInterface;
use Volucer\Grpc\ServiceDispatcher;

/**
 * The SDK's dispatcher, wired to the Laravel container.
 *
 * The dispatcher itself is framework-agnostic: it knows how to strip a gRPC frame and how to turn
 * a thrown exception into a status code, but not how to build a handler or where to report an
 * unexpected failure. This wires those two seams to Laravel — handlers are resolved through the
 * application container, exactly like a controller, and failures go to the application's logger.
 */
final class GrpcDispatcher
{
    /**
     * Build a dispatcher with the application's services registered.
     *
     * Handlers are resolved **once**, at registration, so a handler is an ordinary long-lived
     * service: constructor-inject the singletons you need, and reach for anything request-scoped
     * through the container at call time, which is what {@see GrpcWorker} resets after.
     *
     * A project with no services registered gets a dispatcher with nothing in it, and every call
     * is `UNIMPLEMENTED` — the truthful answer for an application that serves no gRPC, and the
     * reason a worker that serves both protocols needs no configuration.
     *
     * @param array<string, class-string> $services gRPC service name => handler class
     */
    public static function create(Container $app, array $services = []): ServiceDispatcher
    {
        $dispatcher = new ServiceDispatcher(
            static fn (string $class): object => $app->make($class),
            self::reporter($app),
        );

        foreach ($services as $name => $handler) {
            $dispatcher->service($name, $handler);
        }

        return $dispatcher;
    }

    /**
     * The logger seam, or null to fall back to the SDK's `error_log()`.
     *
     * A gRPC client reads only a status code, so an unexpected failure needs a second channel to
     * be diagnosable at all. Laravel binds `Psr\Log\LoggerInterface` in a full application; a
     * console command or a test container may not, and a missing logger must not be a fatal error
     * on the path that *reports* an error.
     */
    private static function reporter(Container $app): ?\Closure
    {
        if (!$app->bound(LoggerInterface::class)) {
            return null;
        }

        $logger = $app->make(LoggerInterface::class);

        if (!$logger instanceof LoggerInterface) {
            return null;
        }

        return static function (string $message, \Throwable $error) use ($logger): void {
            $logger->error($message, ['exception' => $error]);
        };
    }
}
