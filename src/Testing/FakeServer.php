<?php

declare(strict_types=1);

namespace Dopbase\Testing;

use Dopbase\Http\HttpRequest;
use Dopbase\Http\HttpResponse;

/** Answers `GET /api/v1/runtime/secrets` with its values, and 304 to the current ETag. */
final class FakeServer
{
    public const ENVIRONMENT_ID = 'env_000000';

    private int $revision = 1;

    /** @param array<string, string> $values */
    public function __construct(
        private array $values = [],
        private readonly string $project = 'test-project',
        private readonly string $environment = 'test',
    ) {}

    /** @param array<string, string> $values */
    public function set(array $values): void
    {
        $this->values = $values;
        ++$this->revision;
    }

    public function __invoke(HttpRequest $request): HttpResponse
    {
        $etag = "\"test-{$this->revision}\"";
        if (($request->headers()['If-None-Match'] ?? null) === $etag) {
            return new HttpResponse(304, ['etag' => $etag]);
        }
        $entries = [];
        foreach ($this->values as $key => $value) {
            $entries[] = ['key' => (string) $key, 'value' => $value];
        }

        return new HttpResponse(200, ['etag' => $etag], json_encode([
            'success' => true,
            'message' => 'RUNTIME_SECRETS_FETCHED',
            'data' => [
                'projectId' => 'prj_test',
                'project' => $this->project,
                'environment' => $this->environment,
                'environmentId' => self::ENVIRONMENT_ID,
                'revision' => "test-{$this->revision}",
                'entries' => $entries,
            ],
        ], \JSON_THROW_ON_ERROR));
    }
}
