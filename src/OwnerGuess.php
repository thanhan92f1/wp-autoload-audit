<?php

declare(strict_types=1);

namespace AutoloadAudit;

/**
 * Result of guessing who created an option.
 */
final class OwnerGuess
{
    public const TYPE_CORE = 'core';
    public const TYPE_PLUGIN = 'plugin';
    public const TYPE_THEME = 'theme';
    public const TYPE_UNKNOWN = 'unknown';

    public const HIGH = 'high';
    public const MEDIUM = 'medium';
    public const LOW = 'low';

    /**
     * @param string    $type       One of the TYPE_* constants.
     * @param string    $owner      Plugin/theme slug, `wordpress` for core, or empty.
     * @param string    $confidence One of HIGH, MEDIUM, LOW, or empty when unknown.
     * @param bool|null $active     Whether the owning plugin/theme is active (null if n/a).
     * @param bool      $transient  Whether the option is a (site) transient.
     */
    public function __construct(
        public readonly string $type,
        public readonly string $owner,
        public readonly string $confidence,
        public readonly ?bool $active = null,
        public readonly bool $transient = false,
    ) {
    }

    public static function unknown(bool $transient = false): self
    {
        return new self(self::TYPE_UNKNOWN, '', '', null, $transient);
    }

    /**
     * Short label for tables, e.g. `plugin:akismet`, `theme:twentytwentyfour (inactive)`.
     */
    public function label(): string
    {
        if ($this->type === self::TYPE_UNKNOWN) {
            return 'unknown';
        }
        if ($this->type === self::TYPE_CORE) {
            return 'core';
        }

        $label = $this->type . ':' . $this->owner;
        if ($this->active === false) {
            $label .= ' (inactive)';
        }

        return $label;
    }
}
