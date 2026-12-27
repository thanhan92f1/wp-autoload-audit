<?php

declare(strict_types=1);

namespace AutoloadAudit\Tests\Unit;

use AutoloadAudit\Component;
use AutoloadAudit\OwnerGuess;
use AutoloadAudit\OwnerGuesser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OwnerGuesserTest extends TestCase
{
    private OwnerGuesser $guesser;

    protected function setUp(): void
    {
        $this->guesser = new OwnerGuesser(
            [
                Component::fromPluginFile('akismet/akismet.php', ['TextDomain' => 'akismet'], true),
                Component::fromPluginFile('wordpress-seo/wp-seo.php', ['TextDomain' => 'wordpress-seo'], true),
                Component::fromPluginFile('woocommerce/woocommerce.php', ['TextDomain' => 'woocommerce'], false),
                Component::fromPluginFile(
                    'contact-form-7/wp-contact-form-7.php',
                    ['TextDomain' => 'contact-form-7'],
                    true
                ),
                Component::fromPluginFile('hello.php', [], false),
                Component::fromPluginFile('easy-gallery/easy-gallery.php', [], true),
                Component::fromPluginFile('acme-forms/acme-forms.php', [], true),
                Component::fromPluginFile('acme-forms-pro/acme-forms-pro.php', [], true),
                new Component(Component::THEME, 'twentytwentyfour', true),
                new Component(Component::THEME, 'twentytwentythree', false),
            ],
            'site1_'
        );
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function guessProvider(): iterable
    {
        // option name, expected type, expected owner, expected confidence
        yield 'core option' => ['siteurl', OwnerGuess::TYPE_CORE, 'wordpress', OwnerGuess::HIGH];
        yield 'core option mixed case' => ['WPLANG', OwnerGuess::TYPE_CORE, 'wordpress', OwnerGuess::HIGH];
        yield 'core cron' => ['cron', OwnerGuess::TYPE_CORE, 'wordpress', OwnerGuess::HIGH];
        yield 'user roles with prefix' => ['site1_user_roles', OwnerGuess::TYPE_CORE, 'wordpress', OwnerGuess::HIGH];
        yield 'core widget' => ['widget_recent-posts', OwnerGuess::TYPE_CORE, 'wordpress', OwnerGuess::HIGH];
        yield 'plugin slug prefix' => ['akismet_strictness', OwnerGuess::TYPE_PLUGIN, 'akismet', OwnerGuess::HIGH];
        yield 'plugin exact' => ['woocommerce', OwnerGuess::TYPE_PLUGIN, 'woocommerce', OwnerGuess::HIGH];
        yield 'dash in slug matches underscore' => [
            'contact_form_7_settings', OwnerGuess::TYPE_PLUGIN, 'contact-form-7', OwnerGuess::HIGH,
        ];
        yield 'main file name' => ['wp_seo_cache', OwnerGuess::TYPE_PLUGIN, 'wordpress-seo', OwnerGuess::HIGH];
        yield 'glued long prefix' => ['woocommercedata', OwnerGuess::TYPE_PLUGIN, 'woocommerce', OwnerGuess::MEDIUM];
        yield 'single file plugin' => ['hello_dolly', OwnerGuess::TYPE_PLUGIN, 'hello', OwnerGuess::HIGH];
        yield 'leading underscore' => ['_akismet_cache', OwnerGuess::TYPE_PLUGIN, 'akismet', OwnerGuess::HIGH];
        yield 'longest prefix wins' => [
            'acme_forms_pro_license', OwnerGuess::TYPE_PLUGIN, 'acme-forms-pro', OwnerGuess::HIGH,
        ];
        yield 'shorter sibling still matches' => [
            'acme_forms_entries', OwnerGuess::TYPE_PLUGIN, 'acme-forms', OwnerGuess::HIGH,
        ];
        yield 'first word low confidence' => ['acme_cache', OwnerGuess::TYPE_PLUGIN, 'acme-forms', OwnerGuess::LOW];
        yield 'generic first word ignored' => ['easy_settings', OwnerGuess::TYPE_UNKNOWN, '', ''];
        yield 'theme mods active' => [
            'theme_mods_twentytwentyfour', OwnerGuess::TYPE_THEME, 'twentytwentyfour', OwnerGuess::HIGH,
        ];
        yield 'theme mods of removed theme' => [
            'theme_mods_oldtheme', OwnerGuess::TYPE_THEME, 'oldtheme', OwnerGuess::HIGH,
        ];
        yield 'plugin widget' => ['widget_akismet_widget', OwnerGuess::TYPE_PLUGIN, 'akismet', OwnerGuess::HIGH];
        yield 'unknown' => ['some_leftover_option', OwnerGuess::TYPE_UNKNOWN, '', ''];
        yield 'glued prefix is medium' => ['akismetx', OwnerGuess::TYPE_PLUGIN, 'akismet', OwnerGuess::MEDIUM];
        yield 'prefix must be at the start' => ['xakismet', OwnerGuess::TYPE_UNKNOWN, '', ''];
    }

    #[DataProvider('guessProvider')]
    public function testGuess(string $option, string $type, string $owner, string $confidence): void
    {
        $guess = $this->guesser->guess($option);

        self::assertSame($type, $guess->type, 'type');
        self::assertSame($owner, $guess->owner, 'owner');
        self::assertSame($confidence, $guess->confidence, 'confidence');
    }

    public function testTransientIsFlaggedAndAttributed(): void
    {
        $guess = $this->guesser->guess('_transient_woocommerce_cache_hash');

        self::assertTrue($guess->transient);
        self::assertSame(OwnerGuess::TYPE_PLUGIN, $guess->type);
        self::assertSame('woocommerce', $guess->owner);
        self::assertFalse($guess->active);
        self::assertSame('plugin:woocommerce (inactive)', $guess->label());
    }

    public function testSiteTransientTimeout(): void
    {
        $guess = $this->guesser->guess('_site_transient_timeout_akismet_check');

        self::assertTrue($guess->transient);
        self::assertSame('akismet', $guess->owner);
    }

    public function testCoreTransient(): void
    {
        $guess = $this->guesser->guess('_site_transient_update_plugins');

        self::assertTrue($guess->transient);
        self::assertSame(OwnerGuess::TYPE_CORE, $guess->type);
        self::assertSame('core', $guess->label());
    }

    public function testUnknownTransient(): void
    {
        $guess = $this->guesser->guess('_transient_xyz123');

        self::assertTrue($guess->transient);
        self::assertSame(OwnerGuess::TYPE_UNKNOWN, $guess->type);
        self::assertSame('unknown', $guess->label());
    }

    public function testInactiveThemeLabel(): void
    {
        self::assertSame(
            'theme:twentytwentythree (inactive)',
            $this->guesser->guess('theme_mods_twentytwentythree')->label()
        );
        self::assertSame('theme:twentytwentyfour', $this->guesser->guess('theme_mods_twentytwentyfour')->label());
    }

    public function testActiveComponentWinsTie(): void
    {
        $guesser = new OwnerGuesser([
            new Component(Component::PLUGIN, 'shared', false),
            new Component(Component::THEME, 'shared', true),
        ]);

        self::assertSame(OwnerGuess::TYPE_THEME, $guesser->guess('shared_option')->type);
    }

    public function testWithoutComponentsOnlyCoreIsKnown(): void
    {
        $guesser = new OwnerGuesser([]);

        self::assertSame(OwnerGuess::TYPE_CORE, $guesser->guess('wp_user_roles')->type);
        self::assertSame(OwnerGuess::TYPE_UNKNOWN, $guesser->guess('akismet_strictness')->type);
        self::assertSame(OwnerGuess::TYPE_UNKNOWN, $guesser->guess('')->type);
    }

    public function testNormalizeName(): void
    {
        self::assertSame('contact_form_7', OwnerGuesser::normalizeName(' Contact-Form-7_ '));
    }

    public function testComponentFromPluginFile(): void
    {
        $windows = Component::fromPluginFile('my-plugin\\my-plugin.php', [], true);
        self::assertSame(Component::PLUGIN, $windows->type);
        self::assertSame('my-plugin', $windows->slug);

        $single = Component::fromPluginFile('hello.php', [], false);
        self::assertSame('hello', $single->slug);
        self::assertSame(['hello'], $single->prefixes);

        $seo = Component::fromPluginFile('wordpress-seo/wp-seo.php', ['TextDomain' => 'wordpress-seo'], true);
        self::assertSame('wordpress-seo', $seo->slug);
        self::assertSame(['wordpress_seo', 'wp_seo'], $seo->prefixes);
    }

    public function testComponentDropsTooShortPrefixes(): void
    {
        $component = new Component(Component::PLUGIN, 'ab', true, ['x', 'abc']);

        self::assertSame(['abc'], $component->prefixes);
    }
}
