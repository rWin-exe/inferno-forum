<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\I18n;

use Inferno\I18n\Translator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Translations must cover the English catalogue key for key, use the same
 * arguments, and compile as ICU MessageFormat in their own locale.
 */
final class CatalogueTest extends TestCase
{
    private const string LANG = __DIR__ . '/../../../resources/lang';

    /**
     * Phrases that are spelled the same as in English on purpose. Anything
     * else identical to English is most likely a phrase nobody translated.
     */
    private const array SAME_AS_ENGLISH = [
        'de' => [
            'account.website', 'admin.administrator', 'admin.choice_corners_standard', 'admin.choice_tone_neutral',
            'admin.choice_tone_warm', 'admin.nav_tags', 'admin.node', 'admin.notice_style_info',
            'admin.perm_category_admin', 'admin.prefix_style_orange', 'admin.prefix_style_pink',
            'admin.system', 'admin.system_group',
            'admin.tag_name', 'admin.tool_cache', 'api.admin_name', 'api.admin_status', 'appearance.css_label',
            'appearance.logo_title', 'case_file.section_log', 'common.filter', 'common.moderation',
            'common.optional', 'common.theme_auto',
            'defaults.forum_community', 'defaults.forum_support', 'defaults.group_administrators_title', 'defaults.group_moderators_title',
            'emails.api_key_created_name', 'emails.sign_in_device', 'emoji.code', 'extensions.version', 'extensions.website', 'feeds.forum_threads',
            'forum.forum', 'forum.highlights_title', 'forum.link_forum', 'help.key_link', 'help.section_text', 'install.db_host', 'install.db_port',
            'install.driver_pgsql', 'install.mail_port', 'install.state_ok', 'invitations.link_title', 'layout.block', 'layout.link', 'layout.text', 'legal.body', 'links.forum', 'logs.field_body', 'logs.field_emoji', 'logs.field_forum', 'logs.field_is_filterable',
            'logs.field_logo', 'logs.field_name', 'logs.field_shortcode', 'logs.field_suggestion_status', 'logs.field_version', 'logs.target_block', 'logs.target_node', 'logs.target_tag',
            'logs.target_webhook', 'logs.target_website', 'macros.failed_status', 'macros.failed_tags', 'macros.macro_title', 'macros.step_failed', 'mail.status', 'members.profile_part_avatar', 'members.profile_part_website', 'members.sort_name', 'members.staff_nav', 'members.subject_avatar', 'members.subject_name', 'moderation.dashboard', 'moderation.moderator',
            'oidc.admin_name', 'oidc.admin_scopes',
            'passkeys.default_name', 'passkeys.name', 'passkeys.title', 'posting.create_thread_in',
            'posting.post_number', 'posting.toolbar_code', 'posting.toolbar_spoiler', 'reactions.emoji',
            'reactions.name', 'reactions.name_haha', 'reactions.name_wow', 'reactions.weight_neutral', 'saved_replies.message', 'saved_replies.reply_title',
            'scheduled.in_forum', 'search.in_forum', 'suggestions.status', 'system.group_board', 'system.group_server', 'system.indexnow', 'system.state_info',
            'system.state_ok', 'system.state_problem', 'system.task_ms', 'system.uploads', 'system.version', 'system.webhooks_off',
            'tags.field', 'tags.title', 'thread_events.details_added', 'thread_events.separator', 'thread_fields.filter_pill', 'thread_fields.type_text', 'webhooks.title', 'websites.forum', 'websites.name', 'websites.website',
        ],
    ];

    /**
     * @return iterable<string, array{string}>
     */
    public static function translations(): iterable
    {
        foreach (glob(self::LANG . '/*', GLOB_ONLYDIR) ?: [] as $directory) {
            $locale = basename($directory);
            if ($locale !== 'en') {
                yield $locale => [$locale];
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function locales(): iterable
    {
        yield 'en' => ['en'];
        yield from self::translations();
    }

    public function testAGermanTranslationShips(): void
    {
        self::assertArrayHasKey('de', iterator_to_array(self::translations()));
    }

    #[DataProvider('translations')]
    public function testTranslationHasExactlyTheEnglishKeys(string $locale): void
    {
        $english = self::catalogue('en');
        $translated = self::catalogue($locale);

        self::assertSame([], array_keys(array_diff_key($english, $translated)), "Phrases missing from '{$locale}'.");
        self::assertSame([], array_keys(array_diff_key($translated, $english)), "Phrases in '{$locale}' that English no longer has.");
    }

    #[DataProvider('translations')]
    public function testTranslationUsesTheSameArguments(string $locale): void
    {
        $english = self::catalogue('en');
        $mismatches = [];
        foreach (self::catalogue($locale) as $key => $pattern) {
            if (isset($english[$key]) && self::arguments($pattern) !== self::arguments($english[$key])) {
                $mismatches[$key] = implode(', ', self::arguments($pattern)) . ' ≠ ' . implode(', ', self::arguments($english[$key]));
            }
        }
        self::assertSame([], $mismatches);
    }

    #[DataProvider('translations')]
    public function testOnlyDeliberatePhrasesAreLeftInEnglish(string $locale): void
    {
        $english = self::catalogue('en');
        $identical = array_keys(array_filter(
            self::catalogue($locale),
            static fn (string $pattern, string $key): bool => ($english[$key] ?? null) === $pattern,
            ARRAY_FILTER_USE_BOTH,
        ));
        sort($identical);

        self::assertSame(self::SAME_AS_ENGLISH[$locale] ?? [], $identical);
    }

    #[DataProvider('locales')]
    public function testEveryPhraseCanBeFilledIn(string $locale): void
    {
        $broken = array_filter(self::catalogue($locale), static fn (string $pattern): bool => !Translator::accepts($locale, $pattern));
        self::assertSame([], $broken, 'Phrases that would be shown with their braces; an argument may only be of one kind: "{n, plural, …}" and "{n, number}" go together, "{n}" does not');
    }

    public function testAPhraseIsOnlyAcceptedIfItCanBeFilledIn(): void
    {
        self::assertTrue(Translator::accepts('en', '{n, plural, one {a day} other {# days}}'));
        self::assertTrue(Translator::accepts('en', '{max, plural, one {used} other {{used, number} of #}} by {name}'));
        self::assertFalse(Translator::accepts('en', '{n, plural, one {a day} other {{n} days}}'), 'a number and a text at once');
        self::assertFalse(Translator::accepts('en', '{n, plural, one {a day}'));
    }

    public function testArgumentScannerUnderstandsNestedPatterns(): void
    {
        self::assertSame([], self::arguments('Plain text, it’s fine'));
        self::assertSame(['name'], self::arguments('Hello {name}!'));
        self::assertSame(['count', 'forum'], self::arguments('{count, plural, =0 {Nothing in {forum}} one {# post} other {# posts}}'));
        self::assertSame(['count', 'gender', 'user'], self::arguments('{gender, select, female {{user} has {count, number} posts} other {{user}}}'));
        self::assertSame(['x'], self::arguments("Literal '{braces}' and {x}"));
        self::assertSame(['count'], self::arguments("{count, plural, offset:1 one {'#' #} other {#}}"));
    }

    /**
     * Flattened phrases ("group.key" => pattern), as the translator sees them.
     *
     * @return array<string, string>
     */
    private static function catalogue(string $locale): array
    {
        $flat = [];
        foreach (glob(self::LANG . '/' . $locale . '/*.php') ?: [] as $file) {
            $phrases = require $file;
            self::assertIsArray($phrases, "{$file} must return an array.");
            self::flatten($phrases, basename($file, '.php'), $flat);
        }
        ksort($flat);
        return $flat;
    }

    /**
     * @param array<array-key, mixed> $phrases
     * @param array<string, string> $flat
     */
    private static function flatten(array $phrases, string $prefix, array &$flat): void
    {
        foreach ($phrases as $key => $value) {
            if (is_array($value)) {
                self::flatten($value, $prefix . '.' . $key, $flat);
            } else {
                self::assertIsString($value, "{$prefix}.{$key} must be a string.");
                $flat[$prefix . '.' . $key] = $value;
            }
        }
    }

    /**
     * Argument names used by an ICU MessageFormat pattern, sorted:
     * "{count, plural, one {# reply} other {# replies}} in {forum}" → [count, forum].
     *
     * @return list<string>
     */
    private static function arguments(string $pattern): array
    {
        $names = [];
        $offset = 0;
        self::scanMessage($pattern, $offset, $names, false);
        $names = array_values(array_unique($names));
        sort($names);
        return $names;
    }

    /**
     * Message text up to the end of the pattern or the "}" that closes the
     * enclosing plural/select branch.
     *
     * @param list<string> $names
     */
    private static function scanMessage(string $pattern, int &$i, array &$names, bool $inPlural): void
    {
        $length = strlen($pattern);
        while ($i < $length) {
            $char = $pattern[$i];
            if ($char === '}') {
                return;
            }
            if ($char === '{') {
                self::scanArgument($pattern, $i, $names);
                continue;
            }
            if ($char === "'") {
                $next = $pattern[$i + 1] ?? '';
                if ($next === '{' || $next === '}' || ($inPlural && $next === '#')) {
                    // Quoted literal: up to the next single apostrophe ('' is an escaped one).
                    $i += 2;
                    while ($i < $length && !($pattern[$i] === "'" && ($pattern[$i + 1] ?? '') !== "'")) {
                        $i += $pattern[$i] === "'" ? 2 : 1;
                    }
                }
                $i += $next === "'" ? 2 : 1;
                continue;
            }
            $i++;
        }
    }

    /**
     * @param list<string> $names
     */
    private static function scanArgument(string $pattern, int &$i, array &$names): void
    {
        if (preg_match('/\{\s*(\w+)\s*(?:\}|,\s*(\w+)\s*(\}|,))/A', $pattern, $m, 0, $i) !== 1) {
            self::fail("Unreadable argument at offset {$i} in: {$pattern}");
        }
        $names[] = $m[1];
        $i += strlen($m[0]);
        $type = $m[2] ?? '';
        if (($m[3] ?? '}') === '}') {
            return; // {name} or {name, number}
        }
        if (!in_array($type, ['plural', 'select', 'selectordinal'], true)) {
            $close = strpos($pattern, '}', $i); // style such as {n, number, integer}
            $i = $close === false ? strlen($pattern) : $close + 1;
            return;
        }
        while (preg_match('/\s*(?:offset:\d+\s*)?(\}|=?[\w-]+\s*\{)/A', $pattern, $m, 0, $i) === 1) {
            $i += strlen($m[0]);
            if ($m[1] === '}') {
                return;
            }
            self::scanMessage($pattern, $i, $names, $type !== 'select');
            $i++; // the branch's closing "}"
        }
        self::fail("Unterminated {$type} argument in: {$pattern}");
    }
}
