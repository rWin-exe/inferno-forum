<?php

declare(strict_types=1);

namespace Inferno\Profile;

use Inferno\Auth\Visitor;
use Inferno\Forum\Post;
use Inferno\Forum\PostRepository;
use Inferno\Kernel\Clock;
use Inferno\Permission\Permission;
use Inferno\User\IgnoreService;

/**
 * What the members someone follows wrote in the last 30 days: threads and
 * replies in forums the reader may open, and profile posts. Put together
 * when it is read, so a change of rights or of whom they follow shows at
 * once. Pages go back in time from a position ("before"), so the list does
 * not shift when something new comes in while reading.
 */
final readonly class FollowingFeed
{
    public const int PER_PAGE = 25;
    public const int DAYS = 30;

    public function __construct(
        private FollowService $follows,
        private IgnoreService $ignores,
        private PostRepository $posts,
        private ProfilePostService $profilePosts,
        private Clock $clock,
    ) {
    }

    /**
     * @param list<int> $nodeIds the forums the visitor may read
     * @return array{items: list<array{kind: string, time: int, post?: Post, thread_title?: string, node_id?: int, is_thread?: bool, profile_post?: ProfilePost}>, next: ?string, following: int}
     */
    public function page(Visitor $visitor, array $nodeIds, ?string $before): array
    {
        $following = $this->follows->followingCount($visitor->id);
        $members = array_values(array_diff($this->follows->followedIds($visitor->id), $this->ignores->ignoredIds($visitor->id)));
        if ($members === []) {
            return ['items' => [], 'next' => null, 'following' => $following];
        }
        $since = $this->clock->timestamp() - self::DAYS * 86_400;
        [$time, $kind, $id] = self::parse($before);

        $items = [];
        // Within one second, profile posts come before posts; the position says which side of it a page ended on.
        foreach ($this->posts->byMembersInNodes($members, $nodeIds, $since, self::PER_PAGE + 1, $time, $id, sameTimeToo: $kind === 'w') as $row) {
            $items[] = ['kind' => 'post', 'time' => $row['post']->createdAt, 'id' => $row['post']->id, 'rank' => 0, ...$row];
        }
        if ($visitor->can(Permission::ViewProfiles)) {
            foreach ($this->profilePosts->byMembers($members, $since, self::PER_PAGE + 1, $time, $id, olderOnly: $kind === 'p') as $post) {
                $items[] = ['kind' => 'profile_post', 'time' => $post->createdAt, 'id' => $post->id, 'rank' => 1, 'profile_post' => $post];
            }
        }
        usort($items, static fn (array $a, array $b): int => [$b['time'], $b['rank'], $b['id']] <=> [$a['time'], $a['rank'], $a['id']]);
        $more = count($items) > self::PER_PAGE;
        $items = array_slice($items, 0, self::PER_PAGE);
        $last = $items === [] ? null : $items[count($items) - 1];

        return [
            'items' => array_map(static function (array $item): array {
                unset($item['id'], $item['rank']);
                return $item;
            }, $items),
            'next' => $more && $last !== null ? $last['time'] . '.' . ($last['rank'] === 1 ? 'w' : 'p') . $last['id'] : null,
            'following' => $following,
        ];
    }

    /**
     * @return array{0: int, 1: string, 2: int} time, kind (p: post, w: profile post, '' from the newest) and id
     */
    private static function parse(?string $before): array
    {
        if ($before === null || preg_match('/^(\d{1,12})\.([pw])(\d{1,12})$/', $before, $m) !== 1) {
            return [0, '', 0];
        }
        return [(int) $m[1], $m[2], (int) $m[3]];
    }
}
