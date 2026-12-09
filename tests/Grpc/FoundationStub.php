<?php

declare(strict_types=1);

namespace Sailantis\LaravelVolucer\Tests\Grpc;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Sailantis\LaravelVolucer\ResettableContainer;

/**
 * A bare container that looks enough like a Laravel application for the provider.
 *
 * The provider calls `mergeConfigFrom()`, which needs a `config` binding, and the dispatcher
 * singleton reads `basePath()` — a `Foundation\Application` method, not a `Container` one. Both are
 * provided here rather than pulling in the whole framework for a test that is about the provider's
 * own wiring.
 */
final class FoundationStub extends Container implements ResettableContainer
{
    public function __construct(private readonly string $root)
    {
        $this->instance('config', new class implements Repository {
            /** @var array<string, mixed> */
            private array $items = [];

            public function has($key): bool
            {
                return array_key_exists($key, $this->items);
            }

            public function get($key, $default = null): mixed
            {
                return $this->items[$key] ?? $default;
            }

            public function all(): array
            {
                return $this->items;
            }

            public function set($key, $value = null): void
            {
                if (is_array($key)) {
                    $this->items = array_merge($this->items, $key);

                    return;
                }

                $this->items[$key] = $value;
            }

            public function prepend($key, $value): void
            {
                $this->items[$key] = array_merge([$value], (array) ($this->items[$key] ?? []));
            }

            public function push($key, $value): void
            {
                $this->items[$key] ??= [];
                $this->items[$key][] = $value;
            }
        });
    }

    public function basePath(): string
    {
        return $this->root;
    }
}
