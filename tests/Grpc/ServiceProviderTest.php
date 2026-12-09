<?php

declare(strict_types=1);

namespace Sailantis\LaravelVolucer\Tests\Grpc;

use PHPUnit\Framework\TestCase;
use Sailantis\LaravelVolucer\Grpc\ServiceRegistry;
use Sailantis\LaravelVolucer\LaravelVolucerServiceProvider;
use Volucer\Grpc\ServiceDispatcher;

/**
 * The provider, as a container sees it.
 *
 * The gRPC dispatcher is a container singleton, which is the part a unit test of the runner would
 * not cover, and the part an application actually relies on: it is what makes `grpc-services.php`
 * load once at boot and what lets a provider add a service.
 */
final class ServiceProviderTest extends TestCase
{
    /** @var list<string> */
    private array $temporaryRoots = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryRoots as $root) {
            @unlink(rtrim($root, '/\\') . DIRECTORY_SEPARATOR . ServiceRegistry::FILE);
            @rmdir($root);
        }

        $this->temporaryRoots = [];
    }

    /** A throwaway project root containing `grpc-services.php` with the given body. */
    private function projectRoot(string $registrationFile): string
    {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'laravel-volucer-prov-' . bin2hex(random_bytes(6));

        if (!mkdir($root, 0777, true) && !is_dir($root)) {
            throw new \RuntimeException('could not create ' . $root);
        }

        file_put_contents(rtrim($root, '/\\') . DIRECTORY_SEPARATOR . ServiceRegistry::FILE, $registrationFile);

        $this->temporaryRoots[] = $root;

        return $root;
    }

    public function test_the_dispatcher_is_a_singleton_loaded_from_the_project_root(): void
    {
        $root = $this->projectRoot(<<<'PHP'
            <?php

            use Volucer\Grpc\ServiceDispatcher;
            use Sailantis\LaravelVolucer\Tests\Grpc\EchoService;

            return static function (ServiceDispatcher $rpc): void {
                $rpc->service('greeter.Greeter', EchoService::class);
            };
            PHP);

        $container = self::app($root);

        $first = $container->make(ServiceDispatcher::class);
        $second = $container->make(ServiceDispatcher::class);

        self::assertSame($first, $second, 'the file is read once, not per resolution');
        self::assertSame(['greeter.Greeter'], $first->services());
    }

    public function test_an_application_can_register_a_service_on_the_singleton(): void
    {
        // The reason the dispatcher is in the container rather than built inside the runner: an
        // application with its own provider can add a service to the same dispatcher the worker
        // answers from.
        $container = self::app($this->projectRoot('<?php return static function (): void {};'));

        $dispatcher = $container->make(ServiceDispatcher::class);
        $dispatcher->service('other.Service', EchoService::class);

        self::assertSame(['other.Service'], $dispatcher->services());
        self::assertSame($dispatcher, $container->make(ServiceDispatcher::class));
    }

    /**
     * A container the provider has been registered on, rooted at `$root`.
     *
     * `basePath()` is the Foundation application's, so a test container provides it rather than
     * the provider reaching for a method the class does not have.
     */
    private static function app(string $root): FoundationStub
    {
        $container = new FoundationStub($root);

        (new LaravelVolucerServiceProvider($container))->register();

        return $container;
    }
}
