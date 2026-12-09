<?php

declare(strict_types=1);

namespace Sailantis\LaravelVolucer\Tests\Grpc;

use Volucer\Grpc\Context;

/**
 * A handler that records what it saw, so a test can assert it was reached.
 */
final class EchoService
{
    /** @var list<string> */
    public array $seen = [];

    public function SayHello(Context $ctx, FakeMessage $in): FakeMessage
    {
        $this->seen[] = $in->payload;

        return new FakeMessage('hello:' . $in->payload);
    }

    /**
     * Not an RPC method — the first parameter is not a context — so registration ignores it.
     */
    public function helper(FakeMessage $in): string
    {
        return $in->payload;
    }
}
