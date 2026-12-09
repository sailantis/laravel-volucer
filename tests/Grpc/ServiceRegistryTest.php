<?php

declare(strict_types=1);

namespace Sailantis\LaravelVolucer\Tests\Grpc;

use PHPUnit\Framework\TestCase;
use Sailantis\LaravelVolucer\Grpc\ServiceRegistry;
use Sailantis\LaravelVolucer\Tests\ResettableTestContainer;
use Volucer\Request as VolucerRequest;

/**
 * What the registry adds to the SDK's loader.
 *
 * Reading `grpc-services.php`, refusing a file that returns nothing callable, and answering an
 * absent file with an empty dispatcher are all `Volucer\Grpc\ServiceRegistry`'s, and its own suite
 * covers them. What is Laravel's is one decision: the dispatcher handed to the loader resolves
 * handlers through the application container.
 */
final class ServiceRegistryTest extends TestCase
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
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'laravel-volucer-grpc-' . bin2hex(random_bytes(6));

        if (!mkdir($root, 0777, true) && !is_dir($root)) {
            throw new \RuntimeException('could not create ' . $root);
        }

        file_put_contents(rtrim($root, '/\\') . DIRECTORY_SEPARATOR . ServiceRegistry::FILE, $registrationFile);

        $this->temporaryRoots[] = $root;

        return $root;
    }

    /** The registration file a test registers `EchoService` with. */
    private function registration(): string
    {
        return <<<'PHP'
            <?php

            use Volucer\Grpc\ServiceDispatcher;
            use Sailantis\LaravelVolucer\Tests\Grpc\EchoService;

            return static function (ServiceDispatcher $rpc): void {
                $rpc->service('greeter.Greeter', EchoService::class);
            };
            PHP;
    }

    public function test_the_file_is_the_sdk_s_so_every_adapter_reads_the_same_one(): void
    {
        self::assertSame(\Volucer\Grpc\ServiceRegistry::FILE, ServiceRegistry::FILE);
    }

    public function test_a_registering_file_loads_through_the_sdk_loader(): void
    {
        $dispatcher = ServiceRegistry::load(new ResettableTestContainer(), $this->projectRoot($this->registration()));

        self::assertSame(['greeter.Greeter'], $dispatcher->services());
    }

    public function test_a_handler_is_resolved_through_the_application_container(): void
    {
        // The decision this class exists for. A handler bound as an instance must be the instance
        // the container holds — constructor injection, decoration and `scoped()` all depend on
        // resolution going through the container rather than `new`.
        $container = new ResettableTestContainer();
        $handler = new EchoService();
        $container->instance(EchoService::class, $handler);

        $dispatcher = ServiceRegistry::load($container, $this->projectRoot($this->registration()));

        // A call proves which instance answered, which `services()` cannot.
        $answer = $dispatcher->handle(new VolucerRequest(
            method: 'POST',
            uri: '/greeter.Greeter/SayHello',
            protocol: 'HTTP/2',
            headers: ['content-type' => 'application/grpc+proto', 'te' => 'trailers'],
            remoteAddr: '127.0.0.1',
            scriptFilename: '',
            https: false,
            body: "\x00\x00\x00\x00\x03ada",
        ));

        self::assertTrue($answer->isOk());
        self::assertSame(['ada'], $handler->seen, 'the container instance served the call, not a new one');
    }
}
