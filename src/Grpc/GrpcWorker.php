<?php

declare(strict_types=1);

namespace Sailantis\LaravelVolucer\Grpc;

use Volucer\Grpc\ServiceDispatcher;
use Volucer\GrpcResponse;
use Volucer\Request as VolucerRequest;
use Volucer\Response as VolucerResponse;
use Volucer\Worker;

/**
 * The gRPC half of a worker.
 *
 * Volucer serves both protocols from one process: a call is identified by its content type, so
 * registering a handler here is all it takes for a worker that already serves pages to answer
 * calls too. The SDK owns the wire format and the dispatch — unframing, parsing, framing, and
 * mapping an exception to a status — and this class adds the two things only a Laravel bridge can:
 *
 * - **the reset after every call**, because a handler runs inside the booted application and a
 *   `scoped()` binding made during one call must not answer the next;
 * - **a last-resort net**, so one broken call cannot cost the worker the calls queued behind it.
 *
 * ## Why the dispatcher is not rebuilt per call
 *
 * A gRPC service is a fixed contract, unlike free-form routes, so services are registered once and
 * handlers are resolved once — at registration, through the container. A handler is therefore an
 * ordinary long-lived service, built with constructor injection exactly like a controller.
 */
final class GrpcWorker
{
    /**
     * @param \Closure(): void|null $afterCall Runs after every call, whatever its outcome. The
     *        runner passes its own reset, so both protocols leave the application in one state.
     */
    public function __construct(
        private readonly ServiceDispatcher $dispatcher,
        private readonly ?\Closure $afterCall = null,
    ) {
    }

    /**
     * Register the gRPC handler on a worker.
     *
     * Separate from {@see run()} so a worker can serve both protocols: the HTTP loop owns
     * `run()`, and this only decides who answers a call.
     */
    public function register(Worker $worker): void
    {
        $worker->onGrpc($this->handler($worker));
    }

    /**
     * Serve gRPC calls *only*, with no HTTP routes.
     *
     * For a process that exists to answer calls. A worker that serves both calls {@see register()}
     * and then runs its HTTP loop instead.
     */
    public function run(?Worker $worker = null): void
    {
        $worker ??= Worker::connect();

        $this->register($worker);

        $worker->run(static fn (VolucerRequest $request): VolucerResponse => new VolucerResponse(
            404,
            [['Content-Type', 'text/plain; charset=utf-8']],
            "this worker serves gRPC calls; an HTTP request reached it because its backend has no\n"
            . 'HTTP route and this process has no HTTP handler' . "\n",
        ));
    }

    /**
     * Answer one call.
     *
     * The dispatcher never throws — every failure becomes a status a client reads — so the reset
     * in `finally` is what a call leaves behind, successful or not.
     */
    public function answer(VolucerRequest $request): GrpcResponse
    {
        try {
            return $this->dispatcher->handle($request);
        } finally {
            if ($this->afterCall !== null) {
                ($this->afterCall)();
            }
        }
    }

    /**
     * The closure the SDK calls.
     *
     * The last-resort net is here rather than in {@see answer()} for the same reason it is in the
     * HTTP loop: the dispatcher turns application failures into statuses, so reaching the `catch`
     * means the *bridge* failed, and one broken call must not cost the worker every call behind it.
     *
     * @return \Closure(VolucerRequest, Worker): GrpcResponse
     */
    private function handler(Worker $worker): \Closure
    {
        return function (VolucerRequest $request) use ($worker): GrpcResponse {
            try {
                return $this->answer($request);
            } catch (\Throwable $error) {
                $worker->emitLog(
                    'unhandled gRPC error: ' . $error::class . ': ' . $error->getMessage(),
                    'error',
                );

                return GrpcResponse::fail(
                    GrpcResponse::INTERNAL,
                    'the application failed to answer this call',
                );
            }
        };
    }
}
