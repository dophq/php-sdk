<?php

declare(strict_types=1);

namespace Dopbase\Internal;

use Dopbase\InjectOptions;

/** @internal */
final class Injector
{
    // `dopbase run`'s lists, from core/app/src/constants/config.rs. DOPBASE_ is wider than run's
    // six DOPBASE_* names: an app has no reason to get any of them from a secret.
    private const RESERVED = ['PATH', 'HOME', 'PS1', 'PS2'];
    private const RESERVED_PREFIXES = ['DOPBASE_', 'XDG_', 'LC_'];
    private const CODE_LOADING = [
        'LD_PRELOAD',
        'LD_LIBRARY_PATH',
        'LD_AUDIT',
        'DYLD_INSERT_LIBRARIES',
        'DYLD_LIBRARY_PATH',
        'DYLD_FRAMEWORK_PATH',
        'NODE_OPTIONS',
        'NODE_PATH',
        'PERL5OPT',
        'PERL5LIB',
        'PYTHONWARNINGS',
        'PYTHONPATH',
        'RUBYOPT',
        'RUBYLIB',
        'JAVA_TOOL_OPTIONS',
        'JDK_JAVA_OPTIONS',
        '_JAVA_OPTIONS',
        'PHPRC',
        // Not in run's list: a folder of ini files, which can set auto_prepend_file in every
        // PHP process the app starts.
        'PHP_INI_SCAN_DIR',
        'BASH_ENV',
        'PROMPT_COMMAND',
        'ZDOTDIR',
        'GIT_SSH',
        'GIT_SSH_COMMAND',
        'GIT_PROXY_COMMAND',
        'GIT_EXTERNAL_DIFF',
        'GIT_ASKPASS',
        'SSH_ASKPASS',
        'GIT_PAGER',
        'GIT_EDITOR',
        'PAGER',
        'EDITOR',
        'VISUAL',
    ];
    // GIT_CONFIG_COUNT with GIT_CONFIG_KEY_n and GIT_CONFIG_VALUE_n sets any Git option,
    // core.sshCommand included.
    private const CODE_LOADING_PREFIXES = ['GIT_CONFIG_'];

    /** @var array<string, true> names this SDK set, which a later sync may replace or remove */
    private array $owned = [];

    /**
     * @param array<string, string> $values
     *
     * @return array{set: int, blocked: list<string>} blocked: code-loading names `allow` didn't list
     */
    public function inject(#[\SensitiveParameter] array $values, InjectOptions $options): array
    {
        $set = 0;
        $blocked = [];
        foreach ($values as $key => $value) {
            $key = (string) $key;
            if (!self::selected($key, $options) || self::matches($key, self::RESERVED, self::RESERVED_PREFIXES)) {
                continue;
            }
            if (
                self::matches($key, self::CODE_LOADING, self::CODE_LOADING_PREFIXES)
                && !\in_array($key, $options->allow, true)
            ) {
                $blocked[] = $key;

                continue;
            }
            if (!$options->override && !isset($this->owned[$key]) && Env::has($key)) {
                continue;
            }
            Env::set($key, $value, $options->putenv);
            $this->owned[$key] = true;
            ++$set;
        }
        foreach (array_diff_key($this->owned, $values) as $key => $_) {
            Env::remove((string) $key, $options->putenv);
            unset($this->owned[$key]);
        }

        return ['set' => $set, 'blocked' => $blocked];
    }

    private static function selected(string $key, InjectOptions $options): bool
    {
        return ($options->only === null || \in_array($key, $options->only, true))
            && !\in_array($key, $options->exclude, true)
            && ($options->prefix === null || str_starts_with($key, $options->prefix));
    }

    /**
     * @param list<string> $names
     * @param list<string> $prefixes
     */
    private static function matches(string $key, array $names, array $prefixes): bool
    {
        // Windows env names are case-insensitive, so `path` is PATH there.
        $name = \PHP_OS_FAMILY === 'Windows' ? strtoupper($key) : $key;
        foreach ($prefixes as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return \in_array($name, $names, true);
    }
}
