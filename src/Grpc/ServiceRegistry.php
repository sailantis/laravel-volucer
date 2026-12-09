<?php

declare(strict_types=1);

namespace Sailantis\LaravelVolucer\Grpc;

use Illuminate\Container\Container;
use Volucer\Grpc\ServiceDispatcher;

/**
 * Loads the application's gRPC service registrations.
 *
 * The loading itself is the SDK's — {@see \Volucer\Grpc\ServiceRegistry} reads `grpc-services.php`
 * from the project root — because it needs no container: a dispatcher already carries the resolver
 * that builds handlers. What is specific to Laravel is the dispatcher, whose resolver goes through
 * the application container and whose failures go to the application's logger.
 *
 * The file sits in the project root and returns a callable receiving the {@see ServiceDispatcher}:
 *
 *     <?php
 *     use Volucer\Grpc\ServiceDispatcher;
 *
 *     return static function (ServiceDispatcher $rpc): void {
 *         $rpc->service('greeter.v1.Greeter', \App\Grpc\GreeterService::class);
 *     };
 *
 * A file rather than an array in `config/volucer.php`, because a handler is a class name and the
 * config is read before the application has finished booting — a class behind a deferred provider
 * would not be autoloadable at that point. This file is required when the worker starts.
 *
 * `ServiceRegistry` rather than `Services` because that is what it produces: a dispatcher with
 * services registered on it, ready to answer calls.
 */
final class ServiceRegistry
{
    /** The file an application puts its registrations in, relative to the project root. */
    public const FILE = \Volucer\Grpc\ServiceRegistry::FILE;

    /**
     * Build a dispatcher with the project's services registered.
     *
     * A project with no registration file gets a dispatcher with nothing in it: every call is then
     * `UNIMPLEMENTED`, which is the truthful answer for an application that has no gRPC services,
     * and it means a worker serving both protocols does not need the file to exist.
     */
    public static function load(Container $app, string $projectRoot): ServiceDispatcher
    {
        return \Volucer\Grpc\ServiceRegistry::load(GrpcDispatcher::create($app), $projectRoot);
    }
}
