<?php

declare(strict_types=1);

namespace Sailantis\LaravelVolucer\Tests\Grpc;

use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sailantis\LaravelVolucer\Grpc\GrpcDispatcher;
use Sailantis\LaravelVolucer\Tests\ClosureKernel;
use Sailantis\LaravelVolucer\Tests\ResettableTestContainer;
use Sailantis\LaravelVolucer\WorkerRunner;
use Volucer\Frame;
use Volucer\GrpcResponse;
use Volucer\Header;
use Volucer\MessageType;
use Volucer\Worker;

/**
 * gRPC through the real worker loop.
 *
 * The SDK's own suite tests the framing and the dispatch. What is specific to this bridge is that
 * a call travels through the same loop as a page request and leaves the same application state
 * behind — both properties of the bytes on the wire, so both are asserted against real frames
 * rather than against an adapter method.
 */
final class GrpcWorkerTest extends TestCase
{
    /** A container with the facade application set, since a facade caches what it resolved. */
    private static function container(): ResettableTestContainer
    {
        $container = new ResettableTestContainer();
        Facade::setFacadeApplication($container);
        Facade::clearResolvedInstances();

        return $container;
    }

    /**
     * A runner serving pages with a closure kernel and calls with the given services.
     *
     * @param array<string, class-string> $services
     */
    private static function runner(
        ResettableTestContainer $container,
        array $services,
        ?callable $kernel = null,
    ): WorkerRunner {
        return new WorkerRunner(
            new ClosureKernel(
                $kernel ?? static fn () => new \Illuminate\Http\Response('', 200),
                $container,
            ),
            $container,
            grpcDispatcher: GrpcDispatcher::create($container, $services),
        );
    }

    /** Frame one message, as a gRPC client does. */
    private static function message(string $payload): string
    {
        return "\x00" . pack('N', strlen($payload)) . $payload;
    }

    /**
     * The metadata a call arrives with.
     *
     * @return array<string, mixed>
     */
    private static function callMetadata(string $uri): array
    {
        return [
            'method' => 'POST',
            'uri' => $uri,
            'protocol' => 'HTTP/2',
            'headers' => [
                ['content-type', 'application/grpc+proto'],
                ['te', 'trailers'],
                ['x-tenant', 'acme'],
            ],
            'remote_addr' => '127.0.0.1',
            'script_filename' => '/srv/app/public/index.php',
            'https' => false,
        ];
    }

    /**
     * Drive one wire exchange through the runner and decode every RESPONSE.
     *
     * The frames are written by hand rather than with a helper that emits its own handshake,
     * because the protocol has exactly one handshake per process and only requests after it.
     *
     * @param list<array{metadata: array<string, mixed>, body?: string}> $calls
     * @return list<array{status: int, headers: array<string, string>, body: string}>
     */
    private static function drive(WorkerRunner $runner, array $calls): array
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');

        $wire = (new Frame(MessageType::HELLO, 0, json_encode(
            ['protocol_version' => Header::PROTOCOL_VERSION],
            JSON_THROW_ON_ERROR,
        ), Header::FLAG_LAST))->encode();

        foreach ($calls as $call) {
            $body = $call['body'] ?? '';

            $wire .= (new Frame(MessageType::REQUEST, 1, json_encode(
                $call['metadata'] + ['body_len' => strlen($body)],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
            ), Header::FLAG_LAST))->encode();

            if ($body !== '') {
                $wire .= (new Frame(MessageType::BODY, 1, $body, Header::FLAG_LAST))->encode();
            }
        }

        fwrite($in, $wire);
        rewind($in);

        $runner->run(new Worker($in, $out, fopen('php://memory', 'w+')));

        rewind($out);
        $raw = (string) stream_get_contents($out);

        $answers = [];
        $offset = 0;

        while ($offset + Header::HEADER_LEN <= strlen($raw)) {
            $header = Header::decode(substr($raw, $offset, Header::HEADER_LEN));
            $offset += Header::HEADER_LEN;
            $payload = substr($raw, $offset, $header->payloadLen);
            $offset += $header->payloadLen;

            if ($header->messageType === MessageType::RESPONSE) {
                /** @var array{status: int, headers: list<array{0: string, 1: string}>} $head */
                $head = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);

                $headers = [];
                foreach ($head['headers'] as [$name, $value]) {
                    $headers[strtolower($name)] = $value;
                }

                $answers[] = ['status' => $head['status'], 'headers' => $headers, 'body' => ''];
            } elseif ($header->messageType === MessageType::BODY) {
                $answers[count($answers) - 1]['body'] .= $payload;
            }
        }

        return $answers;
    }

    public function test_a_call_is_answered_with_a_framed_reply(): void
    {
        $container = self::container();
        $runner = self::runner($container, ['greeter.Greeter' => EchoService::class]);

        $answers = self::drive($runner, [[
            'metadata' => self::callMetadata('/greeter.Greeter/SayHello'),
            'body' => self::message('ada'),
        ]]);

        self::assertCount(1, $answers);
        self::assertSame(200, $answers[0]['status'], 'a gRPC reply is an HTTP 200 whatever the outcome');
        self::assertSame('0', $answers[0]['headers']['grpc-status'] ?? null);
        self::assertSame('application/grpc+proto', $answers[0]['headers']['content-type'] ?? null);
        self::assertArrayNotHasKey('grpc-message', $answers[0]['headers'], 'a success has nothing to say');

        $reply = new FakeMessage();
        $reply->mergeFromString(substr($answers[0]['body'], 5));

        self::assertSame('hello:ada', $reply->payload);
    }

    public function test_a_call_to_an_unregistered_method_is_unimplemented(): void
    {
        $container = self::container();
        $runner = self::runner($container, ['greeter.Greeter' => EchoService::class]);

        $answers = self::drive($runner, [[
            'metadata' => self::callMetadata('/greeter.Greeter/Nope'),
        ]]);

        self::assertSame(200, $answers[0]['status']);
        self::assertSame(
            (string) GrpcResponse::UNIMPLEMENTED,
            $answers[0]['headers']['grpc-status'] ?? null,
        );
        self::assertStringContainsString('Nope', $answers[0]['headers']['grpc-message'] ?? '');
        self::assertSame('', $answers[0]['body']);
    }

    public function test_an_exception_becomes_internal_and_is_not_leaked_to_the_client(): void
    {
        $container = self::container();
        // The logger seam, which is what makes the failure diagnosable at all: a client reads
        // only a status, so without a second channel the exception would vanish.
        $container->instance(\Psr\Log\LoggerInterface::class, new NullLogger());

        $runner = self::runner($container, ['greeter.Greeter' => FailingService::class]);

        $answers = self::drive($runner, [[
            'metadata' => self::callMetadata('/greeter.Greeter/Boom'),
        ]]);

        self::assertSame((string) GrpcResponse::INTERNAL, $answers[0]['headers']['grpc-status'] ?? null);
        self::assertStringNotContainsString(
            'kaboom',
            $answers[0]['headers']['grpc-message'] ?? '',
            'an exception message is as likely to hold a connection string as an explanation',
        );
    }

    public function test_an_http_request_still_reaches_the_kernel(): void
    {
        // The same loop serves both protocols, so a page request must not be intercepted by the
        // gRPC handler — that is what makes one worker serve both.
        $container = self::container();
        $runner = self::runner(
            $container,
            ['greeter.Greeter' => EchoService::class],
            static fn (\Illuminate\Http\Request $request) => new \Illuminate\Http\JsonResponse([
                'path' => $request->path(),
            ]),
        );

        $answers = self::drive($runner, [[
            'metadata' => [
                'method' => 'GET',
                'uri' => '/nope',
                'protocol' => 'HTTP/1.1',
                'headers' => [['Host', 'example.test']],
                'remote_addr' => '127.0.0.1',
                'script_filename' => '/srv/app/public/index.php',
                'https' => false,
            ],
        ]]);

        self::assertSame(200, $answers[0]['status']);
        self::assertArrayNotHasKey('grpc-status', $answers[0]['headers']);
        self::assertSame(
            ['path' => 'nope'],
            json_decode($answers[0]['body'], true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function test_a_call_runs_the_same_reset_as_a_page_request(): void
    {
        // A handler runs inside the booted application, so a `scoped()` binding made during a call
        // must not answer the next one. The runner's own reset is what guarantees it, and the
        // observable proof is that the reset ran — `forgetInstance('request')` is one of the things
        // it does, and the test container records every call.
        $container = self::container();
        $runner = self::runner($container, ['greeter.Greeter' => EchoService::class]);

        self::drive($runner, [
            ['metadata' => self::callMetadata('/greeter.Greeter/SayHello'), 'body' => self::message('one')],
            ['metadata' => self::callMetadata('/greeter.Greeter/SayHello'), 'body' => self::message('two')],
        ]);

        self::assertContains('request', $container->forgottenInstances);
        self::assertGreaterThanOrEqual(
            2,
            count(array_keys($container->forgottenInstances, 'request', true)),
            'the reset ran after each call, not once for the process',
        );
    }

    public function test_a_handler_registers_once_and_is_not_rebuilt_per_call(): void
    {
        $container = self::container();

        // A handler registered as a class name is resolved at registration and kept, so a call
        // must reuse the instance rather than build a new one each time.
        $handler = new EchoService();
        $container->instance(EchoService::class, $handler);

        $runner = self::runner($container, ['greeter.Greeter' => EchoService::class]);

        self::drive($runner, [
            ['metadata' => self::callMetadata('/greeter.Greeter/SayHello'), 'body' => self::message('one')],
            ['metadata' => self::callMetadata('/greeter.Greeter/SayHello'), 'body' => self::message('two')],
        ]);

        self::assertSame(['one', 'two'], $handler->seen);
    }
}
