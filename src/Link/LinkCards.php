<?php

declare(strict_types=1);

namespace Inferno\Link;

use Inferno\Auth\Visitor;
use Inferno\Kernel\Clock;
use Inferno\Media\ImageProxy;
use Inferno\Push\Base64Url;
use Inferno\Security\Keyring;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\View\Engine;
use Inferno\View\SafeHtml;

/**
 * Turns links that stand on a line of their own into cards that say what
 * they lead to. The formatter marks such lines; the cards are made when a
 * message is shown, since they depend on the reader (links to the board) or
 * on what is known by then (links elsewhere, see LinkPreviews).
 *
 * Links in private conversations never make the board contact another site.
 */
final readonly class LinkCards
{
    /** How the formatter begins a line that is nothing but an address. */
    private const string MARK = '<p data-link-card>';
    private const string LINE = '~<p data-link-card><a (href="([^"]*)"[^>]*)>.*?</a></p>~s';
    /** Further links of a message stay links. */
    private const int PER_MESSAGE = 10;

    public function __construct(
        private Settings $settings,
        private BoardLinks $board,
        private LinkPreviews $previews,
        private ImageProxy $images,
        private Keyring $keyring,
        private Clock $clock,
        private Engine $view,
    ) {
    }

    /**
     * Messages with their cards.
     *
     * @template TKey of array-key
     * @param array<TKey, string> $messages rendered messages
     * @param array<TKey, bool>|null $mayRead for each message, whether the board may read
     *        pages it links to now; null when links to other sites stay links
     * @return array<TKey, string> those that have cards, or will have one in a moment
     */
    public function fill(Visitor $visitor, array $messages, ?array $mayRead): array
    {
        if ($this->settings->string(Setting::LinkPreviews) === 'off') {
            return [];
        }
        $lines = [];
        $here = [];
        $elsewhere = [];
        foreach ($messages as $key => $html) {
            if (!str_contains($html, self::MARK) || preg_match_all(self::LINE, $html, $found, PREG_SET_ORDER) < 1) {
                continue;
            }
            foreach (array_slice($found, 0, self::PER_MESSAGE) as [$line, $attributes, $href]) {
                $link = html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $lines[$key][$line] = [$link, $attributes];
                if ($this->board->isHere($link)) {
                    $here[$link] = true;
                } elseif ($mayRead !== null) {
                    $elsewhere[$link] = ($elsewhere[$link] ?? false) || ($mayRead[$key] ?? false);
                }
            }
        }
        if ($lines === []) {
            return [];
        }
        $cards = $this->board->cards($visitor, array_keys($here));
        $previews = $this->previews->of($elsewhere);
        $now = $this->clock->timestamp();
        $filled = [];
        foreach ($lines as $key => $links) {
            $replace = [];
            foreach ($links as $line => [$link, $attributes]) {
                $preview = $previews[$link] ?? null;
                $card = $cards[$link] ?? ($preview !== null ? $this->card($preview) : null);
                if ($card !== null) {
                    $replace[$line] = $this->render($card, $attributes);
                } elseif ($preview !== null && $preview->isPending($now)) {
                    $replace[$line] = '<p data-link-card="' . $this->key($preview->id) . '">' . substr($line, strlen(self::MARK));
                }
            }
            if ($replace !== []) {
                $filled[$key] = strtr($messages[$key], $replace);
            }
        }
        return $filled;
    }

    /**
     * The cards of links that were waiting for theirs, as far as they are
     * there by now.
     *
     * @param list<string> $keys
     * @return array<string, string> HTML by key
     */
    public function ready(array $keys): array
    {
        $cards = [];
        foreach (array_slice(array_unique($keys), 0, 50) as $key) {
            $id = (int) $key;
            $preview = $id > 0 && hash_equals($this->key($id), $key) ? $this->previews->find($id) : null;
            $card = $preview !== null ? $this->card($preview) : null;
            if ($preview !== null && $card !== null) {
                $cards[$key] = $this->render($card, 'href="' . htmlspecialchars($preview->url, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8') . '" rel="nofollow ugc noopener"');
            }
        }
        return $cards;
    }

    private function card(LinkPreview $preview): ?LinkCard
    {
        if (!$preview->isReady()) {
            return null;
        }
        // Pictures come through the board or not at all: a card is no reason to contact another site.
        $picture = $preview->imageUrl !== null && $this->settings->string(Setting::LinkPreviews) === 'pictures'
            && $this->settings->string(Setting::ExternalImages) === 'proxy';
        return new LinkCard(
            place: $preview->site(),
            title: $preview->title,
            text: $preview->description,
            image: $picture ? $this->images->url($preview->imageUrl) : '',
        );
    }

    /** @param string $attributes of the link, as the formatter wrote them */
    private function render(LinkCard $card, string $attributes): string
    {
        return trim($this->view->render('partials/link-card', ['card' => $card, 'attributes' => new SafeHtml($attributes)]));
    }

    /** Names a preview in a page, so that nobody can ask for others. */
    private function key(int $id): string
    {
        return $id . '.' . substr(Base64Url::encode($this->keyring->mac('link-card', (string) $id)), 0, 22);
    }
}
