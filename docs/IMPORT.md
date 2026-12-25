# Importing another forum

Inferno Forum can take over a phpBB, MyBB, SMF, NodeBB, Flarum, Discourse, Vanilla,
XenForo, Invision Community, vBulletin, WoltLab, FluxBB, PunBB, bbPress or wpForo forum:
members with their passwords, groups, forums and who may read and write in them, threads
and posts with their attachments, polls, private messages, bans, and watched threads and
forums. Old addresses such as `viewtopic.php?t=12`, `showthread.php?tid=12`,
`showthread.php?t=12`, `index.php?topic=12.0`, `/topic/12/its-title`, `/d/12-its-title`,
`/t/its-title/12`, `/discussion/12/its-title`, `/threads/its-title.12/`,
`/topic/12-its-title/`, `/thread/12-its-title/`, `/forums/topic/its-title/` or
`/community/its-forum/its-title/` keep working afterwards.

| Software | Versions | Command |
| --- | --- | --- |
| phpBB | 3.0 to 3.3 | `bin/inferno import phpbb` |
| MyBB | 1.8 | `bin/inferno import mybb` |
| SMF (Simple Machines Forum) | 2.0 and 2.1 | `bin/inferno import smf` |
| NodeBB | 3 and 4, on MongoDB, Redis or PostgreSQL | `bin/inferno import nodebb` |
| Flarum | 1 and 2, with its common extensions | `bin/inferno import flarum` |
| Discourse | 2.8 (2022) and later, with its poll, solved, topic voting and reactions plugins | `bin/inferno import discourse` |
| Vanilla Forums | 2 and later, up to its last open-source version; not tried with a real forum yet (see [Vanilla](#what-is-carried-over-from-vanilla)) | `bin/inferno import vanilla` |
| XenForo | 1.2 to 1.5 and 2.0 to 2.3; not tried with a real forum yet (see [XenForo](#what-is-carried-over-from-xenforo)) | `bin/inferno import xenforo` |
| Invision Community, and IP.Board before it | IP.Board 3, Invision Community 4 and 5; not tried with a real forum yet (see [Invision](#what-is-carried-over-from-invision-community)) | `bin/inferno import invision` |
| vBulletin | 3.6 to 4.2 and 5 (6 as far as it keeps the same tables); not tried with a real forum yet (see [vBulletin](#what-is-carried-over-from-vbulletin)) | `bin/inferno import vbulletin` |
| WoltLab Suite Forum, and Burning Board before it | Burning Board 2, 3 and 4, WoltLab Suite Forum 5 and 6; not tried with a real forum yet (see [WoltLab](#what-is-carried-over-from-woltlab)) | `bin/inferno import woltlab` |
| FluxBB | 1.4 and 1.5, also Visman's version | `bin/inferno import fluxbb` |
| PunBB | 1.3 and 1.4, with its makers' extensions | `bin/inferno import punbb` |
| bbPress (WordPress) | 2.2 and later, with BuddyPress; not tried with a real website yet (see [bbPress](#what-is-carried-over-from-bbpress)) | `bin/inferno import bbpress` |
| wpForo (WordPress) | 1.5 to 3.2, with BuddyPress; not tried with a real website yet (see [wpForo](#what-is-carried-over-from-wpforo)) | `bin/inferno import wpforo` |

The import reads the old board and never changes it.

## Before you start

1. **Install Inferno Forum** as described in the [deployment guide](DEPLOYMENT.md), with
   its own, empty database. The import refuses a board that already has threads, posts
   or conversations. The forums the installer created are replaced by the imported ones.
2. **Use your old e-mail address for the administrator** if you want your old account to
   become the new administrator account: a member whose address matches an account the
   board already had becomes that account, posts and all.
3. **Close the old board** (or make it read-only), so nothing is written while you
   import, and keep a backup of it.
4. **Make the old database reachable** from the new server: MySQL or MariaDB, PostgreSQL
   or an SQLite file. A user with read access is enough. NodeBB's Redis or PostgreSQL
   database is read directly; its MongoDB database through an export (see
   [NodeBB](#what-is-carried-over-from-nodebb)). Flarum 1 runs on MySQL or MariaDB,
   Flarum 2 also on PostgreSQL or SQLite. Discourse runs on PostgreSQL; in its usual
   Docker installation the database is inside the container (see
   [Discourse](#what-is-carried-over-from-discourse)). Vanilla, XenForo, Invision
   Community, vBulletin, WoltLab and WordPress run on MySQL or MariaDB, FluxBB and PunBB
   on any of the three.
5. **Copy the old board's files** to the new server if you want attachments and avatars.
   phpBB keeps them in `files/` and `images/avatars/upload/` of its installation
   directory, MyBB in `uploads/` (gallery avatars in `images/avatars/`), SMF where its
   settings say (by default `attachments/`, `custom_avatar/` and `avatars/`), and all
   three their smilies in `images/smilies/` or, SMF, `Smileys/`; NodeBB keeps files in
   `public/uploads/`, Flarum in `public/assets/avatars/` and (files of fof/upload)
   `public/assets/files/`, Discourse in `public/uploads/` (in a Docker installation
   `/var/discourse/shared/standalone/uploads/`, and in a backup archive `uploads/`),
   Vanilla in `uploads/`, XenForo attachments in `internal_data/attachments/` and
   avatars in `data/avatars/`, Invision everything in `uploads/` (IP.Board 3 its smilies
   in `public/style_emoticons/`), vBulletin in its database or in the directories its
   settings name (often `attachments/` and `customavatars/`; version 5 has much of it
   below `core/`), WoltLab in `_data/`, `attachments/` and `images/` of its core, which
   in version 3 was often a directory `wcf/` beside the forum's, FluxBB and PunBB have
   avatars in `img/avatars/`, and WordPress keeps all files in `wp-content/uploads/`;
   the import reads them from there. Keep the folders where they were relative to each
   other: for SMF, the import finds them below `--path` as they were below SMF's own
   directory. Copy Vanilla's `conf/config.php` as well: the import looks up there
   whether guests could read the forum, and nothing else. In Invision's
   `conf_global.php` it looks up the address the forum had, which its links to itself do
   not say, and in vBulletin's `includes/config.php` who its super administrators are.
6. **SMF 2.0 only:** the board must keep its text in UTF-8. If it does not yet, convert
   it in SMF first (Admin → Forum Maintenance → Routine → "Convert the database to
   UTF-8"); the import refuses it otherwise. SMF 2.1 always uses UTF-8.

## Running the import

```bash
bin/inferno import phpbb --db=mysql --db-host=127.0.0.1 --db-name=phpbb --db-user=reader \
    --prefix=phpbb_ --path=/srv/old-forum

bin/inferno import mybb --db=mysql --db-host=127.0.0.1 --db-name=mybb --db-user=reader \
    --prefix=mybb_ --path=/srv/old-forum

bin/inferno import smf --db=mysql --db-host=127.0.0.1 --db-name=smf --db-user=reader \
    --prefix=smf_ --path=/srv/old-forum

# NodeBB on Redis (--db-name is the database number in NodeBB's config.json)
bin/inferno import nodebb --db=redis --db-host=127.0.0.1 --db-port=6379 --db-name=0 \
    --path=/srv/nodebb

# NodeBB on MongoDB: export its "objects" collection, then import the export
mongoexport --uri="mongodb://127.0.0.1:27017/nodebb" --collection=objects --out=/srv/objects.json
bin/inferno import nodebb --db=mongo-export --db-path=/srv/objects.json --path=/srv/nodebb

# Flarum: the prefix is the one in Flarum's config.php (none by default)
bin/inferno import flarum --db=mysql --db-host=127.0.0.1 --db-name=flarum --db-user=reader \
    --prefix=flarum_ --path=/srv/flarum

# Discourse: its PostgreSQL database, and the directory that holds its uploads/
bin/inferno import discourse --db=pgsql --db-host=127.0.0.1 --db-name=discourse --db-user=reader \
    --path=/var/discourse/shared/standalone

# Vanilla
bin/inferno import vanilla --db=mysql --db-host=127.0.0.1 --db-name=vanilla --db-user=reader \
    --prefix=GDN_ --path=/srv/vanilla

# XenForo
bin/inferno import xenforo --db=mysql --db-host=127.0.0.1 --db-name=xenforo --db-user=reader \
    --prefix=xf_ --path=/srv/xenforo

# Invision Community, or IP.Board 3: the prefix is sql_tbl_prefix in conf_global.php, often none
bin/inferno import invision --db=mysql --db-host=127.0.0.1 --db-name=invision --db-user=reader \
    --prefix= --path=/srv/invision

# vBulletin: the prefix is $config['Database']['tableprefix'] in includes/config.php, often none
bin/inferno import vbulletin --db=mysql --db-host=127.0.0.1 --db-name=vbulletin --db-user=reader \
    --prefix= --path=/srv/vbulletin

# WoltLab Suite Forum and Burning Board 3 and 4 (Burning Board 2: --prefix=bb1_)
bin/inferno import woltlab --db=mysql --db-host=127.0.0.1 --db-name=woltlab --db-user=reader \
    --prefix=wcf1_ --path=/srv/woltlab

# FluxBB (PunBB: "import punbb"): the prefix is $db_prefix in config.php, often none
bin/inferno import fluxbb --db=mysql --db-host=127.0.0.1 --db-name=fluxbb --db-user=reader \
    --prefix= --path=/srv/fluxbb

# bbPress (wpForo: "import wpforo"): the prefix is $table_prefix in WordPress's wp-config.php
bin/inferno import bbpress --db=mysql --db-host=127.0.0.1 --db-name=wordpress --db-user=reader \
    --prefix=wp_ --path=/srv/wordpress
```

| Option | Meaning |
| --- | --- |
| `--db` | `mysql` (also MariaDB), `pgsql` or `sqlite`; for NodeBB `redis`, `pgsql` or `mongo-export`; for Discourse `pgsql`, and for Vanilla, XenForo, Invision, vBulletin, WoltLab, bbPress and wpForo `mysql` (or a copy in `sqlite`) |
| `--db-host`, `--db-port`, `--db-name`, `--db-user`, `--db-pass` | The old database. Without `--db-pass` the command asks for the password without showing it. For Redis, `--db-host` may be a socket path, `--db-name` is the database number and `--db-user` an ACL user (Redis 6 and later). |
| `--db-path` | The database file, for SQLite; the export, for `mongo-export` |
| `--prefix` | The table prefix of the old board (default `phpbb_`, `mybb_`, `smf_`, `GDN_` for Vanilla, `xf_` for XenForo, `wcf1_` for WoltLab and `wp_` for bbPress and wpForo; none for NodeBB, Flarum, Discourse, Invision, vBulletin, FluxBB and PunBB) |
| `--path` | The old board's installation directory, for attachments and avatars |
| `--yes` | Do not ask for confirmation |

Each step prints how many items it brought over and how long it took. At the end the
board rebuilds its counters, permissions and search index, and the command lists what
deserves a look: members who were renamed, addresses that were missing or used twice,
attachments that could not be brought over.

Imported attachments are not held to the board's upload settings (size, file types,
upload space per group): those apply to new uploads. They do count towards a member's
upload space afterwards, so a member who brought many files along may find it full.

**Time zones** come over from the old forum where it kept one, and serve for pages and
e-mails until a member's first visit. From then on the member's browser says which one it
is, until they choose one in their preferences.

**An import that stops can be run again with the same command.** Every batch is written
in one transaction, and each step continues after the last item it imported. The tables
`import_map` and `import_names` record what became of each old item and of the names in
old addresses; keep them, since those addresses are redirected with them.

**Where a forum keeps something in another way than the import knows** (an extension may
have changed its tables), nothing is guessed. The import stops and names what it did not
find. Vanilla, XenForo, Invision, vBulletin and WoltLab, whose tables it knows from
other tools, and bbPress and wpForo, beside which other plugins are at work, are treated
more gently: what the rest does without, such as bookmarks or warnings, stays behind,
and the report says so. Please [report
it](https://github.com/rWin-exe/inferno-forum/issues); once a later version knows these
tables, running the import again brings along what is missing.

## What is carried over from phpBB

| phpBB | Inferno Forum |
| --- | --- |
| Members | Members, with registration date, last visit, language, time zone, signature, website, location, uploaded avatar, and whether they show online and accept private messages. Members waiting for activation must confirm their e-mail address; deactivated members stay disabled. |
| Profile fields, and those of phpBB's own that others could still use (occupation, interests, X, Facebook, YouTube) | Profile fields; an account elsewhere becomes a link to it. Those of services that are gone (ICQ, Skype and the like) are left out |
| Foes | Ignored members |
| Founders and administrators | Administrators |
| Global moderators | Moderators |
| Registered users, newly registered users, COPPA users | Registered members |
| Other groups | Groups of the same name, with their description and members, in the board's colour closest to the group colour |
| How members get into a group, its leaders, and members waiting to be let in | "Open" groups are open, "Request" groups take requests, "Closed" ones invitations, and "Hidden" ones are private, with the same leaders; who was waiting still is (see [below](#groups-members-can-join)) |
| Categories, forums and links | Categories, forums and link forums, in the same tree and order; locked forums stay closed for new posts, and posts count where members' posts counted; a forum's rules, with the address phpBB linked them at |
| Who may see, read and write in each forum | The same, per group (see below) |
| Topics | Threads, with views, sticky (including announcements) and locked state; a sticky or announcement whose time limit has passed is an ordinary thread, and one with time left is unpinned when it is over |
| Global announcements | Announced in every forum, until phpBB's time limit; those of phpBB 3.0, which belonged to no forum, belong to the first forum |
| Posts | Posts with their author, time, IP address, edit count and last editor; guests' posts keep the name they gave |
| Unapproved and soft-deleted topics and posts | Awaiting approval and deleted, with who deleted them, when and why |
| Attachments of posts | Attachments with their download counts, shown where the post placed them |
| Smilies the board added | Emoji of the board's own, with their pictures (see [below](#smilies)) |
| Polls | Polls with their options and votes |
| Ideas (phpBB's own extension) | Suggestions in a suggestion forum, with the votes for them and their status: an implemented idea is done, an invalid one declined, and a duplicate leads to its original. Votes against an idea are left out (the report counts them), as are its links to tickets and proposals |
| Private messages | Conversations: a message and its replies become one conversation, with the files attached to them, what each participant had not read yet and the folders of their own they kept them in |
| Google accounts members linked (phpBB 3.1 and later) | The same connections (see [below](#signing-in-with-other-services)) |
| Bans of members that have not expired | Bans |
| Pages (the extension "Pages") | Pages, linked in the footer; those not shown to guests are for members, those not displayed are not published |
| Thanks for posts (the extension by that name) | Likes |
| Warnings, also those that ran out while phpBB's log still has them, and moderators' notes about members | Warnings without points, in the member's history, and notes for the team |
| Open reports of posts | Open reports, with the post as it was when it was reported |
| Ranks by posts; ranks given to single members or by a group | Titles by number of messages (Administration, Groups); the member's own title |
| Disallowed names, banned e-mail addresses | Reserved names; blocked domains. An address of one person cannot be blocked here |
| Watched topics and forums | Watched threads and forums, with e-mail notifications as in phpBB |
| Bookmarks | Bookmarks of the thread's first post |

Every phpBB hash is checked on the first sign-in, the way phpBB checked it, and then
replaced with the board's own hash: bcrypt and Argon2 (phpBB 3.1 and later), phpass
(phpBB 3.0), the combined hashes phpBB's "update hashes" task makes (`$H\2y$…`), hashes
converted from phpBB 2 (`$CP$…`) and plain MD5. phpBB hashed the password as it saw it,
HTML-escaped and normalised, so passwords with characters such as `&`, `<` or `"`, or
with accents typed in another way, work too; phpBB 2's hashes of passwords with quotes
or backslashes as well. Hashes asking for absurd work (bcrypt above cost 15, Argon2
above 256 MB) are refused. A member whose hash the board cannot read (a phpBB
extension's own scheme) must choose a new password with "Forgot your password?". Bots and phpBB's "Anonymous" user are not
members.

**Forum permissions.** phpBB grants permissions per group and forum, directly or through
roles, with the values Yes, No and Never. The import reads `Can see forum`, `Can read
forum`, `Can start new topics` and `Can reply to topics` for each group: a group may do
in a forum what it had Yes and no Never for. A Never of a group is a Never here too, and
one of phpBB's registered users counts for all groups but the administrators. Where members
could not `post without approval`, what they write waits here too. Permissions given to
single members are not carried over; the report mentions them so you can give them to a
group.

**Not carried over:** styles, extensions and their data, friends, birthdays, drafts,
reports of private messages (the report counts them), moderator and admin logs, topic
icons, and bans of IP addresses.

## What is carried over from MyBB

| MyBB | Inferno Forum |
| --- | --- |
| Members | Members, with registration date, last visit, language, time zone, signature, website, location (MyBB's "Location" profile field), custom user title, uploaded or gallery avatar, and whether they show online and accept private messages. Members waiting for e-mail activation must confirm their address; those waiting for an administrator await approval. |
| Profile fields, except "Location" and "Bio" | Profile fields; the biography is "About me" here |
| Ignore lists | Ignored members |
| Birthdays that everyone could see | Birthdays, with the year when it was given |
| Administrators | Administrators |
| Super moderators | Moderators |
| Registered, Awaiting Activation | Registered members |
| Other groups, MyBB's "Moderators" among them | Groups of the same name, with their description and members (additional groups included), in the board's colour closest to the colour of the group's username style; the report names the groups that could moderate or use MyBB's admin area |
| Joinable groups, their leaders, join requests and invitations | The same (see [below](#groups-members-can-join)): groups members joined freely are open, moderated ones take requests, and those by invitation take invitations. In any other group, only administrators decide who is in it. |
| Categories, forums and links | Categories, forums and link forums, in the same tree and order; closed forums stay closed for new posts, and a forum keeps its order of threads and whether posts count; the rules MyBB showed, with their title |
| Who may view each forum and its threads, start some and reply | Per group, as MyBB decided it: a forum's own permissions, else those of the nearest parent forum that has some, else the group's defaults. Groups that could see only their own threads see only theirs here too |
| Thread prefixes | Thread prefixes in the forums they were offered in, coloured like the old style where it set a colour; forums that required a prefix still do |
| Threads | Threads, with views, sticky and closed state |
| Announcements | Locked, sticky threads, announced in the same forums until the announcement's end. One for a category or for all forums belongs to the first forum in it that every member may read. Those that had ended are left out, and one that was to start later awaits approval |
| Posts | Posts with their author, time, IP address and whether they were edited; guests' posts keep the name they gave |
| Unapproved and soft-deleted threads and posts | Awaiting approval and deleted |
| Approved attachments of posts | Attachments with their download counts, shown where the post placed them |
| Smilies the board added | Emoji of the board's own, with their pictures (see [below](#smilies)) |
| Polls | Polls with their options, votes, multiple choice and closing time |
| Private messages | Conversations between two members: a message and its replies become one conversation, with what each had not read yet and the folders of their own they kept it in |
| Members in a banned group | Bans with their reason and end, and the member's groups from before the ban; bans that have ended are not carried over |
| Members whose posts were moderated, or who could not post | Their posts wait for approval until the same time |
| Warnings, and the notes moderators kept about a member | Warnings without points, in the member's history, and a note for the team; what a warning counted in MyBB is in the note to it |
| Unread reports of posts and members | Open reports |
| Help documents the administrators had written | Pages, linked in the footer |
| User titles by posts | Titles by number of messages (Administration, Groups) |
| Disallowed names, banned e-mail addresses | Reserved names; blocked domains. An address of one person cannot be blocked here |
| Thread and forum subscriptions | Watched threads and forums, with e-mail notifications where MyBB sent them |
| Positive reputation given for a post | Likes of that post |
| Whom new members named as the one who sent them (referrals) | By whose invitation they came: their case file shows it, and the one who sent them sees it among the members they invited |
| Custom moderator tools for threads | Moderation macros, in the same forums: moving, the prefix, sticking or unsticking, opening or closing, and a reply (MyBB's `{username}` and `{subject}` become `{moderator}` and `{thread}`). Tools for posts, and tools that also delete, merge, copy, approve, rename, send a private message or switch back and forth, are left out and named in the report: without those steps they would do something else than their name says |

Salted MD5 hashes are checked on the first sign-in and then replaced with the board's
own hash. Members without a salt (MyBB could not sign them in either) must choose a new
password with "Forgot your password?". MyBB stores time zones as hours from UTC; each
offset becomes a city with that offset, so daylight saving time may apply where it did
not before.

**Forum permissions.** A group may see a forum when it could view it in MyBB, and read
its threads when it could view threads there too. It may start threads and reply where
it could, and where MyBB moderated its new threads or posts, they wait for approval here
too. Three cases need a look, and the report mentions each:

- Forums behind a password, and forums MyBB had deactivated, are open only to
  administrators until you allow others.
- Where a group could reply to its own threads only, although it read the others', it
  cannot reply here until you allow it: the board has no such permission.
- MyBB's moderators of single forums are not carried over: give their groups moderation
  permissions in those forums.

**Private messages.** MyBB keeps a copy of each message for every recipient. Copies
between the same two members with the same subject (ignoring "RE:", "FW:" and the like)
become one conversation. A message to several members becomes a conversation with each
of them, so blind copies stay private. Drafts and messages the board sent itself are
left out.

**Not carried over:** themes, plugins and their data, reputation that was negative,
neutral or not given for a post, and reports of it, warning types, thread ratings,
calendar events, buddy lists, drafts, moderator and admin logs, post icons, attachments
still waiting for approval (the report counts them) and bans of IP addresses.

## What is carried over from SMF

| SMF | Inferno Forum |
| --- | --- |
| Members | Members, with registration date, last sign-in, language, time zone, signature, website, location, custom title, uploaded or gallery avatar, and whether they show online and accept personal messages. Members waiting for e-mail activation must confirm their address; those waiting for approval (or a parent's consent) await approval; members who had asked for their account to be deleted are disabled. |
| Profile fields, except those only administrators saw | Profile fields; SMF 2.1's "Gender" only when somebody used it |
| Ignore lists | Ignored members |
| Administrators | Administrators |
| Global moderators | Moderators |
| Regular members | Registered members |
| Other membergroups | Groups of the same name, with their description and members (additional groups included), in the board's colour closest to the group's colour; the report names the groups that could administer the forum or moderate members |
| How members get into a group, its moderators, and open requests | "Free" groups are open, "Requestable" ones take requests, and other groups with moderators take invitations; invisible groups are private, and group moderators lead their group here (see [below](#groups-members-can-join)) |
| Categories, boards and redirect boards | Categories, forums and link forums, in the same tree and order, and whether posts count |
| Who may see each board, start topics and reply there | Per group, as SMF's board access and the board's permission profile decided it (see below) |
| Topics | Threads, with views, sticky and locked state |
| Posts | Posts with their author, time, IP address and when they were last edited (and by whom, if it was the author: SMF kept only the editor's name); guests' posts keep the name they gave |
| Unapproved topics and posts | Awaiting approval |
| The recycle bin | A forum like any other; what it held from boards and topics that still exist is back there, deleted, so moderators can restore it |
| Notices SMF 2.1 left where a topic was moved from | No threads of their own: their old addresses lead to the topic |
| Approved attachments of posts | Attachments with their download counts, shown where the post placed them |
| Smileys the forum added | Emoji of the board's own, with their pictures (see [below](#smilies)) |
| Polls | Polls with their options, members' votes, multiple choice, changing votes, closing time and when results are shown |
| Personal messages | Conversations: a message and its replies become one conversation among those who wrote in it and those it went to, with what each had not read yet; the first label someone gave it becomes a folder |
| Bans of members that kept them out of the forum or from signing in | Bans with their reason and end; bans that have ended are not carried over |
| Bans from posting, and warning levels that kept posts waiting or members from posting | Their posts wait for approval: until the ban ends, or until the level would have sunk far enough |
| Changes of members' warning levels | Raised: warnings without points, in the member's history, with the notice that was sent; lowered: notes for the team |
| Open reports of posts and members | Open reports, with the post as it was when it was reported |
| Post-count groups | Titles by number of messages (Administration, Groups) |
| Reserved names, banned e-mail addresses | Reserved names; blocked domains. An address of one person cannot be blocked here |
| Notifications of topics and boards | Watched threads and forums, with e-mail notifications where SMF sent them |
| Ignored boards, where the forum allowed ignoring them | Ignored forums |
| Likes of posts (SMF 2.1) | Likes |

**Names and passwords.** SMF knows each member by two names: the one they sign in with
and the one everyone sees. Here they are known by the name everyone saw, and sign in
with it or their e-mail address; the report counts the members whose sign-in name
changes, so you can tell them. Their old passwords keep working: SMF 2.1's bcrypt and
SMF 2.0's SHA-1 hashes are checked on the first sign-in and then replaced with the
board's own hash.

**Time zones.** Until their first visit, members have the time zone they chose in SMF 2.1.
Hours SMF added on top (the only setting SMF 2.0 had) turn it into a city with that offset,
so daylight saving time may apply where it did not before.

**Board access.** SMF lists for each board the groups that may see it; SMF 2.1 can also
keep groups out, whatever else their members may ("deny" in the board's settings). A
group may see and read a forum here when SMF listed it and did not keep it out. A group
SMF kept out of a board is kept out here the same way, administrators who are in that
group included (SMF lets administrators see every board). When SMF kept out guests,
regular members or global moderators, their members still see the forum where another
of their groups may. The report names the boards of both cases, and the boards that
post-count groups or a board's own moderators could see, which those cannot here until
you allow them.

Who may start topics and reply says the board's permission profile ("Default", "Read
Only" and the like); what it denies a group stays denied to its members, if the forum had
switched that on. While SMF's moderation of posts was on, groups that could post only
"unapproved" topics or replies write here with approval, too. A group that could reply to
its own topics only cannot reply here until you allow it; the report names the boards.

**Personal messages.** A member who had a blind copy (BCC) of a message gets a
conversation of their own with its sender, so no one learns of them. Members who had
deleted every message of an exchange have left its conversation; an exchange everyone
deleted is left out, and so are messages SMF sent on its own to a single member.

**Not carried over:** themes, modifications and their data, birthdays, personal text,
board moderators (the report reminds you of them), karma, buddy lists, drafts,
moderation and admin logs, calendar events, message icons, votes of guests (the report
counts them), attachments still waiting for approval (counted too) and bans of IP
addresses or host names.

## What is carried over from NodeBB

| NodeBB | Inferno Forum |
| --- | --- |
| Members | Members, with registration date, last visit, language, signature, website, location, "About me", uploaded avatar, and whether they show online and accept chats (here: conversations). Members who had not confirmed their e-mail address must confirm it here. |
| Custom user fields | Profile fields |
| By whose invitation members came | The same, on their page for the team |
| Custom emoji (nodebb-plugin-emoji) | Emoji of the board's own, with their pictures and other names (see [below](#smilies)) |
| Members a member follows | Followed members, without an alert to them |
| administrators | Administrators |
| Global Moderators | Moderators |
| registered-users, verified-users, unverified-users | Registered members |
| Other groups | Groups of the same name, with their description and members; the groups NodeBB keeps for category privileges are not groups here |
| How members get into a group, its owners, requests and invitations | Groups open to all are open, private ones take requests, or invitations where NodeBB had turned requests off, and hidden groups are private; owners lead their group here (see [below](#groups-members-can-join)) |
| Categories | Top-level sections become categories, other categories forums (sections inside a category take no topics), links link forums, in the same tree and order. Disabled categories are open only to administrators. |
| Who may see and write in each category | Per group: a group may see a category when it had "Access category" (`read`) there, read its topics when it also had "Access topics" (`topics:read`), start some with "Create topics" and answer with "Reply to topics" |
| Topics | Threads, with views, pinned state (the board unpins a topic when its pin expires) and locked state, and their tags (tags longer than 30 characters, or with other signs than the board allows, are left out and counted) |
| Topics scheduled for later | Scheduled threads, published at the same time; those by somebody who is no member here await approval |
| Questions and what solved them (nodebb-plugin-question-and-answer) | Question threads with their solution |
| Posts | Posts with their author, time, IP address and last editor; guests' posts keep the name they gave |
| Deleted topics and posts | Deleted, with who deleted them |
| Files uploaded into posts | Attachments, shown where the post linked to them |
| Polls of nodebb-plugin-poll | Polls with their options, votes, multiple choice, closing time and whether votes could be changed |
| Upvotes | Likes (not of members' own posts) |
| Reactions of nodebb-plugin-reactions | Reactions with the same emoji, where the board has one (the report lists the others) |
| Chats | Conversations among the room's members, with the files they showed and what each had not read yet |
| Bans | Bans with their reason and end; members keep the groups NodeBB took them out of for the ban |
| Muted members | Their posts wait for approval until the same time |
| Moderators' notes about members | Notes for the team |
| Flags of posts and members that are open or in progress | Open reports |
| Followed topics and watched categories | Watched threads and forums, with e-mails where the member chose e-mails |
| Followed tags | Followed tags |
| Ignored categories | Ignored forums, unless the member watched a category inside one |
| Bookmarks | Bookmarks |
| Blocked members | Ignored members |
| GitHub, Google and Discord accounts of the sign-in plugins | The same connections (see [below](#signing-in-with-other-services)) |

**Where NodeBB keeps its data.** NodeBB runs on MongoDB (its default), Redis or
PostgreSQL. The import reads Redis and PostgreSQL directly. PHP has no MongoDB support
of its own, so for MongoDB export NodeBB's `objects` collection with `mongoexport` (one
document per line, its default; not `--jsonArray`) and import the export. The import
copies the export into an SQLite file next to it (`objects.json.inferno.sqlite`, about as
large as the export) and deletes the copy when it is done. When an import stops part of
the way, the copy stays, so running it again continues without copying again; a changed
export is copied anew.

**Passwords.** NodeBB's bcrypt hashes are checked on the first sign-in and then replaced
with the board's own hash. Members who only ever signed in through another site (single
sign-on plugins) have no password; they go on
[signing in there](#signing-in-with-other-services), or choose one with "Forgot your
password?".

**Formatting.** NodeBB's posts are Markdown already and stay as they are, except for:

- Quotes, which NodeBB starts with a line such as "@jane said in [Title](/post/12):" in
  the language of whoever quoted, become quotes of the post here, with its author.
- Mentions name members by their address name (`@jane-doe`); they become the name here
  (`@"Jane Doe"`).
- Links to uploaded files (`/assets/uploads/files/…`) become the attachments here, when
  `--path` points to NodeBB's directory. Without it, posts and chats keep their links and
  the report says so.

Emoji such as `:smile:` stay, since the board knows the same names. Code is left as it
is. Markup of other plugins stays as text.

**Content from other sites.** NodeBB 4 can follow other sites over ActivityPub. Topics
that came from elsewhere and members of other sites are not part of the forum and are
left out; their replies in the forum's own topics are kept, under their address
(`alice@social.example`).

**Not carried over:** themes, plugins and their data (other than polls and reactions),
widgets, birthdays, reputation (members' reaction scores are counted anew), down votes,
the post queue, chat rooms anyone could join (the report counts them), the history of
moderation, category moderators and privileges given to single members (the report
reminds you of both), topic thumbnails, invitations, and bans of IP addresses.

## What is carried over from Flarum

| Flarum | Inferno Forum |
| --- | --- |
| Members | Members, with registration date, last visit, language, bio (fof/user-bio), signature (fof/signature), uploaded avatar, and whether they show online and accept private discussions (fof/byobu). Members who had not confirmed their e-mail address must confirm it here. |
| Profile fields (fof/masquerade) | Profile fields |
| Ignored members (fof/ignore-users) | Ignored members |
| Admins | Administrators |
| Mods | Moderators |
| Members (the group) | Registered members |
| Other groups | Groups of the same name, with their members; hidden groups are private (see [below](#groups-members-can-join)) |
| Primary tags | Forums, in the same tree and order: child tags below their parent; a tag's default order stays |
| Other tags | Tags |
| Who may see each tag, start discussions with it and reply | Per group, as Flarum decided it (see below) |
| Discussions | Threads, with views (fof/discussion-views), sticky and locked state |
| Posts | Posts with their author, time, IP address and when, and by whom, they were last edited |
| Hidden discussions and posts | Deleted, with who hid them and when |
| Discussions and posts awaiting approval | Awaiting approval |
| Files of fof/upload | Attachments, shown where the post or private message showed them |
| Best answers (fof/best-answer) | Questions with their solution; discussions in a tag for questions are questions |
| Polls of fof/polls | Polls with their options, votes, multiple choice, closing time, whether votes could be changed and whether results were hidden until the end |
| Likes | Likes (not of members' own posts) |
| Reactions of fof/reactions | Reactions with the same emoji, where the board has one (the report lists the others) |
| Private discussions of fof/byobu, direct messages of Flarum 2 | Conversations, with what each participant had not read yet; members who left or were removed have left |
| Suspensions that have not ended | Bans until the same time, with their reason; a suspension "indefinitely" is a ban without end |
| Warnings (fof/moderator-warnings), notes about members (fof/moderator-notes) | Warnings without points, in the member's history; notes for the team |
| Flags of posts | Open reports |
| Pages (fof/pages) | Pages, linked in the footer; those that were hidden, or only for some groups, are not published |
| Followed discussions | Watched threads, with e-mails unless the member turned them off |
| Followed tags (fof/follow-tags) | Watched forums (primary tags) and followed tags (the others), with e-mails where the member chose them |
| Hidden tags (fof/follow-tags) | Ignored forums (primary tags), unless the member followed a tag inside one; hidden secondary tags are left out |
| Connected GitHub, Google and Discord accounts | The same connections, one per member and service (see [below](#signing-in-with-other-services)) |

**Tags and who may use them.** A Flarum discussion has one or more tags. Its primary
tag decides its forum here (a child tag's rather than its parent's); its other tags
become the board's tags. Flarum lets a group see a discussion only when the group may
see every one of its tags: a restricted tag with its own permission, any other with
"View forum". A discussion that a restricted secondary tag hid from most groups goes
into a forum of its own below its primary tag's forum, named after that tag and open to
exactly the groups that could see the discussion, so the import never shows it to more
people than Flarum did; the report names these forums. Discussions without a primary tag
go into a forum "Discussions without a tag" (or "Discussions", when Flarum had no tags).
In the same way, groups may start discussions and reply in a tag's forum where Flarum let
them, and with the extension "Approval" what had to be approved waits here too.

**Passwords.** Flarum's bcrypt hashes are checked on the first sign-in and then replaced
with the board's own hash. Members who only ever signed in through another site have no
password; they go on [signing in there](#signing-in-with-other-services), or choose one
with "Forgot your password?".

**Names.** Members go by their username here. Display names of flarum/nicknames are not
carried over; the report counts the members who had one.

**Formatting.** Flarum keeps posts in the stored format of s9e/TextFormatter, as phpBB
does. Its Markdown and BBCode formatting becomes the board's Markdown, as described
[below](#formatting), and:

- Mentions of members become mentions of their name here (`@jane_doe`), and replies to
  a post a link to it under its author's name. Mentions of members or posts that were
  not imported, and of groups, stay text and mention no one here; mentions of tags become
  `#tag`.
- Files of fof/upload become attachments when `--path` points to Flarum's directory.
  Files it kept on other services (Imgur, S3 and the like), files that are missing, and
  all files without `--path` stay links to where they were. The report counts each.

**Not carried over:** themes, extensions and their data other than those above, the
events Flarum lists in discussions ("renamed the discussion", "stickied"), tag and group
colours and icons, display names, avatars on other sites (Gravatar), drafts, ignored
discussions and tags, a discussion's second poll and polls of no discussion (the report
counts them), and unread markers.

## What is carried over from Discourse

| Discourse | Inferno Forum |
| --- | --- |
| Members | Members, with registration date, last visit, language, time zone, title, bio ("About me"), website, location, signature (discourse-signatures), uploaded avatar, and whether they show their presence and accept personal messages. Members who had not confirmed their e-mail address must confirm it here; members waiting for approval await it here too. |
| User fields | Profile fields; those shown neither on the profile nor on the user card are for the team |
| admins | Administrators |
| moderators | Moderators |
| Trust levels | Not groups here, except the trust levels a category was opened to: those become groups ("Trust level 1") of the members at that level or above |
| Other groups (not the automatic ones) | Groups with their full name (or their name), with their "About Group" text and members |
| How members get into a group, its owners, and open requests | Groups with "public admission" are open, those with membership requests take them, and others take invitations; groups that only some could see are private, and owners lead their group here (see [below](#groups-members-can-join)) |
| Categories | Forums, in the same tree and order: subcategories below their parent. "Uncategorized" only when topics were in it. A category keeps its order of topics. A category's topic template starts new threads there. |
| Who may see a category, reply there and start topics | Per group, as Discourse decided it (see below) |
| Topics | Threads, with views, pinned (also pinned globally) as sticky until `pinned_until`, when the board unpins them, closed or archived as locked, and their tags. Topics pinned globally are also announced in every forum until then |
| Unlisted topics | Awaiting approval, so only moderators see them |
| Posts | Posts with their author, time, edit count, and when and by whom they were last edited; a topic's featured link above its first post |
| Whispers, and posts that flags hid | Awaiting approval |
| Deleted topics and posts | Deleted, with who deleted them and when |
| Uploads in posts and personal messages | Attachments, shown where the text showed them |
| Custom emoji | Emoji of the board's own, under the same names, with their groups as categories (see [below](#smilies)) |
| Accepted answers (discourse-solved) | Questions with their solution (the answer accepted first, where a topic had several); topics in categories with accepted answers are questions |
| Topics in categories with votes (discourse-topic-voting) | Suggestions in suggestion forums, with the votes for them, all open to votes (see below) |
| Polls | Polls with their options, votes, multiple choice up to its maximum, closing time and when results are shown; a thread here has one poll (see below) |
| Likes | The board's ❤️ reaction (or the emoji discourse-reactions used for likes; without either, the board's first reaction), not of members' own posts |
| Reactions of discourse-reactions | Reactions with the same emoji, where the board has one (the report lists the others) |
| Personal messages | Conversations, with what each participant had not read yet (see below) |
| Suspensions that have not ended | Bans until the same time, with the reason staff gave; a suspension "forever" is a ban without end |
| Silenced members | Their posts wait for approval until the same time |
| Official warnings, staff notes about members (discourse-user-notes) | Warnings without points, in the member's history; notes for the team |
| Flagged posts in the review queue | Open reports, with what members told the moderators |
| Reserved usernames, blocked e-mail domains | Reserved names; blocked domains, with those below them |
| Watched topics, watched categories (also "watching first post") and watched tags | Watched threads, watched forums and followed tags, with e-mails unless the member turned e-mails off |
| Muted categories | Ignored forums, unless the member watched a category inside one |
| Bookmarks | Bookmarks (of a topic: of its first post) |
| Ignored members | Ignored members (where ignoring had not run out yet; here it has no end) |
| Who invited whom | The same: the case file shows it, and members see whom they invited. Invitations nobody had used yet are not carried over |
| Connected GitHub, Google and Discord accounts | The same connections (see [below](#signing-in-with-other-services)) |
| Permalinks | Their addresses keep leading there, when they end in `.php` or `.html` (see [Old addresses](#old-addresses)) |
| Websites that show comments (embedding), and the topic of each of their pages | The same websites and pages (see below) |

**Where Discourse keeps its data.** Discourse keeps everything in PostgreSQL, which the
import reads directly. In the usual Docker installation the database runs inside the
container and is not reachable from outside. The simplest way to it is a backup: create
one in Discourse (Admin → Backups, with uploads), unpack it on the new server and
restore its database dump into a PostgreSQL database of your own:

```bash
tar -xzf forum-2026-12-01.tar.gz -C /srv/discourse-backup
createdb discourse_old
gunzip -c /srv/discourse-backup/dump.sql.gz | psql discourse_old
bin/inferno import discourse --db=pgsql --db-host=127.0.0.1 --db-name=discourse_old \
    --db-user=reader --path=/srv/discourse-backup
```

`psql` may report extensions the server does not have (Discourse uses some for its
search, plugins such as Discourse AI others); the tables the import reads are restored
without them. Uploads stored on S3 or another service are not part of the backup; the
posts keep their links to them.

**Who may see a category, reply there and start topics.** Discourse lets groups see a
category ("See"), reply there ("Reply") or start topics too ("Create"); a category open
to everyone without saying more is open to all. Here, members get what Discourse's
groups "everyone", "logged_in_users" and "trust_level_0" had in a category, moderators
also what "moderators" and "staff" had, each imported group also what that group had,
and the groups made from trust levels what those levels had. Guests see the categories
that were not restricted, and post nowhere. Administrators keep access everywhere. Where a
category asked the staff to approve new topics or replies, they wait here too.

**Passwords.** Discourse's hashes (PBKDF2-SHA256, of any age) are checked on the first
sign-in and then replaced with the board's own hash. Members who only ever signed in
through another site (Google, GitHub, DiscourseConnect and the like), staged members
(they only wrote by e-mail), and members whose password Discourse had marked as expired
have no password here; they choose one with "Forgot your password?", or go on
[signing in with the other site](#signing-in-with-other-services) where that comes over.

**Names.** Members go by their username here. Full names are not carried over; the
report counts the members who had one.

**Formatting.** Discourse's posts are Markdown already and stay as they are, except for:

- Quotes (`[quote="jane, post:3, topic:45"]`) become quotes of the post here, with its
  author's name.
- `[details="Summary"]` (and `<details>`) becomes a spoiler with that title, an inline
  `[spoiler]` an inline spoiler; BBCode and the HTML Discourse allows (`<b>`, `<kbd>`,
  `<a href>`, …) become Markdown, or their text where the board has no counterpart
  (colours, underline, `[wrap]`, `[grid]`); `[date=…]` becomes the date and time as text.
- Uploads (`upload://…` and `/uploads/…/original/…` addresses) become attachments when
  `--path` points to the directory that holds Discourse's `uploads/`. Uploads on S3 or
  another service, uploads whose file is missing, and all uploads without `--path` stay
  links to where they were. The report counts each.
- Mentions of members become mentions of their name here; mentions of groups, and of
  members who were not imported, stay text and mention no one.
- Emoji keep their names (`:tada:`, `:slight_smile:`), skin tones aside, and the
  community's own come over with their pictures (see [below](#smilies)).

Code is left as it is.

**Polls.** A thread here has one poll: its topic's first, from the first post with one.
Further polls, and ranked-choice polls (which the board's polls cannot hold), stay in
their posts as lists of their options; the report counts them. Results shown only to
staff are shown to everyone here once the poll has closed.

**Suggestions.** Discourse says of a topic with votes only whether it is closed, not what
became of it. All of them are open to votes here until the team sets a status: on the
thread's own page, or for many at once with a batch change, which finds closed
suggestions, for example. Authors' votes for their own topics do not count here.
Discourse limits votes by trust level across all categories; here each forum can have a
limit of its own (*Votes per member*), and has none after the import.

**Comments on other websites.** Every host allowed to embed comes over as a website of its
own, with its forum and the member who started its topics, and every page finds its thread
again. The websites themselves need one change: this board's code in place of Discourse's
(*Administration → Comments for websites*, see [Comments for other websites](EMBEDDING.md)).
Restrictions to some paths of a host are not carried over; the report says how many had one.

**Personal messages.** The members a message was sent to and the members of the groups
it was sent to (as the groups are now) take part; members who wrote in it and were
removed from it have left. Messages that fewer than two members took part in (greetings
and tutorials from Discourse itself or its bots) are left out.

**Not carried over:** themes and theme components, plugins and their data (other than
polls, discourse-solved, discourse-topic-voting, discourse-reactions and
discourse-signatures), chat, badges, trust levels as such, full names, birthdays, the
review queue except for flagged posts, drafts, notifications, earlier versions of posts
(only their number), small actions ("closed the topic"), topic timers, slow mode,
tracking and muting of topics, categories and tags, tags only some groups could see (the
report counts them), group mentions, category colours, and unread markers.

## What is carried over from Vanilla

| Vanilla | Inferno Forum |
| --- | --- |
| Members | Members, with registration date, last visit, time zone, title, location, "About me" text, signature (Signatures plugin) and uploaded avatar. Members who had not confirmed their e-mail address must confirm it here; applicants await approval here too. |
| Profile fields (ProfileExtender, or Vanilla's own of later versions) | Profile fields. The plugin keeps them in `conf/config.php`; without it (`--path`), every answer becomes text under its field's name |
| Ignored members (plugin "Ignore") | Ignored members |
| The account that set the forum up, and the role "Administrator" | Administrators |
| The role "Moderator" | Moderators |
| The roles "Guest", and "Member", "Unconfirmed" and "Applicant" | Guests, and registered members |
| Other roles | Groups of the same name, with their description and members. The report names those that could moderate or use Vanilla's dashboard: such rights are not carried over |
| Categories | Forums, in the same tree and order. Headings, and categories at the top that only lead to others, become categories; archived ones stay closed for new posts |
| Who may see a category, start discussions and comment there | Per group, as Vanilla decided it (see below) |
| Discussions and their comments | Threads and posts with their author, time, IP address and last edit, views, tags, announcements as sticky, closed ones as locked, and sunk ones as sunk: new replies do not bring them back to the top |
| Files, attached or placed in the text | Attachments, shown where the text showed them |
| Questions (the QnA plugin) | Questions, with the accepted answer as their solution |
| Ideas | Suggestions in a suggestion forum, with the votes for them and what became of them. Votes against an idea are left out (the report counts them) |
| Polls, also those of the plugin "Discussion Polls" | Polls with their options and votes; a thread here has one, so further questions of a poll are left out (the report counts them) |
| Reactions, also those of the plugins Yaga and Kudos | The board's reaction closest to each: "LOL" 😂, "Awesome" 🔥, "Love" ❤️, and its first reaction for other friendly ones. What spoke against a post ("Disagree", "Off Topic", "Spam") is left out (the report counts it) |
| Private conversations | Conversations, with their files and what each participant had not read yet |
| Posts on a member's profile | Profile posts |
| Banned members | Bans without an end |
| Notes about members, warnings | Notes for the team; warnings without points, in the member's history |
| Ranks that took a number of posts and nothing else | Titles by number of messages (Administration, Groups) |
| Rules that ban names or e-mail addresses | Reserved names; blocked domains. An address of one person cannot be blocked here |
| Bookmarked discussions, followed categories | Watched threads and forums, with e-mails for those who had asked Vanilla for them |
| Who invited whom | The same: the case file shows it, and members see whom they invited |
| Websites that show comments (embedding), and the discussion of each of their pages | The same websites and pages. The websites need this board's code in place of Vanilla's (see [Comments for other websites](EMBEDDING.md)) |

**What this rests on.** Vanilla's maker no longer publishes its open-source version. The
import was written from what other projects' public tools for moving away from Vanilla say
about its tables and formats ([Discourse's import
scripts](https://github.com/discourse/discourse/tree/main/script/import_scripts),
[Nitro Porter](https://github.com/prosembler/nitro-porter)), and tested with a forum
rebuilt from that, on MariaDB and SQLite. **It has not met a real Vanilla forum yet.** Some
parts rest on general knowledge of Vanilla alone: private communities, social groups, ideas,
moved discussions, comments on other websites, and the old addresses of tags. Try it on a
copy first, and compare a few categories and discussions with the original before you open
the board.

**Who may see a category, start discussions and comment there.** Vanilla gives these rights
to roles, for the whole forum or for categories with permissions of their own. Here, each
group gets what its role had. Everybody with an account is a registered member here, and
that group may do what Vanilla's role "Member" could. If only members could read the forum
(a "private community"), guests see none of the imported forums; this stands in Vanilla's
`conf/config.php`, which the import looks for below `--path`. What members of a role with
"Approval Require" wrote waits for approval here too.

**Passwords.** Vanilla's hashes (phpass and bcrypt, and MD5 from its first days) are
checked on the first sign-in and then replaced with the board's own hash. Vanilla also kept
hashes of forums it had imported itself, and accounts that only ever signed in through
another site: those members choose a password with "Forgot your password?"; the report
counts them. Accounts at other sites (Facebook, Google, single sign-on and the like) are
not carried over.

**Formatting.** Vanilla kept every text in the format it was written in: HTML, Markdown,
BBCode, plain text, and what its two editors wrote ("Wysiwyg" and "Rich"). All of them
become the board's Markdown:

- Quotes keep their author, and lead to the quoted post where the text says which one it
  was. A quote of a comment in the first post of a discussion names its author only.
- Mentions become mentions, spoilers spoilers, and cards of links and videos links on a
  line of their own, which the board shows as [cards or players](../README.md#features)
  again where it is set up to.
- Files in Vanilla's `uploads/` become attachments when `--path` points to its directory.
  Files Vanilla kept elsewhere stay links to where they were; the report counts them.

**Not carried over:** discussions of private social groups (the report counts them),
posts awaiting approval and deleted posts, which Vanilla keeps in a log of its own (so
decide about the queue in Vanilla before the import), drafts, replies to posts on
profiles, rules that ban IP addresses, badges, points, ranks for more than posts,
events, themes, and the data of other plugins. The report counts most of these.

## What is carried over from XenForo

| XenForo | Inferno Forum |
| --- | --- |
| Members | Members, with registration date, last visit, language, time zone, custom title, signature, website, location, "About" text, avatar, whether they show online and take conversations, and who may write on their profile. Members who had not confirmed their e-mail address must confirm it here; those waiting for approval await it here too; rejected and disabled accounts stay disabled. |
| Birthdays members let others see | Birthdays, with the year where they showed that too |
| Profile fields | Profile fields; those not shown on profiles are for the team |
| Former names (2.2 and later) | Former names, but for changes that were not to be seen by everybody |
| Members somebody ignores or follows | The same |
| Connected accounts of GitHub, Google and Discord | The same connections (see [below](#signing-in-with-other-services)) |
| Administrators nothing is kept from, and super moderators | Administrators and moderators (see below) |
| "Unregistered / Unconfirmed" and "Registered" | Guests and registered members |
| Other groups | Groups of the same name with their members, in the board's colour closest to that of their username style |
| Categories, forums and link forums | The same, in the same tree, with their order of threads, whether posts count, whether they are closed and whether threads need a prefix. Article, question and suggestion forums (2.2 and later) stay what they are |
| Who may see a forum, read in it, read the threads of others, start some and reply | Per group, as XenForo decided it (see below) |
| Pages | Pages, linked in the footer, for those who could see them; what XenForo's templates have beyond HTML is left out |
| Thread prefixes, and thread fields (2.0 and later) | The same, in the forums they were offered in; prefixes keep their colour |
| Threads | Threads, with views, sticky and closed state and tags; one that was moved leads to where it is |
| Posts | Posts with their author, time and IP address, when, how often and by whom they were edited, and what they said before each edit |
| Posts and threads that await approval or were deleted | Awaiting approval and deleted, with who deleted them, when and why |
| Attachments of posts and conversations | Attachments with their download counts, shown where the text placed them |
| Questions and their solution, votes for answers | Questions with their solution, and answers members found helpful |
| Suggestions and the votes for them | Suggestions; the prefix XenForo gave to an implemented or closed one makes it done or declined |
| Polls | Polls with their options, votes, closing time, how many answers one could give, whether votes could be changed and whether results showed before voting |
| Reactions; likes before 2.1 | The board's reaction with the same emoji, or of the same name; the report counts those of others |
| Smilies the forum added | Emoji of the board's own, with their pictures (see [below](#smilies)) |
| Conversations | Conversations, with what each member had not read yet, their stars, and whether they were closed; who had left one has left it here |
| Profile posts | Profile posts; the comments on them stay behind |
| Bans that have not ended; members kept from replying in one thread | The same |
| Warnings | Warnings without points, in the member's history; the line below a post that says the author was warned |
| Open reports of posts and members | Open reports, with the post as it was when it was reported |
| User titles by number of messages | Titles by number of messages (Administration, Groups) |
| Disallowed names, banned e-mail addresses | Reserved names; blocked domains. An address of one person cannot be blocked here |
| Watched threads and forums | Watched threads and forums, with e-mails for those who had asked for them |
| Bookmarks (2.1 and later) | Bookmarks, with their note |
| Featured threads (2.3) | Featured threads |

**What this rests on.** XenForo's code is not public, and nothing of it was used. What its
tables hold is known from other projects' public tools ([WoltLab's
exporter](https://github.com/WoltLab/com.woltlab.wcf.exporter), [Discourse's import
scripts](https://github.com/discourse/discourse/tree/main/script/import_scripts)) and, where
those say nothing, from general knowledge of XenForo. The import was tested with forums
rebuilt from that: XenForo 2.3 on MariaDB and SQLite, and XenForo 1.5 on SQLite. **It has
not met a real XenForo forum yet.** Try it on a copy first, and compare a few forums,
threads and members with the original before you open the board.

**Administrators and moderators.** Who could do everything is an administrator here, and a
super moderator a moderator. XenForo 1 names its super administrators in a file; from there
it is whoever had every permission of the control panel. Others had only some of these
powers, or had them in some forums. They have none here, and the report names them. They
keep the groups "Administrative" and "Moderating" as ordinary groups, which see the same
forums as before; give those groups the permissions their members need.

**Who may do what in a forum.** XenForo gives permissions to groups, for the whole forum or
for a category or forum and everything below it, and of several answers one counts: "Never"
first, then "Yes" and "No" of a forum, then what holds everywhere. The import works this out
for each group and forum. Everybody with an account is a registered member here as well, so
a forum closed to "Registered" is closed to all their other groups that it does not name, as
in XenForo. Permissions of single members are not carried over; the report names those who
had some.

**Passwords.** XenForo's hashes are checked on the first sign-in and then replaced with the
board's own hash, those of its first versions among them. Accounts XenForo itself had taken
over from vBulletin, MyBB, IP.Board or SMF keep their passwords too, when it had kept these
forums' hashes. Members without a hash the board can check, such as those who only ever
signed in through another site, choose a password with "Forgot your password?"; the report
counts them.

**Formatting.** Quotes lead to the post they quote, mentions (`[USER=3]@Mira[/USER]`) stay
mentions, and `[ISPOILER]` stays a spoiler in the middle of a line. XenForo keeps embedded
media by the name of the site and a number there (`[MEDIA=youtube]…`); they become links to
the video or song, which the board shows as [cards or players](../README.md#features) where
it is set up to. For sites the import does not know, the text says which site and number it
was.

**Not carried over:** the Media Gallery, the Resource Manager and other add-ons (the report
counts the first two), reactions to profile posts and conversations, comments on profile
posts, votes against answers and suggestions, trophies, user upgrades, notices, help pages,
RSS feeds that posted threads, news feeds, styles, and drafts.

## What is carried over from Invision Community

The import reads Invision Community 4 and 5, and IP.Board 3, which kept much of this in
another way. Where the two differ, the table says so.

| Invision Community | Inferno Forum |
| --- | --- |
| Members | Members, with registration date, last visit, language, time zone, title, signature, photo, and whether they take conversations and let others write on their profile. Members who had not confirmed their e-mail address must confirm it here; those waiting for an administrator await approval here too |
| Profile fields | Profile fields; those called "Location", "Website" and "About me" become these parts of the profile. Fields only the team saw are for the team |
| Birthdays, if the forum showed them to everybody | Birthdays |
| Former names | Former names, if everybody could see them |
| Members somebody ignores or follows | The same. Friends of IP.Board 3 stay behind |
| Accounts connected with Google | The same connections (see [below](#signing-in-with-other-services)) |
| Who invited whom (referrals) | The same |
| Administrators and moderators nothing was kept from | Administrators and moderators (see below) |
| "Guests" and "Members" | Guests and registered members; "Validating" become registered members who have yet to confirm their address |
| Other groups | Groups of the same name with their members, in the board's colour closest to theirs |
| Clubs | Groups members can join (see below), with their leaders, requests and invitations; their forums are in a category of the club's name |
| Categories, forums and links | The same, in the same tree, with their rules, their order of topics, and whether posts count |
| Who may see a forum, read, start topics and reply, and whether that waits for approval | Per group, as it was there |
| Topics | Threads, with views, pinned and locked state, tags, and when they were to open or close by themselves. A tag shown before the title is a prefix |
| Topics that were to appear later | Scheduled threads |
| Posts, also those the forum had moved to its archive | Posts with their author, time and IP address, when and by whom they were last edited, and what they said before each edit |
| Topics and posts that await approval, or were hidden or deleted | Awaiting approval, or deleted, with who did it, when and why |
| What members wrote anonymously | Posts by "Anonymous". Neither the team nor anybody else learns here who it was |
| Files of posts and conversations | Attachments with their download counts, shown where the text placed them. A picture somebody quoted is in both posts |
| Questions with their best answer, votes for answers | Questions with their solution, and answers members found helpful |
| Polls | Polls with their votes and closing time. Of a poll with several questions, the first; the report counts the others |
| Reactions; in IP.Board 3 votes for a post | The board's reaction with the same meaning; the report counts others |
| Smilies the forum added | Emoji of the board's own, with their pictures (see [below](#smilies)) |
| Conversations | Conversations, with what each member had not read yet and the folders they were in |
| Status updates | Profile posts; the replies to them stay behind |
| Bans that have not ended | The same |
| Members who could not post, or only with approval | Their posts wait for approval, until the same time |
| Warnings | Warnings without points, in the member's history |
| Open reports of posts (4 and 5) | Open reports |
| Titles by number of posts | Titles by number of posts. Since version 4.5 ranks go by points for much else; the report lists them |
| Names nobody may take, blocked e-mail addresses | Reserved names; blocked domains |
| Followed topics and forums | Watched threads and forums, by e-mail for those who wanted a daily or weekly summary |
| Featured topics | Featured threads |
| Saved actions of the moderators | Macros, where the board knows each of their steps; the report names the others |

**What this rests on.** Invision's code is not public, and nothing of it was used. What its
tables hold is known from other projects' public tools ([WoltLab's
exporter](https://github.com/WoltLab/com.woltlab.wcf.exporter), [MyBB's merge
system](https://github.com/mybb/merge-system), [Nitro
Porter](https://github.com/prosembler/nitro-porter)) and, where those say nothing, from
general knowledge of Invision. The import was tested with forums rebuilt from that:
versions 4.7 and 3.4, on MariaDB and SQLite. **It has not met a real Invision forum yet**,
and of version 5 it knows least. Try it on a copy first, and compare a few forums,
topics and members with the original before you open the board. Look above all at who may
start topics and who may reply: Invision keeps these two as numbers, whose order differs
between version 3 and the later ones.

**Administrators and moderators.** Whoever could do everything is an administrator here, and
a moderator of everything a moderator. Others had only some of these powers, or had them in
some forums. They have none here, and the report names them; give them, or a group of
theirs, the permissions they need.

**Clubs** become groups: open ones are open here, closed ones take requests, and private ones
are private. Public and read-only clubs are joined by invitation. The forums of closed and
private clubs are for their members only, whatever else the forum says of them. Pages,
events and pictures of a club stay behind, and so do clubs that waited for approval.

**What the board cannot ask for** stays closed until an administrator opens it, and the
report names it: forums behind a password (groups that needed none keep their access), and
forums only members with enough posts could see or write in.

**Permissions of single members.** IP.Board 3 could give a member other permissions than
those of their groups. They are in a group with the name of these permissions here, and
not in their former ones. Where a forum of version 4 let single members do more than
others, the report names the forum.

**Passwords.** The hashes of version 4 and 5 and those of IP.Board 3 are checked on the first
sign-in, and then replaced with the board's own. Whoever had not signed in since the forum
moved from IP.Board 3 to version 4 keeps their password as well.

**Formatting.** Texts are HTML since version 3.4, and BBCode with HTML before. Quotes lead to
the post they quote, mentions stay mentions, and embedded videos and links from other sites
become the address of what they showed.

**Files at a storage service** (Amazon S3 and others like it) come along only if you copy
them into `uploads/` below `--path` first. The report says so if the forum had one.

**Not carried over:** what other applications hold (Gallery, Blogs, Downloads, Calendar, Pages
and Commerce, which the report counts), badges, announcements, replies to status updates,
reactions to other things than posts, votes against posts, answers and questions, reports of
IP.Board 3, and drafts.

## What is carried over from vBulletin

The import reads vBulletin 3.6 to 4.2 and vBulletin 5, which keeps forums, threads and
messages in another way than those before it. It sees by itself which one it has. Where
they differ, the table says so.

| vBulletin | Inferno Forum |
| --- | --- |
| Members | Members, with registration date, last visit, language, time zone, custom title, signature, website, avatar (their own, or one of the forum's), whether they show online, take private messages, and who may write on their profile. Members who had not confirmed their e-mail address must confirm it here; those waiting for an administrator await approval here too |
| Profile fields | Profile fields; those called "Location" and "Biography" become these parts of the profile. Fields only the team saw are for the team. Messenger names (ICQ, AIM and the like) are left out |
| Birthdays, as far as members showed the date | Birthdays |
| Members somebody ignores; since version 5 those somebody follows | The same. Contacts and friends stay behind |
| Who invited whom (referrals) | The same |
| Administrators and super moderators nothing was kept from | Administrators and moderators (see below) |
| "Unregistered" and "Registered Users" | Guests and registered members |
| Other groups | Groups of the same name with their members, in the board's colour closest to theirs. Public ones are open, or on request where they had leaders; leaders and requests come along |
| Categories, forums and links | The same, in the same tree, with whether they are closed, need a prefix, count posts, and how their threads are sorted |
| Who may see a forum, read, start threads and reply, and whether that waits for approval | Per group, as it was there |
| Threads | Threads, with views, sticky and closed state, prefix and tags. What a moved thread had left behind leads to it |
| Threads that were to appear later (version 5) | Scheduled threads |
| Posts, and the comments of version 5 | Posts with their author, time and IP address, when and by whom they were last edited, and what they said before each edit, where the forum kept that |
| Threads and posts that await approval, or were deleted | Awaiting approval, or deleted, with who did it, when and why |
| Files of posts, and of messages in version 5 | Attachments with their download counts, shown where the text placed them; from the database, or from the directories `--path` holds |
| Polls | Polls with their votes and closing time |
| Private messages | Conversations (see below), with what each member had not read yet and, up to version 4, the folders they were in |
| Visitor messages (up to version 4) | Profile posts, where everybody could see them |
| Announcements that have not ended (up to version 4) | Closed threads at the top of their forums |
| Thanks, of the extension "Post Thank You" | The board's like |
| Smilies the forum added | Emoji of the board's own, with their pictures (see [below](#smilies)) |
| Bans that have not ended | The same |
| Infractions and warnings | Warnings without points, in the member's history |
| Notes about members | Notes about members |
| Titles by number of posts | The same |
| Names nobody may take, banned e-mail domains | Reserved names; blocked domains |
| Subscribed threads and forums | Watched threads and forums, by e-mail for those who wanted that |

**What this rests on.** vBulletin's code is not public, and nothing of it was used. What
its tables hold is known from public tools for moving forums: [vBulletin's own import
system](https://github.com/internetbrands/vbimpex), [WoltLab's
exporter](https://github.com/WoltLab/com.woltlab.wcf.exporter), [Discourse's
scripts](https://github.com/discourse/discourse/tree/main/script), [MyBB's merge
system](https://github.com/mybb/merge-system) and [Nitro
Porter](https://github.com/prosembler/nitro-porter), and, where those say nothing, from
general knowledge of vBulletin. The import was tested with forums rebuilt from that:
versions 3.8, 4.2 and 5.7, on MariaDB and SQLite. **It has not met a real vBulletin
forum yet.** Try it on a copy first, and compare a few forums, threads and members with
the original before you open the board. What versions 5 and 6 added late, such as marked
answers, these tools do not describe; it stays behind.

**Administrators and moderators.** Whoever could change settings, forums, threads,
members and permissions, and all else any administrator there could, is an administrator
here; so is whoever `includes/config.php` names as a super administrator. Super
moderators who could edit, delete, close, approve, see IP addresses and ban everywhere
are moderators. Others had only some of these powers, or had them in single forums. They
have none here, and the report names them; give them, or a group of theirs, the
permissions they need.

**What stays closed** until an administrator opens it: forums behind a password, which
the board cannot ask for, and forums that were switched off or left out of the list of
forums. The report names them. It also names groups that could reply only in threads of
their own where they saw all, which the board does not tell apart (they cannot reply
there), and members with access of their own to single forums ("access masks"), which
stays behind.

**Private messages.** Up to version 4 every message stood alone. Those between the same
people about the same thing (their subject without "Re:") become one conversation. Whoever
got a blind copy is in a conversation with its writer, which the others do not see here
either. Members who had deleted all of their copies are not in it, and what everybody had
deleted stays behind.

**Profiles.** Members could show parts of their profile only to other members or to
their contacts. What only some could see stays behind, with the visitor messages on such
profiles, and so do the messages of members who had switched them off.

**Old letters.** Many old forums told the database that all they wrote was Western
European, whatever it was: read as it says, a Russian name looks like "Ìèðà". The import
compares the forum's own language setting with its texts, reads them as what they are,
and says so in the report. Look at a few names and posts afterwards.

**Passwords.** The hashes of all these versions are checked on the first sign-in, and then
replaced with the board's own. Members whose hash is of another kind choose a new password
with "Forgot your password?"; the report says how many.

**Formatting.** vBulletin's BBCode becomes Markdown (see [Formatting](#formatting)): quotes
with a link to the quoted post, mentions, files in the text, videos, and links to threads
and posts by their number. Codes administrators had added keep their text. Posts that could
be HTML are read as HTML, without scripts or styles.

**Not carried over:** reputation and the likes of version 5 (not everybody could see who
had given them), blogs, articles, albums, social groups, the calendar, and reports to the
team; the report counts these. Drafts and what extensions had added stay behind as well.

## What is carried over from WoltLab

The import reads WoltLab Suite Forum and Burning Board, which came before it: versions 2,
3 and 4. It sees by itself which one it has, and the report says so. Where they differ,
the table says so; "Suite" is WoltLab Suite Forum 5 and later.

| WoltLab | Inferno Forum |
| --- | --- |
| Members | Members, with registration date, last visit, language, time zone, title, signature, avatar, whether they show online, take messages, and who may write on their profile. Members who had not confirmed their e-mail address must confirm it here; those waiting for an administrator await approval here too |
| Profile fields | Profile fields, with their choices and who saw them; "About me", location, website and birthday become these parts of the profile, as far as everybody saw them. Messengers and networks that are gone (ICQ, Skype and the like) are left out |
| Former names, for as long as the forum showed them (since version 4) | Former names |
| Members somebody ignores; since version 4 those somebody follows | The same. The friends of version 3 stay behind |
| Administrators and moderators nothing was kept from (since version 3) | Administrators and moderators (see below) |
| "Everyone", "Guests" and "Registered users" | Guests and registered members |
| Other groups | Groups of the same name with their members, in the board's colour closest to theirs: open, on request, or by invitation where only their leaders let somebody in. Leaders come along |
| Categories, forums and links | The same, in the same tree, with whether they are closed, need a label, count posts, and how their threads are sorted |
| Who may see a forum, read, start threads and reply, and whether that waits for approval | Per group, as it was there (see below). In private forums, and where rights did the same before version 5.1, members see only their own threads |
| Threads | Threads, with views, sticky and closed state, and tags. What a moved thread had left behind leads to it |
| Labels, and the prefixes of versions 2 and 3 | The first is the thread's prefix, in the same forums; further labels are tags |
| Threads marked as done | A prefix with the forum's word for it, or a tag where the thread has a label |
| Forums with best answers | Forums for questions, with their solutions |
| Forms for new threads (Suite) | Thread fields of the same forums, with what threads answered |
| Threads that were to appear later (since version 4.1) | Scheduled threads |
| Announcements | Threads at the top of their forum, announced in the others |
| Posts | Posts with their author, time and IP address, by whom and when they were last edited, and what they said before each edit (since version 4.1). A title of their own stands above the text |
| Threads and posts that await approval, or were deleted | Awaiting approval, or deleted, with who did it, when and why |
| Files of posts and messages | Attachments with their download counts, shown where the text placed them |
| Polls | A thread has one here: that of its first post, else the first in a reply. The report counts the others |
| Reactions, and the likes before them | The board's reactions, where it has the emoji; "Thanks" is a like. Dislikes stay behind |
| Conversations, and the private messages of versions 2 and 3 | Conversations (see below), with what each member had not read yet, and their labels as folders |
| Comments on profiles, the guest book of version 3 | Profile posts, where everybody could see them |
| Bans that have not ended | The same |
| Warnings (since version 4) | Warnings without points, in the member's history |
| Comments of the administrators on a member (since version 3) | Notes about members |
| Reports nobody had dealt with (since version 4) | Open reports |
| Ranks by number of posts (version 2) | Titles by number of posts |
| Names and addresses nobody may register with | Reserved names; blocked domains |
| Pages, the legal notice and the privacy policy (Suite) | Pages in the footer; those not everybody could read are not published |
| Watched threads and forums; ignored forums (since version 5.5) | The same |
| Connected accounts of GitHub and Google (since version 4) | Connected accounts (see [Signing in with other services](#signing-in-with-other-services)) |
| Smilies the forum added | Emoji of the board's own, with their pictures (see [below](#smilies)) |

**What this rests on.** WoltLab's forum is not free software, and nothing of it was
used. Much around it is public, though, by WoltLab itself: [the
core](https://github.com/WoltLab/WCF) all its applications stand on, which holds
members, groups, files, labels, polls and reactions,
[conversations](https://github.com/WoltLab/com.woltlab.wcf.conversation), and [the tool
it moves forums with](https://github.com/WoltLab/com.woltlab.wcf.exporter), its own old
ones among them. Others are [MyBB's merge system](https://github.com/mybb/merge-system)
and [vBulletin's import system](https://github.com/internetbrands/vbimpex). Where all of
these say nothing, such as on what groups may in version 2, it rests on general
knowledge. The import was tested with forums rebuilt from that, versions 2, 3.1, 4.1 and
6.2, on MariaDB and SQLite, and with the core's real tables of each version since
Burning Board 4.0. **It has not met a real forum yet.** Try it on a copy first, and
compare a few forums, threads and members with the original before you open the board.

**Which tables.** The number in the prefix is that of the installation: `wcf1_` for the
first. The forum's own tables (`wbb1_…`, in version 3 `wbb1_1_…`) are found by it. Those
of version 3 often stay in the database when a forum moves on; the import reads the
newest, and the older with `--prefix=wbb1_1_`. Version 2 has one prefix for all, mostly
`bb1_`.

**Permissions.** What a forum, or one it is in, says of a group counts there more than
what the group may in general. A yes to one of somebody's groups is enough, but as soon
as a forum says something of one of them, what the others may in general counts no more
([WoltLab on this, in
German](https://www.woltlab.com/community/thread/313335-beitragsinhalte-ungewollt-mittels-google-suchmaschine-sichtbar/)).
The import works this out for every combination of groups members were in, so nobody can
do more than before (see [Permissions](#permissions)). Rights that single members had in
a forum stay behind, and the report names them. So do moderators of single forums.

**Administrators and moderators.** Whoever had the administration and could reach every
group is an administrator here, as WoltLab itself sees it. Whoever could edit, delete,
close, pin, move and approve in all forums is a moderator. Others had only some of these
powers and have none here; give them, or a group of theirs, the permissions they need.
In version 2 nobody outside knows for certain which rights make an administrator, so
nobody is one here. The report names all of them.

**What stays closed** until an administrator opens it: forums that were left out of the
list of forums, and those behind a password (version 2). The report names them.

**Conversations.** Here everybody reads all of a conversation and sees who takes part.
Whoever had joined later and read only what came after, had left, or could not be seen
by the others, has a closed one of their own with what they could read; its files stay
in the one the others share. In versions 2 and 3 every message stood alone: in version 3
it is one conversation with its answers, in version 2 with those between the same people
about the same thing. Whoever got a blind copy has it alone. Messages never sent stay
behind.

**Profiles.** Members could show their profile only to other members, or to those they
follow. What only some could see stays behind, with the comments on such profiles.

**Passwords.** The hashes of all versions are checked on the first sign-in, and then
replaced with the board's own: bcrypt, the salted SHA-1 of version 3 in each of the ways
administrators could choose, and version 2's MD5 and SHA-1. So are most of those WoltLab
had taken over from another forum before. Members whose hash is of another kind choose a
new password with "Forgot your password?"; the report says how many.

**Polls of version 2** kept how many had voted for each answer, but not who. The numbers
stand behind the answers, and the poll is closed.

**Not carried over:** replies to comments on profiles, ranks by points, trophies, what
members were suspended from, requests to join a group, stars for threads, articles and
notices, and the gallery, blog, filebase and calendar. The report counts these. Drafts,
and what others' extensions had added, stay behind as well.

## What is carried over from FluxBB and PunBB

FluxBB came from PunBB, and their tables are nearly the same, so one import reads both.
Both are lean on purpose. What PunBB's makers offered as extensions comes along: private
messages (pun_pm), polls (pun_poll), files (pun_attachment) and tags (pun_tags). From
Visman's FluxBB, its private messages do.

| FluxBB, PunBB | Inferno Forum |
| --- | --- |
| Members | Members, with registration date, last visit, language, time zone, title, signature, website, location and avatar. Members who had not confirmed their e-mail address must confirm it here. |
| Real name; Facebook, X and LinkedIn (PunBB) | Profile fields, when somebody used them. Those of services that are gone (ICQ, MSN and the like) are left out |
| Notes administrators had made about a member | Notes for the team |
| Members who wanted no messages from somebody (Visman's FluxBB) | Ignored members |
| Administrators, guests, and the group new members come into | Administrators, guests and registered members |
| Other groups | Groups of the same name with their members. Moderators had powers in the forums they were assigned to alone; the report names those, so you can give them again |
| Categories, forums and redirect forums | Categories, forums and link forums, in the same order, with their order of topics |
| Who may read a forum, start topics and reply | The same, per group |
| Topics | Threads, with views, sticky and closed state; one that was moved leads to where it is |
| Tags (pun_tags) | Tags |
| Posts | Posts with their author, time, IP address, and when, and by whom, they were last edited |
| Files (pun_attachment) | Attachments, listed below their post |
| Polls (pun_poll) | Polls with their options, votes, closing time, whether votes could be changed and whether results showed before voting |
| Private messages (pun_pm) | Conversations: messages between the same two members under the same subject are one. Drafts are left out |
| Private messages of Visman's FluxBB | Conversations; who had deleted one has left it |
| Bans of members that have not ended | Bans with their message and end |
| Bans of e-mail domains | Blocked domains. An address of one person cannot be blocked here |
| Reports nobody had marked as read | Open reports |
| Ranks | Titles by number of messages (Administration, Groups) |
| Subscriptions | Watched threads and forums, with e-mails, which both had always sent |
| The forum's rules | A page, linked in the footer |

**Passwords.** FluxBB kept SHA-1 hashes without a salt, PunBB with one; both, and what PHP
hashed for later versions, are checked on the first sign-in and then replaced with the
board's own hash.

**Links by number** (`[topic=12]`, `[post]34[/post]`) become links to the old addresses,
which lead on.

**Not carried over:** styles, other extensions and modifications and their data (the
report counts polls of FluxBB's modifications), words to censor, bans of IP addresses,
promotions from group to group by number of posts (the report names the groups), and the
announcement below the header.

## What is carried over from bbPress

bbPress is a plugin of WordPress: its forums, topics and replies are entries of a
website among many others, and its members are the website's. The import reads only what
belongs to the forum; pages, articles and the shop stay where they are.

| bbPress | Inferno Forum |
| --- | --- |
| Accounts that took part in the forum | Members, with registration date, when they were last there, language, website, "About me" (WordPress's biographical info), avatar and, from GD bbPress Tools, signature |
| Accounts that never had to do with the forum, such as customers of the website's shop | Stay behind; the report counts them |
| Keymasters, moderators, participants | Administrators, moderators, registered members |
| Spectators | The group "Spectators", which reads but writes nowhere |
| Blocked members, and spammers of whom something is still there | Bans |
| Categories and forums | Categories and forums, in the same tree and order; closed forums, and those below them, stay closed for new posts |
| Public, private and hidden forums | Everybody reads them, only members, or only the team |
| Topics | Threads, with sticky and closed state and their tags. Topics that were in no forum are in one named "Topics without a forum" |
| Topics sticky in all forums | Announced in every forum |
| Topics to be published later | Scheduled threads |
| Replies | Posts with their author, time, IP address, and when, and by whom, they were last edited. Guests' keep the name they gave, but not their e-mail address. Replies to replies are in the order of time, like all posts here |
| Pending topics and replies, and those in the trash | Awaiting approval; deleted. Replies that went to the trash with their topic come back with it |
| Earlier versions of topics and replies | Earlier versions, for the author and the team |
| Files attached to topics and replies (GD bbPress Attachments), and images from the website's own library | Attachments, shown where the text had them |
| Subscriptions to topics, forums and (bbPress 2.7) tags | Watched threads, forums and tags, with the e-mails bbPress had sent |
| Favourites | Bookmarks of the thread's first post |
| Likes of WP ULike | Likes |
| BuddyPress's groups | Groups: public ones are open, private ones take requests, hidden ones are private; with their description, their leaders (administrators and moderators), requests and invitations |
| Forums of BuddyPress's groups | Forums: that of a public group is read by everybody and written in by its members, all others are for the group and the team |
| BuddyPress's profile fields | Profile fields |
| BuddyPress's messages | Conversations, with what each member had not read yet, had deleted or marked with a star |
| What members wrote on their own profile in BuddyPress, for everybody to see | Profile posts |
| Whom members follow (BuddyPress Follow), and by whose invitation they came | The same |
| Groups of the plugin Private Groups, and which forums they open | Groups of the same name with their members, and the same rights |
| Reserved names and blocked e-mail domains of a network of websites | The same |

**What the import rests on.** WordPress, bbPress and BuddyPress are open source, and the
import was written after their code (bbPress 2.5 to 2.7). Its tests rebuild a website
from that, on MariaDB and SQLite. It has not met a real one yet, so try it on a copy
first.

**Names and passwords.** Members are here under the name the forum showed, which may
differ from the one they signed in to WordPress with. They sign in with it, or with
their e-mail address; the report says how many this concerns. Somebody whom WordPress
showed under an e-mail address gets the part before the "@". WordPress's hashes of all
its versions are checked on the first sign-in and then replaced with the board's own
hash. So are those bbPress still kept from a phpBB, MyBB, SMF, vBulletin, XenForo,
Invision, FluxBB or PunBB forum it had taken over itself.

**What was private stays private.** Private replies and topics (of the plugins Private
Replies and GD bbPress Toolbox), and topics with a password or the status "private", are
deleted here, so only the team sees them; the report counts them. The team can restore
each one, and then everybody reads it. Answers in BuddyPress's profile fields keep who
saw them: everybody, members, or the team, for "only friends" and "only me" as well. An
answer whose author showed it to fewer people than the field usually does stays behind,
as a field has one audience here. If the community was for members only, so are the
fields.

**Forums that other plugins close.** Members, Groups, Ultimate Member, Paid Memberships
Pro and similar plugins let only some people into a forum, each in a way of its own.
Where the import sees that one did, or that a forum had a password, only the team sees
that forum here. The report names those forums, and any plugin at work that might have
closed one unseen: look through who may see what **before** you open the board.

**Formatting.** Texts are HTML, and become the board's Markdown with their quotes,
lists, code, links and images. Mentions (`@jane`) become mentions, and WordPress's
smilies emoji. The BBCode of plugins (GD bbPress Tools, bbPress2 BBCode) counts where
such a plugin was in use. Without `--path`, images stay links to the website.

**A network of websites** (WordPress Multisite) shares its accounts. Give the prefix of
the website with the forums, such as `--prefix=wp_2_`; the import finds the accounts
beside it.

**Your website goes on.** Give the board an address of its own, such as
`forum.example.com`, and have the website send the forum's old addresses there (see [Old
addresses](#old-addresses)). Then deactivate bbPress. For nginx, with bbPress's usual
addresses:

```nginx
location ^~ /forums/ { return 301 https://forum.example.com$request_uri; }
```

If BuddyPress goes as well, do the same for `/members/` and `/groups/`.

**Not carried over:** posts marked as spam (the report counts them), drafts, the
website's own pages, comments and menus, friendships and what members wrote below
others' profile posts in BuddyPress (counted), accounts at other services, who moderated
a single forum (the report names them), and the data of other plugins, such as polls or
topic prefixes.

## What is carried over from wpForo

wpForo is a plugin of WordPress as well, with tables of its own. As with bbPress, the
import reads what belongs to the forum, and leaves the rest of the website alone.

| wpForo | Inferno Forum |
| --- | --- |
| Accounts that opened the forum at least once while signed in, or wrote something | Members, with registration date, when they were last there, language, time zone, title, location, website, "About me", signature and avatar |
| Accounts that never did, such as customers of the website's shop: wpForo has a profile for each of them, too | Stay behind; the report counts them |
| Usergroups | "Registered" are registered members, "Guest" guests, and "Admin" and "Moderator" administrators and moderators, if they could do all of that. All others, "Customer" among them, are groups of the same name and colour, with their members |
| WordPress's administrators | Administrators: they could do everything in the forum, whatever their usergroup |
| Banned members, and those marked as spammers of whom something is still there | Bans |
| Registrations that wait for the team, and members who never confirmed their address but wrote something | The same |
| Several boards | A category for each, with its forums below. Boards in different languages are [for readers of that language](TRANSLATING.md#forums-in-one-language) |
| Categories and forums | Categories and forums, in the same tree and order |
| What each usergroup may in a forum (its "access") | The same for reading, starting topics and replying, and whether what a group writes waits for approval |
| Forums in the Q&A layout | Forums for questions. Of several answers marked as the best, the one with the most votes is the solution |
| Ticket forums (wpForo 3) | Forums where members see only their own threads, and the team all |
| Topics | Threads, with sticky and closed state, views, tags, and the prefix of the add-on Topic Prefix |
| Replies, answers and comments | Posts with their author, time, and when, and by whom, they were last edited; all in the order of time. Guests' keep the name they gave, but not their e-mail address |
| Unapproved topics and replies | Awaiting approval |
| Files attached to posts, also with the add-on Advanced Attachments, and images from the website's library | Attachments, shown where the text had them |
| Likes and other reactions | Reactions; votes for an answer count as votes for it. Dislikes and votes against a post stay behind, and the report counts them |
| Subscriptions to topics, forums and everything | Watched threads and forums, with e-mails: for new topics alone, or for every post |
| Bookmarks, and whom members follow | The same |
| Occupation, and accounts at Facebook, YouTube and other networks | Profile fields, if anybody filled them in |
| BuddyPress's messages, profile fields, invitations, and what members wrote on their own profile | As from [bbPress](#what-is-carried-over-from-bbpress). Its groups stay behind |
| Reserved names and blocked e-mail domains of a network of websites | The same |

**What the import rests on.** wpForo is open source, and the import was written after
its code (1.5, 1.8, 2.2 and 3.2). Its tests rebuild a website from that, on MariaDB and
SQLite, with one board and with several, and as wpForo 1 kept it. It has not met a real
one yet, so try it on a copy first.

**Add-ons that are for sale** keep things in tables nobody outside describes: polls,
private messages, and what administrators added to profiles and topics with *User Custom
Fields* and *Topic Custom Fields*. The import does not guess what they mean. It leaves
them behind, and the report names the tables and fields it found. If you need them,
please [open an issue](https://github.com/rWin-exe/inferno-forum/issues) with the names
of the tables and their columns, but without what is in them.

**What was private stays private.** Private topics are deleted here, so only the team
sees them; the report counts them, and the team can restore each one, which shows it to
everybody. Those in ticket forums stay as they are, for their author and the team. What
guests could not see of profiles, such as the website with wpForo's usual settings,
becomes a profile field for members, unless guests cannot open profiles here either.
What members did not see of each other stays behind, and so do avatars, titles and
signatures that some readers did not see.

**Teams.** Administrators here can do everything, and moderators moderate every forum
they see. So "Admin" and "Moderator" become these only if they could do all of it:
"Moderator" needs the right to moderate, and wpForo's rights to edit, delete, move,
close, pin and approve, and to see private topics, in each forum it sees. Otherwise it
becomes an ordinary group, and the report says so. It also names other groups that could
moderate something.

**What a forum here cannot say:** reading topics without their replies, and replying
only to one's own topics. Groups that could do just that may do less here; the report
names them with their forums.

**Names, passwords, networks of websites and plugins that close pages** are treated as
described for [bbPress](#what-is-carried-over-from-bbpress).

**Formatting.** Texts are HTML, and become the board's Markdown, with wpForo's quotes
(with their author and a link to the quoted post) and spoilers. Mentions (`@jane`)
become mentions, and WordPress's smilies emoji.

**Your website goes on.** Give the board an address of its own, such as
`forum.example.com`, and have the website send the forum's old addresses there (see [Old
addresses](#old-addresses)). For nginx, with wpForo's usual addresses:

```nginx
location ^~ /community/ { return 301 https://forum.example.com$request_uri; }
location ^~ /participant/ { return 301 https://forum.example.com$request_uri; }
```

**Not carried over:** drafts, points and the levels and badges that follow from them,
what wpForo's AI features stored, subscriptions of guests by e-mail (counted), and
topics marked as solved without a best answer (counted; the topics come along as they
are).

## For all of them

### Members

- Names stay as they were unless the board already has the same or a confusingly similar
  name; then a number is added ("Admin 2"), and the report says so. Groups whose name the
  board already uses get a number too ("Moderators (2)").
- Two members with the same e-mail address (the old software may have allowed that)
  stay two members; the second gets a placeholder address until an administrator sets
  one. The same happens to members without a valid address.
- Posts of deleted members and guests keep the name shown with them.
- Birthdays come along only from MyBB, XenForo, Invision, vBulletin and WoltLab, and
  only of members who let others see the date. The other forums may have shown them to
  fewer people, or not at all; their members add them again if they want to. A date in a
  profile field of BuddyPress stays one.
- **Hidden profiles** stay empty. Where members had let only some see their profile
  (Discourse, XenForo, vBulletin, WoltLab), what it said stays behind, and so do the
  posts on it, since here everybody who may open profiles sees them all. The report
  counts them. Profiles XenForo showed to members only come along if guests cannot open
  profiles here: if you want that, take "View member profiles" from guests before the
  import. What stood beside posts, and what only the team saw, comes along.
- **Profile fields** the old forum had added keep their name, type and options, whether an
  answer is required, whether they show beside posts, and who may see them: everyone,
  members or the team. Several choices at once become text. Members see everything in
  their own profile here, so fields that only the team saw (SMF, Vanilla) are left out, and
  the report names them. An answer its field cannot hold here, such as an option that no
  longer exists, is counted in the report.
- **Ignored members** stay ignored, except members of the team, whom nobody can ignore
  here. Lists of friends stay behind: here a member follows somebody to hear of their
  threads, which is more than a friend was there. ("Follow" in NodeBB, XenForo,
  Invision, WoltLab and wpForo means the same, and comes along.)

### Warnings, notes and reports

- **Warnings** become part of the member's history, without points and without effects.
  Every forum counts them on a scale of its own, and points that came along could hold
  back a member's posts or ban them the moment the import is over. The team's note to a
  warning says what it had counted there. Members see their warnings here as well.
- **Notes about members** stay with the team.
- **Open reports** wait for the team under "Reports"; those somebody had dealt with stay
  behind.
- **Names nobody could register with** are reserved here as they are written. Where the
  old forum had a wildcard ("admin*"), the report lists the entry, so you can add the
  names it stood for.

### Signing in with other services

GitHub, Discord and Google give a person the same number at every site, so members of
Discourse, Flarum, NodeBB, phpBB, XenForo, Invision and WoltLab who signed in with them
can go on doing so. The import adds each service it finds under **Admin control panel →
Sign-in providers**, switched off and marked "Not set up yet". It works once you enter a
client: register one for the board as the page describes, or add the board's redirect
address to the old forum's client and use that one. For Google, keep the issuer address
as it is; changing it removes the connections.

- Accounts at other services (Facebook, X, Apple and others) are not carried over; the
  report counts them, as it does all of those members connected in WordPress. phpBB's
  extensions store such accounts in ways of their own, so from phpBB only Google comes
  over, which phpBB itself supports.
- Each member keeps one account per service, and it must be one no other member has. The
  report counts those left out.
- An account that the board had before the import, such as yours, gets no connections. The
  import finds it by its e-mail address, which the old forum may never have checked, and a
  stranger's account there must not open yours. Connect it under **Password & security**.

### Permissions

Who may see, read, start threads and reply comes along for each forum, and so does
whether threads and replies wait for approval there. Groups that become one group here (all
members' groups become "Registered") may do what any of them could, and wait only if all
of them did. Administrators always keep access, and guests read only: what they write is
posted once they have signed up. Moderation and all other permissions start from the
board's defaults: check them under **Admin control panel → Forums** after the import.

**Nobody may do more than before.** Everybody with an account is a registered member here,
which not every forum software says of everyone: somebody whose only group there was
"Read-only" would so get the rights of all members. Such a group therefore refuses, in each
forum, what its members could not do and registered members can. It does so with
[*Never*](PERMISSIONS.md#allow-revoke-and-never), which holds whatever other groups they are
in and in the forums below, too. To give somebody more, take them out of the group. The
report names these groups with their forums. It also says where some of a group's members
could do more by another group (most of them decide), and in which forums below.

### Formatting

Posts become the board's Markdown, so they can be edited like any other post. NodeBB's
and Discourse's posts are Markdown already (see
[NodeBB](#what-is-carried-over-from-nodebb) and
[Discourse](#what-is-carried-over-from-discourse)); the rest of this section is about
the BBCode of phpBB, MyBB, SMF, XenForo, vBulletin, Burning Board, FluxBB and PunBB,
Flarum's formatting (see [Flarum](#what-is-carried-over-from-flarum) for its mentions
and files), the formats of Vanilla (see [Vanilla](#what-is-carried-over-from-vanilla)),
and the HTML of [Invision](#what-is-carried-over-from-invision-community), [WoltLab
Suite](#what-is-carried-over-from-woltlab),
[bbPress](#what-is-carried-over-from-bbpress) and
[wpForo](#what-is-carried-over-from-wpforo).

- Bold, italics, strike-through, links, e-mail addresses, images (with their description),
  quotes (with the author and a link to the quoted post), code, lists, spoilers, tables, headings,
  horizontal rules and YouTube or Vimeo videos keep their meaning; videos of other
  services become links.
- Attachments placed in the text stay where they were. Below the post, every attachment
  is listed, as for posts written here.
- Smilies become emoji (see [below](#smilies)). Posts that turned smilies off keep
  their codes as text.
- MyBB's and SMF's `/me` becomes the author's name in italics.
- SMF's mentions (`[member=7]Lena[/member]`) become mentions here (`@Lena`), and its
  `[time]` the date and time in UTC.
- What Markdown has no words for (underline, colours, font sizes, alignment) and BBCodes
  of extensions, MyCodes of plugins or tags of SMF's modifications keep their text
  without the formatting.
- Text that only looked like formatting (`*stars*`, `[b]` in a code block) stays text.

Unread markers are not imported: everything counts as read at the time of the import.

### Smilies

The smilies phpBB, MyBB, SMF, XenForo, vBulletin and WoltLab come with, and the emoji
the board knows by the same name (`:beer:`), become emoji. So do the other codes of the
same picture: where `:o` and `:gasp:` showed the same face, both are 😮.

What the old forum had added itself comes over as [emoji of the board's
own](../README.md#features), with its picture, its description and its order, when
`--path` points to the old forum's directory. An emoji is named after its code
(`:party_parrot:`), or after its file where the code is no name (`(y)`); messages are
written with that name, so members can go on using it and administrators can change it
like any other. From Discourse, the community's custom emoji come over with their names
and groups.

- PNG, WebP, GIF, JPEG and AVIF files up to 1 MB can become emoji, animated GIFs up to
  256 KB and 128 pixels; the report counts pictures that are missing or cannot be used
  (SVG drawings among them). Their codes stay in the messages as text, and turn into
  the emoji once an administrator adds one of that name.
- From SMF, the smileys of the default set come over, when the forum used smileys of its
  own ("Enable customized smileys"). MyBB's and SMF's codes count where those forums
  showed a picture: names between colons anywhere, others (`:P`, `(y)`) on their own.
- From XenForo, smilies with a picture of their own come over. Those that share one large
  picture (a "sprite") have none to bring along; their codes stay in the messages as text.
- NodeBB's custom emoji come over with their other names. Emoji of Flarum's extensions and
  Vanilla's sets of smilies do not come over as pictures. The usual smilies in Vanilla's
  posts become emoji, except in those written in Markdown, where they stay as they were
  typed.

## Groups members can join

Groups come over with the way members got into them, in the terms of
[this board](PERMISSIONS.md#groups-members-can-join): open, on request, by invitation or
private. Who led a group (its leaders, moderators or owners) leads it here, and requests
and invitations nobody had answered are still open; the report counts them. Each member
finds them under *Groups*.

- **Groups that had rights of the team** in the old forum (moderating, or its admin
  area) are filled by administrators only, and nobody leads them, however it was before.
  Such rights are not carried over, but you will probably give them again, and then
  nobody should get into the group by asking a leader. phpBB's report names them; for
  MyBB and SMF they are the groups the report names with such rights.
- **Groups that only some could see** are private: their members see the group and each
  other, nobody else does. The report names those of Discourse that only their owners or
  the staff could see, since here their members see them as well.
- **What a group may do** is not part of this: check its permissions before you leave an
  open group open. Whoever joins it may read whatever the group may.

## Old addresses

Links to the old board keep working: the board answers the old addresses with a
permanent redirect (301) to the same thread, post, forum, member or attachment. Search
engines move their entries over in time.

| phpBB | MyBB | SMF | Leads to |
| --- | --- | --- | --- |
| `viewtopic.php?t=12` (also with `f=` and `start=`) | `showthread.php?tid=12` (also with `page=` or `action=`), `thread-12.html`, `thread-12-page-2.html`, `thread-12-lastpost.html` | `index.php?topic=12.0` (also `topic=12.15`, `topic=12.new`, `;all`) | The thread |
| `viewtopic.php?p=34` | `showthread.php?pid=34`, `thread-12-post-34.html`, `post-34.html` | `index.php?topic=12.msg34`, `index.php?msg=34` | The post |
| `viewforum.php?f=5` | `forumdisplay.php?fid=5`, `forum-5.html`, `forum-5-page-2.html` | `index.php?board=5.0` | The forum |
| `memberlist.php?mode=viewprofile&u=7` | `member.php?action=profile&uid=7`, `user-7.html` | `index.php?action=profile;u=7` | The member's profile |
| `memberlist.php?mode=group&g=8` | | `index.php?action=groups;sa=members;group=8` | The group's page, for those who may see it |
| `download/file.php?id=9` | `attachment.php?aid=9` | `index.php?action=dlattach;topic=12.0;attach=9` | The attachment |
| `index.php` | `index.php` | `index.php` (and its other actions) | The forum index |

NodeBB's addresses lead to the same places: `/topic/12/its-title` (also with the number
of a post in it after the title) to the thread, `/post/34` to the post,
`/category/5/its-name` to the forum, `/user/jane-doe` (also its pages, such as
`/user/jane-doe/posts`) and `/uid/7` to the member's profile, and `/groups/its-name` to
the group. Links from elsewhere to files NodeBB served (`/assets/uploads/…`) are not
redirected.

Flarum's addresses lead to the same places too: `/d/12-its-title` and `/d/12` to the
thread, `/d/12-its-title/5` to its fifth post, `/u/jane_doe` (also its pages, such as
`/u/jane_doe/discussions`) to the member's profile, and `/t/its-slug` to the forum of a
primary tag or to the board's tag. Files (`/assets/files/…`) are not redirected.

Discourse's addresses lead to the same places as well: `/t/its-title/12` and `/t/12` to
the thread, `/t/its-title/12/5` and `/t/12/5` to its fifth post (to the thread, when that
post did not come over), `/p/34` to the post, `/u/jane` and `/users/jane` (also their
pages, such as `/u/jane/activity`) to the member's profile, `/c/its-name/5` and
`/c/parent/its-name/5` (and, from before Discourse 2.4, `/c/its-name` and
`/c/parent/its-name`, also with a list such as `/l/latest` after them) to the forum,
`/tag/its-name` to the board's tag, and `/g/its-name` to the group. Discourse's permalinks keep leading where they led,
when their address ends in `.php` or `.html` (so the old forum's `viewtopic.php?t=12`
from before Discourse keeps working too). Files (`/uploads/…`) are not redirected.

FluxBB's and PunBB's addresses do, too: `viewtopic.php?id=12`, `viewtopic.php?pid=34`,
`viewforum.php?id=5` and `profile.php?id=7`, and PunBB's short ones, `/topic/12/its-title/`,
`/post/34/`, `/forum/5/its-name/` and `/user/7/`.

Vanilla's addresses lead to the same places too: `/discussion/12/its-title` (also with the
number of a page) to the thread, `/discussion/comment/34` to the post, `/categories/its-name`
to the forum, `/profile/9/jane`, `/profile/jane` and a member's other pages (such as
`/profile/comments/9/jane`) to the member's profile, and `/discussions/tagged/its-name` to the
board's tag. Forums without readable addresses used `index.php?p=/discussion/12`, which works
as well. The address of a discussion that was moved leads to where it went, and other lists of
discussions to what is new here. Files (`/uploads/…`) are not redirected.

XenForo's addresses do as well: `/threads/its-title.12/` (also with a page) leads to the
thread, `/threads/its-title.12/post-34` and `/posts/34/` to the post, `/forums/its-name.5/`,
`/categories/its-name.4/` and `/link-forums/its-name.6/` to the forum, `/members/jane.7/` to
the member's profile, `/attachments/tent-jpg.9/` to the attachment and `/tags/its-name/` to
the board's tag; servers that rewrote no addresses had `index.php?threads/its-title.12/`.
`/threads/12` and `/posts/34` are addresses of this board as well. With a slash at the end,
as XenForo wrote them, they mean XenForo's numbers, and without one the board's.

Invision's addresses lead to the same places too: `/topic/12-its-title/` (also with a page)
to the thread, the same with `?do=findComment&comment=34` to the post, `/forum/5-its-name/`
to the forum, `/profile/9-jane/` to the member's profile, `/clubs/3-its-name/` to the group,
`/tags/its-name/` to the board's tag, and the address of a file
(`…/interface/file/attachment.php?id=7`) to the attachment. Servers that rewrote no
addresses had `index.php?/topic/12-its-title/`. IP.Board 3's work as well:
`index.php?showtopic=12`, `index.php?showtopic=12&view=findpost&p=34`,
`index.php?showforum=5`, `index.php?showuser=9` and `/user/9-jane/`. Files
(`/uploads/…`) are not redirected.

vBulletin's addresses do, too, in each of the ways it could write them:
`showthread.php?t=12`, `showthread.php?12-Its-title`, `showthread.php/12-Its-title` and
`/threads/12-Its-title` (also with a page) lead to the thread, the same with `p=34` and
`showpost.php?p=34` to the post, `forumdisplay.php?f=5` and `/forums/5-Its-name` to the
forum, `member.php?u=7` and `/members/7-Jane` to the member's profile,
`attachment.php?attachmentid=9` to the attachment, `announcement.php?a=3` to the
announcement, and `archive/index.php/t-12.html` from its archive to the thread. In
version 5 the address of a thread begins with those of its forums
(`/forum/main-forum/its-forum/12-its-title`); it leads to the thread, also where it was
moved from, and that of a forum to the forum. `/node/12`, `/member/7-jane` and
`/filedata/fetch?id=9` work as well. Addresses that extensions such as vBSEO had made
are not known to the import.

WoltLab's addresses lead to the same places, in the terms of each version. Suite's are
`/thread/12-its-title/` for the thread (also with a page), the same with `?postID=34`
for the post, `/board/5-its-name/` for the forum, `/user/7-jane/` for the member's
profile, `/attachment/9-tent-jpg/` for the attachment and `/tagged/3-its-name/` for the
board's tag; servers that rewrote no addresses had them behind `index.php?`, and version
4 of Burning Board behind `index.php/` (`index.php/Thread/12-its-title/`). Version 3
wrote `index.php?page=Thread&threadID=12` or `/board5-its-name/12-its-title/`, and
version 2 `thread.php?threadid=12`, `thread.php?postid=34`, `board.php?boardid=5`,
`profile.php?userid=7` and, in its archive, `archive/12/thread.html`. If the
administrators had given Suite's pages other names (`/thema/12-its-title/`), its old web
server must send these there.

bbPress's addresses hold names instead of numbers, and administrators could choose every
part of them; the import notes each as it was. So `/forums/topic/its-title/` (also with
a page) leads to the thread, `/forums/forum/its-name/` and
`/forums/forum/parent/its-name/` to the forum, `/forums/reply/34/` to the post,
`/forums/users/jane/` to the member's profile and `/forums/topic-tag/its-name/` to the
board's tag. BuddyPress's do as well: `/members/jane/` (also its other pages),
`/groups/its-name/`, and in it `/groups/its-name/forum/` and
`/groups/its-name/forum/topic/its-title/`. If the board has an address of its own, the
website's web server must send these there. Links to one reply (`…/its-title/#post-34`)
lead to the thread, because browsers keep what follows the `#` to themselves. A website
without readable addresses had `/?topic=its-title`, which is not redirected, nor are its
files (`/wp-content/uploads/…`).

wpForo's addresses hold names as well, and the import notes each as it was, whatever the
board's address was called. `/community/its-forum/its-title/` (also with a page) leads
to the thread, `/community/its-forum/` to the forum, `/community/postid/34/` to the post
and `/community/topicid/12/` to the thread; each board has numbers of its own.
`/participant/jane/` (also its other pages) leads to the member's profile, as wpForo 1's
`/community/profile/jane/` does. The address of a topic that no longer exists leads to
its forum. Files (`/wp-content/uploads/…`) are not redirected.

MyBB's archive addresses (`archive/index.php?thread-12.html` and
`archive/index.php/thread-12.html`) lead to the thread, forum or member as well, and the
address of a thread MyBB had moved, with a redirect left behind, leads to the thread
itself. So do SMF's addresses without a query (`index.php/topic,12.0.html`,
`index.php/board,5.0.html`) and the notices SMF 2.1 left where a topic was moved from.

- The old board may have lived in a directory: `/forum/viewtopic.php?t=12` works too, as
  long as the new board answers requests for that path (install it at the same address,
  or point the old address to it).
- Only what the visitor may see is redirected to. Hidden forums, deleted threads and
  addresses that never existed are "not found" alike, so old addresses reveal nothing.
- The nginx configuration in `deploy/nginx.conf` passes addresses ending in `.php` to
  the front controller, which runs no other PHP file. If your configuration answers them
  with 404 (as earlier versions of that file did), change it as shown there.

## How long it takes

Measured with generated boards of 2,000 members, 5,000 topics, 100,000 posts (each with
formatting, a smiley and a link, every third with a quote), 333 image attachments and
1,000 private conversations, on 4 cores of an Intel Xeon at 2.1 GHz:

| Old forum | Board on SQLite | Board on MariaDB 10.11 | Board on PostgreSQL 16 |
| --- | --- | --- | --- |
| phpBB 3.3 | 25 s (import 17 s, counters, permissions and search index 8 s) | 58 s (36 s, 22 s) | 66 s (39 s, 28 s) |
| MyBB 1.8 | 23 s (15 s, 8 s) | 57 s (34 s, 23 s) | 66 s (38 s, 29 s) |
| SMF 2.1 | 24 s (16 s, 7 s) | 57 s (34 s, 22 s) | 64 s (37 s, 27 s) |
| NodeBB 4 (MongoDB export) | 22 s (15 s, 8 s) | 58 s (34 s, 24 s) | 65 s (37 s, 28 s) |
| Flarum 1.8 | 25 s (18 s, 7 s) | 61 s (39 s, 21 s) | 67 s (41 s, 25 s) |
| Discourse, with 100,000 likes as well | 28 s (19 s, 8 s) | 82 s (55 s, 27 s) | 99 s (64 s, 34 s) |

These are single runs; repeated runs varied by a few seconds. Converting and rendering
the posts is most of the import itself, and the search index most of the rest. For
NodeBB, the import includes copying the 68 MB export (119,000 documents) into SQLite,
which took about a second. Flarum's private discussions (of fof/byobu) stand in for the
private conversations, and its files of fof/upload for the attachments; for Discourse,
its personal messages and uploads. The Discourse forum also had 100,000 likes, which
took most of the extra time (on PostgreSQL 13 s to carry over and 9 s to count), and
the import notes every post's number for the old addresses. Reading Discourse's data
straight from PostgreSQL took as long as reading a SQLite copy (27 s into a board on
SQLite). The command needed 17 to 29 MB of memory, since it reads and writes in
batches. Real boards with long posts or many attachments take longer: images are
re-encoded, like uploads.

Vanilla was measured later, when the same machine was slower, side by side with MyBB: a
forum of the same size, its posts in five of Vanilla's formats, took 44 s into a board
on SQLite, and MyBB's 39 s. XenForo came next, again beside MyBB: 38 s for a forum of
the same size, with 24 MB of memory, and 47 s for MyBB's. The next two are WordPress's.
bbPress: 5,000 topics with 100,000 posts by 5,000 members, read straight from MariaDB
among 47,500 other entries of the website, took 46 s, with 34 MB of memory; a wpForo
forum of the same size, with 25,000 likes and votes, took 36 s, with 32 MB. An Invision
4 forum of the same size, with 25,000 likes, took 41 s from MariaDB, with 30 MB, and one
of vBulletin 4 with as many thanks 35 s, with 32 MB (version 5: 33 s, with 35 MB).
WoltLab Suite's, with as many reactions, took 40 s, with 40 MB, and Burning Board 3's 31
s.

## After the import

1. Read the report the command printed and fix what it lists.
2. Check the forum permissions, the group names and the board settings, and set up the
   sign-in providers it added.
3. Look at a few threads with quotes, code and attachments.
4. Point the old address to the new board, and open it.
