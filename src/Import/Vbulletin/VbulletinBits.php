<?php

declare(strict_types=1);

namespace Inferno\Import\Vbulletin;

/** What the bits of vBulletin's numbers stand for, the same from version 3.6 to 5. */
final class VbulletinBits
{
    // What a group may in a forum
    public const int VIEW = 1;
    public const int OTHERS = 2;
    public const int START = 16;
    public const int REPLY_OWN = 32;
    public const int REPLY = 64;
    /** Without it, all a group writes waits for approval; with it, what the forum says decides. */
    public const int FORUM_DECIDES = 131_072;
    public const int READ = 524_288;

    // What a forum is like
    public const int ACTIVE = 1;
    public const int OPEN = 2;
    public const int HOLDS_THREADS = 4;
    public const int HOLD_REPLIES = 8;
    public const int HOLD_THREADS = 16;
    public const int HTML = 256;
    public const int COUNTS_POSTS = 4096;
    public const int PASSWORD = 8192;
    public const int NEEDS_PREFIX = 131_072;

    // What a group is, and may everywhere
    public const int MODERATES = 1;
    public const int CONTROL_PANEL = 2;
    public const int SEES_PROFILES = 1;
    /** Whether members whose first group it is have the rights of their other groups, too. */
    public const int HAS_OTHERS = 16;
    public const int NOT_BANNED = 32;

    /** What an administrator of everything may at least: settings, forums, threads, members and permissions. */
    public const int ADMINISTRATOR = 4 | 32 | 64 | 256 | 512;
    /** What a moderator of everything may at least: edit and delete posts, close, edit and manage threads, approve, see IP addresses and ban. */
    public const int MODERATOR = 1 | 2 | 4 | 8 | 16 | 64 | 1024 | 4096;

    // What a member has chosen
    public const int INVISIBLE = 512;
    public const int TAKES_MESSAGES = 2048;
    public const int MESSAGES_FROM_CONTACTS = 131_072;
    public const int VISITOR_MESSAGES = 8_388_608;
    public const int VISITOR_MESSAGES_FROM_CONTACTS = 16_777_216;
}
