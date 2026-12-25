# Permissions

What a visitor may do on a board is decided by their **groups**. Each group has a value
for every permission, once for the whole board and, for forum permissions, again for
single forums and categories where it should differ. A few rules on top of that handle
bans, accounts that are not yet active, locked threads and staff who have not yet set up
two-step verification.

This guide explains how the board decides, lists every permission and ends with
recipes for common set-ups.

## Groups

Every member has a **primary group** and any number of **secondary groups**. The
primary group gives their title and the colour of their name; for permissions, all
their groups count together.

Four groups come with the board and cannot be deleted:

| Group | Who is in it |
| --- | --- |
| **Guests** | Visitors who are not signed in. Members who are banned, or whose account waits for its e-mail address to be confirmed or for approval by the team, also browse with the Guests group's permissions. |
| **Registered** | The primary group of every new member. |
| **Moderators** | Staff who moderate. |
| **Administrators** | Its members are *full administrators* (see below). The group always keeps *Access the Admin control panel* and *Manage groups and permissions*, so nobody can lock every administrator out. |

Groups that administrators add work the same way. Next to permissions, a group has
settings of its own under **Groups & permissions → (group)**:

- **Staff group:** its members are listed on the staff page with a badge and cannot be
  ignored. Nobody can ban, warn or delete them, put them on a reply ban or clean them
  out with the spam cleaner; take them out of their staff groups first. Only those who
  may manage members open their case file.
- **Upload space per member:** members get the most space any of their groups gives,
  and a group without a limit lifts it.
- **Name for mentions** and **Who may alert the group**, for `@moderators` and the like.
- **Titles from the title ladder**, for members without a title of their own.
- **Seeing and joining**, with its **leaders**: see the next section.

### Groups members can join

Under **Groups & permissions → (group) → Seeing and joining**, administrators choose who
sees a group and how members get into it. *Groups*, linked in the footer once the board
has a group that is not private, lists those a visitor can see, for everyone who may
*View member profiles*. Profiles link to the groups a member is in.

| Setting | Who sees the group and its members | How members get in |
| --- | --- | --- |
| **Only administrators decide** (the default) | It has no page; its name shows on its members' profiles. | An administrator adds them. |
| **Private** | Its members, leaders and whom they invited, and administrators who manage members or groups. Nobody else sees it, on profiles neither. | A leader invites them. |
| **By invitation** | Everyone | A leader invites them. |
| **On request** | Everyone | They ask, with a note if they like, and a leader decides. A leader can invite them, too. |
| **Open** | Everyone | They join at once. |

- **Leaders** decide about requests, invite members and remove them. They get no other
  rights by it and need not be in the group themselves. They cannot remove each other,
  and only administrators make someone a leader; a leader can stop leading at any time.
  While a group has no leader, whoever may *Manage members* hears of its requests. They
  can do what leaders do in every group.
- **No group with staff rights** can be joined or led, nor one of the board's own four:
  neither a staff group nor a group that holds any moderation or administration
  permission, board-wide or in a forum. The board checks this at every step, so a group
  that is given such a permission later stops taking members at once, and its leaders
  can do nothing until it is taken away again.
- **Such memberships are additional ones.** They add the group's permissions to those of
  the member's other groups and leave the primary group alone. Members leave whenever
  they like, except a group that is their primary one.
- **Nobody is pestered.** A member who was declined can ask again after 7 days, one who
  was removed can join or ask again after 30, unless a leader invites them sooner. Who
  refused an invitation can be invited again after 30 days.
- What leaders decide is in the moderation log, with the reason they gave; the member
  reads that reason, too. Making someone a leader is in the administration log.

Give an open group only permissions that every member of the board may have: anyone
can join it.

## Allow, Revoke and Never

Each permission is set per group to one of these values:

| Value | Board-wide | In a forum or category |
| --- | --- | --- |
| **Allow** | Grants the permission. | Grants it here and in the forums below. |
| **Not set** / **Inherit** | Not granted, unless another group grants it. | Takes the value from the parent forum, or else the group's board-wide value. |
| **Revoke** | (Board-wide, the same as Not set.) | Takes this group's grant away here and below. Another of the member's groups can still grant it. |
| **Never** | Denies it to every member of the group, whatever their other groups say. | The same, here and in every forum below: no forum further down can give it back. |

**Revoke** is the value to use in almost every case. **Never** is absolute: as every
member, staff included, is usually in the Registered group, *Never* on Registered
also takes the permission from moderators and administrators. An
[import](IMPORT.md#permissions) uses it for groups that could do less in the old forum
than its registered members.

In a forum's editor, each permission shows under its name what *Inherit* gives the
group there: *allowed*, *not allowed*, or *never* when a Never above cannot be undone.

## How the board decides

**Board-wide permissions** (such as *Use search* or *Ban members*): each of the member's
groups contributes its board-wide value. If any group says **Never**, the permission
is denied; otherwise, if any group says **Allow**, it is granted; otherwise it is denied.

**Forum permissions** (such as *Reply to threads* or *Edit any post*) are worked out for
each forum separately:

1. For each of the member's groups, the board starts with the group's board-wide value
   (forum permissions set on the group's page are the defaults for every forum) and
   walks down from the category to the forum. At each level, the group's own value
   for that forum replaces what came from above: **Allow** grants, **Revoke** clears,
   and a **Never** from above stays, whatever comes below.
2. The groups are then combined as above: Never beats Allow beats nothing.
3. A forum inside a category or forum that the member may not view (*View forum*)
   gives them no permissions at all, whatever its own values are.

**Rules on top of permissions:**

- **Guests cannot post**, react, vote or report, even where their group allows it:
  writing needs an account.
- **Banned members** and **accounts that are not active yet** browse with the Guests
  group's permissions. A ban that ends gives the member their groups' permissions back.
- **Two-step verification for staff:** when **Settings → Require two-step verification
  for staff** is on, members whose groups grant any forum moderation, board moderation
  or administration permission keep only their other permissions until they set up an
  authenticator app. A passkey alone does not count.
- **The board while it is closed** (**Maintenance**) can be used by members with
  *Access the Admin control panel* or *Use the board while it is closed*, and by staff
  whose rights wait for two-step verification, so that they can set it up. Signing
  in always works.
- **Forums that do not allow new posts** (*Allow new posts in this forum* off) accept
  threads and replies only from members who may *Lock and unlock threads* there.
- **Locked threads** accept replies only from members who may *Lock and unlock
  threads* in their forum. Authors can no longer edit or delete their posts in them,
  nor change their title or tags.
- **The edit time limit** (**Settings → Edit time limit**) applies to editing and
  deleting one's own posts. *Edit any post* and *Delete and restore any post* are not
  limited by it.
- **Reply bans** keep one member out of one thread, whatever their permissions.
- **Scheduled thread changes** need the permission for the change itself (*Lock and
  unlock threads*, *Stick and unstick threads* or *Move threads*) when they are planned,
  and again when they are carried out; a change its moderator may no longer make is
  skipped.
- **API keys** act with their owner's permissions, narrowed by the key's scopes (see
  [API.md](API.md)).

### When content needs approval

*Post without approval* lets a member's threads and replies appear at once, skipping
every rule below. Without it, a new thread or reply still appears at once, unless:

- the forum has *New threads require approval* or *New replies require approval*,
- the member has written fewer messages than **Settings → Moderate first posts of new
  members** asks for,
- the member has fewer than five messages and the post has more links than
  **Settings → Link limit for new members** allows,
- a warning step holds the member's posts (see below),
- or the post contains a word the word filter holds.

An edit cannot wait for approval, so it is refused instead where a new post would be
held: an edit with a filtered word, and an edit by a member with fewer than five
messages that gives their visible post more links to other sites than the link limit
allows, unless the post already had that many.

The author sees what they wrote, marked as waiting. So do moderators with *View content
awaiting approval* or *Approve content* in the forum. Those with *Approve content* who
can also read the forum's threads, including those of others, decide on it: in the
thread, or in the moderation area under **Approval queue**, which lists everything that
waits in their forums, the longest wait first, with the reason. Rejecting deletes the
thread or post; a reason can be given, and the author is told unless the moderator
chooses not to.

### Who can register, and invitations

**Settings → Who can register** has three answers: *Everyone*, *Only people with an
invitation*, or *Nobody*. An invitation is a link that whoever made it passes on: in a
message, on paper, as a QR code. The board writes to nobody and stores no address of
someone who has not joined.

| | A member's invitation | A link of the board |
| --- | --- | --- |
| Who makes it | Members whose group may *Invite people to the board*, under **Account settings → Invitations** | Administrators who may *Manage members*, under **Invitations** in the Admin control panel |
| For how many people | Up to 50, within **Settings → People a member may invite** (5 within 30 days at first); whoever may *Manage members* is exempt from that limit | Any number, or as many as you say |
| How long it works | 1 to 30 days | 7 days to a year, or until it is withdrawn |
| What it can do besides | | Add new members to a group, and skip the team's approval |

- **Places come back** when an invitation is withdrawn or ends unused, and when an
  account made with it is deleted because its e-mail address was never confirmed.
- **A member's invitations rest** while the member is banned or their group may not
  invite people, and work again after that.
- **No link adds anyone to a group with staff rights.** The board checks that again
  when someone joins, as it does for [joinable groups](#groups-members-can-join).
- **Everything else still applies** to people with an invitation: confirming the e-mail
  address, the registration check, blocked e-mail domains and addresses, and the terms.
  With *Nobody*, invitations do not work either.
- **Who brought whom:** members see whom they invited and hear when someone joins. The
  team sees by whose invitation, or through which link, someone came, next to
  registrations to approve and on the case file. Administrators see the invitations of
  members with their words, but not their links, and can withdraw them.

### Writing before registering

With **Settings → Write first, register after** on, which it is at first, guests can write
before they have an account. They find a reply box under a thread, and the form for a new
thread in a forum, where all of this is true:

- They can see the thread or forum as guests.
- A new member could write there, that is, someone in the *Registered* group with the
  board's permissions for that forum.
- They can sign up: anyone while *Everyone* can register, otherwise only people who
  opened a valid invitation.

Once they have signed up or logged in, the board posts the text under their name, with
**their own** permissions at that moment and every rule for posts: the word filter, the
forum's rules, bans, and approval where new members' posts need it. If the account still
has to confirm its e-mail address or wait for the team, the text waits with it, and
moderators see it next to the registration. A text that cannot be posted goes back to its
author with the reason, under **Written before signing in**.

A guest cannot add files, polls or a time to publish; those need an account. Members whose
session has ended keep what they send in the same way, also while nobody can register.

### Approving new members

With **Settings → Approve new members manually** on, a new account waits for the team
before it becomes a member, and meanwhile browses with the Guests group's permissions.
Where e-mail addresses must be confirmed, the account joins the queue once its address
is confirmed. Applicants can leave the team a note when they sign up, also when they
sign up through a sign-in provider.

Moderators with *Approve registrations* decide in the moderation area, under
**Registrations to approve**. They see the note, how and when the account was created,
and the domain of its e-mail address; those who manage members see the whole address,
and those who may see IP addresses in every forum also see the addresses the account
used and other accounts on them. Approving makes the account a member. Rejecting deletes
it, so that its name and address are free again; the moderation log keeps the decision,
but like any deleted account, not the name or the reason. The applicant gets an e-mail
either way, with the reason if one was given. Administrators can also approve an account
by setting its state to Valid under **Members**, which e-mails the applicant too.

### Blocking addresses from registering

The spam cleaner can keep new accounts from the IP addresses a spam account used in the
last 30 days, for a number of days the moderator chooses. Addresses that established
members use too are left out, since they are probably a shared connection: staff, members
with at least 5 messages, and accounts older than 30 days, unless they are banned. Other
new accounts on the same addresses are listed for those who may see IP addresses. The
server's own address is never blocked. An IPv6 address blocks its /64 network, which one
connection usually has. A block only stops new accounts, through the form and through
sign-in providers alike: members on a blocked address still sign in and post.

Those with *Ban members* see the blocks in force under **Moderation → Registration
blocks**, with the account they came from, the reason and when they end, and lift them
early. The addresses themselves, and the form to block one by hand, are only for those
who may see IP addresses in every forum. Blocks end by themselves after at most a year,
and no longer than **Settings → Keep IP addresses for (days)** allows.

## Where to set them

- **Groups & permissions → (group) → Permissions** sets a group's board-wide values,
  including the defaults of every forum permission.
- **Forums → (forum or category) → Permissions** sets the values of every group for that
  forum, and through *Inherit*, for the forums below it.

Saving recompiles every combination of groups at once; members get the new
permissions with their next page, and pages cached for guests are renewed. Every change
is recorded in the administration log with the values before and after.

## Finding out why

**Groups & permissions → Explain permissions** (also linked beside every permission
grid) answers "why can't she reply here?" for a member, a group or guests, board-wide or
in one forum:

- The answer comes first: allowed or not, and in a sentence why (which groups allow it,
  which group set *Never*, which forum above cannot be viewed, or that no group allows it).
- A table follows each group from the board-wide value down through every forum on the
  way, showing its own entry at each level and the value it passes down.
- For a member, what else holds them back is listed too: a ban or an account that waits for
  confirmation or approval (both mean the rights of guests), staff rights that wait for
  two-step verification, posts held by a warning or as a newcomer's, and reply bans.
- Without a single permission it lists all of them for that forum or board-wide, each with
  its answer and a link to the explanation.

The explanation follows the same rules as the compiled permissions; a test compares the
two for many random forum trees, groups and entries.

To see the result rather than read it, **Look at the board as … see it** (on the
explanation of a group or of guests) shows every page with that group's permissions, after
confirming who you are. A bar on every page says so and ends it. While looking, nothing can
be sent, and every page is made inside a database transaction that is rolled back, so that
not even what a page view writes (read markers, view counts, who is online) stays. As
guests, you see the board without your account; as a group, the pages still show your own
account (your avatar, alerts and conversations, and notices or profile fields meant for the
team), while forums, threads and actions follow the group. Starting is recorded in the
administration log, and looking ends by itself once your own account may no longer manage
groups.

## The permissions

The **Default** column says which groups the installer grants each permission to:
G = Guests, R = Registered, M = Moderators. Administrators have every permission.

### General

| Permission | Default | Notes |
| --- | --- | --- |
| View the board | G R M | Without it, guests are asked to sign in and members are turned away. Signing in, registering, account recovery, the terms and the privacy policy stay open, and members keep their privacy page to download their data or delete the account. Taking it from Guests makes the board members-only, and feeds, the sitemap and search engines then see nothing. |
| View member profiles | G R M | |
| View the member list | G R M | |
| View who's online | G R M | Also who is reading a thread or forum. |
| Use search | G R M | |
| Edit own profile | R M | |
| Upload an avatar | R M | |
| Set a custom title | M | |
| Use a signature | R M | |
| Report content | R M | |
| Bypass the flood interval | M | |
| Use the board while it is closed | M | |
| Change own username | R M | As often as **Settings** allows. |
| Write profile posts | R M | Members can still turn profile posts off on their own profile. |
| Create API keys for one's own account | M | Under **Account settings → API keys**, see the [API guide](API.md#keys). Keys a member made stop working while their groups lack this permission. |
| Invite people to the board | M | Under **Account settings → Invitations**, see [above](#who-can-register-and-invitations). The invitations a member made rest while their groups lack this permission. |

### Conversations

| Permission | Default | Notes |
| --- | --- | --- |
| Start conversations | R M | |
| Reply to conversations | R M | |
| Attach files in conversations | R M | Counts towards the member's upload space like files in posts. |

### Forum content

These can be set board-wide (as defaults) and per forum.

| Permission | Default | Notes |
| --- | --- | --- |
| View forum | G R M | The forum appears in lists and can be opened. Forums inside it need it too. |
| Read threads | G R M | Without it, the forum's threads are not listed or opened: a forum visitors know about but must join to read. |
| Read other members' threads | G R M | Without it, members see only the threads they started, as in a forum for applications or support requests, while the team, with it, sees all. Such forums stay out of lists across forums (What's new, tags, search, profiles, feeds) for those members; their own threads there are found in the forum itself and through alerts. |
| Post new threads | R M | |
| Reply to threads | R M | |
| React to posts | R M | |
| Vote answers helpful | R M | In question threads. |
| Vote for suggestions | R M | In suggestion forums, not for one's own. Who voted is shown to nobody. |
| Edit own posts | R M | Within the edit time limit, not in locked threads. |
| Delete own posts | R M | Within the edit time limit, not in locked threads. |
| Delete own threads | R M | Deleting a thread's first post deletes the thread. |
| Edit own thread titles | R M | Not in locked threads. |
| Upload attachments | R M | Within the member's upload space. |
| View attachments | G R M | |
| Post without approval | M | See [When content needs approval](#when-content-needs-approval). Also exempts from the word filter. |
| Create polls | R M | |
| Vote in polls | R M | |
| Tag their own threads | R M | Up to the number of tags **Settings** allows. |
| Schedule new threads for later | M | |

### Forum moderation

These can be set board-wide and per forum, so a group can moderate only some forums.

| Permission | Default | Notes |
| --- | --- | --- |
| View deleted content | M | |
| View content awaiting approval | M | In the thread and the forum's list. Authors always see their own. |
| Approve content | M | Also opens the approval queue. See [When content needs approval](#when-content-needs-approval). |
| Lock and unlock threads | M | Also: posting in locked threads and in forums closed to new posts. |
| Stick and unstick threads | M | Also announcing a thread in other forums: in those where they have it too, and in every forum only with it in every forum. |
| Feature threads | M | Featured threads show above the forum list, under Featured and in its feed, for those who may read them. Given wherever *Stick and unstick threads* was when it came in. |
| Sink threads | M | Lists place a sunk thread by when it was started, and new replies no longer bring it back to the top. Given wherever *Stick and unstick threads* was when it came in. |
| Move threads | M | Needed in the thread's forum; the destination only has to be one the moderator can view. |
| Edit any post | M | Also any thread title. |
| Delete and restore any post | M | Restoring needs *View deleted content* too. |
| Permanently delete content | (A) | Cannot be undone; only administrators have it by default. |
| View IP addresses | M | |
| Change the tags of any thread | M | |
| Stop members from replying to a thread | M | Reply bans. |
| Set the status of suggestions | M | *Planned*, *Done*, *Declined* and so on, with a note, and marking duplicates. Everyone involved is notified. |

### Board moderation

| Permission | Default | Notes |
| --- | --- | --- |
| Handle reports | M | Reports about posts, private messages, profile posts and members. |
| Ban members | M | Also the spam cleaner, the member case file and the [registration blocks](#blocking-addresses-from-registering). |
| Warn members | M | Also withdrawing warnings, lifting the holds they led to, and the member case file. The reasons and steps to choose from are set up under **Warnings** with *Change board settings*. |
| Tidy up member profiles | M | Remove a member's avatar, signature, text about them, custom title, location, website or what they entered in a custom profile field, from a report or the case file. The profile of a team member is for administrators (*Manage members*). |
| View the moderator log | M | |
| Moderate profile posts | M | Authors and profile owners can always delete. |
| Approve registrations | M | See [Approving new members](#approving-new-members). Also the staff e-mails about waiting registrations. |
| Handle contact messages | (A) | Read what guests and members send through the contact form, reply by e-mail, add notes for the team, hand a message on, close and delete. Also the staff e-mails about new messages. |

A member's earlier usernames are shown to the member, and to those who may warn or ban
members or manage members.

### Administration

| Permission | Default | Opens |
| --- | --- | --- |
| Access the Admin control panel | (A) | The Admin control panel itself; every page in it needs its own permission too. |
| Manage forums | (A) | Forums and categories, thread prefixes, tags, moderation macros, the saved replies the team shares, and batch changes to threads. |
| Manage members | (A) | Members, profile fields, trophies, batch changes to members (never to the team), deciding in place of the leaders of a group; IP addresses and members who hide their status in *Who's online*. |
| Manage groups and permissions | (A) | Groups, how members get into them and who leads them, the permissions of groups and forums, promotions. |
| Change board settings | (A) | Settings, appearance, notices, terms and privacy policy, maintenance, reactions. |
| View admin logs | (A) | The administration log. |
| Run maintenance tools | (A) | Rebuilding counters, the search index, the permission cache and the caches. |

Each of the first four also covers translating what it lets one change, under
*Translations* (see [Translating](TRANSLATING.md#names-administrators-give)).

## Full administrators

Administration permissions can be handed out one by one, for example *Manage forums*
to a group of forum managers. So that such a right cannot be turned into every other
one, some things are left to **full administrators**, the members of the
Administrators group. They concern *staff groups*: the Administrators group, groups
marked as staff, and groups that hold any moderation or administration permission,
board-wide or in a forum.

- giving members a staff group,
- editing or deleting a staff group, or marking a group as staff,
- granting or changing moderation and administration permissions, board-wide or in a
  forum, and any permission of a staff group,
- managing the accounts of staff members (password, e-mail, groups, two-step
  verification, bans), and turning off anyone's two-step verification,
- **System status**, **Extensions**, **Webhooks**, the **API keys** of all members
  and **Sign-in providers**.

Nobody takes their own way back in by a slip: a change to one's own groups, or to the
permissions of a group one is in, that would take away *Access the Admin control panel*
or the right being used is refused. Should a board end up without an administrator
anyway, `bin/inferno admin:grant <username>` on the server makes a member a full
administrator again (see [Deployment](DEPLOYMENT.md#12-account-recovery)).

Moving a thread takes *Move threads* in the forum it leaves **and** in the forum it goes
to; seeing the target forum is not enough. Merging threads and moving posts work the same
way.

## Recipes

**Members-only board:** in **Groups & permissions → Guests → Permissions**, set *View the
board* to Not set. Guests then see the sign-in page. Registration stays open: under
**Settings → Who can register**, choose *Only people with an invitation*, or *Nobody*.

**Staff-only forum:** in the forum's permissions, set *View forum* to **Revoke** for
Guests and for Registered. Moderators and Administrators keep it through their own
groups. Do not use *Never* on Registered here: staff are members of Registered too.

**Announcements:** set *Post new threads* to **Revoke** for Registered in that forum.
Members can still reply; set *Reply to threads* to Revoke too for a forum that only the
team writes in. The installer sets up its "Announcements" forum like this.

**A forum for one group** ("Supporters"): create the group, add the members as a
secondary group, and in the forum's permissions set *View forum* to **Revoke** for
Guests and Registered and to **Allow** for Supporters. To let members ask for access
themselves, set the group's *Seeing and joining* to **On request** and name a leader who
decides.

**Readable by members, visible to guests:** in the forum's permissions, set *Read
threads* to **Revoke** for Guests. The forum stays listed; guests who open it are told
that they do not see its threads, with a link to sign in.

**Moderators for some forums:** create a group ("Support team") without any moderation
permissions on its own page. In the permissions of each forum they look after, set the
forum moderation permissions to **Allow** for that group. Add *Handle reports* on the
group's page if they should handle reports, and add the members as a secondary group.

**Forum managers:** a group with *Access the Admin control panel* and *Manage forums*.
They arrange forums, prefixes and tags. Setting a forum's permissions needs *Manage
groups and permissions* as well.

**Hold everything a member writes:** under **Warnings** in the Admin control panel, add
a step that holds new posts for approval at some number of active warning points, and
warn the member with enough points to reach it. A step that holds posts while the points
stay that high ends when the warnings expire or are withdrawn; one for some days ends
then, and one until lifted ends when a moderator lifts it on the member's case file.
A step never shortens a hold or a ban the member already has. (Setting *Post without
approval* to Never does not hold posts: it only stops a group from skipping the
approval rules.)

**Mute a member:** add them to a group ("Muted") where *Post new threads*, *Reply to
threads* and *Start conversations* are **Never**. Unlike a ban, they keep reading as
members. To keep them out of a single thread only, use a reply ban.

**Testers during maintenance:** give a group *Use the board while it is closed*; its
members can try the board before it reopens.
