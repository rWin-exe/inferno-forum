<?php

declare(strict_types=1);

namespace Inferno\Media;

use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Uri\WhatWg\Url;

/**
 * The sites whose players the board offers for links on a line of their own,
 * as its administrators chose them. PeerTube is software that runs on many
 * servers; those are named one by one.
 */
final readonly class EmbedSites
{
    /** By their names in messages (see MediaEmbed), in the order of the settings page. */
    public const array NAMES = ['youtube' => 'YouTube', 'vimeo' => 'Vimeo', 'twitch' => 'Twitch', 'spotify' => 'Spotify', 'soundcloud' => 'SoundCloud'];
    /** Where their players come from (see modules/embeds.js). */
    private const array FRAMES = [
        'youtube' => ['https://www.youtube-nocookie.com'],
        'vimeo' => ['https://player.vimeo.com'],
        'twitch' => ['https://player.twitch.tv', 'https://clips.twitch.tv'],
        'spotify' => ['https://open.spotify.com'],
        'soundcloud' => ['https://w.soundcloud.com'],
    ];

    public function __construct(private Settings $settings)
    {
    }

    /** Whether the board offers the player of this link; $id as MediaEmbed gives it. */
    public function offers(string $provider, string $id): bool
    {
        return $provider === 'peertube'
            ? in_array(strstr($id, '/', true), $this->peertubeServers(), true)
            : in_array($provider, $this->settings->lines(Setting::MediaEmbeds), true);
    }

    /** @return list<string> the names of all sites with players, for people */
    public function names(): array
    {
        return [...array_values(array_intersect_key(self::NAMES, array_flip($this->settings->lines(Setting::MediaEmbeds)))), ...$this->peertubeServers()];
    }

    /** @return list<string> the origins a page may load players from */
    public function frameSources(): array
    {
        $sources = array_map(static fn (string $host): string => 'https://' . $host, $this->peertubeServers());
        foreach (self::FRAMES as $provider => $origins) {
            if (in_array($provider, $this->settings->lines(Setting::MediaEmbeds), true)) {
                array_push($sources, ...$origins);
            }
        }
        return $sources;
    }

    /** @return list<string> host names */
    public function peertubeServers(): array
    {
        return array_values(array_unique(array_filter(array_map(self::host(...), $this->settings->lines(Setting::PeertubeServers)))));
    }

    /**
     * The host name in a line of the list ("tube.example", or an address
     * there), or '' if there is none. The names go into a security header, so
     * nothing but a plain public name passes.
     */
    public static function host(string $line): string
    {
        $url = Url::parse(preg_match('~^https?://~i', $line) === 1 ? $line : 'https://' . $line);
        $host = $url?->getAsciiHost() ?? '';
        return $url?->getPort() === null && preg_match('/^(?=.{4,100}$)[a-z0-9](?:[a-z0-9.\-]*[a-z0-9])?\.(?=[a-z0-9\-]*[a-z])[a-z0-9\-]{2,}$/D', $host) === 1 ? $host : '';
    }
}
