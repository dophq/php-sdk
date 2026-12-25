<?php

declare(strict_types=1);

namespace Dopbase\Http;

final class HttpResponse
{
    /** @var array<string, string> lowercase names */
    public readonly array $headers;

    private readonly \SensitiveParameterValue $body;

    /** @param array<string, string> $headers */
    public function __construct(
        public readonly int $status,
        array $headers = [],
        #[\SensitiveParameter]
        string $body = '',
    ) {
        $this->headers = array_change_key_case($headers);
        $this->body = new \SensitiveParameterValue($body);
    }

    public function header(string $name): ?string
    {
        $value = $this->headers[strtolower($name)] ?? '';

        return $value === '' ? null : $value;
    }

    /** A method, not a property, so that dumping the response doesn't show the secrets in it. */
    public function body(): string
    {
        /** @var string */
        return $this->body->getValue();
    }
}
