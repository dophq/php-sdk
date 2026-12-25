<?php

declare(strict_types=1);

namespace Dopbase\Tests\Support;

use Dopbase\Http\HttpRequest;
use Dopbase\Http\HttpResponse;
use Dopbase\Http\TransportError;

/** A transport that serves `$values` at `$etag`, or does whatever `$answer` says. */
final class ScriptedServer
{
    /** @var list<HttpRequest> */
    public array $requests = [];

    /** @var (\Closure(HttpRequest): HttpResponse)|null */
    public ?\Closure $answer = null;

    /** @param array<string, string> $values */
    public function __construct(public array $values = ['A' => '1'], public string $revision = 'r1') {}

    public function __invoke(HttpRequest $request): HttpResponse
    {
        $this->requests[] = $request;
        if ($this->answer !== null) {
            return ($this->answer)($request);
        }
        $etag = "\"{$this->revision}\"";
        if (($request->headers()['If-None-Match'] ?? null) === $etag) {
            return new HttpResponse(304, ['ETag' => $etag]);
        }

        return new HttpResponse(200, ['ETag' => $etag], self::body($this->values, $this->revision));
    }

    /** @param array<string, string> $values */
    public function publish(array $values, string $revision): void
    {
        $this->values = $values;
        $this->revision = $revision;
    }

    public function down(): void
    {
        $this->answer = static fn() => throw new TransportError('refused', 'CONNECTION_REFUSED');
    }

    public function up(): void
    {
        $this->answer = null;
    }

    public function refuse(int $status, string $code): void
    {
        $this->answer = static fn() => self::error($status, $code);
    }

    /** @param array<string, string> $headers */
    public static function error(int $status, string $code, array $headers = []): HttpResponse
    {
        return new HttpResponse($status, $headers, (string) json_encode([
            'success' => false,
            'error' => [$code => 'said the server'],
        ]));
    }

    public function count(): int
    {
        return \count($this->requests);
    }

    /** The If-None-Match of the last request. */
    public function lastEtag(): ?string
    {
        return $this->requests[$this->count() - 1]->headers()['If-None-Match'] ?? null;
    }

    /** @param array<string, string> $values */
    public static function body(array $values, string $revision = 'r1'): string
    {
        $entries = [];
        foreach ($values as $key => $value) {
            $entries[] = ['key' => (string) $key, 'value' => $value];
        }

        return json_encode([
            'success' => true,
            'data' => [
                'projectId' => 'prj_1',
                'project' => 'shop',
                'environment' => 'dev',
                'environmentId' => 'env_1',
                'revision' => $revision,
                'entries' => $entries,
            ],
        ], \JSON_THROW_ON_ERROR);
    }
}
