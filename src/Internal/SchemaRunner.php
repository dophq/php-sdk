<?php

declare(strict_types=1);

namespace Dopbase\Internal;

use Dopbase\Errors\DopbaseIssue;
use Dopbase\Errors\DopbaseValidationError;

/**
 * Runs the app's schema without letting a secret value into an error.
 *
 * @internal
 */
final class SchemaRunner
{
    /**
     * @param \Closure(array<string, string>): mixed $schema
     * @param array<string, string> $values
     *
     * @return mixed the schema's output, or the values as they are when it returns nothing
     */
    public static function run(\Closure $schema, #[\SensitiveParameter] array $values, string $environment): mixed
    {
        try {
            return $schema($values) ?? $values;
        } catch (\Throwable $error) {
            $issues = self::issues($error);

            // The schema's own exception may quote the value it refused, and its trace holds the
            // values, so it isn't passed along as `previous`.
            throw new DopbaseValidationError(self::message($environment, $issues), $issues, 'SCHEMA_INVALID');
        }
    }

    /** @return non-empty-list<DopbaseIssue> */
    private static function issues(\Throwable $error): array
    {
        if ($error instanceof DopbaseValidationError && $error->issues !== []) {
            return $error->issues;
        }
        // Laravel's ValidationException. Its messages can hold another field's value
        // (`required_if`), so only the names are used.
        if (method_exists($error, 'errors')) {
            $errors = $error->errors();
            if (\is_array($errors) && $errors !== []) {
                return array_map(
                    static fn(int|string $key) => new DopbaseIssue("didn't pass validation", (string) $key),
                    array_keys($errors),
                );
            }
        }

        return [new DopbaseIssue('the schema threw ' . $error::class)];
    }

    /**
     * One line per issue, so a long list stays readable. Never includes values.
     *
     * @param list<DopbaseIssue> $issues
     */
    private static function message(string $environment, array $issues): string
    {
        $one = \count($issues) === 1;
        $lines = [\sprintf(
            '%d %s in "%s" %s match your schema:',
            \count($issues),
            $one ? 'secret' : 'secrets',
            $environment,
            $one ? "doesn't" : "don't",
        )];
        foreach ($issues as $issue) {
            $lines[] = '  - ' . ($issue->key === null ? '' : "{$issue->key}: ") . $issue->message;
        }
        $lines[] = 'Fix ' . ($one ? 'it' : 'them') . ' in Dopbase, or change the schema.';

        return implode("\n", $lines);
    }
}
