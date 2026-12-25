<?php

declare(strict_types=1);

namespace Dopbase\Internal;

use Dopbase\Http\RuntimeSnapshot;
use Dopbase\Stores\CacheStore;

/**
 * Reads and writes the encrypted copy: AES-256-GCM with an HKDF-SHA256 key.
 *
 * Salt, AAD, info, the IV-then-ciphertext layout, the record and the store id
 * all match the Node SDK's crypto.ts, so a copy one SDK writes the other can
 * read when both use the same DOPBASE_CACHE_DIR.
 *
 * @internal
 */
final class Vault
{
    private const CIPHER = 'aes-256-gcm';
    private const SALT = 'dopbase-sdk-cache-v1';
    private const RECORD_AAD = 'dopbase-sdk-record-v1';
    private const ATTEMPT_AAD = 'dopbase-php-attempt-v1';
    private const RECORD_VERSION = 1;
    private const IV_BYTES = 12;
    private const TAG_BYTES = 16;

    /** A hash, so it reveals neither the token nor the host. */
    public readonly string $id;
    private readonly string $attemptId;
    private readonly \SensitiveParameterValue $key;

    public function __construct(
        private readonly CacheStore $store,
        string $baseUrl,
        #[\SensitiveParameter]
        string $token,
    ) {
        $this->id = substr(hash('sha256', "dopbase-sdk-cache-id\0{$baseUrl}\0{$token}"), 0, 32);
        $this->attemptId = substr(hash('sha256', "dopbase-php-attempt-id\0{$baseUrl}\0{$token}"), 0, 32);
        $this->key = new \SensitiveParameterValue(hash_hkdf('sha256', $token, 32, $baseUrl, self::SALT));
    }

    public function read(): ?StoredState
    {
        $record = $this->open($this->id, self::RECORD_AAD);
        if ($record === null) {
            return null;
        }
        $fetchedAt = $record->fetchedAt ?? null;
        if (($record->v ?? null) !== self::RECORD_VERSION || !(\is_int($fetchedAt) || \is_float($fetchedAt))) {
            throw new \RuntimeException('the stored copy has an unknown format');
        }
        $etag = $record->etag ?? null;

        return new StoredState(
            RuntimeSnapshot::parse($record->snapshot ?? null),
            \is_string($etag) ? $etag : null,
            $fetchedAt / 1000,
        );
    }

    public function write(#[\SensitiveParameter] StoredState $state): void
    {
        $this->seal($this->id, self::RECORD_AAD, [
            'v' => self::RECORD_VERSION,
            'snapshot' => $state->snapshot->toRecord(),
            'etag' => $state->etag,
            'fetchedAt' => self::milliseconds($state->fetchedAt),
        ]);
    }

    public function readAttempt(): ?Attempt
    {
        $record = $this->open($this->attemptId, self::ATTEMPT_AAD);
        $at = $record->at ?? null;
        $outcome = $record->outcome ?? null;
        if (!\is_int($at) || !\in_array($outcome, [Attempt::ASKING, Attempt::FAILED, Attempt::REFUSED], true)) {
            return null;
        }

        return new Attempt($at / 1000, $outcome);
    }

    public function writeAttempt(Attempt $attempt): void
    {
        $this->seal($this->attemptId, self::ATTEMPT_AAD, [
            'at' => self::milliseconds($attempt->at),
            'outcome' => $attempt->outcome,
        ]);
    }

    /** @param array<string, mixed> $record */
    private function seal(string $id, string $aad, #[\SensitiveParameter] array $record): void
    {
        $plaintext = json_encode($record, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        $iv = random_bytes(self::IV_BYTES);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $this->key(), \OPENSSL_RAW_DATA, $iv, $tag, $aad, self::TAG_BYTES);
        if ($ciphertext === false) {
            throw new \RuntimeException("couldn't encrypt the stored copy");
        }
        // Web Crypto returns the tag at the end of the ciphertext.
        $this->store->set($id, $iv . $ciphertext . $tag);
    }

    /** Null when there is no copy. Throws if it was changed, or was sealed with another token. */
    private function open(string $id, string $aad): ?\stdClass
    {
        $blob = $this->store->get($id);
        if ($blob === null) {
            return null;
        }
        // openssl_decrypt accepts a truncated tag, which would make a forged one easy to guess.
        $plaintext = \strlen($blob) < self::IV_BYTES + self::TAG_BYTES ? false : openssl_decrypt(
            substr($blob, self::IV_BYTES, -self::TAG_BYTES),
            self::CIPHER,
            $this->key(),
            \OPENSSL_RAW_DATA,
            substr($blob, 0, self::IV_BYTES),
            substr($blob, -self::TAG_BYTES),
            $aad,
        );
        if ($plaintext === false) {
            throw new \RuntimeException("the stored copy didn't decrypt");
        }
        $record = json_decode($plaintext, false, 512, \JSON_THROW_ON_ERROR);

        return $record instanceof \stdClass ? $record : null;
    }

    private function key(): string
    {
        /** @var string */
        return $this->key->getValue();
    }

    private static function milliseconds(float $seconds): int
    {
        return (int) round($seconds * 1000);
    }
}
