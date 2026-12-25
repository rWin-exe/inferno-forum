<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Emoji\EmojiRepository;
use Inferno\Formatter\ExternalImages;
use Inferno\Formatter\Formatter;
use Inferno\Forum\MessageRenderer;
use Inferno\Http\Controller;
use Inferno\Http\Response;
use Inferno\Media\EmbedSites;
use Inferno\Routing\Attribute\CacheForGuests;
use Inferno\Routing\Attribute\Get;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\User\GroupMentions;
use Inferno\View\SafeHtml;

use function Inferno\View\listed;
use function Inferno\View\message_html;
use function Inferno\View\t;

/**
 * How to format messages. Each example is rendered by the board's own
 * formatter, so the page shows exactly what a post would show; the sample
 * words are translated, the same in what one types and what one gets. Where
 * the result depends on the board's settings (pictures and videos from other
 * sites), the page says what this board does.
 */
final class HelpController extends Controller
{
    /** Names of the languages that code blocks are highlighted in, by grammar. */
    public const array LANGUAGE_NAMES = [
        'php' => 'PHP', 'javascript' => 'JavaScript', 'typescript' => 'TypeScript', 'json' => 'JSON',
        'python' => 'Python', 'java' => 'Java', 'c' => 'C', 'cpp' => 'C++', 'csharp' => 'C#', 'go' => 'Go',
        'rust' => 'Rust', 'kotlin' => 'Kotlin', 'swift' => 'Swift', 'ruby' => 'Ruby', 'sql' => 'SQL',
        'bash' => 'Bash', 'powershell' => 'PowerShell', 'css' => 'CSS', 'scss' => 'SCSS', 'markup' => 'HTML/XML',
        'yaml' => 'YAML', 'ini' => 'INI/TOML', 'diff' => 'Diff', 'dockerfile' => 'Dockerfile', 'nginx' => 'nginx',
        'lua' => 'Lua',
    ];

    public function __construct(
        private readonly MessageRenderer $renderer,
        private readonly Settings $settings,
        private readonly GroupMentions $groups,
        private readonly EmbedSites $sites,
        private readonly EmojiRepository $emoji,
    ) {
    }

    #[Get('/help/formatting', name: 'help.formatting')]
    #[CacheForGuests]
    public function formatting(): Response
    {
        $languages = array_map(static fn (string $grammar): string => self::LANGUAGE_NAMES[$grammar] ?? $grammar, Formatter::highlightedLanguages());
        return $this->render('help/formatting', [
            'sections' => [
                ['id' => 'text', 'title' => t('help.section_text'), 'rows' => $this->textRows()],
                ['id' => 'links', 'title' => t('help.section_links'), 'rows' => $this->linkRows()],
                ['id' => 'blocks', 'title' => t('help.section_blocks'), 'rows' => $this->blockRows($languages)],
                ['id' => 'people', 'title' => t('help.section_people'), 'rows' => $this->peopleRows()],
            ],
            'ownEmoji' => $this->emoji->all(),
            'emoji' => Formatter::emojiShortcodes(),
            'maxLength' => $this->settings->int(Setting::MaxMessageLength),
        ]);
    }

    /**
     * @return list<array{source: string, html: ?SafeHtml, note: string}>
     */
    private function textRows(): array
    {
        return [
            $this->example('**' . t('help.word_bold') . '**'),
            $this->example('*' . t('help.word_italic') . '*'),
            $this->example('~~' . t('help.word_struck') . '~~'),
            $this->example('`' . t('help.word_code') . '`', t('help.note_code_span')),
            $this->example('||' . t('help.word_secret') . '||', t('help.note_inline_spoiler')),
            $this->example(':smile: :+1: :tada: :rocket:', t('help.note_emoji')),
            $this->example(t('help.word_line_one') . "\n" . t('help.word_line_two') . "\n\n" . t('help.word_paragraph'), t('help.note_lines')),
            $this->example('\\*' . t('help.word_not_italic') . '\\*', t('help.note_escape')),
        ];
    }

    /**
     * @return list<array{source: string, html: ?SafeHtml, note: string}>
     */
    private function linkRows(): array
    {
        $sites = $this->sites->names();
        $images = $this->renderer->externalImages();
        return [
            $this->example('[' . t('help.word_link') . '](https://example.com)'),
            $this->example('https://example.com', t('help.note_autolink')),
            ...($this->settings->string(Setting::LinkPreviews) === 'off' ? [] : [
                $this->described('https://example.com/article', t($this->settings->string(Setting::LinkPreviews) === 'board' ? 'help.note_link_card_board' : 'help.note_link_card')),
                $this->described('<https://example.com/article>', t('help.note_link_plain')),
            ]),
            $this->described('![' . t('help.word_picture') . '](https://example.com/picture.jpg)', match ($images) {
                ExternalImages::Consent => t('help.note_image_consent'),
                ExternalImages::Links => t('help.note_image_links'),
                ExternalImages::Proxy, ExternalImages::Direct => t('help.note_image_proxy'),
            }),
            $this->described($this->mediaExample(), $sites === []
                ? t('help.note_video_off')
                : t('help.note_video', ['sites' => listed($sites, or: true)])
                    . ($images === ExternalImages::Proxy ? ' ' . t('help.note_video_poster') : '')),
        ];
    }

    /** An address at the first site whose players the board offers. */
    private function mediaExample(): string
    {
        $offered = $this->settings->lines(Setting::MediaEmbeds);
        $server = $this->sites->peertubeServers()[0] ?? null;
        return match (true) {
            in_array('youtube', $offered, true) => 'https://www.youtube.com/watch?v=…',
            in_array('vimeo', $offered, true) => 'https://vimeo.com/…',
            in_array('twitch', $offered, true) => 'https://www.twitch.tv/…',
            in_array('spotify', $offered, true) => 'https://open.spotify.com/track/…',
            in_array('soundcloud', $offered, true) => 'https://soundcloud.com/…',
            $server !== null => "https://{$server}/w/…",
            default => 'https://www.youtube.com/watch?v=…',
        };
    }

    /**
     * @param list<string> $languages
     * @return list<array{source: string, html: ?SafeHtml, note: string}>
     */
    private function blockRows(array $languages): array
    {
        $item = t('help.word_item');
        return [
            $this->example('# ' . t('help.word_heading'), t('help.note_heading')),
            $this->example("- {$item}\n- {$item}\n  - " . t('help.word_inner_item'), t('help.note_list')),
            $this->example('1. ' . t('help.word_first') . "\n2. " . t('help.word_second')),
            $this->example('- [ ] ' . t('help.word_todo') . "\n- [x] " . t('help.word_done')),
            $this->example('> ' . t('help.word_quoted')),
            $this->example('[quote="' . t('help.word_name') . "\"]\n" . t('help.word_quote_text') . "\n[/quote]", t('help.note_quote')),
            $this->example('[spoiler="' . t('help.word_spoiler_title') . "\"]\n" . t('help.word_spoiler_text') . "\n[/spoiler]", t('help.note_spoiler')),
            $this->example("```php\necho 'Hello';\n```", t('help.note_code_block', ['languages' => implode(', ', $languages)])),
            $this->example('| ' . t('help.word_member') . ' | ' . t('help.word_posts') . " |\n| --- | ---: |\n| "
                . t('help.word_name') . " | 12 |\n| " . t('help.word_other_name') . ' | 7 |', t('help.note_table')),
            $this->example('---', t('help.note_rule')),
        ];
    }

    /**
     * @return list<array{source: string, html: ?SafeHtml, note: string}>
     */
    private function peopleRows(): array
    {
        $name = t('help.word_name');
        $rows = [
            $this->described("@{$name}", t('help.note_mention')),
            $this->described('@"' . t('help.word_full_name') . '"', t('help.note_mention_spaces')),
        ];
        // Groups only where the administrators have given one a name to be mentioned by.
        $groups = $this->groups->all();
        if ($groups !== []) {
            $rows[] = $this->described('@' . $groups[0]->name, t('help.note_mention_group'));
        }
        $rows[] = $this->described('[attach=12]', t('help.note_attachment'));
        return $rows;
    }

    /**
     * An example with what the board's formatter makes of it.
     *
     * @return array{source: string, html: ?SafeHtml, note: string}
     */
    private function example(string $source, string $note = ''): array
    {
        return ['source' => $source, 'html' => message_html($this->renderer->render($source)->html), 'note' => $note];
    }

    /**
     * An example whose result depends on other sites or members, so it is
     * described instead of rendered.
     *
     * @return array{source: string, html: ?SafeHtml, note: string}
     */
    private function described(string $source, string $note): array
    {
        return ['source' => $source, 'html' => null, 'note' => $note];
    }
}
