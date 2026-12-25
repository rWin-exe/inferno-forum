<?php

declare(strict_types=1);

namespace Inferno\Console\Commands;

use Inferno\Attachment\AttachmentService;
use Inferno\Auth\Visitor;
use Inferno\Console\AsCommand;
use Inferno\Console\Command;
use Inferno\Console\DemoArticles;
use Inferno\Console\DemoEmoji;
use Inferno\Console\DemoMarket;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Database\Connection;
use Inferno\Emoji\EmojiLibrary;
use Inferno\Formatter\Formatter;
use Inferno\Forum\Article;
use Inferno\Forum\Articles;
use Inferno\Forum\Fields\ThreadFieldRepository;
use Inferno\Forum\ForumMode;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\NodeType;
use Inferno\Forum\PostingService;
use Inferno\Forum\SuggestionService;
use Inferno\Forum\SuggestionStatus;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadRepository;
use Inferno\Group\GroupAccess;
use Inferno\Group\GroupDirectory;
use Inferno\Group\GroupMembership;
use Inferno\Http\UploadedFile;
use Inferno\Invitation\Invitations;
use Inferno\Kernel\Application;
use Inferno\Kernel\Clock;
use Inferno\Kernel\Config;
use Inferno\Kernel\FrozenClock;
use Inferno\Kernel\Paths;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionSet;
use Inferno\Permission\Scope;
use Inferno\Reaction\ReactionRepository;
use Inferno\Reaction\ReactionService;
use Inferno\Session\Session;
use Inferno\Support\Str;
use Inferno\Support\Value;
use Inferno\User\GroupStyle;
use Inferno\User\User;
use Inferno\User\UserRepository;
use Inferno\User\UserService;
use Override;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use Time\Duration;

/**
 * Fills a fresh board with realistic demo content by driving the real
 * services (posting, quoting, mentions, reactions), so counters, read
 * state, alerts and the search index are all exercised.
 */
#[AsCommand(name: 'demo:seed', description: 'Populate the board with demo members and discussions (development only)')]
final class DemoSeedCommand extends Command
{
    private const array MEMBERS = [
        ['Ember', 'Moderating since the early days. Coffee first, then threads.'],
        ['Mira Okafor', 'Frontend engineer, typography nerd.'],
        ['Jonas', 'Backend dev. PostgreSQL apologist.'],
        ['Zoë Lindqvist', 'Designer & occasional illustrator.'],
        ['Kenji', 'Writes compilers for fun. Mostly harmless.'],
        ['Priya_S', 'Product person. Asks “why?” a lot.'],
        ['Søren', 'Woodworker by day, sysadmin by night.'],
        ['Lucía', 'Learning PHP 8.6 and loving the pipe operator.'],
        ['Theo.Grant', 'Data, maps and long walks.'],
        ['Nadia', 'Accessibility advocate. Tab key enthusiast.'],
        ['Felix', 'Home-lab tinkerer.'],
    ];

    /** Groups: [title, access, style, description, leader, members, requests as [member, note], invited]. */
    private const array GROUPS = [
        ['Photographers', GroupAccess::Open, GroupStyle::Blue, 'Pictures taken by members, and what we learn from them. Every month has a **theme**.', 'Zoë Lindqvist', ['Kenji', 'Priya_S', 'Nadia'], [], []],
        [
            'Beta testers', GroupAccess::Request, GroupStyle::None,
            "We try new versions before everyone else and report what breaks.\n\nYou need:\n\n- a board to break\n- a few minutes a week",
            'Ember', ['Jonas', 'Søren', 'Mira Okafor'], [['Felix', 'I run three boards at home and like to break things.'], ['Lucía', '']], ['Theo.Grant'],
        ],
    ];

    /**
     * Private conversations: [participants, title, [author, message]...].
     * The first participant starts the conversation; "@admin" stands for
     * the first administrator.
     */
    private const array CONVERSATIONS = [
        [['Ember', '@admin'], 'Moderator handbook draft', [
            ['Ember', "Hi! I put together a first draft of the moderator handbook. Could you look over the section on **warnings vs. bans** before we share it with the team?"],
            ['@admin', "Thanks Ember, reading it now. The escalation table is great. I would add a note that deleted posts stay restorable until they are purged."],
            ['Ember', "Good call — added. I'll post it in the staff area tomorrow."],
        ]],
        [['Mira Okafor', '@admin', 'Nadia'], 'Accessibility pass on the new theme', [
            ['Mira Okafor', "We ran the new colour tokens through a contrast checker. Everything passes **WCAG AA**; two muted labels were borderline in dark mode, so I nudged them."],
            ['@admin', "Nice. Did you also check focus rings on the reaction picker?"],
            ['Nadia', "I did, with a screen reader and keyboard only. Focus rings are visible in both themes and the picker announces each reaction properly."],
        ]],
        [['Jonas', 'Kenji'], 'Query plan question', [
            ['Jonas', "Quick one: would you index `(user_id, is_unread, state)` or just `(user_id)` for an unread badge count?"],
            ['Kenji', "The composite one. The count becomes an index-only scan over the unread rows, which are usually a handful."],
        ]],
    ];

    /**
     * Written by a newcomer, with more links than new members may post, so the
     * approval queue has something to decide: a thread worth approving, and an
     * advertisement as a reply.
     */
    private const array NEWCOMER = [
        'name' => 'Robin Hale',
        'thread' => ['Four free courses that got me into programming', "Hi, I'm new here! People keep asking me where to start, so here is what helped me most:\n\n1. [Programming from zero](https://learn.example.org/zero): short lessons, lots of exercises\n2. [Databases by drawing them](https://learn.example.org/databases)\n3. [The web in ten evenings](https://web.example.net/evenings)\n4. [Reading other people's code](https://code.example.net/reading): the one I wish I had done first\n\nWhich ones would you add?"],
        'reply_in' => 'What does your perfect workspace look like?',
        'reply' => "**Office chairs up to 70 % off**, only today!\n\n- https://chairs.example.com/sale\n- https://desks.example.com/sale\n- https://lamps.example.com/sale\n- https://chairs.example.com/newsletter",
    ];

    /** Forum title => list of [title, opening post] */
    private const array THREADS = [
        'Announcements' => [
            ['Welcome to the new community! 🔥', "Hi everyone and **welcome**! 👋\n\nThis board runs on *Inferno Forum* — fast, accessible and secure. A few things to get you started:\n\n- Say hello in **Introductions**\n- Use `Markdown` to format your posts (try the preview tab!)\n- Mention people with @Mira or quote a post with the *Quote* button\n- Be kind. Seriously.\n\n> Communities are built one thoughtful reply at a time.\n\nHave fun! :fire:"],
            ['Community guidelines', "### The short version\n\n1. Be respectful — disagree with ideas, not people\n2. Stay on topic and search before posting\n3. No spam or self-promotion without context\n4. Report problems instead of replying to them\n\n### Moderation\n\nModerators may edit, move or lock threads to keep things tidy. Questions about a decision? Start a thread in **Feedback & Ideas**.\n\n||Yes, there is a secret easter egg somewhere.||"],
        ],
        'Introductions' => [
            ['Hello from Copenhagen 🇩🇰', "Hej! I'm Søren. I build furniture and run a small homelab with way too many Raspberry Pis.\n\nLooking forward to learning from all of you."],
            ['New here — designer from Stockholm', "Hi all! Zoë here. I mostly do product design and type design on the side. I came for the dark mode, I'm staying for the people 😄"],
            ['First post!', "Long-time lurker on other forums, first time actually posting. Hello world! :wave:"],
        ],
        'General Discussion' => [
            ['What does your perfect workspace look like?', "Standing desk or not? Mechanical keyboard? One monitor or three?\n\nShare a photo or describe your setup. Mine:\n\n- 27\" monitor + laptop\n- Split keyboard (took two weeks to get used to)\n- A plant that I'm *trying* to keep alive"],
            ['Books you read this year that changed how you think', "I'll start: **Thinking in Systems** by Donella Meadows. It made me see feedback loops everywhere — including in online communities.\n\nWhat about you?"],
            ['Tabs vs. spaces, 2026 edition', "I know, I know. But hear me out: with `.editorconfig` everywhere, does it even matter anymore?\n\n```ini\n[*]\nindent_style = space\nindent_size = 4\n```\n\nFight me (politely)."],
            ['The pipe operator changed how I write PHP', "Since PHP 8.5 I've been writing things like this:\n\n```php\n\$slug = \$title\n    |> trim(...)\n    |> strtolower(...)\n    |> str_replace(' ', '-', ?);\n```\n\nThat last `?` is **partial function application** from PHP 8.6. It reads top to bottom like a recipe. Anyone else hooked?"],
            ['Favourite keyboard shortcuts nobody knows about', "Mine: in this forum, press `/` to jump straight to search, and `Ctrl`+`Enter` to post a reply. Small things, big difference."],
        ],
        'Showcase' => [
            ['I built a walnut desk organiser', "Took me three weekends. Hand-cut dovetails, finished with hard wax oil.\n\nLessons learned:\n\n1. Sharpen your chisels. Then sharpen them again.\n2. Measure twice, cut once is a lie — measure **five** times.\n3. Walnut dust gets *everywhere*."],
            ['Weekend project: a tiny weather station', "ESP32 + BME280 sensor, posting readings every 5 minutes to a small dashboard.\n\n```c\nfloat temp = bme.readTemperature();\nfloat hum  = bme.readHumidity();\n```\n\nNext step: a solar panel so I can stop replacing batteries."],
        ],
        'Off-Topic' => [
            ['What are you cooking this week?', "Trying a slow-cooked ragù tonight. Recipe in the spoiler for those who want it:\n\n[spoiler=Recipe]\n- 500 g beef shin\n- 1 onion, 2 carrots, 2 celery sticks\n- 400 g tomatoes\n- red wine, bay leaf, patience\n\nBrown, deglaze, simmer 4 hours. Done.\n[/spoiler]\n\nSaturday is easier: a :campfire: and a bag of :marshmallow: :marshmallow:"],
            ['Post a photo of your pet (or describe them in great detail)', "This is a judgement-free zone. My cat is named *Pixel* and believes 3 a.m. is the ideal time for parkour."],
            ['Unpopular opinion thread', "Mine: pineapple on pizza is fine and we should all move on.\n\nKeep it light, keep it friendly 🙂"],
        ],
        'Questions & Help' => [
            ['How do I format code in posts?', "I tried pasting some SQL and it lost all the indentation. What's the trick?"],
            ['Can I get notified about replies by e-mail?', "I'd like to follow a few threads without checking the site every day. Is that possible?"],
            ['Two-step verification: which app should I use?', "I want to turn on 2FA for my account. Any recommendations for an authenticator app that's open source?"],
        ],
        'Feedback & Ideas' => [
            ['A "solved" marker for help threads', "It would be great if the person asking could mark the reply that solved their problem, and have it shown right below the first post."],
            ['A weekly photo challenge in Showcase', "One theme a week, one photo per person, and everybody votes at the end. It would get people to post who usually only read.\n\nThemes to start with: *shadows*, *something red*, *a door*."],
            ['An index of all recipes from the cooking threads', "There are so many good recipes in \"What are you cooking this week?\", and nobody ever finds them again. How about a page that lists them all?"],
            ['No private messages from newcomers', "I got two odd messages from accounts that were an hour old. Could new members wait a week before they can write to others?"],
            ['A meet-up once a year', "We talk to each other every day, and most of us have never met. A weekend in spring, somewhere in the middle?"],
            ['Photo contest every week', "What if there were a small photo contest every week? The winner picks the next theme."],
        ],
    ];

    /** What the team says about suggestions, in this order: [title, status, note, title of the original]. */
    private const array ANSWERS = [
        ['A "solved" marker for help threads', SuggestionStatus::Done, 'Threads in **Questions & Help** have it now: whoever asked marks the reply that helped.', null],
        ['An index of all recipes from the cooking threads', SuggestionStatus::Planned, '', null],
        ['A weekly photo challenge in Showcase', SuggestionStatus::InProgress, 'Zoë is collecting themes. The first challenge starts as soon as there are ten.', null],
        ['No private messages from newcomers', SuggestionStatus::Declined, 'New members would not be able to ask us for help either. Please report such messages, we look at every report.', null],
        ['Photo contest every week', SuggestionStatus::Duplicate, '', 'A weekly photo challenge in Showcase'],
    ];

    private const array REPLIES = [
        "Great point! I hadn't thought about it that way.",
        "Totally agree with this. :+1:",
        "I had the same experience — it took me a while to get used to it, but now I can't go back.",
        "Interesting! Do you have any resources where I can read more about this?",
        "Haha, this made my day 😂",
        "Counterpoint: it depends a lot on the context. For small teams it's fine, but at scale things change.",
        "Thanks for sharing, bookmarking this thread.",
        "Here's how I do it:\n\n```bash\nfind . -name '*.php' -print0 | xargs -0 -n1 php -l\n```\n\nWorks great in CI too.",
        "Small tip: you can use `Ctrl`+`K` in the editor to insert a link.",
        "Welcome aboard! 🎉 Make yourself at home.",
        "This is exactly the kind of discussion I joined for.",
        "I'd add one more thing:\n\n- **Document the why**, not just the what.\n- Future you will be grateful.",
        "Not sure I agree, but I respect the reasoning. What would change your mind?",
        "Same here! Also, the search on this board is *fast*.",
        "Following this thread — curious where it goes.",
        "Hard agree. Also: backups. Always backups.",
        "Lovely work! The attention to detail really shows. :heart:",
        "For code, wrap it in triple backticks and add the language after the first three:\n\n```sql\nSELECT title FROM threads ORDER BY last_post_at DESC;\n```",
        "Yes — click **Watch** on a thread and enable e-mails in your preferences.",
        "I use Aegis on Android and 2FAS on iOS. Both open source, both excellent.",
    ];

    public function __construct(private readonly Application $app, private readonly Paths $paths)
    {
    }

    #[Override]
    public function run(Input $input, Output $output): int
    {
        if ($this->app->environment->isProduction() && !$input->flag('force')) {
            $output->error('Refusing to seed demo content in production (use --force to override).');
            return self::FAILURE;
        }

        $random = new Randomizer(new Xoshiro256StarStar(42));
        $clock = new FrozenClock(time() - 45 * 86400);
        // A dedicated application whose services all share the frozen clock.
        $app = new Application($this->paths->base);
        $app->container->instance(Clock::class, $clock);
        $c = $app->container;

        $db = $c->get(Connection::class);
        $marker = array_first(array_first(self::THREADS))[0];
        if ((int) $db->scalar('SELECT COUNT(*) FROM threads WHERE title = ?', [$marker]) > 0) {
            $output->error('The demo content is already present; seeding twice would duplicate it.');
            return self::FAILURE;
        }
        $users = $c->get(UserRepository::class);
        $userService = $c->get(UserService::class);
        $posting = $c->get(PostingService::class);
        $nodes = $c->get(NodeRepository::class);
        $threads = $c->get(ThreadRepository::class);
        $reactionService = $c->get(ReactionService::class);
        $reactions = array_keys($c->get(ReactionRepository::class)->active());

        $output->info('Creating members…');
        $members = [];
        foreach (self::MEMBERS as $i => [$name, $about]) {
            $existing = $users->findByUsername($name);
            $member = $existing ?? $userService->create($name, 'demo' . ($i + 1) . '@example.com', 'demo-password-' . ($i + 1) . '!', enforceReserved: false);
            $users->update($member->id, ['about' => $about, 'created_at' => $clock->timestamp() - $random->getInt(10, 400) * 86400]);
            $members[] = $users->find($member->id) ?? $member;
            $this->pass($clock, $random->getInt(5, 90));
        }
        if ($ember = $users->findByUsername('Ember')) {
            $users->setGroups($ember->id, 4, [2]);
            $users->update($ember->id, ['custom_title' => 'Community lead']);
        }
        $admin = $db->first('SELECT id FROM users ORDER BY id LIMIT 1');
        $adminUser = $admin !== null ? $users->find((int) $admin['id']) : null;

        $output->info('Painting emoji…');
        $emoji = $c->get(EmojiLibrary::class);
        foreach (DemoEmoji::LIST as $code => [$shows, $rows]) {
            $file = (string) tempnam(sys_get_temp_dir(), 'inferno-demo-');
            try {
                file_put_contents($file, DemoEmoji::picture($rows));
                $emoji->add($file, $code, DemoEmoji::CATEGORY, $shows, anyCode: true);
            } finally {
                @unlink($file);
            }
        }

        $output->info('Writing discussions…');
        $forumIds = [];
        foreach ($nodes->tree()->all() as $node) {
            if ($node->type === NodeType::Forum) {
                $forumIds[$node->title] = $node->id;
            }
        }

        $created = [];
        $postCount = 0;
        foreach (self::THREADS as $forum => $list) {
            $node = $nodes->find($forumIds[$forum] ?? 0);
            if ($node === null) {
                continue;
            }
            foreach ($list as [$title, $body]) {
                $starter = $forum === 'Announcements' && $adminUser !== null ? $adminUser : $members[$random->getInt(0, count($members) - 1)];
                $this->pass($clock, $random->getInt(60, 1800));
                $thread = $posting->createThread($this->visitor($starter), $node, $title, $body);
                $created[] = $thread;
                $postCount++;
            }
        }

        $output->info('Replying, quoting and reacting…');
        // Interleave replies across threads so activity looks like a real board.
        $schedule = [];
        foreach ($random->shuffleArray($created) as $index => $thread) {
            array_push($schedule, ...array_fill(0, $random->getInt(1, $index < 4 ? 26 : 9), $thread));
        }
        foreach ($random->shuffleArray($schedule) as $thread) {
            $this->pass($clock, $random->getInt(3, 400));
            $author = $members[$random->getInt(0, count($members) - 1)];
            $fresh = $threads->find($thread->id) ?? $thread;
            $message = self::REPLIES[$random->getInt(0, count(self::REPLIES) - 1)];

            $roll = $random->getInt(1, 10);
            if ($roll === 1) {
                $last = $db->first('SELECT id, username, message FROM posts WHERE thread_id = ? ORDER BY id DESC LIMIT 1', [$thread->id]);
                if ($last !== null) {
                    $message = Formatter::quote((string) $last['message'], (string) $last['username'], (int) $last['id'], 400) . "\n\n" . $message;
                }
            } elseif ($roll === 2) {
                $mentioned = $members[$random->getInt(0, count($members) - 1)];
                $message = '@' . (str_contains($mentioned->username, ' ') ? '"' . $mentioned->username . '"' : $mentioned->username) . ' ' . $message;
            }

            $node = $nodes->find($fresh->nodeId);
            if ($node === null) {
                continue;
            }
            $post = $posting->reply($this->visitor($author), $fresh, $node, $message);
            $postCount++;

            foreach ($random->pickArrayKeys($members, $random->getInt(0, 4) ?: 1) as $reactorIndex) {
                if ($random->getInt(0, 2) === 0 || $members[$reactorIndex]->id === $post->userId) {
                    continue;
                }
                $reactionService->react($this->visitor($members[$reactorIndex]), $post, $fresh, $reactions[$random->getInt(0, min(3, count($reactions) - 1))]);
            }
        }

        $output->info('Voting for suggestions…');
        $suggesting = $c->get(SuggestionService::class);
        $ideas = [];
        foreach ($created as $thread) {
            if ($thread->isSuggestion()) {
                $ideas[$thread->title] = $thread->id;
                foreach ($random->pickArrayKeys($members, $random->getInt(3, count($members))) as $voter) {
                    if ($members[$voter]->id !== $thread->userId) {
                        $suggesting->vote($this->visitor($members[$voter]), $thread, true);
                    }
                }
            }
        }
        foreach (self::ANSWERS as [$title, $status, $note, $original]) {
            $thread = $threads->find($ideas[$title] ?? 0);
            if ($thread !== null && $adminUser !== null) {
                $this->pass($clock, $random->getInt(30, 600));
                $suggesting->setStatus($this->visitor($adminUser), $thread, $status, $note, $original !== null ? $threads->find($ideas[$original] ?? 0) : null);
            }
        }

        // A link on a line of its own becomes a card.
        $byTitle = array_column(array_map(static fn (Thread $t): array => [$t->title, $t->id], $created), 1, 0);
        $talk = $threads->find($byTitle['Favourite keyboard shortcuts nobody knows about'] ?? 0);
        $node = $talk !== null ? $nodes->find($talk->nodeId) : null;
        if ($talk !== null && $node !== null && isset($byTitle['The pipe operator changed how I write PHP'])) {
            $this->pass($clock, 45);
            $board = rtrim(Value::string($c->get(Config::class)->get('app.url')), '/');
            $posting->reply($this->visitor($members[0]), $talk, $node, "Not a shortcut, but it saves me as much typing:\n\n{$board}/threads/{$byTitle['The pipe operator changed how I write PHP']}");
            $postCount++;
        }

        $output->info('Leaving something for the approval queue…');
        $newcomer = $users->findByUsername(self::NEWCOMER['name'])
            ?? $userService->create(self::NEWCOMER['name'], 'newcomer@example.com', 'demo-password-new!', enforceReserved: false);
        $node = $nodes->find($forumIds['General Discussion'] ?? 0);
        $discussion = array_find($created, static fn (Thread $t): bool => $t->title === self::NEWCOMER['reply_in']);
        if ($node !== null && $discussion !== null) {
            $this->pass($clock, 90);
            $posting->createThread($this->visitor($newcomer, trusted: false), $node, ...self::NEWCOMER['thread']);
            $this->pass($clock, 20);
            $posting->reply($this->visitor($newcomer, trusted: false), $threads->find($discussion->id) ?? $discussion, $node, self::NEWCOMER['reply']);
        }

        $output->info('Starting private conversations…');
        $conversations = $c->get(\Inferno\Conversation\ConversationService::class);
        $byName = array_column(array_map(static fn (User $u): array => [$u->username, $u], $members), 1, 0);
        if ($adminUser !== null) {
            $byName['@admin'] = $adminUser;
        }
        foreach (self::CONVERSATIONS as [$names, $title, $messages]) {
            if (array_any($names, static fn (string $n): bool => !isset($byName[$n]))) {
                continue;
            }
            [$starter, $opening] = [$byName[$messages[0][0]], $messages[0][1]];
            $this->pass($clock, $random->getInt(30, 600));
            $recipients = array_map(static fn (string $n): string => $byName[$n]->username, array_slice($names, 1));
            $id = $conversations->start($this->visitor($starter), $recipients, $title, $opening);
            foreach (array_slice($messages, 1) as [$name, $text]) {
                $this->pass($clock, $random->getInt(5, 240));
                $conversation = $conversations->find($id, $byName[$name]->id);
                if ($conversation !== null) {
                    $conversations->reply($this->visitor($byName[$name]), $conversation, $text);
                }
            }
        }

        $output->info('Forming groups…');
        $groups = $c->get(GroupDirectory::class);
        $membership = $c->get(GroupMembership::class);
        foreach (self::GROUPS as [$title, $access, $style, $description, $leader, $joined, $asking, $invited]) {
            $group = $groups->find($db->insert('user_groups', [
                'title' => $title, 'style' => $style->value, 'access' => $access->value, 'is_system' => false, 'is_staff' => false,
                'created_at' => $clock->timestamp(), ...$groups->describe($description),
            ]));
            if ($group === null) {
                continue;
            }
            $membership->addLeader($group, $byName[$leader]);
            foreach ([$leader, ...$joined] as $name) {
                $users->addToGroup($byName[$name]->id, $group->id);
            }
            foreach ($asking as [$name, $note]) {
                $this->pass($clock, $random->getInt(30, 600));
                $membership->request($this->visitor($byName[$name]), $group, $note);
            }
            foreach ($invited as $name) {
                $membership->invite($this->visitor($byName[$leader]), $group, $name, 'Your maps would be a good test');
            }
        }
        $groups->forget();

        $output->info('Inviting people…');
        $invitations = $c->get(Invitations::class);
        $personal = $invitations->invite($this->visitor($byName['Ember']), 'Come and join us, we talk about boards all day.', 30, 3);
        $invitations->redeem($personal, $byName['Jonas']);
        if ($adminUser !== null) {
            $photographers = (int) $db->scalar('SELECT id FROM user_groups WHERE title = ?', [self::GROUPS[0][0]]);
            $link = $invitations->createLink($this->visitor($adminUser), 'Photo walk in June', 'It was good to meet you at the photo walk!', 0, 0, $photographers, false);
            foreach (['Kenji', 'Nadia'] as $name) {
                $invitations->redeem($link, $byName[$name]);
            }
        }

        $output->info('Publishing articles…');
        $parent = $nodes->find($forumIds['General Discussion'] ?? 0)->parentId ?? 0;
        $magazine = $db->insert('nodes', [
            'parent_id' => $parent, 'node_type' => NodeType::Forum->value, 'title' => DemoArticles::FORUM, 'slug' => Str::slug(DemoArticles::FORUM),
            'description' => DemoArticles::DESCRIPTION, 'icon' => 'book', 'display_order' => 90, 'created_at' => $clock->timestamp(),
            'forum_mode' => ForumMode::Articles->value, 'default_sort' => ForumMode::Articles->naturalSort()->value,
        ]);
        $nodes->forget();
        $c->get(PermissionService::class)->rebuildAll();
        $attachments = $c->get(AttachmentService::class);
        $articles = $c->get(Articles::class);
        foreach (DemoArticles::LIST as $i => [$author, $title, $teaser, $colors, $shown, $text, $comments]) {
            $node = $nodes->find($magazine);
            if ($node === null) {
                break;
            }
            $this->pass($clock, 600);
            $writer = $this->visitor($byName[$author]);
            $key = 'demo-article-' . $i;
            if ($colors !== null) {
                $file = (string) tempnam(sys_get_temp_dir(), 'inferno-demo');
                file_put_contents($file, DemoArticles::cover($colors, $i));
                $attachments->upload($writer->id, new UploadedFile($file, 'cover.jpg', (int) filesize($file), UPLOAD_ERR_OK), $key);
                unlink($file);
            }
            $article = $posting->createThread($writer, $node, $title, $text, $key);
            $articles->describe($writer, $article, Article::FIRST_IMAGE, $shown, $teaser);
            foreach ($comments as [$name, $comment]) {
                $this->pass($clock, $random->getInt(20, 200));
                $posting->reply($this->visitor($byName[$name]), $threads->find($article->id) ?? $article, $node, $comment);
                $postCount++;
            }
            $created[] = $article;
            $postCount++;
        }

        $output->info('Opening the marketplace…');
        $market = $db->insert('nodes', [
            'parent_id' => $parent, 'node_type' => NodeType::Forum->value, 'title' => DemoMarket::FORUM, 'slug' => Str::slug(DemoMarket::FORUM),
            'description' => DemoMarket::DESCRIPTION, 'icon' => 'tag', 'display_order' => 100, 'created_at' => $clock->timestamp(),
        ]);
        $nodes->forget();
        $c->get(PermissionService::class)->rebuildAll();
        $threadFields = $c->get(ThreadFieldRepository::class);
        foreach (DemoMarket::FIELDS as $i => [$title, $hint, $type, $unit, $decimals, $required, $listed, $options]) {
            $threadFields->save(null, [
                'title' => $title, 'description' => $hint, 'type' => $type, 'unit' => $unit, 'decimals' => $decimals, 'maxLength' => 60,
                'isRequired' => $required, 'showInLists' => $listed, 'isFilterable' => true, 'displayOrder' => ($i + 1) * 10,
            ], array_map(static fn (string $option): array => ['id' => 0, 'title' => $option], $options), [$market]);
        }
        $asked = $threadFields->forNode($market);
        foreach (DemoMarket::OFFERS as [$author, $title, $text, $says]) {
            $node = $nodes->find($market);
            if ($node === null) {
                break;
            }
            $this->pass($clock, 600);
            $answers = [];
            foreach ($asked as $i => $field) {
                $answer = $says[$i];
                $options = array_keys($field->options);
                $answers[$field->id] = match (true) {
                    is_array($answer) => array_map(static fn (int $position): int => $options[$position], $answer),
                    is_int($answer) => $answer > 0 ? gmdate('Y-m-d', $clock->timestamp() + $answer * 86_400) : '',
                    default => $answer,
                };
            }
            $created[] = $posting->createThread($this->visitor($byName[$author]), $node, $title, $text, answers: $answers);
            $postCount++;
        }

        // A sticky announcement and a locked thread for variety.
        $db->execute("UPDATE threads SET is_sticky = 1 WHERE node_id = ? AND title LIKE 'Community guidelines%'", [$forumIds['Announcements'] ?? 0]);
        $db->execute("UPDATE threads SET is_sticky = 1 WHERE title LIKE 'How do I format code%'");
        $db->execute("UPDATE threads SET is_locked = 1 WHERE title LIKE 'Unpopular opinion%'");
        $db->execute('UPDATE threads SET view_count = reply_count * 7 + 23 + (id * 13) % 50');

        // A blog that shows the replies to one of the threads below its page.
        $built = $db->first("SELECT id, node_id, user_id, title FROM threads WHERE title LIKE 'I built a walnut%'");
        if ($built !== null) {
            $websites = $c->get(\Inferno\Website\Websites::class);
            $blog = $websites->find($websites->create([
                'title' => 'Workshop blog', 'origins' => ['https://blog.example'], 'node_id' => (int) $built['node_id'],
                'user_id' => (int) $built['user_id'], 'starts_early' => false, 'is_active' => true,
            ]));
            if ($blog !== null) {
                $c->get(\Inferno\Website\WebsitePages::class)->remember($blog, ['https://blog.example/walnut-desk-organiser'], 'A desk organiser made of walnut', (int) $built['id']);
            }
        }

        // A page of the board's own, linked from the footer.
        $pages = $c->get(\Inferno\Page\PageService::class);
        if ($adminUser !== null && $pages->findBySlug('about') === null) {
            $pages->save(
                null,
                'about',
                \Inferno\Page\PageAudience::Everyone,
                \Inferno\Page\PagePlacement::Footer,
                1,
                true,
                'en',
                'About this community',
                "This is a demo community for **Inferno Forum**.\n\n## Who runs it\n\nThe staff listed on the [staff page](/staff).\n\n## How to reach us\n\nStart a private conversation with any staff member.",
                $adminUser->id,
            );
        }

        // A message to the team through the contact form, waiting for an answer.
        $db->insert('contact_messages', [
            'user_id' => 0,
            'name' => 'Robin',
            'email' => 'robin@example.org',
            'subject' => 'Can I link to your guides from our club site?',
            'message' => "Hello,\n\nwe run a small hiking club and would like to link to a few of your guides. Is that all right?\n\nThanks, Robin",
            'ip' => '',
            'locale' => 'en',
            'state' => 'open',
            'created_at' => $clock->timestamp(),
            'last_activity_at' => $clock->timestamp(),
        ]);

        $c->get(\Inferno\Forum\BoardStats::class)->forget();
        $app->terminate(); // run deferred notifications
        $c->get(\Inferno\Statistics\DailyStatistics::class)->record();
        $output->success(sprintf('Seeded %d members, %d threads and %d posts.', count($members), count($created), $postCount));
        return self::SUCCESS;
    }

    /**
     * Moves the demo's time on, in ever smaller steps when it comes close to the present: a message from
     * the future would read oddly, and one from this minute would make its author wait to write again.
     */
    private function pass(FrozenClock $clock, int $minutes): void
    {
        $left = max(1, intdiv(time() - 3600 - $clock->timestamp(), 2));
        $clock->advance(Duration::fromSeconds(min(60 * $minutes, $left)));
    }

    /** A posting identity with full permissions (demo data bypasses flood and moderation, unless it is not to be trusted). */
    private function visitor(User $user, bool $trusted = true): Visitor
    {
        $permissions = array_filter(Permission::inScope(Scope::Node), static fn (Permission $p): bool => $trusted || $p !== Permission::BypassModeration);
        $nodes = array_fill_keys(range(1, 200), array_reduce($permissions, static fn (int $m, Permission $p): int => $m | $p->mask(), 0));
        $global = array_reduce(Permission::inScope(Scope::Global), static fn (int $m, Permission $p): int => $m | $p->mask(), 0);
        return new Visitor($user, new PermissionSet($global, $nodes), Session::start(), '127.0.0.1');
    }
}
