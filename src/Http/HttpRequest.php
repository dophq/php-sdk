<?php

declare(strict_types=1);

namespace Dopbase\Http;

/** One GET for a transport to make. */
final class HttpRequest
{
    private readonly \SensitiveParameterValue $headers;

    /**
     * @param non-empty-string $url
     * @param array<string, string> $headers
     * @param float $timeout seconds for the whole exchange, body included
     * @param int $maxBody read at most one byte past this; a longer body is refused anyway
     */
    public function __construct(
        public readonly string $url,
        #[\SensitiveParameter]
        array $headers,
        public readonly float $timeout,
        public readonly int $maxBody,
    ) {
        $this->headers = new \SensitiveParameterValue($headers);
    }

    /**
     * A method, not a property, so that dumping the request doesn't show the
     * token in `Authorization`.
     *
     * @return array<string, string>
     */
    public function headers(): array
    {
        /** @var array<string, string> */
        return $this->headers->getValue();
    }
}
