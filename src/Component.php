<?php

declare(strict_types=1);

namespace AutoloadAudit;

/**
 * An installed plugin or theme that may own options.
 */
final class Component
{
    public const PLUGIN = 'plugin';
    public const THEME = 'theme';

    /** @var list<string> */
    public readonly array $prefixes;

    /**
     * @param self::PLUGIN|self::THEME $type
     * @param string                   $slug     Directory name (or file name without `.php`
     *                                           for single-file plugins), or theme stylesheet.
     * @param list<string>             $prefixes Extra candidate prefixes such as the main
     *                                           file name or the text domain.
     */
    public function __construct(
        public readonly string $type,
        public readonly string $slug,
        public readonly bool $active,
        array $prefixes = [],
    ) {
        $candidates = [];
        foreach ([$slug, ...$prefixes] as $prefix) {
            $normalized = OwnerGuesser::normalizeName($prefix);
            if (strlen($normalized) >= OwnerGuesser::MIN_PREFIX_LENGTH) {
                $candidates[$normalized] = true;
            }
        }
        $this->prefixes = array_keys($candidates);
    }

    /**
     * Builds a plugin component from a `get_plugins()` entry.
     *
     * @param string               $file    Plugin file relative to the plugins directory,
     *                                      e.g. `akismet/akismet.php` or `hello.php`.
     * @param array<string, mixed> $headers Plugin headers as returned by `get_plugins()`.
     */
    public static function fromPluginFile(string $file, array $headers, bool $active): self
    {
        $file = str_replace('\\', '/', $file);
        $dir = dirname($file);
        $main = basename($file, '.php');
        $slug = ($dir === '.' || $dir === '') ? $main : $dir;

        $prefixes = [$main];
        $textDomain = $headers['TextDomain'] ?? '';
        if (is_string($textDomain) && $textDomain !== '') {
            $prefixes[] = $textDomain;
        }

        return new self(self::PLUGIN, $slug, $active, $prefixes);
    }
}
