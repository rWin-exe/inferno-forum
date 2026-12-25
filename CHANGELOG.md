# Changelog

All notable changes to Inferno Forum are documented in this file. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses
[Semantic Versioning](https://semver.org/).

## [0.1.0] - Unreleased

The first version. Nothing has been released yet, so this lists what it will contain. What
comes next is in the [roadmap](docs/ROADMAP.md).

### Added

#### Forums and threads

- **Forums:** categories, forums, sub-forums and link nodes; sticky and locked threads;
  sorting and pagination; per-thread and per-forum unread tracking; watched threads with
  alerts and optional e-mail; live new-reply updates; a "What's new" feed.
- **Thread prefixes:** labels such as "Question" or "Guide", defined in the Admin control
  panel and offered per forum, optionally required for new threads. Colours come from a
  palette that stays readable in both themes. Forum lists can be filtered by prefix; the
  author or a moderator can change a thread's prefix, and moving a thread drops a prefix
  the new forum does not offer.
- **Question threads:** forums can make questions optional or the only kind of thread.
  The author or a moderator marks the reply that solves a question; the solution is
  shown under the title, lists mark solved questions, forums can list unsolved ones, and
  the answer's author gets an alert. Members' profiles and posts show how many solutions
  they have given (answers to one's own questions do not count). Moderators change the
  kind of a thread, also to a suggestion or an article and back, and nothing is lost by
  it.
- **Helpful votes:** in question threads members mark replies as helpful (not the
  question, not their own replies). Who voted stays private; replies show how many
  members found them helpful, and **Most helpful first** orders the replies by votes
  with the question on top. The permission *Vote answers helpful* decides who may. At
  most 60 votes per member per 10 minutes.
- **Community experts:** members whose answers in a forum's question threads were often
  accepted or voted helpful become its experts, with a badge beside their posts there,
  a card on the forum page and a line on their profile. Administrators set the number
  of solutions needed, how many helpful votes count as one solution and the time window
  (**Settings → Questions and experts**; 0 turns experts off). Answers to one's own
  questions, hidden content and banned members never count. Becoming an expert sends an
  alert that members can turn off; experts are recalculated after each solution or vote
  and once an hour, and someone who drops out and qualifies again within 90 days is not
  announced again.
- **Suggestion forums.** A forum can take suggestions instead of discussions. Members
  vote in favour, in the list or in the thread, and take their vote back whenever they
  like. There are no votes against, nobody votes for their own, and only the number is
  shown, not who voted. The list starts with what is open to votes, the most wanted
  first, and can be filtered by status or by one's own votes. The team answers with a
  status (*Planned*, *In progress*, *Done*, *Declined*) and a note if they like; the
  author, everyone who voted and everyone who watches the thread hears of it. A
  suggestion that repeats another becomes its duplicate: whoever supports it counts for
  the original too, until it is reopened. Merged suggestions unite their votes. A forum
  can limit how many suggestions a member supports at a time; a vote is free again once
  the team is done with the suggestion. Macros and batch changes set statuses as well,
  the REST API filters by status and votes, and the data download lists a member's
  votes. The permissions are *Vote for suggestions* and *Set the status of suggestions*.
- **Article forums.** A forum can take articles: longer texts to read, with a cover image,
  a teaser and their reading time. The list shows them as cards, the newest first. An
  article is read in one column with its contents at the side, and what follows it are
  its comments. The first image attached becomes the cover; on *Cover and teaser* the
  author picks another one or none, says what it shows for people who cannot see it, and
  writes a teaser of up to 300 characters. Without a teaser, lists show the first lines
  of the text. Link previews, search engines, feeds, featured threads and the REST API
  use the same cover and teaser, and whoever may not see attachments gets no cover
  anywhere. Any thread can become an article, by changing its kind, with a batch change
  or by moving it into an article forum, and nothing is lost if it changes back.
- **Thread fields.** Forums can ask for more than a title and a text: a price, a
  condition, a version, a date or an address, as text, number (with a unit), one or
  several options, date or link. Administrators define fields under *Thread fields* and
  choose the forums, whether an answer is required, whether lists show it and whether
  readers can filter by it: by an option, or by a range of numbers or days. Answers
  stand above the first post, where an option leads to the forum's other threads with
  it, and the search finds the texts among them. The author changes them on a page of
  its own; once others have read the thread, its history says what changed. Answers go
  with scheduled threads and with texts written before signing in, pass the word filter
  and extensions like any text, and stay with a thread that moves to another forum and
  back. The REST API and webhooks carry them as `fields`.
- **Polls:** a poll can be added when a thread is started or later, by its author or a
  moderator. Single or multiple choice with an optional limit, changeable votes, an
  optional end date, and results shown always, after voting or only after the end. Votes
  are anonymous. Voting works without JavaScript; with it, votes update in place. The
  permissions "Create polls" and "Vote in polls" decide who may.
- **Scheduled threads:** moderators, and groups given the right "Schedule new threads
  for later", can open *Publish later* when starting a thread and choose a date and time
  in their own time zone, up to a year ahead. The thread is checked as if it were posted
  then (title, message, prefix, tags and poll), waits on the *Scheduled threads* page in
  the account menu, and appears as its author at its time: on the next cron run, or as
  soon as someone opens its forum. Until then its author can change it, publish it at
  once or delete it, and so can members who may edit any post in its forum; what they do
  is logged. The forum tells those who manage its scheduled threads how many are
  waiting. Files uploaded with a scheduled thread wait with it, and the attachment page
  says so. A thread that cannot be published, for example because its author was banned
  or may no longer post there, stays on the list with the reason and its author is
  alerted; a new time tries again. Data exports include scheduled threads, deleting an
  account deletes them, and their IP addresses are removed after the retention period.
- **Announcements in several forums**: who may stick threads can announce a thread in
  other forums where they may stick threads too, or in every forum (also those made later)
  when they may stick threads everywhere, from a start time until an optional end. It is
  listed above the pinned threads there, marked "Announcement" with a link to its own forum,
  for readers who may read it; it ends by itself or by hand, follows the thread it is
  merged into and goes with a deleted forum. Announcing and ending it are in the moderation
  log. The phpBB importer turns global announcements into announcements in every forum,
  ending with phpBB's time limit (stickies past their limit arrive as ordinary threads);
  the Discourse importer does the same for topics pinned globally, until `pinned_until`.
- **Featured threads**: the team features threads it wants readers to find, with an
  excerpt of its own or the start of the first post. The newest show above the forum
  list (how many is a setting; 0 hides the block), all of them under Featured, newest
  first, and in an Atom feed of their own; the thread is marked, its author gets an
  alert they can turn off, and the thread's history and the moderation log record it.
  Readers see only featured threads they may read. The permission is "Feature threads".
  Merging carries the feature to the thread that goes on.
- **Forum rules and templates for new threads**: each forum can have rules in Markdown,
  shown above its threads (folded once accepted) and where members write there. A forum
  can ask members to accept them before their first message, and again after a change
  its administrators call substantial; corrections keep the version. Consent is kept per
  forum, in the member's data download and erased with the account, and the REST API
  takes it as `accept_rules`. A template fills the editor for new threads unless a draft
  is waiting. The phpBB and MyBB importers bring forum rules along, the Discourse importer
  topic templates.
- **Forums where members see only their own threads**, for applications or support
  requests: without the permission "Read other members' threads", a member sees only the
  threads they started in that forum, and the forum page says so; others' threads there
  stay out of every list (What's new, search, profiles, tags, similar threads, feeds,
  the sitemap and the REST API), cannot be opened and send them no alerts or e-mails.
  The forum list keeps its numbers but shows no latest thread from such a forum. The
  team, with the permission, sees everything. The MyBB importer carries over MyBB's "can
  only view own threads".
- **Tags:** members add up to five tags (configurable, or turned off) when they start a
  thread, with suggestions from existing tags; the author can change them while the
  thread is open, and moderators always. "PHP" and "php" are one tag. Every tag has a
  page listing its threads across forums, and the tag list sizes tags by use. Members
  follow tags and get an alert when a new thread carries one (once, and not on top of a
  forum watch); followed tags are listed with the watched content. Everything shown
  counts only threads the visitor may read, so tags used only in private forums stay
  private. Merged threads keep their tags, administrators can rename, merge and delete
  tags, and unused tags are cleaned up. The permissions are "Tag their own threads" and
  "Change the tags of any thread".
- **Replying in a new thread:** a post's action bar offers to answer it with a thread of
  its own, for tangents that deserve their own discussion. The form quotes the post, so
  its author hears of it, and keeps its own draft. Where the member may not start threads
  in that forum, as in an announcements forum, they choose one where they may. The new
  thread begins with "started this thread in reply to a post by … in …", and the original
  thread notes "replied to a post by … in a new thread" where the post was written. Both
  links show only to readers who may see the other side. The original thread stays quiet
  where the member could not have replied there, such as a locked thread or one they are
  banned from replying to, and readers who ignore the member are not told either.
- **Thread history between the posts:** locks, pins, moves, renames by moderators,
  merges, splits and posts moved in or out appear where they happened, with who and
  when; planned changes are marked. Readers see only forums and threads they may open,
  earlier titles only moderators see, and posts a reader could not see are neither
  counted nor mentioned. **Settings → Posting** can say "A moderator" instead of the
  name; moderators always see it.

#### Reading and writing

- **Posting:** a Markdown dialect with quotes, spoilers, code, tables and task lists;
  mentions, quoting and emoji shortcodes; image and file attachments with thumbnails;
  server-side preview, draft autosave, quick reply and inline editing.
- **Collecting quotes:** a button beside **Quote** adds a post to the quotes for the next
  reply. The collection stays while the member reads on across pages, and their other
  tabs of the thread see it change. A bar at the bottom of the page shows how many are
  collected and inserts them into the reply in the order the posts were written, up to
  30 at once. Posts deleted or hidden in the meantime are left out, with a note.
- **Quoting a selection:** selecting text in a post offers to quote just that, at once or
  added to the collection. The quote keeps the selection's formatting (bold, links,
  lists, code, tables, spoilers) and names the post's author; text selected inside a
  quote is credited to the post it was quoted from.
- **Edit history:** every edit keeps the version it replaces. The author and moderators
  see all versions with word-level changes marked, and can restore one (a restore is an
  edit too, so nothing is lost). Old versions can expire after a set number of days.
- **Syntax highlighting:** fenced code with a language (```` ```php ````, ```` ```js ````
  and so on) is coloured on the server for 26 languages and their usual aliases, among
  them PHP, JavaScript, TypeScript, Python, Java, C, C++, C#, Go, Rust, SQL, shell,
  PowerShell, HTML, CSS, YAML, diff and Dockerfiles. The colours stay readable in both
  themes; very large blocks stay plain. Posts are coloured the next time they are shown.
  Code blocks can be focused, so that keyboards can scroll long lines.
- **Formatting help:** a page that explains how to format messages, linked from the
  editor (in a new tab, so the draft stays open) and from the footer. Every example is
  rendered by the board's own formatter, with the sample words in the reader's language
  on both sides. Where the result depends on the board's settings, as for pictures and
  videos from other sites, the page says what this board does. It names the languages
  code is highlighted in, lists every emoji short name, the keyboard shortcuts and the
  longest message allowed, and shows mentioning groups once one can be mentioned. On
  narrow screens what one types and what one gets stand one above the other.
- **Emoji of the board's own.** Administrators add pictures under *Emoji*, several at once,
  named after their files, with a description for people who cannot see them and
  categories. Members write them as `:name:`. The name is what a message keeps, so a new,
  changed or removed emoji shows in every message at once. Animated GIFs move, except for
  people who prefer less motion.
- **An emoji picker in the editor**, with a search that knows words for all built-in emoji
  in English and German (`heart`, `Herz`), and suggestions while typing `:` and two
  letters. The help page on formatting shows the board's own emoji too.
- **The editor says how much still fits** when a message is nearly as long as the board
  allows, and how much is too much.
- **Similar threads:** while a member types the title of a new thread, up to five threads
  with similar titles from the forums they can read appear below the field, each opening
  in a new tab, and the list can be hidden. The last page of a thread lists up to five
  similar threads too, those in the same forum first. Titles must share at least half of
  their words; common English and German words do not count.
- **Thread highlights:** in threads with at least 15 replies, up to three replies that
  readers valued most (reaction score plus helpful votes, at least 3) are shown below the
  opening post on the first page, with their author and an excerpt. The accepted solution,
  hidden replies and members the reader ignores are left out.
- **New posts are marked in a thread**: posts written since the member was last there
  (not their own) carry a *New* pill and a stripe, a heading *New since your last visit*
  comes before the first of them, and *Jump to new posts* leads there, or to the page
  they are on.
- **Unread threads** have a tab of their own under *What's new*: every thread with posts
  the member has not read, newest first, without ignored forums, with *Mark everything
  read*, which comes back to the empty list.
- **Catch up:** a new tab under **What's new** shows the unread replies of all watched
  threads on one page, ten replies per thread and ten threads per page, the oldest reply
  first. Nothing counts as read until the member marks a thread, or everything shown,
  as read; marking covers exactly the replies shown, so replies that arrive meanwhile
  stay unread. Replies by ignored members are left out. The list of watched threads
  links to the page.
- **Unanswered and popular threads:** two new tabs in What's new. *Unanswered* lists the
  open threads nobody has replied to yet, newest first. *Popular* ranks the threads with
  the most replies and reactions in the last 24 hours, 7 days or 30 days, where a reply
  counts as much as two reactions, and shows how many each thread had. Both leave out
  forums the visitor may not read or ignores. The popular ranking is worked out for the
  whole board at most every 15 minutes and filtered for each visitor.
- **Best posts.** *What's new* has a page with the posts readers valued most, by reactions
  and helpful votes: of the last week, month or year, of all time, or of one calendar year,
  so that an old or imported board can look back. Each reader's list holds only what they
  may see, and nothing from forums and members they ignore.
- **Who posted?:** every thread with replies links to a list of the members who wrote in
  it, with how many messages each, the most active first. Only messages the reader may
  see are counted.
- **Who is reading:** thread pages name the members reading the same thread and count the
  guests; forum pages do the same for the forum, threads included. Members who hide
  their online status stay hidden, except from administrators who manage members, as on
  the online page. Up to 30 names are shown, then "and 12 more members".
- **Replies by whoever started the thread** carry a label; below an article it says
  *Author*.
- **Bookmarks:** members bookmark threads and posts, add private notes and find them in
  their account. Bookmarks of posts that become hidden stay listed without content.
- **Printing:** pages print without navigation, buttons and forms. A thread prints as
  its messages, each with its author and full date instead of "2 hours ago", with links
  written out and code wrapped. Printing prints the page being read.

#### Pictures, videos and files

- **Media embeds with consent:** links to YouTube videos, Vimeo videos and Spotify
  tracks, albums, playlists and podcasts on a line of their own show a card naming the
  provider. The player loads only after a click, from YouTube's no-cookie host and with
  Vimeo's do-not-track option; visitors can choose to always load a provider, a choice
  kept in their browser only. Nothing is requested from a provider before that, and the
  security policy allows frames from these hosts only. Each site can be switched off by
  itself (*Settings → Posting*), which applies to old messages at once.
- **Players from Twitch, SoundCloud and PeerTube**, next to those from YouTube, Vimeo and
  Spotify, and like them only once the reader agrees. Links to a moment in a video start
  there. PeerTube runs on many servers: administrators name those whose videos play here,
  and readers agree to each one by itself.
- **Videos on Vimeo** that only people with the link can see play as well, and links to a
  moment start there.
- **Video preview frames:** YouTube and Vimeo videos show their preview frame with a
  play sign before the reader agrees to load the player; a click on the frame loads it.
  The board fetches the frame through the image proxy, so readers' browsers still
  contact the video site only after they agree. YouTube's frame has a fixed address;
  Vimeo is asked once per video over oEmbed and the answer is kept for a week (a missing
  frame for six hours), and only frames on Vimeo's image host are used. Asking counts
  towards the visitor's image proxy limit. Frames appear only when the board serves
  images from other sites itself.
- **Cards for links.** A link on a line of its own, also right below the line that
  introduces it, becomes a card that says what it leads to. For a thread, a post, a
  forum or a member of the board, each reader sees only what they may see, and a plain
  link otherwise. Under *Settings → Posting & spam → Cards for links* the board can also
  read pages elsewhere: their title and short description, and their preview picture if
  wanted. It does so in the background, once somebody sees the link, and keeps what it
  learnt for 30 days, so readers' browsers contact nobody. Pages that ask not to be
  quoted are not, administrators can leave sites out, and the board never contacts a
  site because of a private conversation or a post that waits for approval. An address
  in angle brackets (`<https://…>`) stays a link.
- **Images from other sites through the board:** images that posts, signatures,
  conversations and the legal pages embed from other sites do not load from there in
  readers' browsers. The board fetches each image once, keeps it for a week and serves
  it from its own address, so the other site sees neither readers' IP addresses nor what
  they read. It fetches only addresses it signed when it showed the message, only from
  the public internet (checked on every redirect, without proxies), only real images up
  to 10 MB (never SVG), and each visitor can make it fetch at most 120 new images in ten
  minutes. **Settings → Posting & spam** can instead show a card that loads the image
  from its site when the reader agrees (with "always show images from this site"), or
  show images as links. Cron removes old copies; **System status** shows how many the
  board keeps.
- **Animated GIFs** in posts show their first frame with a button that plays and pauses
  them. They play at once unless the reader prefers reduced motion or saves data.
- **Files in the editor.** Editing a post shows the files in it; whoever may edit it can
  tick those to delete, which happens when they save. Files taken out of someone else's
  post are named in the moderation log. A message sent while a file is still uploading
  waits for it instead of arriving without it. Uploaded files stay with a draft, and
  with a form that comes back with an error. The preview of an edited post shows the
  files it has.
- **Large pictures are scaled down before they are uploaded.** A photo from a phone is
  uploaded in a fraction of the time and fits the size limits, also as an avatar. The
  longest side is set under *Settings → Attachments* (2,560 pixels; 0 keeps pictures as
  they are). The server scales what still arrives larger, for example without JavaScript.
  GIFs keep their size, and so do the pictures an import brings over.
- **What is too large is called too large.** Hosting packages often take smaller files
  than the board allows. Whoever sends a larger one reads that it is too large and what
  the server takes, not that the upload failed or the page expired.
- **Your files:** a page in the account lists a member's uploads with their size, date,
  number of views and the post each is in, and how much space they take in all. Files
  that are not in a post yet can be deleted there; files in posts the member can no
  longer see are listed without the post.
- **Upload space per group:** administrators give each group a number of megabytes its
  members may fill with uploads; a member gets the most space any of their groups gives,
  and a group without a limit lifts it. A new board sets no limits. An upload that does
  not fit is refused with how much is in use, and the space is checked again once the
  file is stored, so cleaned images that grow and uploads sent at the same time cannot
  overrun it. "Your files" shows the space in use, and says when it is nearly full.
  Members can take their own files out of posts they may still edit, from the same page,
  to free space; the post shows without the file and its text stays.
- **Files are streamed,** also in parts, so that long videos can be scrubbed and large
  downloads continued.

#### Members and community

- **Community:** reactions and reaction scores, member list and profiles, avatars,
  signatures, custom titles, who's online, alerts, and multi-participant private
  conversations.
- **Following members:** a button on the profile follows a member, who gets an alert. The
  new **Following** tab of What's new lists their threads, replies and profile posts of
  the last 30 days, newest first and without gaps when paging; members one ignores and
  forums one cannot read stay out. Followers hear of new threads unless they watch the
  forum already. **Account → Following** lists both directions, with "Follow back".
  Members follow up to 1,000 others.
- **Profile posts:** members write short messages on each other's profiles, with
  mentions, links and simple formatting but no images. The owner and mentioned members
  get alerts. Each member chooses who may write there: all members, members they follow
  or nobody; members they ignore never can, moderators always. Authors and owners delete
  posts, moderators also restore them, which the moderator log records with a link. Posts
  can be reported. Members whose posts still need approval, filtered words and links from
  new members are refused, since there is no queue to hold them.
- **Custom profile fields:** administrators add single-line, multi-line, web address and
  choice fields under **Members → Profile fields**, each visible to everyone, to members
  or only to the member and staff, optionally required and optionally shown beside the
  member's posts. Web addresses are normalised and must use http or https; a value that
  no longer fits a changed field (a removed option, text in a field that became a web
  address) is not shown.
- **Hiding signatures:** under **Preferences** members turn off the signatures below posts
  and private messages.
- **Ignoring members:** posts of ignored members are collapsed (one click shows them),
  they cannot start conversations with the member, and their activity causes no alerts
  or e-mails. Staff cannot be ignored.
- **Managed reactions:** under **Reactions** administrators add reactions (one emoji and
  a name each), rename and reorder them, set whether they count positively, neutrally or
  negatively towards the reaction score, retire them and offer them again. Up to 20 are
  offered at a time and at least one always is. A reaction can only be deleted while
  nobody has used it; retired reactions stay on the posts that have them, and members
  can take theirs back. Changing a reaction's weight recalculates the reaction scores of
  the posts and members concerned in the background. The built-in reactions keep their
  translated names until renamed.
- **Who reacted** stands below each post by name: "You, Anna, and 3 others", with a link to
  the whole list. Members a reader ignores are only counted.
- **Trophies:** administrators define trophies with a title, description, icon, a colour
  from the contrast-checked palette, points and requirements (messages, threads,
  reaction score, reactions received, accepted solutions, being mentioned, an avatar,
  days of membership). Cron awards them with one query per trophy, whatever the size of
  the board; members get an alert, except when a new trophy recognises what they had
  achieved before it existed. Trophies are kept once earned. Members' trophy points
  appear next to their posts and on their profile, which lists their trophies, and a
  public page lists every trophy with its requirements.
- **Automatic promotions:** members who meet a promotion's requirements (the trophy
  requirements plus trophy points) join its group as an additional group, and leave it
  when they no longer do; their permissions follow at once. Members an administrator
  takes out of the group are not put back, and members added by hand are not taken
  out. Promotions only lead into groups without staff, moderation or Admin CP
  permissions, checked again on every run.
- **Title ladder:** under **Groups & permissions**, administrators define titles by
  message count ("Newcomer" from 0, "Regular" from 100, up to 30 steps). Members without
  a title of their own get the step their message count reaches, in groups that use the
  ladder: the Registered group, until an administrator changes that. The ladder is empty
  until steps are added, so nothing changes by itself.
- **Birthdays:** members can add their birthday to their profile: day and month, and the
  year only if they want their age shown. The index lists the day's birthdays to
  everyone who may view profiles, and the profile shows the date. February 29 is
  celebrated on February 28 in other years. The data export contains the birthday.
- **Most online at once:** the board statistics on the index show the highest number of
  visitors online at the same time (members and guests; robots do not count) and when
  that was.
- **"Who's online" can be narrowed down** to members, guests or robots.
- **The member list can be searched by name** (names that start with what was typed,
  compared as usernames are kept unique). Mention suggestions put the exact name first.
- **Team page** (`/staff`, linked from the footer and the member list): the staff groups
  in order of rank and their members, each listed once under their highest staff group,
  with a button to start a conversation and the online status of members who show it.
- **Groups members can join.** For each group, administrators choose who sees it and how
  members get in: at once, on request, by invitation, or only through an administrator as
  before; a private group shows to its own members only. The groups page lists what a
  member can see, each group has a page with its description, leaders and members, and
  profiles show the groups a member is in. **Leaders** decide about requests, invite
  members and remove them, with a reason if they like, without any other right; members
  hear of each step by an alert, and leaders of new requests. Who was declined waits a week
  before asking again, who was removed a month. Groups with staff rights can be neither
  joined nor led, and one that is given such a right later closes by itself. What leaders
  decide is in the moderation log, and members find their requests and invitations in their
  data download. The importers carry over how members got into groups, who led them, and
  open requests and invitations, from phpBB, MyBB, SMF, NodeBB and Discourse, and old group
  addresses of phpBB, SMF, NodeBB and Discourse lead to the new pages.
- **Group colours:** any group can give its members' names one of eight colours, and a
  staff group's badge takes it on. Each colour reads at 4.5:1 or better on every
  background of both themes, with every background tone, as a name and on a badge; a
  test checks every combination. Imports from phpBB, MyBB and SMF give their groups the
  colour closest to the one their members' names had there.
- **Mentioning groups:** administrators can give a group a name for mentions, such as
  `@moderators`, and choose who may alert it: staff and the group's own members, or
  every member who may post. In forum posts the name links to the group's page in the
  member list, and the editor suggests the groups the writer may alert. A mention alerts
  the group's members who can read the thread, at most 200 of them, those active most
  recently first; members mentioned by name as well hear of it once, and a mention
  inside a quote alerts nobody. Members outside the team alert groups in at most 10
  posts an hour; later mentions name the group without alerting it. Members can turn
  these alerts off. Group names and usernames never collide: neither can take the other's
  name, nor one that looks alike. Conversations, profile posts and signatures do not
  mention groups.
- **Invitations.** The setting *Who can register* has three answers: everyone, only
  people with an invitation, or nobody. Members whose group may *Invite people to the
  board* make links for a few people, which last up to 30 days, as many a month as the
  board allows. On a new board, moderators have the permission. Administrators make
  links for an event, a class or a club: for any number of people, without an end if
  they like, into a group, and past the team's approval. Links can be copied, shared,
  sent with one's own e-mail program or printed as a QR code; the board writes to nobody
  and stores no addresses. Whoever opens a link reads who invites them and what it does,
  and it works with sign-in providers, too. Members hear when someone they invited
  joins, and the team sees by whose invitation, or through which link, someone came. The
  importers for MyBB, Discourse and Vanilla keep who invited whom.
- **Writing before registering.** Wherever a new member could write, guests find a reply
  box under the thread and the form for a new thread. They write first, then sign up or
  log in, by any way the board offers, and the text is posted under their name: at once,
  or as soon as they have confirmed their e-mail address or the team has approved them.
  Until then nobody else can read it, except the team next to a registration to approve;
  texts nobody signs in for are deleted after 24 hours. A text that cannot be posted,
  because the thread was locked or the forum's rules changed meanwhile, is not lost: its
  author gets an alert and finds it with the reason, to open in the editor or to copy.
  What members send after their session has ended is kept in the same way. *Write first,
  register after* under **Settings → Registration** turns it off.

#### Private conversations

- **Conversations are live.** New messages appear by themselves at the end of an open
  conversation, and the reply box stays where it is. To someone reading further up, a
  button offers them instead.
- **Files in private conversations.** Members attach pictures and files to private
  messages as they do to posts. Only those who take part in the conversation can open
  them, and the team only those of a message someone reported. Senders find them under
  *Your files* and can take them out again; they go for good once everyone has left the
  conversation. A permission of its own decides who may attach files. The imports from
  phpBB, NodeBB, Flarum, Discourse and Vanilla bring the files of private messages
  along.
- **Starred conversations:** members star conversations in their list or inside the
  conversation and find them under the new **Starred** tab. A star is visible only to
  the member who set it. With JavaScript, starring from the list happens in place.
- **Folders for conversations:** members sort their private conversations into folders of
  their own, one at a time or several at once. The importers for phpBB, MyBB and SMF bring
  folders and labels along.

#### Finding and following

- **Search:** full-text search on SQLite (FTS5), PostgreSQL (`tsvector`) and MariaDB
  (`FULLTEXT`), with forum, author, type and sort filters.
- **Search in titles only,** on the search page and in the REST API (`type=titles`).
- **Search within one thread:** threads with more than one page have a search button
  that searches only that thread. On the results page, the thread is shown above the
  results and can be removed to search the whole board. Threads the reader cannot see
  are ignored.
- **Watching forums:** alerts, and optionally e-mails, for new threads or for every new
  message in a forum; watched forums are listed with the watched threads.
- **Watching categories and subforums:** a whole category can be watched, which covers
  every forum in it, and a forum can be watched together with its subforums. The closest
  watch decides, so a forum watched on its own keeps its own settings inside a watched
  category, and forums the member ignores stay quiet. The watched page shows what a
  watch covers, and daily or weekly summaries include the forums it covers.
- **Ignoring forums:** members can ignore a forum from its watch menu. Its threads, and
  those of its sub-forums, leave every tab of What's new and never show as unread, and
  new threads there do not reach the member through members or tags they follow. Watched
  threads, quotes and mentions still do, and the forum itself still lists its threads.
  Watching and ignoring exclude each other: ignoring a forum stops watching it and its
  sub-forums. Ignored forums are listed with the watched ones in the account, are part
  of the data export, and are imported from NodeBB (ignored categories), Discourse
  (muted categories) and Flarum (hidden primary tags of fof/follow-tags).
- **Feeds, sitemap and structured data:** Atom feeds of new threads for the board and
  for each forum, an XML sitemap of forums and threads (in files of up to 10,000
  threads), a robots.txt that keeps crawlers out of private areas (or out of the whole
  board when it is closed or members-only), and on thread pages schema.org data
  (`DiscussionForumPosting` with the replies as comments, and the breadcrumb trail),
  a description and Open Graph tags for link previews. All of them show only what
  guests may see, whoever asks.
- **Tag feeds:** every tag has an Atom feed of its newest public threads, linked from
  the tag page. Forum pages show a link to their feed as well.
- **IndexNow** (off by default, **Settings → Search engines**): cron tells Bing, Yandex
  and the other search engines that take part which public threads are new or changed,
  and which ones guests can no longer read after a moderator deleted them or moved them
  out of sight. Nothing is sent about members or about forums guests cannot read; the
  system page shows how the last submission went.

#### Notifications

- **Notification settings:** members turn off the alert types they do not want
  (warnings and the removal of their content always arrive) and choose how e-mails about
  watched content arrive: right away, as a daily or weekly summary, or never. Instant
  e-mails come at most once per thread until the member visits it, whether or not they
  keep alerts on. Summaries list new replies and new threads the member may still read
  and are skipped when nothing happened. Notification e-mails carry `List-Unsubscribe`
  headers with one-click unsubscribe (RFC 8058) that works without signing in.
- **Grouped alerts:** replies to a watched thread, and reactions to one of the member's
  posts, share one alert until the member looks at their alerts or the thread. It names
  the member who replied or reacted last and counts the others ("Jane and 3 others
  replied to the thread"), shows up to three of the reactions given, and moves to the
  top of the list. It stays one unread alert and sends no further push notification.
  A reaction that is changed or taken back changes the alert, which goes when nobody is
  left in it.
- **E-mails about replies and new threads show how the message begins:** up to 400
  characters, without quotes and spoilers. Boards whose messages should not leave them by
  e-mail turn it off under *Settings → Privacy*.
- **Summaries by e-mail** also name new threads with tags and by members one follows. They
  leave out what members one ignores wrote, and replies already read on the board.
- **What you missed:** members who ask for it get one e-mail when they have not been on
  the board for 30 days (adjustable), with what waits for them and what was talked about.
  It names only what they may read, says nothing of what private messages contain, and can
  be stopped on its own with one click.
- **Push notifications:** members turn on browser notifications for alerts and new
  private messages, per browser, in their account, and see and remove the browsers that
  receive them. Notifications use the alert preferences, arrive in the member's
  language, lead to the page they are about, and are skipped when the member has seen
  the alert or read the message in the meantime. The board implements Web Push itself:
  messages are encrypted for the receiving browser (RFC 8291), signed with the board's
  own key (VAPID, RFC 8292, created on first use and stored encrypted), and sent through
  the job queue, one job per browser, with retries when a push service is busy;
  subscriptions a service reports as gone are removed. Only the push services of
  Chrome, Firefox, Safari and Edge are contacted (configurable), never an address taken
  from a request. Administrators can turn push off.

#### Accounts and signing in

- **Accounts:** registration with e-mail verification, password reset, TOTP two-step
  verification with recovery codes, "stay signed in" with token-theft detection, and
  session management.
- **Registration check without third parties:** while the form is filled in, the
  browser solves a small proof of work (finding a number whose SHA-256 hash with a
  one-time challenge starts with 16 zero bits, a fraction of a second). Challenges are
  signed, expire after an hour and count once. Visitors without JavaScript answer a
  question set by the administrators instead. No CAPTCHA service is contacted, and the
  hidden field, minimum fill-in time and rate limit stay in place.
- **Passkeys:** members add passkeys (fingerprint, face or device PIN, on their device
  or in their password manager) in their account after confirming it is them, and log in
  with one instead of a password; as the passkey verifies the person, no second step is
  asked. The board checks registrations and sign-ins itself, with no third party:
  origin, site, a one-time challenge, user verification, the signature (ES256, EdDSA or
  RS256) and the signature counter. Passkeys are offered only where browsers allow them
  (HTTPS on a domain name, or localhost), and can be named and removed.
- **Signing in with other accounts (OpenID Connect):** administrators add providers such
  as Google, Microsoft Entra ID, GitLab, Keycloak or Authentik with the issuer address,
  client ID and secret. The board reads the provider's configuration when it is saved,
  and "Check connection" fetches it and the signing keys again. Members connect a
  provider under Password & security after confirming it is them, and get an e-mail
  about it; from then on they sign in with one click, and two-step verification is still
  asked for. Where an administrator allows it, people without an account can create one
  with a provider: an address the provider confirmed is taken over, otherwise they enter
  one and confirm it as usual. An account is never joined to a member because the e-mail
  addresses match. Accounts made this way have no password until the member sets one
  through an e-mailed link, and the last way to sign in cannot be disconnected. Each
  member connects one account per provider. Sign-ins use the authorization code flow
  with PKCE, a state and a nonce, kept in the browser's session for ten minutes and
  usable once; ID tokens are checked for their signature (RSA, ECDSA, Ed25519, or HMAC
  with the client secret), issuer, audience, lifetime and nonce, and then dropped. The
  client secret is stored encrypted and must be entered again when the issuer or the
  client ID changes; a new issuer removes the members' connections. Requests to
  providers go to public HTTPS addresses only, without following redirects and up to 1
  MB (`config/oidc.php` allows a provider on the local network). The data export lists
  connected accounts, and deleting an account removes them.
- **Signing in with GitHub and Discord.** Both can be added under *Sign-in providers*, next
  to OpenID Connect, each with the steps to follow on its site. Before saving, the board
  asks the service whether the client ID and the secret are right, and *Check connection*
  asks again. Members are recognised by the permanent number of their account, also after
  they rename it there. New members get their name there as a suggestion, tidied up to what
  names may contain here; of several addresses at GitHub the best confirmed one is taken,
  never the stand-in GitHub hands out for private ones.
- **Signing in returns to the page** the member was on: the sign-in and registration
  links carry it (`?return=`, this site only), through two-step verification, passkeys
  and sign-in providers. So do a password reset and a new account that can post right
  away.
- **Two-step verification for staff:** **Settings → Accounts** can require two-step
  verification for everyone with moderator or administrator rights. Until they set it up,
  staff use the board as members: a banner and the "no permission" page take them to the
  setup. An administrator must have it before turning the requirement on. The dashboard
  names the staff accounts without it, and `bin/inferno user:reset-two-step` turns it off
  for someone who lost their authenticator.
- **Sign-in alerts:** members get an e-mail when their account signs in from a browser it
  has not used before, with the browser, its IP address, the time and links to secure
  the account. The browsers an account has used are listed under **Password & security** and
  forgotten after 400 days without use or when the password changes. Members can turn the
  e-mails off; addresses that are not confirmed get none, and at most five go out per
  hour.
- **Readable devices:** sessions, sign-in history and sign-in alerts show "Firefox on
  Windows" or "Safari on iPhone" instead of the browser's raw identification.
- **Confirming again before sensitive actions.** The Admin control panel and changes to
  how an account is reached (name, e-mail address, password, two-step verification,
  passkeys, API keys, sign-in providers, sessions, data export and deletion) ask members
  to confirm it is them when they signed in or last confirmed more than 15 minutes ago
  (*Confirm again after*, 5 to 120 minutes); working on extends the time. They confirm
  with their password, an authenticator code, a passkey, or, without a password, a link
  by e-mail that works only in their browser. Signing in counts, a session resumed from
  "stay signed in" does not. Only changing the password asks for the current one, so
  that members who sign in with a passkey or a provider alone can also change their
  e-mail address, connect providers, add passkeys and API keys, and download or delete
  their data.
- **Members change their own username:** under **Profile**, with their password, at most
  once every 30 days (changes by the team do not count). The old name stays reserved for
  the member for 30 days, and mentions of it still reach them. Everything the member
  wrote shows the new name; stored copies in threads, forum lists, conversations,
  alerts, reports and logs are updated in the background. The member and staff who may
  warn or ban see earlier names on the profile, administrators find members by earlier
  names and see the name history on the member's page. Both intervals are set in
  **Settings → Accounts**; the permission "Change own username" decides who may.
- **Changing the e-mail address:** a new address counts once the link sent to it has
  been opened (where the board confirms addresses). Until then nothing else is sent
  there, and the old address gets a notice that shows the new one only partly.

#### Privacy

- **Personal data download:** members download a ZIP archive with their profile,
  settings, threads, posts, earlier versions, conversation messages, reactions,
  bookmarks, watches, poll votes, warnings, sign-in history and uploads, as JSON files
  with a guide that explains each. Three downloads a day.
- **Account deletion:** members delete their account themselves after a grace period
  (14 days by default), during which they can keep it; administrators can delete an
  account at once. The account and its personal records are removed and reactions it
  gave are withdrawn. Its threads and posts either stay, shown as written by "Deleted
  member", or are removed; opening posts of threads others replied to, and private
  conversations, always stay without the name. Staff accounts cannot be deleted.
- **IP address retention:** IP addresses of posts, conversation messages and logs, and
  the sign-in history, are removed after a configurable number of days (365 by
  default).
- **Terms and privacy policy:** administrators publish both as Markdown; every change is
  a new version, and only versions marked as such ask members to accept them again. New
  members accept them at registration; existing members are asked on their next visit,
  and can still read the documents, sign out or delete their account instead. A version
  can carry a note on what changed, earlier ones stay readable, and members see when
  they accepted. Every acceptance is recorded, included in the data download and removed
  with the account.

#### Moderation

- **Moderation:** approval queues, soft and hard deletion, restore, move, rename, lock and
  stick; reports with discussion threads; a moderator log; IP visibility by permission;
  temporary and permanent bans.
- **An approval queue with a page of its own** (Moderation → Approval queue): everything
  that waits in the forums a moderator decides on, the longest wait first, with the
  whole message, its pictures, files, poll and tags, who wrote it, and why it waits: the
  forum's rule, a new member's first messages or many links, the filtered word,
  warnings, reports, or what an extension says. It can be narrowed to new threads,
  replies, what reports took out of sight, or one forum. Approve or reject one entry or
  several; what two moderators decide at the same moment is decided once. What is
  approved is announced as if it had been visible from the start. The moderation page
  shows how much waits and since when.
- **Rejecting with a reason**: a moderator who rejects a message can give a reason and let
  the author know. Authors are told of deleted threads and posts in the same way. The
  moderation log keeps rejections apart from deletions.
- **Authors see what they wrote while it waits**: a waiting reply stays in its thread
  and a waiting thread on its forum's first page, marked, and visible to its author and
  to those who approve. The API shows them to both as well.
- **Registration queue:** where the board approves new members, applicants can leave the
  team a note when they sign up, and moderators with the permission *Approve
  registrations* decide in the moderation area. They see the note, how and when the
  account was created and, if they may see IP addresses, the addresses it used and other
  accounts on them. Approving makes the account a member; rejecting deletes it, so that
  its name and address are free again. Either way the applicant gets an e-mail in their
  language, with the reason if one was given, also when an administrator approves the
  account under **Members**. Staff e-mails about waiting registrations link to the queue
  and reach whoever may approve.
- **Reports are assigned:** a moderator takes a report, hands it to another moderator
  who may handle it (who gets an alert) or releases it; the report's history records
  each change. A new **Reports** page lists open reports, those assigned to oneself,
  unassigned, resolved and rejected ones, and the dashboard shows who handles what. A
  form that is out of date because someone else took the report meanwhile changes
  nothing and says so. Moderators see only reports from forums they may read; reports of
  private messages go to every moderator who handles reports.
- **Posts held after several reports**: once a set number of established members (with
  enough messages and days of membership, both settings) have reported a post since its
  report was last closed, the board puts it into the approval queue, or the whole thread
  when it is the opening post. Accounts that signed in or posted from the same address
  count as one, and posts by the team are never held. Its author is not told. The queue
  and the report say why it waits, and the moderation log names the board. Rejecting the
  report shows the post again; resolving it leaves it in the queue; approving it there
  shows it without announcing it again or alerting its author. Off until a number is set.
- **Staff e-mails:** under **Preferences**, staff choose e-mails about new reports,
  content waiting for approval and registrations waiting for approval, each offered only
  to those who may act on it, and sent only to confirmed addresses. At most one e-mail of
  a kind goes out per quarter hour; what comes in meanwhile is counted and sent as one
  summary, by the next e-mail or by cron, so nothing is lost and a busy day does not flood
  the team.
- **A badge for the team** in the page header: moderators and administrators see how much
  waits for them, counting only what they may handle (open reports, content waiting for
  approval in their forums, registrations to approve, open contact messages). It is
  counted at most once a minute per member and links to the moderation dashboard.
- **Inline moderation:** moderators select threads in a forum, or posts in a thread, and
  lock, unlock, pin, unpin, approve, restore, delete or move them together. Every item
  goes through the same permission checks as the single action; items that cannot be
  changed are skipped and counted. Works without JavaScript.
- **Merging threads and moving posts:** threads can be merged into one of them or into
  any thread given by its address, and posts can be moved into another thread or split
  off into a new one. Every message keeps its visibility (posts from a deleted or
  unapproved thread stay hidden), each thread starts with its oldest visible message,
  and counters, member statistics, solutions and the search index stay exact. A thread
  that loses all its posts redirects to where they went, and its watchers, views and
  poll carry over.
- **Scheduled thread changes:** moderators plan to lock, unlock, pin, unpin or move a
  thread at a set time, entered in their own time zone, up to a year ahead and ten per
  thread. Cron carries them out, and a thread whose change has come due catches up as
  soon as someone opens it. A change runs with the rights its planner has at that
  moment; one they no longer may make is dropped and logged. Readers see when a locked
  thread opens again or an open one closes.
- **Reply bans:** moderators keep one member out of one thread for 1, 3, 7 or 30 days or
  until lifted, with an optional reason. The member reads why where the reply box was
  and gets an alert; everything else on the board stays open to them. The thread's
  moderation menu lists the bans and lifts them, and a post's menu leads there with its
  author filled in. Staff and the forum's moderators cannot be banned. The permission is
  "Stop members from replying to a thread".
- **Sinking a thread**: moderators sink a thread that keeps coming back to the top.
  Lists then place it by when it was started, so it goes down at once and new replies no
  longer bring it up, neither in its forum nor under What's new, on tag pages or as the
  forum's latest post; the board's latest posts, the popular threads and the list of
  unread threads leave its new replies out. Nothing is hidden and nobody is kept in the
  dark: the thread is marked "Sunk", its history says who did it, whoever writes there
  reads it above the reply box, new replies still mark it as unread and still reach
  those who watch it. Let it rise again, and it goes where its last post belongs. Also
  for several threads at once, at a set time, as a step of a macro (before its reply)
  and in batch changes. The API tells it as `is_sunk`. The permission is "Sink threads".
- **Moderation macros**: administrators who manage forums write macros that do several
  steps at once, in this order: move the thread, set or remove its prefix, add tags, pin
  or unpin it, sink it or let it rise again, reply from a template, lock or unlock it.
  Moderators run one from a thread's menu or on several threads selected in a forum.
  Each step needs the rights it needs when done by hand; if one is not allowed or fails,
  nothing of the macro happens to that thread, and the message names the step and why.
  Every step is logged as if done by hand, and the run as well. A macro can be offered
  in chosen forums only. The MyBB importer brings custom moderator tools for threads
  along as macros.
- **Saved replies**: moderators keep texts of their own, and those who manage forums write
  ones shared with the team, each offered in chosen forums or everywhere. Next to the reply
  box they go in where the cursor is (without JavaScript, the link opens the thread with
  the text in the reply box). In macro replies and saved replies, `{member}`, `{thread}`,
  `{forum}` and `{moderator}` become who started the thread, its title, its forum and who
  writes, shown as written: a title with asterisks or an @ adds no formatting and mentions
  nobody. A moderator's own saved replies are in their data download and go with their
  account; shared ones stay.
- **Batch changes by criteria**: administrators find threads (forums, prefix, when they
  were started, last post, at most so many replies, who started them, visible, awaiting
  approval or deleted, pinned, locked, sunk, unsolved questions) or members (groups,
  when they registered, last seen, messages from and to, unconfirmed, e-mail domain,
  banned), see how many and the first ten, and then move, lock or unlock, pin or unpin,
  sink or let rise again, set or remove the prefix, add a tag, approve, restore, delete
  or delete for good, or add to or remove from a group, change the primary group, ban
  for some days or delete accounts with or without their posts. It runs in the
  background in chunks of 50, with the starter's rights as they are when each chunk runs
  (it stops if they lose them), and a page shows how far it got, also without
  JavaScript. Every change is logged as if made by hand, the batch itself in the admin
  log. Members of the team and the starter are never included, and no group of the team
  is handed out this way. Starting one asks for the password again after a while;
  deleting for good or deleting accounts also asks for an explicit yes. Threads need
  *Manage forums*, members *Manage members*.
- **Warnings:** moderators warn members with a reason, points and an expiry, optionally
  about a specific post. The member gets an alert and finds every warning, with its
  reason, in their account. Expired warnings stop counting. The permission "Warn
  members" decides who may.
- **Prepared warnings and steps:** administrators prepare warning reasons with points,
  an expiry and a message for the member, and set up what points lead to: at a number of
  active points, the member's new posts wait for approval (for some days, until lifted,
  or while the points stay that high) or the member is banned (for some days or until
  lifted). A step never shortens a hold or ban the member already has, and the moderator
  sees which steps a warning will reach before giving it. Moderators add a message for
  the member, a note only the team sees, and a note shown under the post the warning is
  about. Members see the steps and how close they are to the next one.
- **Withdrawing warnings:** a warning that was a mistake is withdrawn. It stays on record,
  marked as withdrawn, stops counting, and the member gets an alert. Holds that last as
  long as the points end with it; moderators lift other holds on the member's case file.
- **Member case files:** staff who may warn or ban members open a member's case file
  from the profile or a report. One timeline holds registration, staff notes, warnings,
  bans and other moderation of the member, reports about their content and by them, and
  name changes, newest first and filterable; counts sit at the top. Each part needs the
  right that goes with it elsewhere, and reports from forums the moderator cannot read
  stay out. Notes are for staff only: their author or an administrator removes them.
  Case files of staff, and one's own, are for administrators who manage members.
  Moderators ban for 1 day to a year or until lifted, with a reason the member sees, and
  lift bans there; banned members see until when and why. Bans from every place,
  including those from warnings and from the Admin control panel, appear in the
  moderation log. Those who manage members also see what administrators changed on the
  account.
- **Shared IP addresses:** the case file lists the addresses a member posted, wrote
  private messages and signed in from, and the other accounts that used them, as a hint
  for multiple accounts. Only administrators who manage members and moderators who may
  see addresses in every forum see this part.
- **Reporting members:** members report another member from their profile, saying
  whether it is about the name, avatar, signature, profile or something else. The report
  keeps what was reported as it was then, so moderators see it even after the member has
  changed it, and whether a reported avatar has been replaced since. Reports about one
  member gather in one report, like reports about a post. Custom profile fields count as
  part of the profile, as far as the reporter can see them.
- **Tidying up profiles:** moderators with the permission "Tidy up member profiles"
  remove a member's avatar, signature, text about them, custom title, location, website
  or what they entered in a custom profile field, from the report or the member's case
  file. The member gets an alert saying what was removed; the moderator log records it.
  Profiles of team members are left to administrators.
- **Spam defences:** a word filter that holds new messages for approval or refuses them
  (edits with filtered words are always refused; staff are exempt), blocked e-mail
  domains for registration and e-mail changes, and limits on links from new members, who
  cannot edit them into their posts later either.
- **Spam cleaner:** one step bans a new account, deletes its threads, posts and profile
  posts (restorably), empties its profile and withdraws its votes. It can also block the
  account's e-mail domain, delete for good the private conversations it started that
  nobody answered, and keep new accounts from the IP addresses it used in the last 30
  days, for as many days as the moderator chooses. Addresses that established members
  use too are left out, other new accounts on the same addresses are listed, and an IPv6
  address blocks its /64 network. Blocked addresses cannot register through the form or
  through sign-in providers. Moderators see and lift the blocks under **Moderation →
  Registration blocks**; those who may see IP addresses also see the addresses and block
  one by hand. Blocks end by themselves, after at most a year and no longer than the
  board keeps IP addresses.
- **What the moderation log records:** besides every action, edits of other people's
  posts with a link to the edit history, changed titles, where merged and split threads
  came from, what the spam cleaner did, and staff notes and contact messages somebody
  else deleted. Entries show what matters about them: who was banned from a thread, for
  how long and why, or which change was planned for when.

#### Administration

- **Administration:** board settings, forum management, groups with Allow / Revoke /
  Never permissions that inherit through the forum tree, delegated admin rights, member
  management, rebuild tools, an admin log and a dashboard.
- **A setup checklist** on the dashboard of a new board, for full administrators: the
  forums, the permissions, the look, the privacy policy, a legal notice, a test e-mail,
  cron and a first backup, each with a line on what it is about and a link to where it
  is done. Steps tick themselves once the board can tell that they are done: cron by its
  first run, e-mail once the mail server took a test e-mail. Where the board as
  installed may be right already, or the host takes care of it, a step can be ticked by
  hand. The list can be closed, and opened again under System status.
- **Search in the Admin control panel**, at the top of its menu: its pages, every setting
  by its label or explanation (in the administrator's language and in English, so
  "registration" finds the German setting too, linked to its field), members, forums,
  groups, thread prefixes, trophies, profile fields, pages, and the texts with a word. Only
  what the administrator may open is found; with one place found, `&go=1` goes straight
  there. The menu and the search share one list of the panel's pages and who may open each.
- **The admin log records what changed:** each change in the Admin control panel keeps
  the fields that changed with the value before and after: settings, forums and their
  permissions (Allow, Revoke, Never, Inherit by name), groups, prefixes, tags, trophies,
  promotions, members, notices, webhooks and the appearance. Long texts keep the stretch
  around the change, long lists what was removed and added. Passwords, secrets, keys and
  e-mail addresses are never stored, only that they changed, and webhook addresses only
  up to the host. **Admin log** lists every entry with filters for area and
  administrator; deleting an account also removes its old names and values from it.
- **Explaining permissions** (Groups & permissions → Explain permissions, linked beside
  every permission grid): why a member, a group or guests may or may not do something,
  board-wide or in one forum. The answer comes with the reason in a sentence, a table of
  every group's entry at each level and the value it passes down, and, for a member, what
  else holds them back (a ban, an account not yet confirmed or approved, staff rights
  waiting for two-step verification, posts held by a warning or as a newcomer's, reply
  bans). Without one permission it lists all of them with their answers. The explanation
  uses the compiler's own rules; a test compares both for many random forum trees.
- **Looking at the board as a group or guests see it**, from the explanation of their
  permissions (after confirming who you are): every page with that group's permissions,
  as guests without your account, with a bar that says so and ends it. It is strictly
  read-only: nothing can be sent, and each page is made inside a transaction that is rolled
  back, with work left for after the response dropped, so not even read markers or view
  counts change. Starting is in the admin log; it ends by itself when your own account may
  no longer manage groups.
- **The dashboard chart covers the last 14 calendar days:** a day without recorded
  statistics (cron did not run) is marked as such instead of being left out or shown as
  a quiet day.
- **Statistics** (Admin control panel): charts of active members, new members, posts, new
  threads and reactions over 30 days, 13 weeks, 12 months or the whole time, each
  compared with the time before, with a table of the same numbers, the busiest forums and
  members, and all days as CSV. The charts need no JavaScript. Days from before the
  board counted, such as those of an imported forum, are filled in by cron.
- **Maintenance mode:** a page of its own in the Admin control panel closes the board
  with a message and an expected end (from 15 minutes to a day, or unknown), with a
  preview. Visitors and members see when the board expects to be back; search engines
  get HTTP 503 with a matching `Retry-After`, and API clients `reopens_at`.
  Administrators and groups with the permission "Use the board while it is closed" (on a
  new board, moderators) keep working. Registration waits; signing in and recovering a
  password do not. The board does not reopen by itself.
- **Removing unconfirmed accounts**: a setting removes accounts that never confirmed their
  e-mail address and never posted, a chosen number of days after they registered (0 keeps
  them, the default). Accounts of the team are never removed.
- **Notices:** banners at the top of every page, or of the start page only, for
  everyone, guests, members of chosen groups, the team alone, or members with fewer
  messages than a set number, with Markdown formatting. They can start and end at times
  the administrator enters in their own time zone; the list says which are waiting,
  showing or over. Visitors can dismiss them, and administrators can show a changed
  notice again.
- **Pages of the board's own**, such as a legal notice, house rules or an FAQ, at
  `/pages/<name>` (Admin control panel → Pages). They are written in Markdown, once per
  language (visitors get their language, or the board's own if there is none), shown to
  everyone, to members or to the team, and linked from the footer, from the menu or not at
  all. Every saved version is kept and can be compared word by word with the current
  text and restored. Unpublished pages can be previewed by administrators. Pages for
  everyone stay open on a private or closed board, as the terms do, so that a legal notice
  can always be read. Public pages are in the sitemap; pages and their versions follow
  account deletion like posts do.
- **A contact form** at `/contact`, linked from the footer, for everyone, members only
  or nobody. Guests give a name and an address and pass the same check as at
  registration; members write under their account, and banned members can still write.
  Messages arrive under **Moderation → Contact messages** for those with the permission
  *Handle contact messages*, who reply by e-mail from the board's address in the
  sender's language, without their own name, add notes for the team, hand a message to
  someone, close and delete it. Staff can choose e-mails about new messages. Closed
  messages are removed after 90 days (*Keep closed contact messages for*), their IP
  addresses with the others'. A member's messages and the replies are in their data
  export and go with the account. The form stays open on a private or closed board.
- **A choice of start page**: the board's address shows the forum list, the latest threads
  or the featured ones (the forum list while nothing is featured). The forum list then has
  an address of its own, `/forums`, which Forums in the menu, the footer and the
  breadcrumbs lead to, and which the sitemap lists.
- **Menus:** administrators choose what the main menu and the footer lead to, in which
  order, for whom and with which wording and icon: the board's own pages, other websites,
  and the pages they wrote. Links are left out for those they lead nowhere.
- **Blocks:** what stands above and below the forum list and in the sidebar can be
  reordered, renamed, hidden or shown to guests, members or the team only. New are texts
  of one's own, popular threads and threads without a reply. All of it can be translated.
- **Changing any text** of the interface and the e-mails, per language, under **Admin
  control panel → Texts**: search by name or wording, change a text, go back to the
  original. A text may use only the placeholders of the original (also inside plural and
  select forms) and must stay a valid ICU message; it is always shown as plain text.
  Changed texts survive updates; texts whose original changed since are marked so they can
  be checked. The changes are laid over the shipped phrases when a language's catalogue is
  built, so pages pay nothing for them, and every server picks up a change at once.

#### Look and languages

- **Interface:** light, dark and automatic themes, responsive layouts and progressive
  enhancement throughout.
- **Appearance editor:** administrators choose an accent colour, one of seven ready-made
  ones or any as `#rrggbb` (with a colour picker when JavaScript runs), and see it at
  once in a preview of both themes. The board derives every shade in OKLCH. Buttons keep
  the chosen colour wherever text on it can be readable, with white text or, for light
  colours such as yellow, near-black text; links and accent text are darkened or
  lightened only as far as each theme needs. Every pairing the interface uses reaches at
  least 4.5 : 1 (WCAG 2.1 AA); the contrast of each is shown, and where a colour had to
  change, and to which. Full administrators can add custom CSS, which every page except
  the Admin CP loads, so a broken stylesheet can always be fixed there. The colours and
  the CSS are served as files named after their content, so the Content Security Policy
  stays at `style-src 'self'`.
- **More of the board's own look:** the appearance editor also sets the tone of the
  greys (warm, neutral, cool, or tinted with the accent) and the corners (sharp,
  standard or round); no pairing of colours reads worse than in the built-in look. A
  logo can replace the mark and name in the header, a second one can be given for the
  dark scheme, and the board name can stay next to a logo (on phones, only screen
  readers get it there). A site icon replaces the flame in browser tabs, bookmarks, on
  home screens, for the installed app, on sign-in pages and in push notifications: one
  image becomes every size, including a maskable app icon. The scheme for visitors who
  have not picked one is set here, too, and browsers colour their own interface to
  match. One button brings back the built-in look; custom CSS stays.
- **Installable app:** a web app manifest with icons (including a maskable one) and a
  service worker make the board installable on phones and desktops. The worker keeps
  fingerprinted assets and shows an offline page, which holds nothing about the
  visitor, when a page cannot be loaded; pages themselves always come from the network.
- **Languages:** a complete German translation; a language switch for guests in the
  footer and a language preference for members; optional detection of the browser's
  language; a board default language in the Admin control panel; e-mails in the
  recipient's language; translated error pages and API error messages.
- **"Automatic" as time zone and language** in the preferences: both then follow the
  browser. New members start that way, unless they picked a language at the foot of a page
  before they signed up.
- **Times in everybody's own time zone.** Guests see all times in the time zone of their
  browser, and so do members who chose none; their account takes it over, for e-mails
  and for pages without JavaScript. Imported members keep the time zone of the old forum
  until their first visit. Nothing is stored about guests, and the comments on other
  websites follow their reader's clock as well. The board has a time zone of its own for
  everyone whose browser does not name one (*Settings → Board*).
- **Names in several languages.** Under *Translations*, administrators write what they
  named themselves in the board's other languages: forums with their descriptions, rules
  and templates, groups and the titles they give, the title ladder, prefixes, thread and
  profile fields with their options, trophies, renamed reactions, notices, and from the
  settings the board's description, the message while it is closed and the question asked
  at registration. Readers see them in their language, also in alerts, e-mails, push
  messages and the REST API, and the original where a translation is missing. Addresses,
  logs and webhooks keep the original. The page shows what is not translated yet and which
  originals changed since; the search of the Admin control panel finds things by any of
  their names.
- **New boards speak every language from the start.** The installers name the first
  forums and groups in the language they run in and add the names in the board's other
  languages. When a board gets another language later, *Translations* offers to add the
  installer's names in it for whatever is still called so.
- **Sections per language.** A category or forum can be marked as written in one language,
  with everything below it. These forums get a list of their own at `/de`, `/en` and so
  on, with a feed, an entry in the sitemap and links between the languages for search
  engines. The forum list, *What's new* and featured threads show readers the forums in
  their language and those for everyone, and say which languages they leave out; members
  choose the languages in their preferences. Nothing is locked: links, search and alerts
  lead into every forum a member may see. Guests who have not picked a language read a
  section in its own, and what is written in another language than the page is marked as
  such for screen readers and spell checkers. The REST API gives the `language` of a
  forum.
- **Languages that run from right to left**, such as Arabic and Hebrew: pages, e-mails, the
  installer and the installed app are mirrored for them. A translation is still needed; none
  ships yet.
- **Every message runs in the direction of its own script**, whatever the language of the
  page: a Hebrew post on an English board begins on the right, with its lists and
  quotations, and so do titles, names and what is being typed. Code stays as it is.

#### API, webhooks, extensions and other websites

- **REST API:** a stateless JSON API (`/api/v1`, see `docs/API.md`) to read forums,
  threads, posts and member profiles, start threads and reply, change and delete what
  the key's member wrote, and report posts. Keys act as a member and are limited further
  by scopes (`read`, `write`); every call goes through the same permission, visibility
  and posting rules as the website. Keys are shown once and stored only as a hash, can
  expire and be revoked, and are limited to 300 requests per 5 minutes. Only full
  administrators make keys for others.
- **Alerts, reactions and search in the REST API:** the member's alerts (`GET /alerts`,
  worded in the member's language, with links) and marking chosen ones or all as seen
  (`POST /alerts/viewed`); the board's reactions (`GET /reactions`), giving one (`PUT
  /posts/{id}/reaction`, not a toggle) and taking it back (`DELETE`), with posts showing
  their reaction counts and the member's own reaction; full-text search (`GET /search`)
  with the reach and limit of the search page; and a forum's threads in a chosen order
  (`sort`, `dir`), by prefix or unsolved. Reading marks no alert as seen. See [the API
  guide](docs/API.md).
- **Moderation in the REST API.** The scope `moderate` is for what the key's member may
  do as a moderator: change, move, lock, sink and pin threads, answer suggestions,
  delete and restore content, decide on what waits for approval, handle reports, warn
  and ban. Several changes to a thread go in one request and are made together or not at
  all. The scope adds no rights, and everything is logged as on the website.
- **Administration in the REST API.** With the scope `admin`, which only full
  administrators give, a key creates, finds, changes and deletes members, puts them into
  groups and takes them out, builds forums and reads the system status for monitoring.
  Accounts and groups of the team, passwords, e-mail addresses, permissions and settings
  stay out of its reach, so that a key somebody finds does not hand them the board.
  Registrations are approved and turned down with `moderate`.
- **Members' own API keys:** members whose groups may (on a new board, moderators and
  administrators) make keys for their own account under **Account settings → API keys**.
  Making a key asks to confirm it is them and is announced by e-mail. Keys run for 30,
  90 or 365 days or until revoked; a member can have 10 working keys and make 10 an
  hour. Keys a member made stop working while their groups lack the permission. Members
  see and can revoke every key acting as them, also those the team made; the security
  page says how many there are, and the Admin control panel says who made each key. The
  data export lists them without the key. The permission is "Create API keys for one's
  own account".
- **The REST API describes itself:** `/api/v1/openapi.json` is an OpenAPI 3.1 document for
  tools, and `/help/api` a reference to read, both made from the same source. The tests
  hold every answer of the API against it.
- **Stable error codes** in every JSON error, also from the REST API: `code` names the
  error (`insufficient_scope`, `terms_not_accepted`, `board_closed` and so on, listed in
  docs/API.md) and stays the same across versions and languages, unlike the message.
- **Copy buttons:** new API keys, webhook secrets and the sign-in callback address have
  a button that copies them, shown in browsers that allow it.
- **Webhooks:** signed JSON requests to other servers about new threads, replies and
  members (and a test ping), for content guests may see. Requests carry an HMAC-SHA256
  signature over a timestamp and the body, and a delivery ID for de-duplication; secrets
  are shown once and stored encrypted. Deliveries go through the job queue and are tried
  again after 1, 5, 30, 120 and 720 minutes; after 10 failed attempts in a row the board
  turns the webhook off and says why. Every attempt is logged. Only `https://` addresses
  are accepted; each delivery resolves the host, refuses private, loopback, link-local,
  multicast and reserved addresses (also inside NAT64 and 6to4 addresses) and connects
  to the address it checked, so webhooks cannot be turned against the board's own
  network. Only full administrators manage webhooks.
- **Webhooks for changes and removals:** `thread.updated` says what changed, `post.updated`
  has the new text, and `thread.deleted`, `post.deleted` and `member.deleted` name what is
  gone for guests, whether deleted, merged, moved out of sight or held back, so that copies
  elsewhere can be taken back.
- **Extensions:** features can be added without changing the board's code. An extension
  is a directory in `extensions/` with an `extension.json`; full administrators install,
  update, turn off and uninstall it in the Admin control panel (Extensions) or with
  `bin/inferno extension`. Extensions listen to events (a member joined, a thread or post
  was created or edited, and before a post is saved, to refuse it or hold it back for
  approval), fill twelve template hooks, and bring pages, database migrations that are
  undone on uninstalling, phrases, stylesheets and scripts, cron tasks and commands.
  Requirements on the board, PHP and other extensions, and pages that would clash with
  others, are checked before anything changes. An extension whose new files have not
  been updated yet does not run; `bin/inferno upgrade` runs those updates too. One that
  fails to start is left out and shown in the Admin control panel; in production,
  failing listeners and hooks are logged and skipped. A safe mode turns them all off.
  See [docs/EXTENSIONS.md](docs/EXTENSIONS.md) and the example in `examples/extensions/`.
- **Comments for other websites.** The pages of a blog, news site or manual can show the
  replies of a thread on the board, with one line of code; readers write theirs on the
  board. A page's thread starts with its first comment, or with its first visit if the
  website is set up that way. Only full administrators enter websites, readers see what
  guests see, and neither the script nor the frame sets cookies. Threads link back to their
  page. A link without any script works as well. See
  [Comments for other websites](docs/EMBEDDING.md). The Discourse import brings over which
  websites showed comments, and which topic belongs to which page.

#### Moving from other forum software

- **Import from phpBB:** `bin/inferno import phpbb` takes over a phpBB 3.0–3.3 board into
  a freshly installed one, from MySQL/MariaDB, PostgreSQL or SQLite: members with their
  passwords (old phpass and MD5 hashes are replaced on the first sign-in), groups,
  forums with who may see and read them, threads and posts converted to Markdown (with
  quotes linked to the quoted post and attachments where they were placed), polls,
  private messages as conversations, bans, watched topics and forums, and bookmarks.
  Members whose name is taken are renamed and listed; a member with the administrator's
  e-mail address becomes the administrator's account. The old board is only read. An
  import that stops continues where it was when run again. See
  [Importing another forum](docs/IMPORT.md).
- **Import from MyBB:** `bin/inferno import mybb` takes over a MyBB 1.8 board the same
  way: members with their passwords (salted MD5 hashes are replaced on the first
  sign-in), groups, forums with who may see and read them as MyBB decided it through
  parent forums and group defaults, thread prefixes with their colours, threads and
  posts converted to Markdown, attachments, polls, private messages as conversations
  between two members, bans, subscriptions, and positive reputation for a post as a like.
  Time zones that MyBB and phpBB 3.0 stored as hours from UTC become a city with that
  offset.
- **Import from SMF:** `bin/inferno import smf` takes over an SMF 2.0 or 2.1 board the
  same way: members with their passwords (SMF 2.1's bcrypt and 2.0's SHA-1 hashes are
  replaced on the first sign-in) and the name everyone saw, membergroups, boards with
  who may see them (groups SMF 2.1 kept out of a board stay out), topics and posts
  converted to Markdown (with mentions, quotes linked to the quoted post and attachments
  where they were placed), attachments and avatars from SMF's folders, polls with when
  their results are shown, personal messages as conversations (blind copies stay
  private), bans, notifications with SMF 2.1's e-mail settings, and likes. What SMF's
  recycle bin holds goes back where it came from, deleted, so moderators can restore it.
  SMF 2.0 boards must be converted to UTF-8 in SMF first.
- **Import from NodeBB:** `bin/inferno import nodebb` takes over a NodeBB 3 or 4 forum
  from Redis or PostgreSQL, or from MongoDB through a `mongoexport` of its "objects"
  collection (copied into SQLite next to it while the import runs; an import that stops
  continues from that copy). Members with their passwords (bcrypt over SHA-512, replaced
  on the first sign-in), "About me", languages, avatars and unconfirmed addresses, groups,
  categories with who may see and read them, topics with their tags, posts with quotes
  linked to the quoted post, mentions by the members' names here and uploaded files as
  attachments, polls (nodebb-plugin-poll, old and new layouts), upvotes as likes,
  reactions (nodebb-plugin-reactions) where the board has the emoji, chats as
  conversations, bans with their reasons, followed topics, watched categories,
  bookmarks and blocked members as ignored ones. Content NodeBB received from other
  sites over ActivityPub is left out. NodeBB's addresses (`/topic/12/its-title`,
  `/post/34`, `/category/5/its-name`, `/user/jane-doe`, `/uid/7`) are redirected.
- **Import from Flarum:** `bin/inferno import flarum` takes over a Flarum 1 or 2 forum
  from MySQL, MariaDB, PostgreSQL or SQLite. Members with their passwords, bios
  (fof/user-bio), languages and avatars, groups, primary tags as forums and the other
  tags as tags, with who may see them as Flarum decided it (discussions that a
  restricted tag hid from most groups go into a forum of their own, open to exactly the
  groups that saw them), discussions and posts with mentions, replies linked to the post
  they answer and files of fof/upload as attachments, hidden and unapproved content,
  best answers (fof/best-answer) as solved questions, polls (fof/polls, old and new
  layouts), likes, reactions (fof/reactions) where the board has the emoji, private
  discussions (fof/byobu) and Flarum 2's direct messages as conversations, suspensions
  as bans, and followed discussions and tags. Flarum's addresses (`/d/12-its-title`,
  `/d/12/5`, `/u/jane_doe`, `/t/its-slug`) are redirected.
- **Import from Discourse:** `bin/inferno import discourse` takes over a Discourse forum
  (2.8 and later) from its PostgreSQL database, for instance one restored from a
  backup. Members with their passwords (PBKDF2, replaced on the first sign-in),
  profiles, signatures (discourse-signatures) and avatars, custom groups and the trust
  levels categories were opened to, categories as forums with who may see them, reply
  and start topics there, topics with their tags, posts with quotes linked to the quoted
  post, mentions by the members' names here, uploads as attachments, spoilers and
  dates, whispers and unlisted topics awaiting approval, accepted answers
  (discourse-solved) as solved questions, polls, likes, reactions (discourse-reactions)
  where the board has the emoji, personal messages (also those sent to groups) as
  conversations, suspensions as bans, watched topics, categories and tags, bookmarks
  and ignored members. Discourse's addresses (`/t/its-title/12`, `/t/12/5`, `/p/34`,
  `/u/jane`, `/c/its-name/5`, `/tag/its-name`) are redirected, and so are its
  permalinks to the addresses of the forum before it that end in `.php` or `.html`.
- **Import from Vanilla:** `bin/inferno import vanilla` takes over a Vanilla forum (2 and
  later) from its MySQL or MariaDB database. Members with their passwords (phpass, bcrypt
  and old MD5 hashes), signatures and avatars, roles as groups, categories as forums with
  who may see them, reply and start discussions there, discussions and comments in every
  format Vanilla stored (HTML, Markdown, BBCode, text, and those of its two editors) with
  quotes linked to the quoted post, mentions, spoilers and files as attachments,
  announcements, closed and sunk discussions, tags, accepted answers as solved questions,
  ideas as suggestions with their votes and status, polls and reactions, also those of the
  free plugins Discussion Polls, Yaga and Kudos, conversations, profile posts, bans,
  bookmarks and followed categories, and websites that showed comments. Vanilla's addresses
  (`/discussion/12/its-title`, `/discussion/comment/34`, `/categories/its-name`,
  `/profile/9/jane`, `/discussions/tagged/its-name`) are redirected. Since Vanilla's source
  is no longer published, this was written after other projects' import tools and tested
  with a rebuilt forum; it has not been tried with a real one yet
  ([what this rests on](docs/IMPORT.md#what-is-carried-over-from-vanilla)).
- **Imports keep who may read and write in each forum:** which groups see a forum, read it,
  start threads and reply comes along, and where threads or replies waited
  for approval, they wait here too. Nobody may do more than before: a group that could do
  less than the old forum's registered members, which everybody with an account is here,
  refuses it to its members for good (*Never*), and the report names it. Forums where
  members could answer only their own threads are named in the report, since the board has
  no such permission.
- **Imports bring profile fields along,** with their options, who may see them and what
  members entered; ignored members, too, and from NodeBB whom members
  follow. MyBB's birthdays come along where the member let everyone see the date. What a
  profile hidden from others said (Discourse, XenForo) stays behind. Pictures keep the
  words that describe them.
- **Import from XenForo:** `bin/inferno import xenforo` takes over a XenForo forum (1.2 to
  2.3) from its MySQL or MariaDB database. Members with their passwords, profile fields,
  former names, connected accounts and avatars, whom they ignore and follow, groups,
  categories, forums and links with who may do what in them, prefixes and thread fields,
  threads with their tags, questions with their solution and votes, suggestions, articles,
  posts with their files and what they said before each edit, polls, reactions,
  conversations, profile posts, bans, members kept from replying in a thread, warnings,
  open reports, watched threads and forums, bookmarks, featured threads and pages. Its
  addresses (`/threads/its-title.12/`, `/posts/34/`, `/members/jane.7/`) are redirected.
  XenForo's source is not public and was not used: this was written after other projects'
  import tools and tested with rebuilt forums; it has not been tried with a real one yet
  ([what this rests on](docs/IMPORT.md#what-is-carried-over-from-xenforo)).
- **Importing from FluxBB and PunBB,** which many small and some large forums still run on:
  members with their passwords, forums and who may do what in them, topics, posts, bans,
  reports and subscriptions, and from PunBB's own extensions private messages, polls, files
  and tags. Old addresses lead on.
- **Import from bbPress:** `bin/inferno import bbpress` takes the forum out of a
  WordPress website (bbPress 2.2 and later), which stays as it is. Members with their
  passwords (all of WordPress's hashes, and those of a forum that had moved to bbPress
  before), names, profiles and avatars, but not the website's other accounts; forums
  with who may read and write in them, topics, replies and their earlier versions, tags,
  files and images, subscriptions and favourites. From BuddyPress come groups with their
  forums, leaders and requests, messages, profile fields with who may see them, and what
  members wrote on their profiles. A forum another plugin had closed to some people is
  the team's alone until an administrator says who else may see it. Addresses such as
  `/forums/topic/its-title/` lead on, whatever administrators had named their parts. It
  was written after the source of the three programs and tested with a rebuilt website,
  not yet with a real one ([details](docs/IMPORT.md#what-is-carried-over-from-bbpress)).
- **Import from wpForo:** `bin/inferno import wpforo` takes over the other large forum
  plugin of WordPress (wpForo 1.5 to 3.2). Members come with their passwords, groups,
  profiles and avatars, but not the website's customers who never opened the forum; each
  board of the website becomes a category, for its language if there are several, with its
  forums and who may read and write in them. Forums for questions keep their votes and best
  answers, and in ticket forums members still see only their own threads. Topics, posts,
  prefixes, tags, files, likes, subscriptions, bookmarks and whom members follow come
  along, and so do BuddyPress's messages. What the add-ons for sale keep in tables of their
  own (polls, private messages) stays behind, and the report names it. Addresses such as
  `/community/its-forum/its-title/` lead on. It was written after wpForo's source and tested
  with a rebuilt website, not yet with a real one
  ([details](docs/IMPORT.md#what-is-carried-over-from-wpforo)).
- **Import from Invision Community:** `bin/inferno import invision` takes over Invision
  Community 4 and 5, and IP.Board 3 before it. Members come with their passwords (those of
  IP.Board 3 as well), groups, profile fields and photos, forums with their rules and who
  may read and write in them, topics with prefixes and tags, posts with their files and
  earlier versions, also from the archive, questions, polls, reactions, conversations with
  their folders, status updates, bans, warnings, reports and saved actions. Clubs become
  groups members can join, with forums of their own, and what somebody wrote anonymously
  stays anonymous. Addresses such as `/topic/12-its-title/` and `index.php?showtopic=12`
  lead on. Invision's source is not public, so the import rests on what other projects'
  tools say about its tables; it was tested with rebuilt forums, not yet with a real one
  ([details](docs/IMPORT.md#what-is-carried-over-from-invision-community)).
- **Import from vBulletin:** `bin/inferno import vbulletin` takes over vBulletin 3.6 to 4.2
  and 5. Members come with their passwords, groups with their leaders, profile fields and
  avatars, forums with who may read and write in them, threads with prefixes and tags,
  posts with their files and earlier versions, polls, visitor messages, announcements,
  bans, infractions and notes about members. Private messages between the same people about
  the same thing become one conversation, in the folders they were in. Texts that an old
  forum had stored in another character set than its database believed, as many did, are
  read as what they are. Addresses such as `showthread.php?t=12`, `/threads/12-its-title`
  and version 5's `/forum/its-forum/12-its-title` lead on. vBulletin's source is not
  public, so the import rests on what its makers' and other projects' import tools say
  about its tables; it was tested with rebuilt forums, not yet with a real one
  ([details](docs/IMPORT.md#what-is-carried-over-from-vbulletin)).
- **Import from WoltLab:** `bin/inferno import woltlab` takes over WoltLab Suite Forum, and
  Burning Board 2, 3 and 4 before it. Members come with their passwords, groups with their
  leaders, profile fields and avatars, forums with who may read and write in them, private
  ones included, threads with labels, tags, best answers, announcements and what their
  forms asked, posts with their files and earlier versions, polls, reactions, conversations
  with their labels, comments on profiles, warnings, reports, the team's comments, pages
  and threads that were to appear later. Whoever read only a part of a conversation has
  just that part here. Addresses such as `/thread/12-its-title/`,
  `index.php?page=Thread&threadID=12` and `thread.php?threadid=12` lead on. WoltLab's forum
  is not free software, so the import rests on what WoltLab publishes around it and on
  other projects' tools; it was tested with rebuilt forums of four versions and with the
  real tables of WoltLab's core, not yet with a real forum
  ([details](docs/IMPORT.md#what-is-carried-over-from-woltlab)).
- **Imports bring along what the team knew:** warnings as history, without points and
  effects, notes about members, open reports, titles by number of posts, reserved names
  and blocked e-mail domains.
- **Imports keep plans:** NodeBB's topics to publish later are scheduled threads, pins
  with an end (phpBB, NodeBB, Discourse) end here at the same time, and MyBB's
  announcements stay up for as long as they were to. Solved questions, followed tags and
  ignored boards come along as well.
- **Imports do not guess:** where a forum keeps something in another way than the import
  knows, it stops and says what it did not find. From Vanilla, XenForo, Invision,
  vBulletin, WoltLab, bbPress and wpForo, whatever the rest does without stays behind
  instead, the report says so, and a later run can bring it along.
- **Whoever was silenced stays held back:** members who could not write in MyBB, SMF,
  NodeBB, Discourse or Invision, or only with approval, have their posts wait for
  approval here until the same time.
- **Threads that waited for approval, or were deleted, come back whole:** other forums
  hide such a thread's first post as well as the thread. Here the thread alone decides, so
  approving or restoring it shows all of it.
- **Imports bring more of what administrators had set up:** pages (phpBB, Flarum, MyBB's
  help documents), the order of threads in a forum, and where posts do not count.
- **Old addresses keep working:** after an import, links such as `viewtopic.php?t=12`,
  `showthread.php?tid=12`, `showthread.php?t=12`, MyBB's `thread-12.html`, SMF's `index.php?topic=12.0` and
  `index.php/topic,12.0.html`, `viewforum.php?f=5`, member profiles and attachment
  downloads are redirected permanently to the same content here, also from a directory
  such as `/forum/`, and only to what the visitor may see. The nginx configuration in
  `deploy/` passes addresses ending in `.php` to the front controller; no other PHP file
  is run.
- **Imports keep the accounts members signed in with**: GitHub, Discord and Google from
  Discourse, Flarum, NodeBB and XenForo, Google from phpBB and Invision. Each service is
  added switched off, and works as soon as an administrator enters a client of the board's own. Members who never
  had a password can go on signing in this way.
- **Imports bring smilies along**: those an old phpBB, MyBB or SMF forum had added, and
  Discourse's custom emoji, become emoji of the board's own with their pictures.
- **Imports carry votes for suggestions over**: from Discourse, categories with topic
  voting, from phpBB, its extension Ideas with the status of each idea, and from Vanilla,
  its ideas.

#### Running the board

- **Operations:** a command-line tool (`install`, `migrate`, `cron`, `cache:clear`,
  `views:warm`, `routes`, `key:generate`, `serve`, `demo:seed`); nginx, PHP-FPM and
  php.ini configurations; and documentation for architecture, deployment, security and
  performance.
- **Hosting packages:** a download runs as it is, after an upload and without a command
  line, Composer or a build step ([guide](docs/WEBHOSTING.md)). `.htaccess` files for
  Apache and LiteSpeed answer every address from `public/` and keep settings, database,
  logs and uploads out of reach, also where the whole board lies in the website. Where PHP
  is too old, or lacks `intl` or `mbstring`, the board says so instead of showing an empty
  page, and it does without functions that providers often switch off.
- **In a directory of a website:** the board also runs at an address such as
  `https://example.com/forum`, beside other content or other boards.
- **Web installer:** without `config/local.php`, every address shows an installer in the
  browser, in English or German, that needs no JavaScript. It finds the board's address by
  itself, checks PHP, its extensions, the writable directories and whether anyone could
  fetch private files from the web, asks for a token it writes to
  `storage/install-token.txt` (so only someone with access to the server's files can
  install), tests the database connection and installs like `bin/inferno install`. It also
  sets up how e-mails are sent, and signs in to the mail server once to see whether that
  works. It keeps SQLite databases out of `public/`, never touches a database that already
  holds a board, and switches itself off by writing `config/local.php`.
- **The installers ask for the board's time zone,** and the language they run in becomes
  the board's: in the browser the one shown, on the command line `--language`.
- **New boards** start with *Questions & Help* as a forum for questions and *Feedback &
  Ideas* as a forum for suggestions.
- **Updates without a command line:** after new files are uploaded, the board stays
  closed until its database has caught up, with a page saying that it is being updated
  (HTTP 503 with `Retry-After`; the API answers in JSON). On that page, whoever holds
  the token from `storage/upgrade-token.txt` applies the changes. `bin/inferno upgrade`
  does the same on the command line; cron and the queue worker do not run meanwhile.
  Compiled templates, routes and phrases are renewed automatically when the board's
  version changes, and **Tools → Caches** in the Admin control panel renews them, too.
- **System status:** a page in the Admin control panel for full administrators that
  checks the setup and the background work, each point with a hint how to fix it: the
  mode and address, PHP extensions, OPcache, memory, PHP's upload limits against the
  board's, disk space, writable directories, the protection of `config/local.php`, whether
  private files can be fetched from the web, the database, when cron last ran, waiting and failed jobs, e-mail delivery and the sender
  address. It lists the newest warnings and errors from `storage/logs`, with repeats
  counted, so administrators without access to the server see what went wrong. The
  dashboard summarises it.
- **What PHP itself complains about never shows in a page,** even where a server's settings
  would show it, and is in the log instead, once for each place. During development it
  ends the request, so nobody overlooks it.
- **Background tasks on the system page:** **System status** lists what cron does, with
  when each task last ran, how many items it handled and how long it took, and runs one
  or all of them at once. A task that fails does not stop the others; its error stays
  next to it, and counts as a warning, until it runs without one. Only one run at a
  time: cron skips its turn while another run is busy.
- **Background tasks without cron:** the system page shows an address that runs them, for
  the scheduler of a hosting package. Where there is neither, visits do it once nothing
  else has for 20 minutes: after the page was sent, for about ten seconds at most, and the
  next visit goes on with what was left.
- **E-mails through PHP's `mail()`** as an alternative to SMTP (`mail.transport` "php"), for
  servers and hosting packages with a mail program of their own.
- **Test e-mail:** **System status** sends a short e-mail to the administrator's own
  address straight away and shows the mail server's error if it fails.
- **Background job queue:** notification e-mails are queued and sent right after the
  request that caused them; failed sends are retried after 1, 2, 4 and 8 minutes, then
  kept as failed. Cron sends whatever is left, the command `bin/inferno queue:work` can
  run as a worker, and the Admin control panel shows waiting and failed jobs and retries
  failed ones.
- **E-mail log** (Admin control panel, full administrators): what the board sent to whom,
  and whether the mail server took it, refused it or sent it back, without the subject or
  the text. Kept for 30 days by default; the system status warns when e-mails fail.
- **E-mails that come back:** the board reads returned e-mails from a POP3 mailbox, or
  gets them from the mail server through `bin/inferno mail:bounce`. A member whose
  address does not work gets no more notifications there, sees why on every page, and
  gets them back with a new address or by opening a link sent to the old one. Password
  resets and security messages are always sent. Members can be searched by it, also with
  the REST API ([setup](docs/DEPLOYMENT.md#e-mails-that-come-back)).
- **Page cache for guests:** the forum index, forums, threads, tags, What's new, member
  pages, trophies and the legal pages are kept for guests for a short time (60 seconds
  by default, **Settings → Performance**) and served again without database work or
  rendering, in about 1.5 ms in our measurement. Each guest still gets their own form token
  and script nonce, and the "who's online" list and thread view counts
  still count them. Members, and guests with a session, always get pages of their own.
  Settings changes and every action of administrators and moderators empty the cache at
  once; new posts reach guests within its lifetime.
- **Redis cache:** the data cache can live in Redis (`config/cache.php`), so that boards
  on several web servers share it and a change made through one server reaches the
  others at once. The client is built in (no PHP extension needed) and speaks to Redis
  over TCP, TLS or a Unix socket, with a password or an ACL user. Entries are signed
  with a key derived from `app.key` and bound to their name, so values that anyone else
  wrote to Redis are ignored. If Redis cannot be reached, the board keeps running
  without a cache; **System status** shows whether Redis answers. `bin/inferno
  cache:clear` and updates clear the data cache wherever it lives.
- **Large boards:** with 646,000 posts, members' pages take 7 to 18 ms
  ([measurements](docs/PERFORMANCE.md)). The last page of a forum with 300,000 threads loads
  about as fast as the first, with stable page numbers and addresses. The database is asked
  only for what a page shows, and cron has SQLite and PostgreSQL look at the sizes of
  tables they would guess wrong. **System status** says when MariaDB has less memory than
  the search index needs.
- **Several servers**: background tasks and updates of the database hold a lease in the
  database, so cron can run on every server and only one run works at a time; servers
  that update at once (the container image does at every start) go one after the other.
  A run that dies frees its lease after half an hour (updates: 15 minutes).
  `bin/inferno upgrade --if-needed` does nothing when nothing waits.
- **Files in an S3-compatible bucket:** attachments, avatars and the files of the board's
  look (logos, site icon, stylesheets) can be kept in a bucket of Amazon S3, Cloudflare
  R2, Backblaze B2, MinIO, Garage or another service that accepts AWS Signature Version
  4, so that several web servers share them (`config/storage.php`). The bucket stays
  private: the board sends the files after its usual permission checks, attachments in
  pieces when players or download managers ask for ranges, avatars with a year of browser
  caching, and each server keeps copies of the board's look for its web server.
  `bin/inferno storage:copy` copies the files already on disk into the bucket (and with
  `--to-local` back), only what the other side lacks; `bin/inferno storage:check` writes,
  reads and removes a test file in each store. If the bucket cannot be reached, pages
  keep working, uploads and changes fail with a message, and files that could not be
  removed are removed by cron once it answers again. System status shows where files are
  kept.
- **Container image:** `Dockerfile` and `compose.yaml` run the board in one container with
  nginx, PHP-FPM 8.6 and its background tasks, next to PostgreSQL
  ([docs/CONTAINER.md](docs/CONTAINER.md)). The container runs as `www-data` with a
  read-only root file system and without capabilities, and keeps the settings, uploads
  and cache in two volumes. The board is installed in the browser (the setup token is in
  the container's log) or with `docker compose exec web inferno install`; cron runs every
  five minutes by itself, compiled templates are renewed when the image changes, and the
  container stops in under a second. The image is built from the repository; none is
  published.
- **The container configured through its environment**: the board's address and key,
  the database, e-mail, Redis and a bucket can be given as `INFERNO_*` variables, each
  also as `NAME_FILE` naming a file that holds it (a Docker or Kubernetes secret). They
  win over the settings file; the installer, in the browser and on the command line, asks
  for nothing the environment names and writes into the file only the rest. A wrong variable
  stops the board with a message that names it, never its value. The system status lists
  which are set. The container image applies a newer image's database changes at start
  (`INFERNO_UPGRADE=off` turns that off), and `compose.yaml` hands the database to the
  board this way.
- **Settings from the environment:** `INFERNO_LOCAL_CONFIG` says where the installer saves
  the generated settings (the container keeps them in its storage volume),
  `INFERNO_TRUSTED_PROXIES` lists the reverse proxies whose forwarded address and scheme
  are believed, and `INFERNO_CRON` tells the board that the container runs cron, so that
  the installer and System status say so instead of asking for a scheduled task.
- **`bin/inferno setup:token`** shows the token that the browser installer and the update
  page ask for.
- **Backups, restoring and moving between databases.** `bin/inferno backup` writes the
  database and the files (attachments, avatars, the board's look, also from a bucket)
  into one ZIP: every table as lines of JSON with its row count and SHA-256 in a
  manifest, read in one consistent snapshot a block at a time while the board runs.
  Configuration and `app.key`, sessions, the search index, rate limits and who is online
  are left out. Files on the server's own disk are held by hard links until they are
  packed, so a backup needs no second copy of them. `--encrypt` encrypts it with a
  passphrase (Argon2id, XChaCha20-Poly1305); `--dir` and `--keep` name it by date and
  keep the newest few, for cron. `bin/inferno restore` makes the tables with the
  backup's migrations, loads and checks the rows, runs newer migrations, lets counters
  continue, puts the files back and rebuilds permissions and the search index, into an
  empty database or, with `--force`, a replaced one. As the database may be of another
  kind than the backup's, this moves a board between SQLite, PostgreSQL and MariaDB. The
  system page shows the last backup and warns after a week.
- **Guides to permissions and to translating:** [docs/PERMISSIONS.md](docs/PERMISSIONS.md)
  explains groups, Allow, Revoke and Never, how the board combines them, every permission
  with its defaults, and recipes for common setups such as a members-only board, a staff
  forum or per-forum moderators. [docs/TRANSLATING.md](docs/TRANSLATING.md) covers the
  phrase files, writing translatable code, the checks and adding a language.

#### For contributors

- **Checks in the test suite.** PHPStan checks the code at level 10, the strictest, with
  no baseline and no ignored errors, and TypeScript the browser scripts in strict mode,
  from their JSDoc comments and without a build step (`node
  tests/Browser/check-scripts.mjs`). Every page an integration test receives is checked
  for ids used twice, labels and ARIA references that point nowhere, and controls
  without a name. After every forum test, the counters the board keeps as it goes must
  equal a recount from scratch. Every phrase must be used somewhere.
- **A browser suite in the repository** (`tests/Browser`, run in CI): Playwright opens
  169 pages as a guest, a member and an administrator, at desktop width and 320 px,
  light and dark, in English and German, checks each with the WCAG 2.2 A/AA rules of
  axe-core and for sideways overflow, and walks posting, replying, editing, reacting,
  searching, conversations and settings, also without JavaScript. Console errors,
  exceptions and CSP or Trusted Types violations fail it. It installs a throwaway board
  of its own.
- **Checks for phrases:** tests fail when code or a template looks up a phrase that does
  not exist, when pages send scripts a phrase they do not use or miss one they do, and
  when a phrase meant for scripts uses MessageFormat that scripts cannot read.
- **`bin/inferno bench:seed`** fills a test board with many members, threads and posts,
  shaped like a real board (three years, a long tail of long threads), on any of the
  three databases, and rebuilds the counters and the search index. It is refused in
  production.
- **The integration tests on a board in a directory** of a website
  (`INFERNO_TEST_DIRECTORY=/board-4711`): every address in every answer must stay in it.
- **Two made-up languages for developers** (`app.pseudo_locales`): one with accents and
  longer words, one from right to left. They show which text is not translatable and where a
  layout has no room.

### Security

- Nonce-based Content Security Policy with Trusted Types, signed CSRF tokens with Fetch
  Metadata checks, Argon2id password hashing, account and IP throttling, upload
  re-encoding and sanitization, and protection against escalation through delegated
  admin rights. See [docs/SECURITY.md](docs/SECURITY.md) for the full list and the results
  of the security review.
