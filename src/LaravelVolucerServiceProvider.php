<?php

declare(strict_types=1);

namespace Sailantis\LaravelVolucer;

use Illuminate\Support\ServiceProvider;
use Sailantis\LaravelVolucer\Grpc\ServiceRegistry;
use Volucer\Grpc\ServiceDispatcher;

/**
 * Wires the runner from the application container.
 *
 * A service provider is the smallest thing that can register a runner without changing how an
 * application boots, and it is the shape Laravel packages use. Nothing here overrides a
 * framework service: the runner takes the application's own kernel, so middleware, exception
 * handling and route binding are all the ones the application already configured.
 */
final class LaravelVolucerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/volucer.php', 'volucer');

        $this->app->singleton(ServiceDispatcher::class, function ($app): ServiceDispatcher {
            // `basePath()` is the Foundation application's; a package registered on a bare
            // container (a console test, say) still works, with the worker's own directory.
            $root = method_exists($app, 'basePath') ? (string) $app->basePath() : (string) getcwd();

            return ServiceRegistry::load($app, $root);
        });

        $this->app->singleton(WorkerRunner::class, function ($app): WorkerRunner {
            /** @var array<string, mixed> $config */
            $config = $app['config']->get('volucer', []);

            return new WorkerRunner(
                $app->make(\Illuminate\Contracts\Http\Kernel::class),
                $app,
                self::trustedProxies($config),
                grpcDispatcher: $app->make(ServiceDispatcher::class),
            );
        });
    }

    /**
     * The trust list to hand the request factory.
     *
     * `null` means "configure nothing", which is the right answer for an empty list: the server
     * has already resolved a forwarded address where it was configured to, and believing a header
     * by default is how a spoofed address gets in.
     *
     * @param array<string, mixed> $config
     * @return list<string>|null
     */
    public static function trustedProxies(array $config): ?array
    {
        $proxies = $config['trusted_proxies'] ?? [];

        if (!is_array($proxies) || $proxies === []) {
            return null;
        }

        return array_values(array_map('strval', $proxies));
    }
}
