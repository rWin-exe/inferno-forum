<?php

declare(strict_types=1);

namespace Inferno\Import;

use Inferno\Database\Connection;

/**
 * The addresses of a forum whose administrators named their parts, and which
 * hold no numbers: bbPress's "/forums/topic/my-tent/" may be
 * "/foren/thema/mein-zelt/". The import writes them down as they were, in
 * small letters and without what they were below ("blog/"), as import_names.
 * wpForo's "/community/tents/my-tent/" are such, and "/community/postid/12/",
 * and since version 5 vBulletin's "/forum/tents/12-my-tent".
 */
final readonly class OldAddresses
{
    /** What a name of one of these kinds leads to; the last two are where posts and threads are found by their number. */
    public const string THREAD = 'address-thread';
    public const string FORUM = 'address-forum';
    public const string MEMBER = 'address-user';
    public const string GROUP = 'address-group';
    public const string TAG = 'address-tag';
    public const string POSTS = 'address-posts';
    public const string THREADS = 'address-threads';

    /** The most an address may be below a directory, and go on after it ("/page/2", "/topics/page/2"). */
    private const int BEFORE = 2;
    private const int AFTER = 4;
    private const int LENGTH = 150;

    public function __construct(private Connection $db)
    {
    }

    /** The name an address is kept under; the end of a long one becomes its hash, so two stay two. */
    public static function name(string $path): string
    {
        $name = mb_strtolower(rawurldecode(trim($path, '/')));
        return mb_strlen($name) <= self::LENGTH ? $name : mb_substr($name, 0, self::LENGTH - 33) . '#' . md5($name);
    }

    /**
     * What an address was of. Of several that fit, the longest says it:
     * "/forums/forum/tents/small/" is the forum in the forum.
     *
     * @return array{type: string, id: int, source: string}|null for POSTS and THREADS, the number the import knows it by: the one it had there, after those of its forum's other boards
     */
    public function find(string $path): ?array
    {
        $segments = array_values(array_filter(explode('/', $path), static fn (string $segment): bool => $segment !== ''));
        $names = [];
        $count = count($segments);
        for ($from = 0; $from <= min(self::BEFORE, $count - 1); $from++) {
            for ($to = $count; $to > max($from, $count - self::AFTER - 1); $to--) {
                $names[self::name(implode('/', array_slice($segments, $from, $to - $from)))] ??= [$to - $from, $segments[$to] ?? ''];
            }
        }
        $found = null;
        $longest = 0;
        foreach ($names === [] ? [] : $this->db->select(
            'SELECT source, content_type, old_name, new_id FROM import_names WHERE source IN (?) AND content_type IN (?) AND old_name IN (?)',
            [[Bbpress\BbpressImporter::key(), Wpforo\WpforoImporter::key(), Vbulletin\VbulletinImporter::key()], [self::THREAD, self::FORUM, self::MEMBER, self::GROUP, self::TAG, self::POSTS, self::THREADS], array_map(strval(...), array_keys($names))],
        ) as $row) {
            [$length, $next] = $names[(string) $row['old_name']] ?? [0, ''];
            $type = (string) $row['content_type'];
            $byNumber = in_array($type, [self::POSTS, self::THREADS], true);
            // The number belongs to the address; vBulletin's has the title behind it.
            $length += $byNumber ? 1 : 0;
            if ($length > $longest && (!$byNumber || preg_match('/^\d{1,18}(?:-|$)/', $next) === 1)) {
                $longest = $length;
                $found = ['type' => $type, 'id' => (int) $row['new_id'] + ($byNumber ? (int) $next : 0), 'source' => (string) $row['source']];
            }
        }
        return $found;
    }
}
