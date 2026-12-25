<?php

declare(strict_types=1);

namespace Inferno\Formatter\Internal;

/**
 * Recognises links to media that can be embedded: videos on YouTube and
 * Vimeo, channels, videos and clips on Twitch, Spotify tracks, albums,
 * playlists and podcast episodes, tracks and playlists on SoundCloud, and
 * what looks like a video on a PeerTube server (the board decides later which
 * servers it knows). The stored HTML keeps the link and names only the
 * provider and the media id; the player is built in the browser, after the
 * visitor agrees to contact the provider.
 *
 * @internal
 */
final class MediaEmbed
{
    /** First parts of Twitch addresses that are pages of the site and no channels. */
    private const array TWITCH_PAGES = ['directory', 'videos', 'downloads', 'jobs', 'turbo', 'settings', 'subscriptions', 'inventory', 'drops', 'wallet', 'search', 'store', 'prime', 'friends', 'moderator', 'team', 'user', 'login', 'signup', 'broadcast', 'popout', 'embed'];
    /** Pages of SoundCloud, and pages of its members, that are no tracks. */
    private const array SOUNDCLOUD_PAGES = ['discover', 'stream', 'you', 'search', 'charts', 'upload', 'pages', 'settings', 'messages', 'notifications', 'people', 'tags', 'jobs', 'imprint', 'community-guidelines', 'terms-of-use', 'mobile', 'pro', 'feed'];
    private const array SOUNDCLOUD_LISTS = ['tracks', 'albums', 'sets', 'reposts', 'likes', 'followers', 'following', 'comments', 'popular-tracks', 'spotlight', 'toptracks'];

    /**
     * @return array{provider: string, id: string, start: int}|null
     */
    public static function match(string $url): ?array
    {
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || !isset($parts['host'])) {
            return null;
        }
        $host = strtolower($parts['host']);
        $path = $parts['path'] ?? '';
        parse_str($parts['query'] ?? '', $query);

        if (in_array($host, ['youtube.com', 'www.youtube.com', 'm.youtube.com'], true)) {
            $id = match (true) {
                $path === '/watch' => is_string($query['v'] ?? null) ? $query['v'] : '',
                preg_match('~^/(?:shorts|embed|live)/([^/]+)/?$~', $path, $m) === 1 => $m[1],
                default => '',
            };
            return self::youtube($id, $query);
        }
        if ($host === 'youtu.be' && preg_match('~^/([^/]+)/?$~', $path, $m) === 1) {
            return self::youtube($m[1], $query);
        }
        if (in_array($host, ['vimeo.com', 'www.vimeo.com', 'player.vimeo.com'], true)) {
            parse_str($parts['fragment'] ?? '', $moment);
            return self::vimeo($path, is_string($query['h'] ?? null) ? $query['h'] : '', self::start($moment));
        }
        if ($host === 'open.spotify.com' && preg_match('~^/(?:intl-[a-z]{2}(?:-[a-z]{2})?/)?(track|album|playlist|episode|show)/([A-Za-z0-9]{22})/?$~', $path, $m) === 1) {
            return ['provider' => 'spotify', 'id' => $m[1] . '/' . $m[2], 'start' => 0];
        }
        if (in_array($host, ['twitch.tv', 'www.twitch.tv', 'm.twitch.tv', 'clips.twitch.tv'], true)) {
            $id = self::twitch($host, $path);
            return $id === null ? null : ['provider' => 'twitch', 'id' => $id, 'start' => str_starts_with($id, 'video/') ? self::start($query) : 0];
        }
        if (in_array($host, ['soundcloud.com', 'www.soundcloud.com', 'm.soundcloud.com'], true)) {
            $id = self::soundcloud($path);
            return $id === null ? null : ['provider' => 'soundcloud', 'id' => $id, 'start' => 0];
        }
        // PeerTube runs on many servers; its addresses are recognised by their path.
        if (!isset($parts['port']) && !isset($parts['user']) && preg_match('/^(?=.{4,100}$)[a-z0-9](?:[a-z0-9.\-]*[a-z0-9])?\.[a-z0-9\-]{2,}$/D', $host) === 1
            && preg_match('~^/(?:w|videos/watch|videos/embed)/([1-9A-HJ-NP-Za-km-z]{20,22}|[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})/?$~D', $path, $m) === 1) {
            return ['provider' => 'peertube', 'id' => $host . '/' . $m[1], 'start' => self::start($query)];
        }
        return null;
    }

    /** "channel/<name>", "video/<number>" or "clip/<name>". */
    private static function twitch(string $host, string $path): ?string
    {
        if ($host === 'clips.twitch.tv') {
            return preg_match('~^/([A-Za-z0-9_-]{4,100})/?$~D', $path, $m) === 1 && $m[1] !== 'embed' ? 'clip/' . $m[1] : null;
        }
        return match (true) {
            preg_match('~^/videos/(\d{1,20})/?$~D', $path, $m) === 1 => 'video/' . $m[1],
            preg_match('~^/[A-Za-z0-9_]{2,25}/clip/([A-Za-z0-9_-]{4,100})/?$~D', $path, $m) === 1 => 'clip/' . $m[1],
            preg_match('~^/([A-Za-z0-9_]{2,25})/?$~D', $path, $m) === 1 && !in_array(strtolower($m[1]), self::TWITCH_PAGES, true) => 'channel/' . strtolower($m[1]),
            default => null,
        };
    }

    /** "<member>/<track>" or "<member>/sets/<playlist>". */
    private static function soundcloud(string $path): ?string
    {
        if (preg_match('~^/([a-z0-9_-]{1,100})/(sets/)?([a-z0-9_-]{1,200})/?$~D', $path, $m) !== 1 || in_array($m[1], self::SOUNDCLOUD_PAGES, true)
            || ($m[2] === '' && in_array($m[3], self::SOUNDCLOUD_LISTS, true))) {
            return null;
        }
        return $m[1] . '/' . $m[2] . $m[3];
    }

    /** @param array<array-key, mixed> $query */
    private static function start(array $query): int
    {
        $start = $query['t'] ?? $query['start'] ?? '';
        return is_string($start) ? self::seconds($start) : 0;
    }

    /**
     * @param array<array-key, mixed> $query
     * @return array{provider: string, id: string, start: int}|null
     */
    private static function youtube(string $id, array $query): ?array
    {
        if (preg_match('/^[A-Za-z0-9_-]{11}$/', $id) !== 1) {
            return null;
        }
        return ['provider' => 'youtube', 'id' => $id, 'start' => self::start($query)];
    }

    /**
     * An unlisted video has a second part in its address, without which it
     * does not play: vimeo.com/123/abc, or ?h=abc for the player.
     *
     * @return array{provider: string, id: string, start: int}|null
     */
    private static function vimeo(string $path, string $hash, int $start): ?array
    {
        if (preg_match('~^/(?:video/)?(\d{1,12})(?:/([0-9a-f]{6,20}))?/?$~D', $path, $m) !== 1) {
            return null;
        }
        $hash = $m[2] ?? $hash;
        return ['provider' => 'vimeo', 'id' => $m[1] . (preg_match('/^[0-9a-f]{6,20}$/D', $hash) === 1 ? '/' . $hash : ''), 'start' => $start];
    }

    /** "90", "90s", "1m30s" or "1h2m3s" as seconds. */
    private static function seconds(string $value): int
    {
        if (ctype_digit($value)) {
            return min((int) $value, 86_400);
        }
        if (preg_match('/^(?:(\d+)h)?(?:(\d+)m)?(?:(\d+)s)?$/', $value, $m) !== 1) {
            return 0;
        }
        return min(((int) ($m[1] ?? 0)) * 3600 + ((int) ($m[2] ?? 0)) * 60 + (int) ($m[3] ?? 0), 86_400);
    }
}
