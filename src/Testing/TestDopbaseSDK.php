<?php

declare(strict_types=1);

namespace Dopbase\Testing;

use Dopbase\DopbaseSDK;

/**
 * A `DopbaseSDK` that serves values from memory, for app tests. They go
 * through the real response handling, schema and change events.
 *
 * @template T = array<string, string>
 *
 * @extends DopbaseSDK<T>
 */
final class TestDopbaseSDK extends DopbaseSDK
{
    private readonly FakeServer $server;

    /**
     * @param array<string, string> $values
     * @param (callable(array<string, string>): (T|null))|null $schema
     * @param array<string, string> $defaults
     */
    public function __construct(
        array $values = [],
        ?callable $schema = null,
        array $defaults = [],
        string $project = 'test-project',
        string $environment = 'test',
    ) {
        $this->server = new FakeServer($values, $project, $environment);
        parent::__construct(
            host: 'http://localhost',
            token: 'dbs_' . str_repeat('t', 43),
            env: FakeServer::ENVIRONMENT_ID,
            refresh: 'once',
            schema: $schema,
            defaults: $defaults,
            fallback: false,
            transport: $this->server,
        );
    }

    /**
     * Replaces every value. Once loaded, change listeners have run when this returns.
     *
     * @param array<string, string> $values
     */
    public function set(array $values): void
    {
        $this->server->set($values);
        if ($this->snapshot() !== null) {
            $this->refresh();
        }
    }
}
