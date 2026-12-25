<?php

declare(strict_types=1);

namespace Dopbase\Http;

/**
 * No answer from the server. Throw one from your own transport to say why in
 * `reason`; any other exception counts as `NETWORK_ERROR`.
 */
final class TransportError extends \RuntimeException
{
    /** @param 'TLS_ERROR'|'CONNECTION_REFUSED'|'DNS_ERROR'|'CONNECTION_RESET'|'TIMEOUT'|'NETWORK_ERROR' $reason */
    public function __construct(
        string $message,
        public readonly string $reason = 'NETWORK_ERROR',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
