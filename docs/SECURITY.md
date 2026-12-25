# Security

This document describes the security controls in Inferno Forum, how they were reviewed,
what the review found and fixed, and the risks that remain. Every control listed here is
implemented in the code and covered by tests unless stated otherwise.

## Controls

### Sessions and authentication

- **Sessions** are stored in the database and keyed by the SHA-256 of a random token.
  Over HTTPS the cookie uses the `__Host-` prefix and is `HttpOnly` and `SameSite=Lax`.
  A board in a directory of a website adds a mark of that directory to its cookies' names:
  two boards on one host keep apart, although `__Host-` cookies reach the whole host.
  The token is regenerated on sign-in, at the two-step verification step, on remember-me
  resumption and on sign-out. Guests get no session row until something is stored.
- **Passwords** are hashed with Argon2id and transparently rehashed when the cost
  parameters change. The password policy rejects short, common and username-derived
  passwords. Sessions are pinned to a fingerprint of the password hash, so a password
  change ends every other session.
- **Sign-in throttling**, per 15 minutes: 30 attempts per network (an IPv4 address or an
  IPv6 /64), 6 per account from one network, and 50 per account from browsers it was not
  signed in with before. Each attempt takes its slot in one statement before the password
  is checked, so parallel guesses cannot all slip through a check made before any of them
  counted; a successful sign-in gives its slots back. The member's own browsers only count
  against the per-network limits, so nobody can lock the owner out of their account from
  other networks. The account is the resolved one, so `Name`, `NAME`, full-width forms,
  invisible characters and the e-mail address share one budget. Unknown accounts take the
  same Argon2id verification time as known ones, so timing does not reveal which accounts
  exist. Confirming the password (10 wrong answers per 15 minutes), the second step
  (5 per 10 minutes) and passkey sign-ins (20 per network per 15 minutes) are counted the
  same way.
- **Two-step verification** (RFC 6238 TOTP): secrets are encrypted at rest
  (XChaCha20-Poly1305 with a key derived from the application key), there is replay
  protection per time step, and verification is limited to 5 attempts per 10 minutes.
  Recovery codes are stored hashed and are single-use; signing in with one says how many
  are left. Turning it on needs a recent confirmation (a taken-over session alone cannot
  put its own device in charge) and signs out every other session; turning it off or
  making new recovery codes needs a recent confirmation and a current code. When the stored
  secret no longer opens (the application key changed), members are told to use a
  recovery code instead of being told their code is wrong.
- **Confirming again** ("Confirm it is you"): the Admin control panel and every change to
  how an account is reached (name, e-mail address, password, two-step verification,
  passkeys, API keys, sign-in providers, sessions, data export and deletion) need the
  member to have proved who they are within the last 15 minutes (**Settings → Accounts →
  Confirm again after**, 5 to 120); each such page or change starts the time again. Signing
  in counts; resuming a session from the "stay signed in" cookie does not. Members confirm
  with their password, a code from their authenticator app (recovery codes are kept for
  signing in), a passkey of their own, or, for accounts without a password, a link e-mailed
  to their confirmed address that works for 15 minutes, once, and only in the browser that
  asked for it (its token is bound to a value in that session). The page leads back only to
  a path on the board. A form sent after the time ran out is not saved: the member confirms
  and sends it again. Scripts get 403 with the address of the confirmation page. A test
  checks that every `/admin` route and every one of these account routes asks for it.
- **Two-step verification for staff** (**Settings → Accounts**): while it is required,
  the rights of a member without it to moderate forums, handle reports, warnings and
  bans, and administer the board are withheld on every request (nothing is stored, so
  setting it up restores them at once). Everything else the member may do stays, so
  they can still reach the setup. An administrator can only turn the requirement on
  with two-step verification of their own. A member who lost both the authenticator and
  the recovery codes is reset by a full administrator (never for their own account) or
  with `bin/inferno user:reset-two-step` (it needs access to the server); either signs
  them out everywhere (sessions, remember-me tokens, known browsers, push subscriptions)
  and is recorded in the admin log and on the member's case file.
- **Known browsers and sign-in alerts**: every browser a member signs in with gets a
  random 256-bit token in the `inferno_browser` cookie (`__Host-` prefixed over HTTPS,
  `HttpOnly`, `SameSite=Lax`, 400 days). The account stores only a keyed hash of the
  token and the account id, so the database neither reveals the token nor links the
  same browser across accounts. A sign-in from a browser the account was not used with
  before is reported by e-mail (browser, IP address, time), at most 5 per hour and only
  to a confirmed address; the first browser of an account and sign-ins right after a
  password reset (which prove access to the address) are not. A password change forgets
  every other browser. Unused browsers are forgotten after 400 days, at most 50 are kept.
- **Confirmed addresses**: an address counts as confirmed only once the member proved
  they receive mail there: by a confirmation link, a password reset link, or a sign-in
  provider that vouches for it. Where the board does not ask new members to confirm
  their address, they can do it on the security page. Mail about the account's security
  (sign-in alerts, new API keys, a connected provider, a changed address) goes to
  confirmed addresses only.
- **Account pre-hijacking**: new ways into an account (two-step verification, passkeys,
  connected providers, API keys) can only be set up once it is active. When a password
  reset is the first proof that someone receives mail at the account's address,
  everything set up before it is removed in the same transaction: passkeys, connected
  providers, two-step verification and its recovery codes, and API keys (revoked). So
  someone who signed up with an address that is not theirs keeps no way in once its
  owner takes the account over. A reset link only works for the address it was sent to,
  and a reset never skips the approval of new accounts.
- **Changing the e-mail address** needs the current password and is limited to 10 per
  hour. Where the board confirms addresses, the new one counts as confirmed only once
  the link sent to it is opened: until then it gets no sign-in alerts, notification
  e-mails or summaries, so entering someone else's address sends them only the link.
  The previous confirmed address gets a notice with the new one partly masked
  (`m•••@example.com`), and pending password reset links stop working. An administrator
  changing a member's address likewise makes it unconfirmed and ends the links sent to
  the old one.
- **Username changes** need the current password, the permission "Change own username"
  and the interval since the member's own last change (30 days by default); they are
  limited to 10 attempts per hour. The old name stays reserved for the member for 30
  days, compared by the same confusable-character skeleton as new registrations, so no
  one else can take it over to receive the member's mentions or pose as them.
  Administrators may assign a reserved name deliberately.
- **Passkeys** (WebAuthn level 3) are discoverable credentials with required user
  verification, verified by the board itself: a strict CBOR decoder (definite lengths,
  bounded nesting), ES256, EdDSA or RS256 keys, the expected origin and site hash, a
  random one-time challenge that expires after five minutes, the user-present and
  user-verified flags, the account handle and a growing signature counter (a counter
  that does not grow is refused as a possible clone; synced passkeys report 0).
  Adding a passkey requires the current password. Members are identified to
  authenticators by a random handle, never by their id or name.
- **Sign-in providers** (OpenID Connect, GitHub and Discord) are added by full
  administrators only. Sign-ins use the authorization code flow with PKCE (S256), a random
  state and a random nonce, all kept in the session of the browser that started the
  sign-in; a sign-in can be finished once, within ten minutes, and only in that browser,
  so a callback link sent to someone else does nothing. An answer that names its provider
  (`iss`, RFC 9207) must name the right one, and one from a provider that says it always
  does so, as Discord does, must not leave the name out. GitHub and Discord have no such
  tokens to check: the board asks their API over HTTPS, with the access token from the
  sign-in, who it belongs to, and then drops the token. It goes by the permanent number of
  the account, never by its name, which can pass to someone else, and trusts an e-mail
  address only if the service has confirmed it. ID tokens are verified by the board itself:
  signature (RS256/384/512 with keys of at least 2048 bits, ES256/384/512, EdDSA with
  Ed25519, or HS256/384/512 with the client secret; `none` and unknown critical headers
  are refused), issuer, audience and authorized party, expiry, issue and not-before
  times with 60 seconds of tolerance, the nonce and the subject. Keys are cached for an
  hour and fetched again at most once a minute when a token names an unknown one. Only
  the provider and subject are kept, with the address the provider gave, for the
  member's overview; tokens are dropped. An identity is never linked because e-mail
  addresses match: members connect a provider themselves, after confirming their
  password, and are told by e-mail; an account is only created through a provider where
  the administrator allowed it, and not when the address belongs to an existing
  account. Two-step verification is asked for after a provider sign-in as after a
  password. Client secrets are encrypted with a key derived from `app.key` and must be
  entered again when the issuer or client ID changes, so a stored secret only goes to
  the server it was issued for; a new issuer removes the members' connections. Requests
  to providers go only to public addresses over HTTPS (every resolved address is
  checked, and curl connects to the checked one), without proxies, without following
  redirects, within 10 seconds and up to 1 MB.
- **Accounts without a password** (created through a provider, or imported without a
  usable hash) store an empty hash, which no password matches; signing in with a
  password is refused after the same verification time. Their owners set a password
  through a link e-mailed to their confirmed address. Disconnecting a provider is
  refused when it would leave the account without a password, passkey or switched-on
  provider.
- **Confirming the password** for sensitive changes (e-mail address, username, password,
  passkeys, two-step verification, connecting a provider, the data export, deleting the
  account) allows 10 wrong answers per account in 15 minutes, then refuses for the rest
  of the window, so a taken-over session cannot be used to guess the password.
- **"Stay signed in"** uses a selector/validator pair. The validator is stored hashed and
  rotated in place, with a 60-second grace period for parallel requests. Replaying an old
  validator is treated as cookie theft and revokes every token of that member.
- **Password reset and e-mail verification** tokens are random, hashed, single-use and
  expiring. The "forgot password" response is the same whether or not the address
  exists, and is limited to 5 per network and 3 per address per hour. The mail is sent
  after the response, in the member's language, so the answer neither waits for the mail
  server nor fails with it.
- **Invitation links** carry the invitation's number and a 132-bit keyed MAC over it and a
  random secret, so they cannot be guessed, and a copy of the database alone contains
  none. Places are counted in one conditional statement, so a link for one person admits
  one, however many register at once. What a link may do is checked when someone joins,
  not when it was made: a personal one needs an inviter who is an active member and may
  still invite, and no link adds anyone to a group with staff rights. Administrators see
  members' invitations, but not their links.
- **Texts written before signing in** are kept in the database, and only the numbers in
  the guest's own session lead to them. They are plain text until they are posted, and
  then pass the same checks as any post, with the permissions of the account that signed
  in. A guest's preview shows no pictures from elsewhere, so nobody can make the image
  proxy fetch addresses of their choice without an account. If someone signs up with a stranger's
  address and the stranger then resets the password, which proves the address for the
  first time, waiting texts are held back for them to check instead of being posted.

### Requests and responses

- **CSRF**: a signed double-submit token (MAC of a per-browser secret, rotated on sign-in
  and sign-out) on every state-changing request, plus a Fetch Metadata check that rejects
  cross-site POSTs.
- **Content Security Policy**: a per-request nonce with `'strict-dynamic'`, no
  `unsafe-inline`, `object-src` and `base-uri` set to `'none'`, `frame-ancestors 'none'`,
  and **Trusted Types** enforced (`require-trusted-types-for 'script'`), with one audited
  policy in `public/assets/js/modules/dom.js`.
- **Frames**: no page of the board can stand in a frame on another website, except the
  comments under `/embed/comments`, and those only on the website whose page they belong to
  and whose address a full administrator entered (`frame-ancestors`). They are stateless:
  they read and set no cookies, show what a guest sees, and have no control that acts for a
  member, so there is nothing to click-jack. The one form in them, which starts the thread
  of a page, needs no form token: all that a forged request can do is give a page that asks
  for comments its thread, within limits per network and website. Before a thread starts,
  the board opens the page through the same guarded fetcher as link previews (public
  addresses and usual ports only) and requires that the page shows the comments.
- **Other headers**: `nosniff`, `Referrer-Policy`, `X-Frame-Options: DENY`, COOP/CORP
  `same-origin`, a restrictive `Permissions-Policy`, and HSTS over HTTPS. Pages are
  `Cache-Control: private, no-cache`; account, administration, sign-in, password and
  registration pages, which can show recovery codes, an authenticator key or a new API
  key, are `private, no-store`, so the browser keeps them neither on disk nor in its
  history.
- **Redirects** go only to same-site paths: `//host`, `/\host`, tabs and newlines are
  rejected. The "back" URL after a validation error comes only from a same-host
  `Referer`.
- **Client IPs**: `X-Forwarded-For` / `X-Forwarded-Proto` are honoured only from proxies
  listed in `app.trusted_proxies`.
- **Errors**: production responses show a reference ID and log the details server-side.

### Authorization

- **Permissions** are compiled per group combination and checked with bit masks. Forum
  content the visitor may not see returns 404, so its existence is not confirmed.
- **Delegated administration**: Admin CP rights can be granted individually, and
  `Admin\PrivilegeGuard` ensures none of them leads to the others. Staff groups are the
  Administrators group, groups marked as staff, and groups holding any moderation or
  administration permission, board-wide or in a forum. Only full administrators (members
  of the Administrators group) may assign staff groups, edit, delete or create them, grant
  moderation or administration permissions anywhere, or manage the accounts of staff
  members (password, e-mail, groups, two-step reset, bans). A change to one's own groups,
  or to a group one is in, that would take away one's own access to the Admin CP is
  refused; `bin/inferno admin:grant` restores an administrator from the server.
- **Moving content** (threads, posts, merges, planned moves) takes *Move threads* in the
  source and the target forum; an author is told where their thread went only if they may
  read threads there.
- **Moderation log**: what the team does to other people's content and accounts, edits of
  their posts included. The old text stays in the edit history and is not copied into the
  log. Moderators see it with "View the moderator log".
- **Admin log**: every change in the Admin CP is recorded with the fields that changed
  and their values before and after (`Admin\Changes`). Passwords, secrets, keys and
  e-mail addresses are never stored, only that they changed; webhook addresses are kept
  without their path, which often carries a token. Only administrators with the "View
  logs" permission see the log; those who manage members find its entries about a member
  on the case file. Deleting an account removes its old names and values from it.
- **Maintenance mode**: a closed board answers everyone but administrators and groups
  with "Use the board while it is closed" with HTTP 503, also on the API. Signing in,
  password recovery, the legal pages and unsubscribe links stay reachable; registration
  does not.
- **Extensions** run code on the server, so only full administrators see and manage
  them, like webhooks and API keys. Nothing in the board uploads or downloads extension
  code: it comes from the server's files.
- **Reply bans** keep one member out of one thread. They are checked wherever a reply
  is saved, not only where the form is shown. Staff and members who moderate the forum
  cannot be banned, and a member is alerted only about a thread they may see.
- **Scheduled thread changes** run as the moderator who planned them, with that
  member's rights when the change is due: a moderator who has lost a right, been banned,
  deleted, or (where staff need it) has no two-step verification any more, plans
  nothing that still runs. Changes that are refused are dropped and logged.
- **Scheduled threads** are checked when they are scheduled, as a thread started then
  would be, and published as their author with the rights the author has when they are
  due: a thread whose author has been banned or deleted, may no longer start threads in
  that forum, or whose text is no longer accepted stays unpublished with the reason, and
  only its author is alerted. Each thread is published once: the run that removes it
  from the list starts it, in one transaction, so cron and a reader opening the forum at
  the same moment cannot both post it. Only the author and members who may edit any post
  in its forum can see, change, publish or delete it (others get 404); what moderators
  do is logged. The IP address stored with it is removed with all others after the
  retention period, and deleting the account deletes its scheduled threads and their
  uploads.
- **Group mentions** alert only members who may read the thread, are not banned, have a
  confirmed account and do not ignore the author, and only when the author may alert the
  group: staff and the group's own members, or everyone where the group allows it. A post
  alerts at most 200 members, and members outside the team alert groups in at most 10
  posts an hour, so a mention cannot become a mass mailing. Mentions inside quotes,
  edits and previews alert nobody. The member list shows a group's members only for
  groups that can be mentioned and for the team, whose members are listed anyway.
  Usernames and group names are compared by their look-alike skeleton, so neither can
  pose as the other.
- **Thread history** tells each reader only what they may know: forums and threads by
  name only where the reader may open them, a renamed thread's earlier title only to
  moderators, and posts that were hidden from the reader neither counted nor mentioned.
  Names come from the phrases with every value escaped; only links the board builds
  itself go in as markup.
- **Member case files** open for staff who may warn or ban members, or manage them.
  Each part needs its own right: warnings the right to warn, the moderation log the
  right to read it (or, without it, only the bans and warnings the visitor may give),
  what administrators changed on the account the right to manage members, reports the
  right to handle them. Case files of staff, and one's own, are for
  administrators who manage members; those of administrators, for full administrators.
  Staff notes are escaped like everything else and never shown to the member. They are
  not part of the export members download themselves; administrators answering a
  request for access under data protection law decide whether to pass them on, from the
  case file. Notes are deleted with the account they are about; those a deleted staff
  member wrote keep the placeholder name.
- **IP addresses in case files**, and the other accounts that used them, are shown to
  administrators who manage members and to moderators who may see IP addresses in every
  forum, never to those who may see them in some forums only. The page says that a
  shared address is a hint, not proof.
- **Reports** reach moderators only for content they may read: a report from a forum a
  moderator cannot open is a 404 for them, on its page and in every list, count, case
  file and staff e-mail. Reports of private messages go to everyone who handles reports.
  A report can only be handed to someone who may handle it; assigning compares the
  assignee shown in the form with the stored one, so a stale form changes nothing.
- **Staff e-mails** go only to members who still hold the right to act on them, are
  active and unbanned, have confirmed their address, and (where staff need it) have
  two-step verification; the summary checks this again when it is sent. They name the
  content's title and the member who caused them, nothing else.
- **Profile posts** follow the member's choice of who may write (all members, members
  they follow, nobody), checked on the server for every post; members they ignore never
  can. Moderators may always write and see deleted posts; a deleted post is a 404 for
  everyone else. Profile posts have no approval queue, so members whose posts would wait
  for approval (new members, warning points) cannot write them yet, filtered words are
  refused rather than held, and new members cannot post more links than in forums. Images
  are not rendered. Alerts are only sent to members who may view profiles, and deleting
  a post takes its alerts back.
- **Profile fields** are shown by audience: everyone, signed-in members, or only the
  member and staff (members of a staff group, or administrators who manage members).
  Values are text, escaped like everything else. Web addresses are parsed with the WHATWG
  URL parser, must be http or https and are stored in their normal form; values are
  checked again when shown, so text from before a field became a web address never ends
  up in a link, and options an administrator removed are not shown.
- **Following** is visible to the member being followed (an alert and the list of
  followers). Follow alerts are taken back on unfollowing, and followers hear only of
  threads they may read.
- **Helpful votes** are private: replies show only how many members found them helpful,
  never who. Votes need their own permission, are checked against the reply and thread
  being visible to the voter, and cannot go to the question or one's own replies.
- **Community experts** are computed from visible question threads only, without answers
  to one's own questions; banned and inactive members never qualify. A profile lists only
  the forums the viewer may see.
- **Reactions** are managed by administrators with the settings permission. A reaction
  someone used cannot be deleted, only retired, and a retired reaction can be taken back
  but not given. Each reaction is a single emoji (one grapheme cluster), checked on the
  server.
- **Private conversations** are visible only to their active participants. Staff get the
  same 404 as everyone else. When a member reports a conversation message, moderators see
  that message and its files only, not the rest of the conversation.
  Stars belong to the participant who sets them and are never shown to anyone else.
- **Files in private conversations** have a permission of their own and open only for the
  conversation's active participants, checked on every request, so a link passed on shows
  nothing to anyone else. Moderators who handle reports can open those of a message
  someone reported. A sender can take their files out of a message, but not while a report
  about it is open. When everyone has left, the conversation is deleted with its files; if
  a report is still open, that waits until it is closed.
- **Similar threads** are taken only from visible threads in forums the reader may read.
  The list below a thread is cached per set of readable forums, and each thread is
  checked again when the list is shown. The lookup while writing needs an account.
- **Catch-up page:** one request marks at most 50 threads read, only visible threads in
  forums the member may read, and never later than the current time, so a crafted form
  cannot mark replies as read before they exist.
- **Who is reading** lists only members who show their online status (administrators who
  manage members see hidden ones, as on the online page), never the reader themselves,
  and guests only as a number. **Who posted?** counts visible messages only and answers
  404 for threads the reader cannot see.
- **Birthdays** are what the member entered, shown to whoever may view profiles; the
  year only as an age, and only if the member gave it. The **team page** needs the same
  permission and shows the online status only of members who show it.
- **Searching one thread** checks that the reader may see the thread and that its forum
  is searched at all; otherwise the thread is ignored and nothing reveals whether it
  exists.
- **Your files** lists only the member's own uploads. A file in a post the member can no
  longer see is listed without the post, and its preview and link are left out where the
  member may not open attachments there. Only the uploader can delete files there: those
  that are not in a post yet, and those in their private messages.
- **Unanswered and popular threads** list only visible threads in forums the visitor
  may read. The popular ranking is kept for the whole board, but holds only thread ids
  and counts; each list is filtered for the visitor before anything is shown, and the
  counts include only visible replies and reactions to visible posts. The best posts work
  the same way, from a ranking of post ids.
- **Replying in a new thread** takes only visible posts in visible threads that the
  member may see (otherwise 404); a thread sent with any other post stands on its own.
  The thread goes only into a forum where the member may start threads. Its opening line
  names the post only to readers who may see that post. The original thread's note
  appears only where the member could also have replied there (not locked, no reply
  ban), and shows only to readers who may see the new thread and do not ignore its
  starter.
- **Ignoring forums** takes only forums the member may see (otherwise 404), and only
  changes what that member is shown and sent. The account names ignored forums only
  while the member may still see them. Ignoring never hides anything that was asked for
  by name: watched threads, quotes and mentions still arrive.

### Content

- **Formatting**: member text never passes through as HTML. The formatter emits a fixed
  set of tags and attributes and escapes every text node. Every link and image URL is
  parsed with the WHATWG URL parser and checked against an allowlist of schemes; images
  must be absolute http(s). Links that dot segments would resolve off-site (`/.//host`)
  are rejected. Links get `rel="nofollow ugc noopener"` unless they point to the board
  itself.
- **Images from other sites** never reach a reader's browser from that site unless the
  board allows it. By default the board fetches them itself (`/proxy/image`); the
  Content Security Policy then allows images from the board only (`img-src 'self'
  data: blob:`). The proxy fetches only addresses the formatter signed when it rendered a
  message (a keyed BLAKE2b MAC from `app.key`), so it is no open relay. Like webhooks, it
  resolves the host, refuses it if any of its addresses is not public (private, loopback,
  link-local and cloud metadata ranges, NAT64 and 6to4 forms of them, names such as
  `localhost` or `*.local`), connects to the address it checked, never through a proxy
  from the environment, and checks every redirect the same way (three at most). Only
  `http` and `https` on their standard ports. Boards on an intranet can allow private
  networks (`config/images.php`); loopback and link-local addresses, where clouds serve
  their metadata, stay refused even then. At most 10 MB, 5 seconds to connect, 10
  without data and 20 in all; at most eight fetches at a time, and one per image however
  many readers ask. The type comes from the bytes (JPEG, PNG, GIF, WebP, AVIF; never
  SVG), and images with more than 50 megapixels or a side above 20,000 pixels are
  refused. Responses carry `nosniff`, a `sandbox` CSP and CORP. Each visitor (an IPv4
  address or an IPv6 /64) may make the board fetch 120 new images in ten minutes. Images
  are kept for a week and fetched again then (the old copy stays if the site fails),
  failures for ten minutes; the cache is pruned hourly and kept under its size limit.
  Boards may instead show a card that loads the image from its site after the reader
  agrees (then `img-src` also allows `https:`), or only a link.
- **Cards for links** to other sites are off until an administrator turns them on
  (*Settings → Posting & spam → Cards for links*). The board then reads the pages itself,
  in the background, with the same network guards as the image proxy, but never from a
  private network, not even where the proxy may: what is read is shown to readers. It
  reads only HTML, at most 512 KB and 8 seconds of it, sends no cookies and no address of
  the page the link is on, and takes nothing but the title, the description and the
  address of a picture, as text. A card always names the host the link leads to, never a
  name the page gives itself; hosts in scripts other than Latin appear in their coded form
  (`xn--…`). Titles pass the word filter. A link is only looked up when a post shows it to
  a member, or to a guest within a week, never for private conversations, previews in the
  editor or posts waiting for approval. At most 300 pages an hour, and 30 from one site in
  ten minutes; a page that fails is asked again after an hour, a day, a week, then every
  30 days. Pages that wait for a card name it by a key the board signed. Pictures come
  through the image proxy or not at all.
- **Cards for links to the board** are made for each reader when a page is built and never
  stored: a thread or forum the reader may not see, a deleted post, or something written
  by a member they ignore stays a plain link.
- **Video preview frames** come through the same proxy and only in its mode, from
  addresses the formatter signed (`/media/posters/{provider}/{id}`, a MAC of provider
  and id under its own key). YouTube's frame address is built from the checked video
  id (`i.ytimg.com`). For Vimeo the board asks its oEmbed endpoint
  (`vimeo.com/api/oembed.json`) with the same network guards, reads at most 64 KB of
  JSON, and uses the answer only if it is an `https` address on `i.vimeocdn.com`
  without port or credentials; answers are cached for a week, missing ones for six
  hours, and each question counts towards the visitor's image proxy limit. The player
  itself still loads only after the reader agrees.
- **Players of other sites** (YouTube, Vimeo, Twitch, Spotify, SoundCloud and PeerTube
  servers the administrators name) load only after the reader agrees. Their addresses are
  built from checked ids, never taken from the message, and the policy's `frame-src`
  names exactly the hosts of the sites that are switched on: `'none'` with none of them.
  A PeerTube server must be entered as a host name; its players run in a sandboxed frame
  like the others.
- **The board's own emoji** are added by administrators only. Every picture is decoded and
  written anew (animated GIFs are rebuilt block by block by the same code as in posts),
  so a file is an image and nothing else; SVG files are refused. Messages hold only the
  name, which is looked up when they are shown.
- **Resource limits**: 500 KB per message before parsing; caps on nesting depth,
  delimiter runs and table cells (5,000 per message, so a few bytes cannot expand into
  megabytes); every scanner is linear-time. Performance tests cover pathological inputs.
- **Syntax highlighting** runs on the server when a message is rendered, so no script
  or third party sees the code. It escapes all text and adds only `<span
  class="tok-…">` elements; tests decode the output of every language back to the exact
  input. A block above 50 KB, or code beyond 100 KB in one message, stays plain, so a
  message cannot make rendering slow or its HTML grow without bound; tests time hostile
  input in every language (the slowest, 100 KB of it, takes under 0.1 s).
- **Uploads**: an extension allowlist, with the type detected from the file content and
  required to match the extension. JPEG, PNG and WebP are decoded and re-encoded with
  GD, which drops EXIF/GPS data and any appended payload. (The browser scales large
  photos down before it sends them, so theirs does not even reach the server.) GIFs are
  rebuilt block by block (`Attachment\GifSanitizer`), which keeps animation but drops
  comments, metadata blocks and trailing data; a GIF may have at most 300 frames and 100
  million pixels across all of them, so a small file cannot make browsers decode
  gigabytes. Images have a pixel-count limit, and one that needs more memory than PHP
  may use is refused before it is decoded. Files are stored outside the web root (or in
  a private bucket) under random names and served through a permission check with
  `nosniff`, a `sandbox` CSP, CORP, and `attachment` disposition for anything that is
  not an image.
- **Avatars** are re-encoded to WebP under fixed names.
- **Files in a bucket** (S3-compatible storage): the bucket stays private and every
  request is signed (AWS Signature Version 4), with certificate checks and without
  following redirects. The key and secret are read from `config/local.php`; messages,
  logs and the system status name the bucket's address, never the credentials. The
  board sends files from the bucket only after the checks it makes for files on its
  disk, avatars only of members who have one, and files of the board's look only under
  the names the current settings use, so made-up addresses never reach the bucket. Removals that fail while the bucket is away are retried by cron until they
  succeed, so deleted content does not stay behind in the bucket.
- **SQL** always uses bound parameters. Sort orders come from enums or allowlists, and
  `LIKE` patterns are escaped.
- **Mail** headers reject CR/LF, and SMTP bodies are normalized and dot-stuffed.
- **Returned e-mails** come from anywhere, so the board believes only those that carry the
  mark of an e-mail it sent: 128 random bits in the Message-ID, known to the recipient
  alone. Someone can therefore make the board stop writing to their own address, but to
  nobody else's, and only until a link sent there is opened. Password resets and
  security messages are sent all the same.
- **The e-mail log** is for full administrators. It has the recipient, the kind of e-mail
  and the mail server's answer, not the subject or the text, which could quote private
  conversations; it is pruned after 30 days by default, is part of a member's data
  download and goes with the account.
- **Push notifications**: the server posts only to HTTPS endpoints on the configured
  push service hosts (no IP addresses, other ports, credentials or redirects), so a
  forged subscription cannot make it request internal addresses. Messages are encrypted
  for the receiving browser (RFC 8291, a fresh key pair and salt per message), so push
  services cannot read them; the board's VAPID private key is stored encrypted with a
  key derived from `app.key`. Each subscription remembers the browser it was made in
  (the keyed hash of its `inferno_browser` cookie): signing out there ends it, and so do
  "sign out everywhere else", a password change or reset and the other sign-outs above,
  so a session someone took over for a moment does not keep receiving the member's
  notifications. Subscriptions are removed with the account and listed in the data export. `/push/renew` accepts no session or CSRF token by design: the browser
  proves itself with its previous endpoint, a secret only it and the board know.
- **REST API**: keys are random 256-bit values stored as SHA-256 hashes, shown once,
  with scopes, expiry and revocation. API requests are stateless (no session, no
  cookies, browser cookies ignored), so CSRF does not apply; every call runs the same
  permission checks as the website for the member the key acts as; `GET` requests
  mark nothing as read or seen (alerts stay unseen), searches count towards the
  member's search limit, and a forum or thread the member cannot read is answered like
  one that does not exist. A scope limits a key further and never adds rights: with
  `moderate`, a key does what its member may do as a moderator, and nothing if the board
  requires two-step verification of staff and the member has none. Members can give this
  scope to keys of their own only if they have such rights. `admin` exists only on keys
  full administrators make, and does not reach accounts and groups of the team, passwords,
  e-mail addresses, permissions, settings, keys or webhooks: a key is no second factor,
  and one that leaks must not be enough to take over the board. 300 requests per key per
  5 minutes. Full administrators
  manage all keys. Members whose groups may
  make keys for their own account confirm their password for each new key, get an
  e-mail about it, have at most 10 working keys and make at most 10 an hour; their keys
  stop working while their groups lack the permission. Members see and can revoke every
  key acting as them.
- **IndexNow** is off until a full administrator switches it on. Then the background
  tasks post addresses to `https://api.indexnow.org/indexnow` with certificate checks
  and without following redirects: addresses of threads guests can read that changed,
  and of threads that guests could read until a moderator deleted them or moved them
  out of sight (recorded when it happens, so a thread that was never public is never
  named, nor is anything that changes in a forum guests cannot read). Nothing about
  members is sent. The key is random (128 bits); the key file that proves it,
  `/<key>.txt`, exists only while IndexNow is on, and the key only lets someone submit
  the board's own addresses.
- **Webhooks**: only `https://` addresses; each delivery resolves the host and refuses
  any address that is not publicly routable (including NAT64 and 6to4 forms of private
  IPv4 addresses), then connects to the checked address (no DNS rebinding) without
  following redirects. Bodies are signed (HMAC-SHA256 over timestamp and body); secrets
  are stored encrypted. Only content guests may see is sent.
- **Appearance**: logos are re-encoded to WebP like avatars, and the site icon to PNG in
  each size, so nothing hidden in an uploaded file reaches visitors. Custom CSS can only
  be changed by full administrators, because a stylesheet can read what a page shows
  (attribute selectors with background images); it is not loaded in the Admin CP. The
  theme (accent, tone, corners) and the CSS are served as files from the board's own
  origin, so the Content Security Policy keeps `style-src 'self'`, and the live preview
  sets colours through the CSSOM, which that policy allows. Theme values are worked out
  by the board from a fixed set of choices and a colour, accepted only as `#rrggbb` (or
  `#rgb`) and written as numbers the board computed; nothing else an administrator types
  goes into that stylesheet.
- **Service worker**: it caches only fingerprinted assets, the board's look (files named
  after their content) and a generic offline page,
  fetched without cookies; pages always come from the network, so nothing personal is
  stored by it. The Trusted Types policy creates no script URL except the worker's own.

### Rate limits (besides sign-in)

| Action | Limit |
| --- | --- |
| Registration | 5 per IP per hour, or 40 with a valid invitation (a class or a club behind one connection), plus a honeypot field, a signed minimum fill time and a one-time proof of work (16 leading zero bits of SHA-256) solved in the browser, or the board's question without JavaScript; a solved check is claimed in one statement, so it counts once even when sent several times at once |
| Texts written before signing in | 20 per IP per hour, at most 5 waiting per guest, and 2,000 texts or 20 million characters on the whole board; previews for guests 30 per IP per minute, similar threads 40, with the same honeypot as registration |
| Contact form | 5 per member or IP per hour, and for guests 3 per e-mail address per hour, with the same honeypot, minimum fill time and proof of work as registration; addresses blocked from registering and blocked e-mail domains cannot write. Only the team's replies are ever sent to the address a guest typed, so the form cannot make the board e-mail strangers |
| Saving the profile | 30 per member per hour; members with fewer than 5 posts cannot add links to their signature |
| Posting | flood interval per member (setting, default 10 s) |
| New conversations | 10 per member per hour |
| Search | 10 per minute per guest IP, 30 per member |
| Reactions | 30 per minute |
| Reports | 10 per hour |
| Uploads | 40 per 10 minutes |
| Previews | 60 per minute |
| Images fetched by the image proxy | 120 per visitor (IPv4 address or IPv6 /64) per 10 minutes, together with questions to Vimeo about video preview frames; images and answers already cached do not count |
| Background tasks started on the system page | 10 per administrator per 10 minutes; one run at a time, across all servers |
| Test e-mails | 5 per administrator per 10 minutes, only to the administrator's own address |
| E-mail address changes | 10 per member per hour |
| Username changes | 10 attempts per member per hour, one change per interval (30 days by default) |
| Sign-in alert e-mails | 5 per member per hour |
| Reply bans | 60 changes per moderator per hour |
| Scheduled thread changes | 60 changes per moderator per hour, at most 10 waiting per thread |
| Scheduled threads | 30 per member per hour, at most 25 waiting per member, up to a year ahead |
| Group mentions | 10 posts that alert groups per member per hour (staff excepted), at most 200 members alerted per post |
| Case-file notes and bans | 60 per moderator per hour |
| Staff e-mails | 1 per kind (reports, approvals, registrations) per member per 15 minutes; the rest is summarised |
| Following | 60 changes per member per hour, at most 1,000 members followed |
| Profile posts | 20 per member per 10 minutes (members who skip the flood check excepted) |
| Helpful votes | 60 per member per 10 minutes |
| Similar-thread lookups while writing a title | 40 per member per minute |
| Sign-ins with a provider | 30 starts and 30 returns per network (IPv4 address or IPv6 /64) per 10 minutes; accounts created through a provider share the registration limit (5 per IP per hour) |
| Password links for accounts without a password | 3 per address per hour, like "forgot password" |

## Review

The code was reviewed in two independent passes: one on authentication, sessions and
access control, the other on output encoding, the formatter, uploads and injection. The
reviewers read the code and confirmed findings against a running instance. Results:

| Severity | Finding | Status |
| --- | --- | --- |
| High | A delegated "manage members" or "manage groups" right could be escalated to full administrator, for example by joining the Administrators group, granting admin rights to a group the delegate belongs to, or resetting an administrator's password or two-step verification. | Fixed (`PrivilegeGuard`) |
| Medium | The per-account sign-in throttle could be bypassed with differently spelled logins for the same account. | Fixed |
| Medium | Links such as `/.//evil.example` resolved to scheme-relative off-site links that were treated as internal (no `nofollow`, not counted by the new-member link check). | Fixed; formatter version bumped so stored content is re-rendered |
| Medium | Table-row padding let ~12 KB of input expand to ~3.5 MB of HTML. | Fixed (cell budget) |
| Low | GIF and AVIF uploads were stored byte-for-byte, keeping metadata. | Fixed (GIF sanitizer; AVIF only if GD can re-encode it) |
| Low | Huge `?page=` values caused HTTP 500. | Fixed (clamped) |
| Low | The "back" URL helper accepted a `//host` path, though this was not reachable through a real browser. | Fixed |
| — | "Preview ignores the message length limit" | Not an issue: the preview service already validates it |

A follow-up profiling pass found that some inline checks let PCRE scan the rest of the
message from every candidate position. That made `[[[[…` input quadratic: 200 KB took
1.1 s, and now takes 0.06 s. Every fix has a regression test that fails on the old code
(`tests/Integration/SecurityRegressionTest.php` and the formatter and attachment unit
tests).

These were reviews by automated agents, not a third-party penetration test or audit.

## Accepted risks and limitations

- **E-mail enumeration through registration or e-mail change.** Both forms report an
  address that is already in use, as most forums do. Registration is limited to 5
  attempts per IP per hour. "Forgot password" does not reveal anything.
- **Banned members can still sign in.** By design they see the ban notice and act with
  guest permissions. Account self-service (password, e-mail, two-step settings) stays
  available to them.
- **IP addresses** of posts, texts waiting for their author to sign in, conversation
  messages, logs and sign-ins are stored in clear text for moderation. They are removed
  after the retention period set in the privacy settings (365 days by default); sign-in
  records are deleted after 90 days and online activity after 24 hours. "Who's online"
  keeps no guest addresses: a guest is stored under a keyed hash of address and browser
  that changes daily, and a network adds at most 20 new guests a minute. The sign-in log
  keeps nothing that was typed for an account that does not exist (it may be a password),
  and no row per held-back attempt.
- **Earlier usernames and known browsers** are personal data too. The name history
  (old and new name, date, whether the member or the team changed it) is kept for as
  long as the account exists, because staff need it to recognise members; only the
  member and staff who may warn or ban see it. Known browsers keep the browser's
  identification and when it was first and last used, no IP address, and are forgotten
  after 400 days without use. Both are part of the data export and are deleted with the
  account.
- **Time zone and language of the browser** are kept with an account that follows it, as
  settings: the last ones it named, for e-mails and for pages without JavaScript. A member
  ends that by choosing their own. Nothing of the kind is kept for guests: their pages are
  written in the board's time zone, and a script in their browser changes the times there.
- **The data export** holds, besides what the member wrote and set: every IP address the
  board keeps of them (once each, with where and when it was recorded: posts, messages,
  sign-ins, sessions, staff actions, the registration request, "who's online"), their
  sessions and their registration note.
- **Reports** keep a copy of the text of a reported post, conversation message or profile
  post, so moderators see what was reported even after it was edited; the copies of what
  a member wrote are removed when their account is deleted. A member counts once per
  open case and subject, and each decision (resolved, rejected, reopened) is recorded in
  the moderation log, and on the reported member's case file.
- **Multi-server setups**: sessions and rate limits are stored in the database and so
  are shared. Uploads must be in a bucket or on shared storage. Cached settings
  converge within a minute, at once with Redis (see docs/DEPLOYMENT.md).
- Dependencies are limited to PHP and its extensions. Keep PHP, OpenSSL, libsodium, ICU
  and GD updated through your distribution.
- **Sign-ups through a provider** skip the board's proof of work and question: the
  provider's own sign-up is the barrier. Allow sign-ups only for providers whose
  accounts are hard to make in bulk (or that only your organisation's people have), and
  keep the registration limit in mind.
- **Extensions run with the board's rights.** There is no sandbox: an extension can read
  and change whatever the board can. The board keeps a *failing* extension from taking
  it down (it is left out and reported), not a malicious one from doing harm. The
  Content Security Policy and Trusted Types apply to extensions' pages and scripts as
  to the board's own.

## Operating securely

- Serve the board over HTTPS only and set `app.url` to the `https://` address. HSTS is
  then sent automatically.
- Keep `config/local.php` (`storage/config/local.php` in the container image) private.
  It contains the application key, from which the keys for CSRF tokens, session
  fingerprints, two-step secret encryption and the registration form signature are
  derived. Rotating it ends current sessions and makes stored two-step secrets
  unreadable, so members with two-step verification then need a reset.
- Expose only `public/` through the web server (see `deploy/nginx.conf`). Where a hosting
  package cannot do that, the `.htaccess` files that come with the board keep everything else
  out of reach. The installer asks the web server for private files and does not go on if it
  gets one; **System status** keeps checking.
- Run `bin/inferno cron` regularly: it expires tokens, sessions and bans. The address that
  does the same holds a secret key; it can start the tasks and nothing else, one run at a
  time, and shows no more than how many ran.
- Back up the board with `bin/inferno backup --encrypt` (see [DEPLOYMENT.md](DEPLOYMENT.md#10-backups)).
  A backup holds the members' personal data; unencrypted ones are written readable by their
  owner only, and encrypted ones need a passphrase kept apart from them (Argon2id and
  XChaCha20-Poly1305 from libsodium, authenticated chunk by chunk, so changes are noticed).
  Backups leave out `config/local.php` with the application key and the sessions, so a
  stolen backup neither decrypts two-step secrets nor signs anyone in.
- Install only extensions whose authors you trust, and keep `extensions/` writable by
  root only (see docs/EXTENSIONS.md).
- In containers, run the image as `compose.yaml` does: as `www-data`, with a read-only
  root file system, without capabilities and with `no-new-privileges`, and with
  `INFERNO_TRUSTED_PROXIES` listing only your reverse proxies (see
  [CONTAINER.md](CONTAINER.md#hardening)).

## Reporting a vulnerability

Please report suspected vulnerabilities privately, as described in the
[security policy](../SECURITY.md), and never in public issues.
