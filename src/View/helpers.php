<?php

declare(strict_types=1);

/**
 * Template helper functions. Compiled templates live in the Inferno\View
 * namespace, so these resolve as plain calls: {{ route('thread', [...]) }}.
 */

namespace Inferno\View;

use BackedEnum;
use Inferno\Formatter\PlainText;
use Inferno\Forum\MessageHtml;
use Inferno\Forum\PrefixRepository;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Language;
use Inferno\Moderation\HoldReason;
use Inferno\Reaction\Reaction;
use Inferno\Support\Str;
use Inferno\Support\TextDiff;
use Inferno\Support\Value;
use Inferno\User\Identity;
use IntlListFormatter;
use Stringable;
use TypeError;
use Uri\WhatWg\Url;

const ESCAPE_FLAGS = ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5;

/**
 * Escapes a value for HTML text and quoted attribute contexts. Htmlable
 * values are trusted and passed through unchanged.
 */
function e(mixed $value): string
{
    return match (true) {
        is_string($value) => htmlspecialchars($value, ESCAPE_FLAGS, 'UTF-8'),
        $value instanceof Htmlable => $value->toHtml(),
        $value === null => '',
        is_int($value), is_float($value) => (string) $value,
        is_bool($value) => $value ? '1' : '',
        $value instanceof BackedEnum => htmlspecialchars((string) $value->value, ESCAPE_FLAGS, 'UTF-8'),
        $value instanceof Stringable => htmlspecialchars((string) $value, ESCAPE_FLAGS, 'UTF-8'),
        default => throw new TypeError('Cannot render a value of type ' . get_debug_type($value) . ' in a template.'),
    };
}

/** Unescaped output for trusted markup ({!! !!}). */
function raw(mixed $value): string
{
    return match (true) {
        $value instanceof Htmlable => $value->toHtml(),
        $value === null => '',
        is_scalar($value), $value instanceof Stringable => (string) $value,
        default => throw new TypeError('Cannot render a value of type ' . get_debug_type($value) . ' in a template.'),
    };
}

/**
 * @param array<string, mixed> $arguments
 */
function t(string $key, array $arguments = []): string
{
    return Runtime::translator()->get($key, $arguments);
}

/**
 * A phrase as HTML. Plain arguments are escaped like the phrase itself;
 * markup (links, times) goes in where its placeholder stood.
 *
 * @param array<string, mixed> $arguments
 */
function t_html(string $key, array $arguments = []): SafeHtml
{
    $markup = [];
    foreach ($arguments as $name => $value) {
        if ($value instanceof Htmlable) {
            // Private-use characters survive formatting and escaping; plain text cannot contain them.
            $token = "\u{E000}" . count($markup) . "\u{E001}";
            $markup[$token] = $value->toHtml();
            $arguments[$name] = $token;
        } elseif (is_string($value)) {
            $arguments[$name] = str_replace(["\u{E000}", "\u{E001}"], '', $value);
        }
    }
    return new SafeHtml(strtr(e(t($key, $arguments)), $markup));
}

/** A language code for HTML's lang attribute. */
function lang_tag(string $locale): string
{
    return Language::tag($locale);
}

/** "ltr" or "rtl", for HTML's dir attribute. */
function text_direction(string $locale): string
{
    return Language::direction($locale);
}

/** "left" or "right", where lines begin; for e-mails, whose readers do not all know "start". */
function text_start(string $locale): string
{
    return Language::isRightToLeft($locale) ? 'right' : 'left';
}

/**
 * @param array<string, scalar|null> $parameters
 * @param array<string, scalar|null> $query
 */
function route(string $name, array $parameters = [], array $query = [], ?string $fragment = null): string
{
    return Runtime::router()->url($name, $parameters, $query, $fragment);
}

/** What the board's address shows: forums, latest or featured. */
function start_page(): string
{
    return Runtime::container()->get(\Inferno\Settings\Settings::class)->string(\Inferno\Settings\Setting::StartPage);
}

/**
 * The forum list: the board's address while it is the start page, else
 * /forums. Pages of a section in another language lead to its own list.
 */
function forum_list_url(): string
{
    $section = Runtime::container()->get(\Inferno\Forum\LanguageSections::class)->toReturnTo();
    return match (true) {
        $section !== '' => route('forums.language', ['language' => Language::tag($section)]),
        start_page() === 'forums' => route('home'),
        default => route('forums'),
    };
}

/** A thread's title or the like, marked with its forum's language where that is not the page's. */
function in_forum_language(string $text, int $forumId): SafeHtml
{
    $lang = (string) content_lang($forumId);
    return new SafeHtml($lang === '' ? e($text) : "<span{$lang}>" . e($text) . '</span>');
}

/**
 * Links to the forums in these languages, as a list in a sentence.
 *
 * @param list<string> $locales
 */
function language_links(array $locales): SafeHtml
{
    $names = Runtime::container()->get(\Inferno\Forum\LanguageSections::class)->choices();
    return new SafeHtml(listed(array_map(static function (string $locale) use ($names): string {
        $tag = lang_tag($locale);
        return '<a href="' . e(route('forums.language', ['language' => $tag])) . "\" lang=\"{$tag}\" hreflang=\"{$tag}\">" . e($names[$locale] ?? $tag) . '</a>';
    }, $locales)));
}

/**
 * The lang attribute for what members wrote in a forum, if its language is
 * not that of the page: screen readers, spell checkers and hyphenation go by it.
 */
function content_lang(int $forumId): SafeHtml
{
    $language = Runtime::container()->get(\Inferno\Forum\LanguageSections::class)->of($forumId);
    return new SafeHtml($language === '' || $language === Runtime::translator()->locale() ? '' : ' lang="' . lang_tag($language) . '"');
}

/**
 * Absolute URL for a named route (e-mails, canonical links, feeds).
 *
 * @param array<string, scalar|null> $parameters
 * @param array<string, scalar|null> $query
 */
function absolute_route(string $name, array $parameters = [], array $query = [], ?string $fragment = null): string
{
    return Runtime::address()->origin . route($name, $parameters, $query, $fragment);
}

function asset(string $path): string
{
    return Runtime::assets()->url($path);
}

/** The URL of a file in an extension's public/ directory: extension_asset('acme/hello', 'css/wall.css'). */
function extension_asset(string $id, string $path): string
{
    return Runtime::container()->get(\Inferno\Extension\ExtensionAssets::class)->url($id, $path);
}

/** An asset's absolute URL, for places outside the page (manifests, notifications). */
function absolute_asset(string $path): string
{
    return Runtime::address()->origin . asset($path);
}

/**
 * @return array<string, string> plain module URL => fingerprinted URL
 */
function module_map(): array
{
    return Runtime::assets()->moduleMap();
}

function icon(string $name, string $class = '', ?string $label = null): SafeHtml
{
    $classes = trim('icon icon-' . $name . ' ' . $class);
    $a11y = $label === null ? 'aria-hidden="true"' : 'role="img" aria-label="' . e($label) . '"';
    return new SafeHtml(sprintf(
        '<svg class="%s" %s focusable="false"><use href="%s#%s"></use></svg>',
        e($classes),
        $a11y,
        e(asset('img/icons.svg')),
        e($name),
    ));
}

/**
 * Structured data for search engines in a JSON-LD block. The JSON escapes
 * <, >, & and quotes, so the data can never close the block.
 *
 * @param array<string, mixed> $data
 */
function json_ld(array $data): SafeHtml
{
    return new SafeHtml('<script type="application/ld+json">' . json($data) . '</script>');
}

/**
 * JSON that is safe to embed inside HTML (script blocks and attributes).
 */
function json(mixed $value): string
{
    return json_encode(
        $value,
        JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
    );
}

/**
 * Builds a class attribute (the template "class" directive) from a list in
 * which string keys are conditional, e.g. ['btn', 'btn--primary' => $primary].
 *
 * @param array<int|string, mixed> $classes
 */
function class_attribute(array $classes): string
{
    $list = [];
    foreach ($classes as $key => $value) {
        if (is_int($key)) {
            if (is_string($value) && $value !== '') {
                $list[] = $value;
            }
        } elseif ($value) {
            $list[] = $key;
        }
    }
    return 'class="' . e(implode(' ', $list)) . '"';
}

function datetime(int $timestamp, string $style = 'medium'): string
{
    $type = match ($style) {
        'short' => \IntlDateFormatter::SHORT,
        'long' => \IntlDateFormatter::LONG,
        'full' => \IntlDateFormatter::FULL,
        default => \IntlDateFormatter::MEDIUM,
    };
    $locale = Runtime::translator()->locale();
    return RelativeTime::formatter($locale, Runtime::timezone(), $type, \IntlDateFormatter::SHORT)->format($timestamp) ?: '';
}

/** A browser as members recognise it, e.g. "Firefox on Windows", from its user agent. */
function device(string $userAgent): string
{
    $device = \Inferno\Support\UserAgent::describe($userAgent);
    $translator = Runtime::translator();
    return match (true) {
        $device['browser'] !== null && $device['system'] !== null => $translator->get('account.device_on', ['browser' => $device['browser'], 'system' => $device['system']]),
        $device['browser'] !== null => $device['browser'],
        $device['system'] !== null => $translator->get('account.device_some_browser_on', ['system' => $device['system']]),
        default => $translator->get('account.device_unknown'),
    };
}

function date_only(int $timestamp, string $style = 'medium'): string
{
    $type = $style === 'long' ? \IntlDateFormatter::LONG : \IntlDateFormatter::MEDIUM;
    $locale = Runtime::translator()->locale();
    return RelativeTime::formatter($locale, Runtime::timezone(), $type, \IntlDateFormatter::NONE)->format($timestamp) ?: '';
}

/** Now in the visitor's time zone. */
function now_local(): \DateTimeImmutable
{
    return Runtime::clock()->now()->setTimezone(Runtime::timezone());
}

/** Day and month without a year, e.g. "14 March" or "14. März" (locale aware). */
function day_month(int $month, int $day): string
{
    $formatter = IntlFormatters::skeleton(Runtime::translator()->locale(), 'dMMMM', 'd MMMM', new \DateTimeZone('UTC'));
    // A leap year, so that 29 February can be shown.
    $timestamp = (int) gmmktime(12, 0, 0, $month, $day, 2000);
    return $formatter->format($timestamp) ?: sprintf('%02d-%02d', $month, $day);
}

/** A day that belongs to no time zone, given as 2026-12-24: "Dec 24, 2026" (locale aware). */
function calendar_date(string $date): string
{
    $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone('UTC'));
    if ($day === false) {
        return $date;
    }
    $formatter = RelativeTime::formatter(Runtime::translator()->locale(), new \DateTimeZone('UTC'), \IntlDateFormatter::MEDIUM, \IntlDateFormatter::NONE);
    return $formatter->format($day->getTimestamp()) ?: $date;
}

/**
 * The names of the months in the visitor's language, for a form.
 *
 * @return array<int, string> month number => name
 */
function month_names(): array
{
    $formatter = IntlFormatters::pattern(Runtime::translator()->locale(), 'LLLL', new \DateTimeZone('UTC'));
    $names = [];
    foreach (range(1, 12) as $month) {
        $names[$month] = $formatter->format((int) gmmktime(12, 0, 0, $month, 1, 2000)) ?: (string) $month;
    }
    return $names;
}

/** Compact month and year, e.g. "May 2026" (locale aware). */
function month_year(int $timestamp): string
{
    return IntlFormatters::skeleton(Runtime::translator()->locale(), 'MMMy', 'MMM y', Runtime::timezone())->format($timestamp) ?: gmdate('M Y', $timestamp);
}

/**
 * A <time> element with relative text, refreshed client-side.
 */
function ago(int $timestamp, string $class = ''): SafeHtml
{
    $zone = Runtime::timezone();
    $locale = Runtime::translator()->locale();
    $iso = gmdate('Y-m-d\TH:i:s\Z', $timestamp);

    return new SafeHtml(sprintf(
        '<time datetime="%s" title="%s" data-ts="%d"%s>%s</time>',
        $iso,
        e(RelativeTime::full($timestamp, $zone, $locale)),
        $timestamp,
        $class !== '' ? ' class="' . e($class) . '"' : '',
        e(RelativeTime::format($timestamp, Runtime::clock()->timestamp(), $zone, $locale)),
    ));
}

/** A time ahead, such as when a closed board expects to reopen ("in 20 minutes"). */
function until(int $timestamp, string $class = ''): SafeHtml
{
    $zone = Runtime::timezone();
    $locale = Runtime::translator()->locale();
    return new SafeHtml(sprintf(
        '<time datetime="%s" title="%s" data-until%s>%s</time>',
        gmdate('Y-m-d\TH:i:s\Z', $timestamp),
        e(RelativeTime::full($timestamp, $zone, $locale)),
        $class !== '' ? ' class="' . e($class) . '"' : '',
        e(RelativeTime::until($timestamp, Runtime::clock()->timestamp(), $zone, $locale)),
    ));
}

/**
 * A <time> element with date and time, written like datetime(). Unlike its
 * text alone, it follows the browser's time zone where nobody chose one.
 */
function moment(int $timestamp, string $style = 'medium', string $class = ''): SafeHtml
{
    return new SafeHtml(sprintf(
        '<time datetime="%s" data-moment="%s"%s>%s</time>',
        gmdate('Y-m-d\TH:i:s\Z', $timestamp),
        e($style),
        $class !== '' ? ' class="' . e($class) . '"' : '',
        e(datetime($timestamp, $style)),
    ));
}

function number(int|float $value, int $decimals = 0): string
{
    return IntlFormatters::number(Runtime::translator()->locale(), $decimals)->format($value) ?: (string) $value;
}

/**
 * A number with what it counts: "49.90 €", "85 km". A whole number shows no
 * decimal places, and thousands are set apart from 10,000 on, so that a year
 * stays a year.
 */
function measure(float $value, int $decimals = 0, string $unit = ''): string
{
    $places = floor($value) === $value ? 0 : $decimals;
    $number = IntlFormatters::exact(Runtime::translator()->locale(), $places, abs($value) >= 10_000)->format($value) ?: (string) $value;
    return $unit === '' ? $number : $number . "\u{00A0}" . $unit;
}

/** A size for people: "512 KB", "1.5 MB" (digits as the locale writes them). */
function bytes(int|float $bytes): string
{
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $unit = 0;
    while ($bytes >= 1024 && $unit < count($units) - 1) {
        $bytes /= 1024;
        $unit++;
    }
    return number($bytes, $unit > 0 && $bytes < 10 ? 1 : 0) . "\u{00A0}" . $units[$unit];
}

/**
 * Short counts: 950 → "950", 15 300 → "15.3K", 2 100 000 → "2.1M" in English
 * ("15,3 Tsd.", "2,1 Mio." in German; the units are phrases).
 */
function compact_number(int $value): string
{
    $abs = abs($value);
    [$divisor, $unit] = match (true) {
        $abs >= 1_000_000_000 => [1_000_000_000, 'common.compact_billions'],
        $abs >= 1_000_000 => [1_000_000, 'common.compact_millions'],
        $abs >= 10_000 => [1_000, 'common.compact_thousands'],
        default => [1, null],
    };
    if ($unit === null) {
        return number($value);
    }
    return Runtime::translator()->get($unit, ['value' => number($value / $divisor, $abs / $divisor < 100 ? 1 : 0)]);
}

function avatar_url(Identity $user, string $size = 'sm'): ?string
{
    if ($user->id === 0 || $user->avatarVersion === 0) {
        return null;
    }
    $bucket = intdiv($user->id, 1000);
    return Runtime::address()->url() . "/data/avatars/{$bucket}/{$user->id}-{$size}.webp?v={$user->avatarVersion}";
}

/**
 * Avatar image, or a deterministic coloured monogram when none is uploaded.
 * Sizes: xs (24px) s (32) m (48) l (96) xl (160).
 */
function avatar(?Identity $user, string $size = 'm', string $class = '', bool $link = false): SafeHtml
{
    $name = $user->username ?? '?';
    $classes = trim("avatar avatar--{$size} {$class}");
    $url = $user !== null ? avatar_url($user, in_array($size, ['l', 'xl'], true) ? 'lg' : 'sm') : null;

    if ($url !== null) {
        $inner = sprintf('<img src="%s" alt="" loading="lazy" decoding="async" width="96" height="96">', e($url));
    } else {
        $initial = mb_strtoupper(grapheme_substr(Str::squish($name), 0, 1) ?: '?');
        $classes .= ' avatar--hue-' . (crc32(mb_strtolower($name)) % 12);
        $inner = '<span aria-hidden="true">' . e($initial) . '</span>';
    }

    if ($link && $user !== null && $user->id > 0) {
        return new SafeHtml(sprintf(
            '<a href="%s" class="%s" aria-label="%s" tabindex="-1">%s</a>',
            e(member_url($user)),
            e($classes),
            e($name),
            $inner,
        ));
    }
    return new SafeHtml(sprintf('<span class="%s">%s</span>', e($classes), $inner));
}

function member_url(Identity $user): string
{
    return route('member', ['id' => $user->id, 'slug' => Str::slug($user->username)]);
}

/**
 * The title under a member's name: their own, or the one their group or
 * message count gives them, in the reader's language.
 */
function member_title(string $own, string $given): string
{
    return $own !== '' ? $own : Runtime::container()->get(ContentTranslations::class)->memberTitle($given);
}

function user_link(?Identity $user, string $class = ''): SafeHtml
{
    if ($user === null) {
        return new SafeHtml('<span class="username username--guest">' . e(t('common.guest')) . '</span>');
    }
    $classes = trim('username ' . ($user->styleClass !== '' ? 'username--' . $user->styleClass : '') . ' ' . $class);
    if ($user->id === 0) {
        return new SafeHtml('<span class="' . e($classes) . ' username--guest">' . e($user->username) . '</span>');
    }
    return new SafeHtml(sprintf(
        '<a href="%s" class="%s" data-user-card="%d">%s</a>',
        e(member_url($user)),
        e($classes),
        $user->id,
        e($user->username),
    ));
}

function old(string $field, mixed $default = ''): mixed
{
    return Runtime::oldInput($field) ?? $default;
}

/**
 * What was entered into a field of the form that came back, as a list: one
 * entry for most fields, one for each box ticked in a group.
 *
 * @return list<string>
 */
function old_values(string $field): array
{
    $value = Runtime::oldInput($field);
    return Value::strings(is_array($value) ? $value : [$value]);
}

/**
 * Returns a normalised URL if it uses a web-safe scheme, else null.
 * Guards href attributes against javascript:, data: and similar schemes.
 */
function safe_url(?string $url): ?string
{
    if ($url === null || trim($url) === '') {
        return null;
    }
    $parsed = Url::parse(trim($url));
    if ($parsed === null || !in_array($parsed->getScheme(), ['http', 'https', 'mailto'], true)) {
        return null;
    }
    return $parsed->toAsciiString();
}

function excerpt(string $text, int $length = 160): string
{
    return Str::limit(Str::squish($text), $length);
}

/**
 * What made a member an expert, leaving out what is zero: "2 solutions · 5
 * helpful votes", "3 solutions" or "4 helpful votes".
 */
function expert_record(int $solutions, int $votes): string
{
    $parts = [];
    if ($solutions > 0) {
        $parts[] = t('experts.solutions', ['count' => $solutions]);
    }
    if ($votes > 0) {
        $parts[] = t('experts.votes', ['count' => $votes]);
    }
    return implode(' · ', $parts);
}

/**
 * Short plain-text preview of a formatted message (without quotes and
 * spoilers); escaped like any other text when printed with {{ }}.
 */
function message_excerpt(string $html, int $length = 160): string
{
    return excerpt(PlainText::forExcerpt($html), $length);
}

/**
 * A message's stored HTML as readers see it: with the players the board
 * offers and its own emoji (see MessageHtml). Every place that shows a
 * formatted text prints it through this.
 */
function message_html(string $stored): SafeHtml
{
    return new SafeHtml(Runtime::container()->get(MessageHtml::class)->show($stored));
}

/**
 * Word-level comparison of two texts: removed parts in <del>, added parts
 * in <ins>, each announced to screen readers.
 */
function diff_html(string $old, string $new): SafeHtml
{
    $translator = Runtime::translator();
    $html = '';
    foreach (TextDiff::words($old, $new) as [$op, $text]) {
        $html .= match ($op) {
            '-' => '<del><span class="visually-hidden">' . e($translator->get('history.removed')) . ' </span>' . e($text) . '</del>',
            '+' => '<ins><span class="visually-hidden">' . e($translator->get('history.added')) . ' </span>' . e($text) . '</ins>',
            default => e($text),
        };
    }
    return new SafeHtml($html);
}

/** A thread prefix label (empty for no prefix or a deleted one). */
function prefix_label(int $prefixId, string $class = ''): SafeHtml
{
    $prefix = $prefixId > 0 ? Runtime::container()->get(PrefixRepository::class)->find($prefixId) : null;
    if ($prefix === null) {
        return new SafeHtml('');
    }
    return new SafeHtml('<span class="' . e(trim('prefix prefix--' . $prefix->style->value . ' ' . $class)) . '">' . e($prefix->title) . '</span>');
}

/** A reaction's name in the visitor's language (empty for none). */
function reaction_name(?Reaction $reaction): string
{
    return $reaction?->name(Runtime::translator()) ?? '';
}

/**
 * Who reacted to a post: "You", "You and Anna", "Anna, Ben, and 12 others".
 *
 * @param bool $you whether the reader is one of them
 * @param list<string> $names of the other latest ones; those the reader ignores are only counted
 */
function reacted_by(int $total, bool $you, array $names): string
{
    $named = array_slice($you ? [t('posting.reacted_you'), ...$names] : $names, 0, $total <= 3 ? 3 : 2);
    if ($named === []) {
        return compact_number($total);
    }
    if ($total > count($named)) {
        $named[] = t('posting.reacted_others', ['count' => $total - count($named)]);
    }
    return listed($named);
}

/**
 * Items as a list in a sentence, as the visitor's language writes it.
 *
 * @param list<string> $items
 * @param bool $or "A, B, or C" instead of "A, B, and C"
 */
function listed(array $items, bool $or = false): string
{
    $locale = Runtime::translator()->locale();
    $items = array_map(static fn (string $item): string => Language::isolate($locale, $item), $items);
    $formatter = new IntlListFormatter($locale, $or ? IntlListFormatter::TYPE_OR : IntlListFormatter::TYPE_AND);
    return $formatter->format($items) ?: implode(', ', $items);
}

/** A moderation or administration log action in the visitor's language. */
function log_action(string $action): string
{
    $translator = Runtime::translator();
    return $translator->has('logs.' . $action) ? $translator->get('logs.' . $action) : str_replace('_', ' ', $action);
}

/** What kind of e-mail a template makes; an extension's own by its name. */
function mail_kind(string $template): string
{
    $translator = Runtime::translator();
    return $translator->has('mail.kind_' . $template) ? $translator->get('mail.kind_' . $template) : str_replace('_', ' ', $template);
}

/**
 * A report's title for people: the thread or conversation it is about, for
 * a profile post the profile it is on, and for a member the member.
 *
 * @param array<string, scalar|null> $report
 */
function report_title(array $report): string
{
    $title = (string) ($report['content_title'] ?? '');
    return match ($report['content_type'] ?? '') {
        'profile_post' => Runtime::translator()->get('profile_posts.on_profile_of', ['name' => $title]),
        'user' => Runtime::translator()->get('members.report_title', ['name' => $title]),
        default => $title,
    };
}

/** Why a post waits for approval, for those who decide on it; null when nothing was kept (see HoldReason). */
function hold_reason(string $stored): ?string
{
    return $stored === '' ? null : HoldReason::explain($stored, Runtime::translator());
}

/** The kind of object an administration log entry refers to. */
function log_target(string $type): string
{
    $translator = Runtime::translator();
    return $type === '' ? '' : ($translator->has('logs.target_' . $type) ? $translator->get('logs.target_' . $type) : $type);
}

/**
 * The way to a forum, and to one of its threads: for the top of a page.
 *
 * @return list<array{title: string, url: string}>
 */
function thread_crumbs(\Inferno\Forum\NodeTree $tree, \Inferno\Forum\Node $node, ?\Inferno\Forum\Thread $thread = null): array
{
    $crumbs = array_map(
        static fn (\Inferno\Forum\Node $n): array => ['title' => $n->title, 'url' => route('forum', ['id' => $n->id, 'slug' => $n->slug])],
        [...$tree->ancestors($node->id), $node],
    );
    if ($thread !== null) {
        $crumbs[] = ['title' => $thread->title, 'url' => route('thread', ['id' => $thread->id, 'slug' => $thread->slug()])];
    }
    return $crumbs;
}

/** The name of a field in an administration log entry: its own phrase, a setting's label, or the field name. */
function log_field(string $field): string
{
    $translator = Runtime::translator();
    $permission = 'admin.perm_' . str_replace('.', '_', $field);
    return match (true) {
        $translator->has('logs.field_' . $field) => $translator->get('logs.field_' . $field),
        $translator->has('admin.setting_' . $field) => $translator->get('admin.setting_' . $field),
        str_contains($field, '.') && $translator->has($permission) => $translator->get($permission),
        default => str_replace('_', ' ', $field),
    };
}

/** Where the label of a field's value is, for fields whose values have labels elsewhere. */
const LOG_VALUE_PHRASES = [
    'state' => ['admin.state_'],
    'style' => ['admin.prefix_style_', 'admin.notice_style_', 'admin.style_'],
    'audience' => ['admin.notice_audience_', 'profile_fields.audience_'],
    'field_type' => ['profile_fields.type_'],
    'thread_field_type' => ['thread_fields.type_'],
    'default_sort' => ['forum.sort_'],
    'forum_mode' => ['admin.forum_mode_'],
    'suggestion_status' => ['suggestions.status_'],
    'weight' => ['reactions.weight_'],
    'tasks' => ['system.task_'],
    // A planned thread change: lock, unlock, stick, unstick or move.
    'action' => ['moderation.'],
    // The part of a profile a moderator removed.
    'part' => ['members.profile_part_'],
    // A warning step: what happens, and for how long.
    'consequence' => ['warnings.step_action_'],
    'duration' => ['warnings.step_duration_'],
];

/** A value in an administration log entry, for people: yes or no, a choice's label, lists joined. */
function log_value(string $field, mixed $value): string
{
    $translator = Runtime::translator();
    return match (true) {
        $value === null, $value === '', $value === [] => '—',
        is_bool($value) => $translator->get($value ? 'common.yes' : 'common.no'),
        is_array($value) => implode(', ', array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $value)),
        is_scalar($value) && $translator->has("logs.value_{$field}_{$value}") => $translator->get("logs.value_{$field}_{$value}"),
        is_string($value) && $translator->has("admin.choice_{$field}_{$value}") => $translator->get("admin.choice_{$field}_{$value}"),
        is_string($value) && ($phrase = array_find(LOG_VALUE_PHRASES[$field] ?? [], static fn (string $prefix): bool => $translator->has($prefix . $value))) !== null => $translator->get($phrase . $value),
        // A permission: allow, deny, never, inherit or unset.
        is_string($value) && str_contains($field, '.') && $translator->has("admin.value_{$value}") => $translator->get("admin.value_{$value}"),
        is_scalar($value) => (string) $value,
        default => '',
    };
}

/**
 * Page numbers to render for a pager: first, last, a window around the
 * current page, and null for gaps (rendered as an ellipsis).
 *
 * @return list<int|null>
 */
function page_window(int $current, int $total, int $radius = 2): array
{
    if ($total <= 1) {
        return [];
    }
    $current = clamp($current, 1, $total);
    $candidates = [1, ...range(max(1, $current - $radius), min($total, $current + $radius)), $total];
    $candidates = array_values(array_unique($candidates));
    sort($candidates);

    $pages = [];
    $previous = 0;
    foreach ($candidates as $page) {
        if ($previous !== 0 && $page - $previous > 1) {
            $pages[] = $page - $previous === 2 ? $previous + 1 : null; // don't hide a single page behind "…"
        }
        $pages[] = $page;
        $previous = $page;
    }
    return $pages;
}

/** Milliseconds since the request started (debug footer). */
function render_time_ms(): int
{
    $start = Value::float($_SERVER['REQUEST_TIME_FLOAT'] ?? null, microtime(true));
    return (int) round((microtime(true) - $start) * 1000);
}

/** Database queries executed so far in this request (debug footer). */
function query_count(): int
{
    return Runtime::container()->get(\Inferno\Database\Connection::class)->queryCount();
}

/**
 * Escaped text excerpt with the given words wrapped in <mark>.
 *
 * @param list<string> $words
 */
function highlight(string $text, array $words, int $length = 260): SafeHtml
{
    $words = array_values(array_filter($words, static fn (string $w): bool => $w !== ''));
    $snippet = Str::excerpt($text, $words, $length);

    if ($words === []) {
        return new SafeHtml(e($snippet));
    }
    $pattern = '/(' . implode('|', array_map(static fn (string $w): string => preg_quote($w, '/'), $words)) . ')/iu';
    $parts = preg_split($pattern, $snippet, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$snippet];
    $html = '';
    foreach ($parts as $i => $part) {
        $html .= $i % 2 === 1 ? '<mark>' . e($part) . '</mark>' : e($part);
    }
    return new SafeHtml($html);
}
