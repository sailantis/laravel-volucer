<?php

declare(strict_types=1);

namespace Sailantis\LaravelVolucer\Tests\Grpc;

/**
 * A stand-in for a protoc-generated message.
 *
 * The SDK requires only the two methods a protobuf runtime provides and imports no protobuf
 * itself, so a handler can be bound without a codec installed — a property worth asserting as
 * much as the dispatch is.
 */
final class FakeMessage
{
    public function __construct(public string $payload = '')
    {
    }

    public function mergeFromString(string $bytes): void
    {
        $this->payload = $bytes;
    }

    public function serializeToString(): string
    {
        return $this->payload;
    }
}
