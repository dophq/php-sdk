<?php

declare(strict_types=1);

namespace Dopbase\Http;

use Dopbase\Errors\DopbaseIssue;
use Dopbase\Errors\DopbaseValidationError;

/**
 * `data` of a `RUNTIME_SECRETS_FETCHED` response.
 *
 * @internal
 */
final class RuntimeSnapshot
{
    /** The server's own limit; the CLI checks the same. */
    public const MAX_ENTRIES = 1000;

    /** Error pages print the arguments of every call in a trace, and snapshots are passed around. */
    private readonly \SensitiveParameterValue $values;

    /**
     * @param string $revision changes when a secret or the `.env` layout changes
     * @param array<string, string> $values
     */
    private function __construct(
        public readonly string $projectId,
        public readonly string $project,
        public readonly string $environment,
        public readonly string $environmentId,
        public readonly string $revision,
        #[\SensitiveParameter]
        array $values,
    ) {
        $this->values = new \SensitiveParameterValue($values);
    }

    /** @return array<string, string> */
    public function values(): array
    {
        /** @var array<string, string> */
        return $this->values->getValue();
    }

    /**
     * The checks `dopbase run` makes before it trusts a response.
     *
     * @param mixed $data decoded to objects, not arrays, which would make `{}` look like `[]`
     */
    public static function parse(#[\SensitiveParameter] mixed $data, ?string $requestId = null): self
    {
        if (!$data instanceof \stdClass) {
            throw self::invalid('data is missing.', $requestId);
        }
        $fields = [];
        foreach (['projectId', 'project', 'environment', 'environmentId', 'revision'] as $name) {
            $value = $data->{$name} ?? null;
            if (!\is_string($value) || $value === '') {
                throw self::invalid("{$name} is empty.", $requestId);
            }
            $fields[] = $value;
        }
        $entries = $data->entries ?? null;
        if (!\is_array($entries)) {
            throw self::invalid('entries is not a list.', $requestId);
        }
        if (\count($entries) > self::MAX_ENTRIES) {
            throw self::invalid('more than ' . self::MAX_ENTRIES . ' entries.', $requestId);
        }
        $values = [];
        foreach ($entries as $entry) {
            $key = $entry instanceof \stdClass ? $entry->key ?? null : null;
            $value = $entry instanceof \stdClass ? $entry->value ?? null : null;
            if (!\is_string($key) || !\is_string($value)) {
                throw self::invalid('an entry is malformed.', $requestId);
            }
            if ($key === '') {
                throw self::invalid('an entry has an empty key.', $requestId);
            }
            if (strpbrk($key, "=\0") !== false) {
                $shown = json_encode($key, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);

                throw self::invalid("key {$shown} contains '=' or NUL.", $requestId, new DopbaseIssue("contains '=' or NUL", $key));
            }
            if (str_contains($value, "\0")) {
                throw self::invalid("the value of {$key} contains NUL.", $requestId, new DopbaseIssue('value contains NUL', $key));
            }
            if (\array_key_exists($key, $values)) {
                throw self::invalid("key {$key} appears twice.", $requestId, new DopbaseIssue('duplicate key', $key));
            }
            $values[$key] = $value;
        }

        /** @var array<string, string> $values */
        return new self(...$fields, values: $values);
    }

    /** @return array<string, mixed> the wire shape, as the Node SDK stores it */
    public function toRecord(): array
    {
        $entries = [];
        foreach ($this->values() as $key => $value) {
            // PHP turns a key such as "123" into an int, and the record needs the string back.
            $entries[] = ['key' => (string) $key, 'value' => $value];
        }

        return [
            'projectId' => $this->projectId,
            'project' => $this->project,
            'environment' => $this->environment,
            'environmentId' => $this->environmentId,
            'revision' => $this->revision,
            'entries' => $entries,
        ];
    }

    public static function invalid(string $message, ?string $requestId, ?DopbaseIssue $issue = null): DopbaseValidationError
    {
        return new DopbaseValidationError(
            "The runtime response was invalid: {$message}",
            [$issue ?? new DopbaseIssue($message)],
            'RESPONSE_INVALID',
            $requestId,
        );
    }
}
