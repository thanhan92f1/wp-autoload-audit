<?php

declare(strict_types=1);

namespace AutoloadAudit;

/**
 * Guesses which plugin, theme or WordPress itself created an option, based
 * only on the option name.
 *
 * WordPress does not record who added an option, so this is a heuristic:
 *
 * 1. Known WordPress core options (and `{prefix}user_roles`) are `core`.
 * 2. `theme_mods_{stylesheet}` belongs to that theme.
 * 3. Otherwise the option name is compared with candidate prefixes of every
 *    installed plugin and theme (slug, main file name, text domain). A prefix
 *    followed by `_` or `-` (or the whole name) is a `high` confidence match,
 *    a long prefix glued to the rest of the name is `medium`, and the first
 *    word of a multi-word slug is `low`. The longest, most confident match wins.
 * 4. Transients (`_transient_*`, `_site_transient_*`) are flagged and the
 *    rest of their name goes through the same matching.
 *
 * Options left behind by plugins that are no longer installed are reported as
 * `unknown`, which is often exactly what you are looking for.
 */
final class OwnerGuesser
{
    public const MIN_PREFIX_LENGTH = 3;

    /** Prefixes shorter than this only match when followed by a separator. */
    private const MIN_GLUED_PREFIX_LENGTH = 5;

    private const TRANSIENT_PREFIXES = [
        '_site_transient_timeout_',
        '_site_transient_',
        '_transient_timeout_',
        '_transient_',
    ];

    /** Transients (name without the `_transient_` part) set by WordPress core. */
    private const CORE_TRANSIENTS = [
        'available_translations', 'browser_', 'community_events_', 'dirsize_cache', 'doing_cron',
        'feed_', 'global_styles', 'health_check_site_status_result', 'php_check_', 'plugin_slugs',
        'theme_roots', 'update_core', 'update_plugins', 'update_themes', 'wp_core_block_css_files',
        'wp_remote_block_patterns_', 'wp_styles_for_blocks', 'wp_theme_files_patterns_',
        'wporg_theme_feature_list',
    ];

    /** Words too generic to identify a plugin on their own. */
    private const GENERIC_WORDS = [
        'admin', 'advanced', 'all', 'auto', 'better', 'block', 'blocks', 'custom', 'easy',
        'extra', 'free', 'lite', 'login', 'mail', 'menu', 'more', 'page', 'plugin', 'post',
        'posts', 'pro', 'simple', 'site', 'smart', 'super', 'the', 'theme', 'ultimate',
        'user', 'woo', 'wordpress', 'wp',
    ];

    private const CORE_WIDGETS = [
        'archives', 'block', 'calendar', 'categories', 'custom_html', 'links', 'media_audio',
        'media_gallery', 'media_image', 'media_video', 'meta', 'nav_menu', 'pages',
        'recent_comments', 'recent_entries', 'recent_posts', 'rss', 'search', 'tag_cloud',
        'text',
    ];

    /** Options created by WordPress core (`populate_options()` and friends). */
    private const CORE_OPTIONS = [
        '_wp_suggested_policy_text_has_changed', 'active_plugins', 'admin_email',
        'admin_email_lifespan', 'adminhash', 'auth_key', 'auth_salt', 'auto_core_update_notified',
        'auto_plugin_update_send_email', 'auto_theme_update_send_email', 'auto_update_core_dev',
        'auto_update_core_major', 'auto_update_core_minor', 'auto_update_plugins',
        'auto_update_themes', 'avatar_default', 'avatar_rating', 'blacklist_keys', 'blog_charset',
        'blog_public', 'blogdescription', 'blogname', 'can_compress_scripts', 'category_base',
        'category_children', 'close_comments_days_old', 'close_comments_for_old_posts',
        'comment_max_links', 'comment_moderation', 'comment_order', 'comment_previously_approved',
        'comment_registration', 'comment_whitelist', 'comments_notify', 'comments_per_page', 'cron',
        'current_theme', 'date_format', 'db_upgraded', 'db_version', 'default_category',
        'default_comment_status', 'default_comments_page', 'default_email_category',
        'default_link_category', 'default_ping_status', 'default_pingback_flag',
        'default_post_format', 'default_role', 'disallowed_keys', 'dismissed_update_core',
        'embed_autourls', 'embed_size_h', 'embed_size_w', 'finished_splitting_shared_terms',
        'finished_updating_comment_type', 'fresh_site', 'gmt_offset', 'hack_file', 'home',
        'html_type', 'https_detection_errors', 'image_default_align', 'image_default_link_type',
        'image_default_size', 'initial_db_version', 'large_size_h', 'large_size_w',
        'link_manager_enabled', 'links_updated_date_format', 'logged_in_key', 'logged_in_salt',
        'mailserver_login', 'mailserver_pass', 'mailserver_port', 'mailserver_url',
        'medium_large_size_h', 'medium_large_size_w', 'medium_size_h', 'medium_size_w',
        'moderation_keys', 'moderation_notify', 'nav_menu_options', 'new_admin_email', 'nonce_key',
        'nonce_salt', 'page_comments', 'page_for_posts', 'page_on_front', 'permalink_structure',
        'ping_sites', 'posts_per_page', 'posts_per_rss', 'recently_activated', 'recently_edited',
        'recovery_keys', 'recovery_mode_email_last_sent', 'require_name_email', 'rewrite_rules',
        'rss_use_excerpt', 'secret', 'secure_auth_key', 'secure_auth_salt', 'show_avatars',
        'show_comments_cookies_opt_in', 'show_on_front', 'sidebars_widgets', 'site_icon',
        'site_logo', 'siteurl', 'start_of_week', 'sticky_posts', 'stylesheet', 'tag_base',
        'template', 'theme_switched', 'thread_comments', 'thread_comments_depth', 'thumbnail_crop',
        'thumbnail_size_h', 'thumbnail_size_w', 'time_format', 'timezone_string',
        'uninstall_plugins', 'upload_path', 'upload_url_path', 'uploads_use_yearmonth_folders',
        'use_balancetags', 'use_smilies', 'use_trackback', 'user_count', 'users_can_register',
        'wp_attachment_pages_enabled', 'wp_calendar_block_has_published_posts',
        'wp_force_deactivated_plugins', 'wp_page_for_privacy_policy', 'wplang',
    ];

    /** @var array<string, true> */
    private readonly array $coreOptions;

    /**
     * @param list<Component> $components  Installed plugins and themes.
     * @param string          $tablePrefix `$wpdb->prefix`, used to recognise `{prefix}user_roles`.
     */
    public function __construct(
        private readonly array $components,
        private readonly string $tablePrefix = 'wp_',
    ) {
        $this->coreOptions = array_fill_keys(self::CORE_OPTIONS, true);
    }

    /**
     * Lower-cases a name and maps `-` to `_` so `my-plugin` matches `my_plugin_settings`.
     */
    public static function normalizeName(string $name): string
    {
        return trim(str_replace('-', '_', strtolower(trim($name))), '_');
    }

    public function guess(string $optionName): OwnerGuess
    {
        $name = strtolower($optionName);

        foreach (self::TRANSIENT_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                $transient = substr($name, strlen($prefix));
                if (self::isCoreTransient($transient)) {
                    return new OwnerGuess(OwnerGuess::TYPE_CORE, 'wordpress', OwnerGuess::MEDIUM, null, true);
                }
                $guess = $this->guessFromComponents($transient);

                return new OwnerGuess(
                    $guess->type,
                    $guess->owner,
                    $guess->confidence,
                    $guess->active,
                    true,
                );
            }
        }

        if (isset($this->coreOptions[$name]) || $name === strtolower($this->tablePrefix) . 'user_roles') {
            return new OwnerGuess(OwnerGuess::TYPE_CORE, 'wordpress', OwnerGuess::HIGH);
        }

        if (str_starts_with($name, 'theme_mods_') && strlen($name) > strlen('theme_mods_')) {
            $stylesheet = substr($name, strlen('theme_mods_'));
            $theme = $this->findTheme($stylesheet);

            return new OwnerGuess(
                OwnerGuess::TYPE_THEME,
                $theme !== null ? $theme->slug : $stylesheet,
                OwnerGuess::HIGH,
                $theme !== null && $theme->active,
            );
        }

        if (str_starts_with($name, 'widget_')) {
            $widget = substr($name, strlen('widget_'));
            if (in_array(self::normalizeName($widget), self::CORE_WIDGETS, true)) {
                return new OwnerGuess(OwnerGuess::TYPE_CORE, 'wordpress', OwnerGuess::HIGH);
            }
            // Widget settings are stored by core but the widget comes from a plugin/theme.
            $guess = $this->guessFromComponents($widget);
            if ($guess->type !== OwnerGuess::TYPE_UNKNOWN) {
                return $guess;
            }
        }

        return $this->guessFromComponents($name);
    }

    private function guessFromComponents(string $name): OwnerGuess
    {
        $subject = self::normalizeName($name);
        if ($subject === '') {
            return OwnerGuess::unknown();
        }

        $best = null;
        $bestScore = [0, 0, 0];
        foreach ($this->components as $component) {
            foreach ($this->candidatePrefixes($component) as [$prefix, $rank]) {
                $matchRank = $this->matchRank($subject, $prefix, $rank);
                if ($matchRank === 0) {
                    continue;
                }
                // Higher confidence first, then longer prefix, then active components.
                $score = [$matchRank, strlen($prefix), $component->active ? 1 : 0];
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $best = $component;
                }
            }
        }

        if ($best === null) {
            return OwnerGuess::unknown();
        }

        $confidence = match ($bestScore[0]) {
            3 => OwnerGuess::HIGH,
            2 => OwnerGuess::MEDIUM,
            default => OwnerGuess::LOW,
        };
        $type = $best->type === Component::THEME ? OwnerGuess::TYPE_THEME : OwnerGuess::TYPE_PLUGIN;

        return new OwnerGuess($type, $best->slug, $confidence, $best->active);
    }

    /**
     * @return list<array{0: string, 1: int}> Prefix and the best rank it may reach.
     */
    private function candidatePrefixes(Component $component): array
    {
        $candidates = [];
        foreach ($component->prefixes as $prefix) {
            $candidates[] = [$prefix, 3];
        }

        $words = explode('_', $component->prefixes[0] ?? '');
        if (count($words) > 1) {
            $first = $words[0];
            if (strlen($first) >= 4 && !in_array($first, self::GENERIC_WORDS, true)) {
                $candidates[] = [$first, 1];
            }
        }

        return $candidates;
    }

    /**
     * @return int 3 = prefix + separator or exact, 2 = long glued prefix,
     *             1 = weak (first word) match, 0 = no match.
     */
    private function matchRank(string $subject, string $prefix, int $maxRank): int
    {
        if ($subject === $prefix || str_starts_with($subject, $prefix . '_')) {
            return $maxRank;
        }

        if (
            $maxRank === 3
            && strlen($prefix) >= self::MIN_GLUED_PREFIX_LENGTH
            && str_starts_with($subject, $prefix)
        ) {
            return 2;
        }

        return 0;
    }

    private static function isCoreTransient(string $transient): bool
    {
        $normalized = self::normalizeName($transient);
        foreach (self::CORE_TRANSIENTS as $known) {
            $isPrefix = str_ends_with($known, '_');
            if ($isPrefix ? str_starts_with($normalized, $known) : $normalized === $known) {
                return true;
            }
        }

        return false;
    }

    private function findTheme(string $stylesheet): ?Component
    {
        $wanted = self::normalizeName($stylesheet);
        foreach ($this->components as $component) {
            if ($component->type === Component::THEME && self::normalizeName($component->slug) === $wanted) {
                return $component;
            }
        }

        return null;
    }
}
