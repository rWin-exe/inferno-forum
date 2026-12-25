# REST API and webhooks

Inferno Forum has a JSON API for bots, integrations and other software. Version 1 can
read forums, threads, posts and member profiles, search, start threads, reply, react,
read the member's alerts, change and delete posts and threads, and moderate: approvals,
reports, warnings and bans. Administrators can also manage members, their groups and
forums with it. Webhooks (at the end of this document) tell other servers
about new, changed and deleted threads and posts, and about members.

The API acts for a member. Everything it shows or does goes through the same checks as
the website, for the member the key belongs to: forums the member cannot see do not
exist for the API either, posts awaiting approval appear only to their author and to
those who may see them, and posting obeys the member's permissions, the flood interval,
locked threads and the word filter.

## Keys

A key has a name, the member it acts as, one or more scopes and an optional expiry
date. It is shown once, when it is created; the board stores only its SHA-256 hash.
Keys can be revoked at any time.

**Keys made by the team.** Full administrators create keys for any member in the Admin
control panel under **API keys**. A dedicated member account for each integration makes
its posts recognisable and its permissions easy to limit.

**Members' own keys.** Members whose groups have the permission "Create API keys for
one's own account" make keys under **Account settings → API keys**, always for their
own account. On a new board moderators and administrators have it; administrators can
grant it to other groups. Making a key asks for the account password, and the member
gets an e-mail about it if their address is confirmed. A member can have up to 10
working keys and make up to 10 an hour. Keys run for 30, 90 (the default) or 365 days,
or until revoked. A key a member made stops working while their groups lack the
permission; keys the team made for them keep working.

Members see every key that acts as their account, including keys the team made, and
can revoke any of them. The Admin control panel lists all keys and says who made each.
Deleting an account deletes its keys; the data export lists them, without the key.

| Scope | Allows |
| --- | --- |
| `read` | All `GET` endpoints |
| `write` | Starting threads, replying, voting for suggestions, reacting, reporting posts, marking alerts as seen, and changing and deleting the member's own posts and threads |
| `moderate` | Everything the member may do as a moderator: changing, moving, locking, deleting and restoring content, deciding on approvals and reports, warning and banning |

| `admin` | Managing members, their groups and forums, and reading the system status, as far as the member may as an administrator. Only keys made in the Admin control panel can have it |

A scope never adds rights: with `moderate`, a key does what its member could do on the
website, in the forums where they could do it. Members can give keys of their own this
scope only if they have such rights. If the board requires two-step verification for
staff, a member without it has none, over the API either.

A key has no second factor and confirms nothing with a password. That is why the API does
not reach what would hand the board to whoever finds a key, whatever its scopes: accounts
and groups of the team, passwords and e-mail addresses of members, permissions, settings,
extensions, keys and webhooks are changed in the Admin control panel only.

Send the key in the `Authorization` header:

```sh
curl -H "Authorization: Bearer ifb_…" https://forum.example.com/api/v1/me
```

The API is stateless: it ignores cookies, sets none and needs no CSRF token. Requests
without a usable key get `401` with `WWW-Authenticate: Bearer realm="api"`.

## Conventions

- Base path: `/api/v1`. Responses are JSON (`application/json`), also for errors.
- Request bodies may be JSON (`Content-Type: application/json`) or form-encoded.
- Times are ISO 8601 in UTC (`2026-11-25T18:04:05Z`); links are absolute.
- Lists have `data` and `meta` (`page`, `per_page`, `total`, `pages`); single objects
  have `data`. `?page=` selects a page; thread lists, alerts and search also accept
  `?per_page=` (at most 100).
- Names that administrators gave and translated (of forums, thread fields, options and
  reactions) are in the language of the member the key acts as. Go by `id`, which never
  depends on it; `url` does not either.
- Reading marks nothing as read or seen: alerts stay unseen until `POST /alerts/viewed`.
- `PATCH` changes only what the request names, and either all of it or, with an error,
  nothing. A request that names nothing the board knows answers `422`, so that a misspelt
  name does not pass for success. Changes show in the logs as they do on the website.
- `204` answers have no body.
- Post `message` is the source as written (Markdown); `html` is the board's sanitised
  rendering, safe to display. Links that the board shows as cards are paragraphs with the
  attribute `data-link-card` there. Emoji of the board's own are
  `<img class="emoji" data-emoji="name">` with a full address. Links to media the board has
  players for are `<figure data-embed="youtube" data-embed-id="…">` around the plain link:
  nothing is loaded from there until you do.

## A description for tools

Every board describes its API itself, at `/api/v1/openapi.json`: all calls with what they
take and answer, for tools that make clients, tests or a reference from it. The same is
there to read at `/help/api`. The board's own tests hold every answer of the API against
this description, so it says what the API does. This guide adds what a list of calls does
not say.

## Endpoints

| Method and path | Scope | Returns |
| --- | --- | --- |
| `GET /me` | read | The member the key acts as, with the key's scopes |
| `GET /openapi.json` | none | This API as an [OpenAPI](https://www.openapis.org/) 3.1 document |
| `GET /forums` | read | The node tree the member can see, in display order, with `depth`. `language` is what members write in there (`de`, `pt-BR`), or `null` in a forum for everyone |
| `GET /forums/{id}` | read | One node, with `can_post_thread` and `fields`, what the forum asks about its threads: for each its `id`, the `name` it is sent with (`field_3`), `title`, `description`, `type` (`text`, `number`, `choice`, `choices`, `date`, `url`), `unit`, `decimals`, `max_length`, whether it is `required`, the parameter that filters by it (`filter`: `f3`, or `null`), and its `options` with `id` and `title` |
| `GET /forums/{id}/threads` | read | Threads of a forum, pinned threads first on page 1. `sort` (`last_post`, `created`, `replies`, `views`, `title`, `votes`; the forum's own order if left out; by `last_post`, a sunk thread (`is_sunk`) comes where it was started) and `dir` (`asc`, `desc`) choose the order, which `meta` repeats; `prefix_id` keeps threads with that prefix, `unsolved=1` the unsolved questions of a question forum, `status` the suggestions of a suggestion forum with this status (`active`, `planned`, `in_progress`, `done`, `declined`, `all`, or `mine` for those the member voted for; all if left out). Thread fields filter by `f3={option id}`, or for numbers and dates by `f4_from` and `f4_to` |
| `GET /threads/{id}` | read | One thread, with its tags. A suggestion carries `suggestion`: its `status` (`open`, `planned`, `in_progress`, `done`, `declined`, `duplicate`), its `votes`, and whether the key's member `voted`; for other threads it is `null`. An article carries `article`: its `teaser` (the author's, or the first lines of the text), its length in `words` and `reading_minutes`, and its `cover` with `url`, `width`, `height` and `description` (`null` without one, or where the key's member may not see attachments); for other threads it is `null`. `fields` lists what the thread says to the fields of its forum: `id`, `title`, `value` (an option's id for `choice`, a list of them for `choices`, a number for `number`, otherwise a text such as `2026-12-24`) and `text` as readers see it |
| `GET /threads/{id}/posts` | read | Posts of a thread in order, in pages of the board's "posts per page" setting |
| `GET /posts/{id}` | read | One post. Posts carry `reactions` (`reaction_id` and `count`, in the board's order) and `own_reaction_id`, the reaction the key's member gave |
| `GET /members/{id}` | read | A member's public profile (needs the "view profiles" permission) |
| `GET /reactions` | read | The board's reactions with `name` (in the member's language), `emoji`, `score` and `is_active`; retired ones stay listed because posts can still carry them |
| `GET /alerts` | read | The member's alerts, newest first: `type`, `content`, `actor`, `others` (how many more did the same), `text` (in the member's language), `url`, and the times it was made, seen and opened. `meta.unviewed` counts the unseen ones |
| `GET /search` | read | Full-text search, like the search page: `q` (required), `type` (`posts`, `threads` for their first posts, or `titles`), `order` (`relevance` or `date`), `forum_id` (with its subforums), `thread_id`, `author_id`. Each hit has the thread, the author, an `excerpt` around the words found and a `url`; `meta.terms` lists the words to highlight, and `meta.capped` says the board stopped counting at 500 |
| `POST /forums/{id}/threads` | write | Starts a thread: `title`, `message`, optional `tags` (comma-separated), `prefix_id`, `type` (`discussion` or `question`, where the forum leaves the choice; in a suggestion forum every thread is a `suggestion`, in an article forum an `article`), what the forum's thread fields ask for as `field_{id}` (for `choices` a list of option ids), and `accept_rules` where the forum asks members to accept its rules first (see below). `201` with the thread |
| `POST /threads/{id}/posts` | write | Replies: `message`, and `accept_rules` like above. `201` with the post |
| `PUT /threads/{id}/vote` | write | Votes for a suggestion; voting again changes nothing. Returns `voted`, `votes` and `votes_left`, how many votes the member has left in that forum (`null` where there is no limit) |
| `DELETE /threads/{id}/vote` | write | Takes the member's vote back, if there is one. Returns the same as `PUT` |
| `PUT /posts/{id}/reaction` | write | Gives the reaction `reaction_id`, replacing the member's previous one; the same one again changes nothing. Returns `own_reaction_id`, `reactions` and `reaction_score` |
| `DELETE /posts/{id}/reaction` | write | Takes the member's reaction back, if there is one. Returns the same as `PUT` |
| `POST /alerts/viewed` | write | Marks alerts as seen: `ids` (up to 100 at a time) or `"all": true`. Returns `unviewed` |
| `POST /posts/{id}/report` | write | Reports a post to the team: `reason`. At most 10 an hour, shared with the website. `204` |

### Changing and deleting

The member's own posts and threads take `write` (`moderate` will do as well), everything
else takes `moderate`. The same limits apply as on the website, such as the time in which
members may edit a post.

| Method and path | Returns |
| --- | --- |
| `PATCH /posts/{id}` | Changes the `message`. Returns the post |
| `DELETE /posts/{id}` | Deletes a post; the first post takes its thread along. Optional: `reason`, `tell_author` (the author gets an alert with the reason), and `permanent` to remove it for good, which takes `moderate`. They can be sent in the body or in the query. `204` |
| `POST /posts/{id}/restore` | Brings a deleted post back (`moderate`). Returns the post |
| `PATCH /threads/{id}` | Changes `title`, `prefix_id` (`0` for none), `tags` (a list, or a text with commas; replaces all of them) and answers to thread fields (`field_{id}`; those not named stay). With `moderate` also `is_sticky`, `is_locked`, `is_sunk`, `forum_id` to move it, and for a suggestion `suggestion_status` with an optional `suggestion_note` and, for `duplicate`, the thread `duplicate_of`. Returns the thread |
| `DELETE /threads/{id}` | Deletes a thread, with the same options as for a post. `204` |
| `POST /threads/{id}/restore` | Brings a deleted thread back (`moderate`). Returns the thread |

### Moderation

All of these take `moderate`.

| Method and path | Returns |
| --- | --- |
| `GET /moderation/approvals` | What waits for approval in the forums the member approves in, the longest waiting first: `thread`, `post`, `is_thread` (the thread itself waits, with its first post), `waiting_since`, `reason` and `report_id`, if reports took it out of sight. `filter` (`all`, `threads`, `replies`, `reported`) and `forum_id` narrow it |
| `POST /posts/{id}/approve` | Approves a waiting reply, or by its first post a waiting thread. Returns the post |
| `POST /posts/{id}/reject` | Refuses it: it is deleted. Optional: `reason`, `tell_author`. `204` |
| `GET /moderation/reports` | Reports, the latest first. `filter`: `open`, `mine`, `unassigned`, `resolved` or `rejected` |
| `GET /moderation/reports/{id}` | One report with its `comments`: who reported what and why, with the content as it was `reported`, and what the team did since |
| `PATCH /moderation/reports/{id}` | `state` (`open`, `resolved`, `rejected`) with an optional `comment`, and `assigned_to`, a moderator's id or `0` for nobody. Returns the report |
| `GET /moderation/registrations` | Accounts that wait for approval, the oldest first, with the `email` (only its domain unless the key's member manages members), the applicant's `note` and `texts` they wrote before signing up |
| `POST /moderation/registrations/{id}/approve` | Makes the account a member, by the member's id. Returns the member |
| `POST /moderation/registrations/{id}/reject` | Deletes the account; the applicant gets the optional `reason` by e-mail. `204` |
| `GET /moderation/log` | The moderation log, newest first |
| `GET /moderation/warning-reasons` | The reasons for warnings the team prepared, with their points and days |
| `GET /members/{id}/warnings` | The member's warnings, newest first; `counts` says whether a warning's points count, `meta.points` how many do |
| `POST /members/{id}/warnings` | Warns a member: a prepared `reason_id`, or a `reason` with `points` and `days` (`0`: never expires). Optional: `post_id`, `member_message`, `staff_note`, `public_note`. `201` with the warning; `meta` has the member's `points` and the `consequences` they led to |
| `POST /warnings/{id}/withdraw` | Takes a warning back; it stays on record. Returns the warning |
| `GET /members/{id}/ban` | The member's ban, or `null` |
| `PUT /members/{id}/ban` | Bans the member for `days` (`0`: until lifted) with a `reason`, or changes their ban. Returns the ban |
| `DELETE /members/{id}/ban` | Lifts the ban, if there is one. `204` |

### Administration

All of these take `admin`. Accounts and groups of the team answer `403` with the code
`staff_protected`. Names are the originals here, not translations.

| Method and path | Returns |
| --- | --- |
| `GET /admin/members` | Accounts, the newest first, with `email`, `state` (`valid`, `email_pending`, `moderated`, `disabled`), `primary_group_id` and `group_ids`, the other groups. `q` finds part of a name, former name or address, `email` a complete address, `state` also takes `banned` and `unreachable` (e-mails to the address come back), `group_id` keeps the members of a group |
| `GET /admin/members/{id}` | One account |
| `POST /admin/members` | Creates an account that works at once: `username`, `email`, and optionally `password`, `primary_group_id`, `group_ids` and `email_confirmed`, if you know that the address is theirs. Without a password, the member sets one through "Forgot your password?". No e-mail is sent. `201` with the account |
| `PATCH /admin/members/{id}` | Changes `username`, `state` (`valid` or `disabled`), `custom_title`, `primary_group_id` or `group_ids` (all of them). Returns the account |
| `DELETE /admin/members/{id}` | Deletes the account at once; `confirm_username` has to name it. Its posts stay or go as the board's privacy setting says. `204` |
| `PUT /admin/members/{id}/groups/{group}` | Adds the member to a group and leaves the others alone. Returns the account |
| `DELETE /admin/members/{id}/groups/{group}` | Takes the member out of a group. Returns the account |
| `GET /admin/groups` | The groups with their `member_count`; `is_team` marks those the API does not change |
| `GET /admin/forums/{id}` | A category, forum or link with all of its settings |
| `POST /admin/forums` | Creates one: `title`, and optionally `type` (`forum` if left out, `category`, `link`), `parent_id`, `description`, `display_order`, `icon`, `link_url`, `language`, `mode` (`discussions`, `questions`, …), `default_sort`, `vote_limit`, `allow_posting`, `count_messages` (both on if left out), `moderate_threads`, `moderate_replies`, `require_prefix`, `rules`, `rules_ack`, `thread_template`. `201` with the forum |
| `PATCH /admin/forums/{id}` | Changes any of these; `rules_again` asks members to accept changed rules again. Returns the forum |
| `DELETE /admin/forums/{id}` | Deletes an empty category, forum or link; `409` while something is in it. `204` |
| `GET /admin/status` | For monitoring, by full administrators' keys: `state` (`ok`, `warning`, `problem`), how many `problems` and `warnings`, and the `checks` of the system status page, without the slow ones |

Examples:

```sh
curl -X POST https://forum.example.com/api/v1/threads/42/posts \
  -H "Authorization: Bearer ifb_…" -H "Content-Type: application/json" \
  -d '{"message": "Build **#1234** passed."}'

curl -X PUT https://forum.example.com/api/v1/posts/1234/reaction \
  -H "Authorization: Bearer ifb_…" -H "Content-Type: application/json" \
  -d '{"reaction_id": 1}'

curl -X POST https://forum.example.com/api/v1/alerts/viewed \
  -H "Authorization: Bearer ifb_…" -H "Content-Type: application/json" \
  -d '{"ids": [87, 88]}'

curl -X PATCH https://forum.example.com/api/v1/threads/42 \
  -H "Authorization: Bearer ifb_…" -H "Content-Type: application/json" \
  -d '{"forum_id": 7, "is_locked": true}'

curl -X DELETE "https://forum.example.com/api/v1/posts/1234?reason=Advertising&tell_author=1" \
  -H "Authorization: Bearer ifb_…"
```

A forum can ask members to accept its rules before their first message there, and again
after a change in substance. Until the member has, writing there answers `422` with an
error for `accept_rules`; send `accept_rules: true` once the member has read them (they are
shown on the forum's page). The consent is kept as if given on the website.

## Errors

| Status | Meaning |
| --- | --- |
| `401` | No key, an unknown key, or a revoked or expired one |
| `403` | The key lacks the scope, the member may not do this, the member's account is banned, disabled or not yet confirmed, the member made the key and may no longer make keys, or the member has not accepted the current terms or privacy policy yet (they do that once in the browser) |
| `404` | Not found, or not visible to the member |
| `405` | The path exists, but not for this method; `Allow` lists the methods it takes |
| `409` | It is in that state already, or someone else was faster: deleted, decided on, withdrawn |
| `422` | Invalid input; `errors` names each field with its message. Search also answers this for a forum or thread the member cannot read, as for one that does not exist |
| `429` | Rate limit or flood interval; `Retry-After` gives the seconds to wait |
| `503` | The board is closed |

Error bodies look like `{"error": "…", "code": "invalid_input", "errors": {"title": "…"}}`.
Messages are in the member's language and may change between versions; `code` does not,
so programs should decide by it:

| Code | Status | Meaning |
| --- | --- | --- |
| `unauthenticated` | 401 | No key, an unknown key, or a revoked or expired one |
| `insufficient_scope` | 403 | The key lacks the scope this needs |
| `account_unusable` | 403 | The member's account is banned, disabled or not yet confirmed |
| `keys_not_allowed` | 403 | The member made the key and may no longer make keys |
| `staff_protected` | 403 | Accounts and groups of the team are not changed over the API |
| `terms_not_accepted` | 403 | The member has not accepted the current terms or privacy policy yet |
| `board_not_allowed` | 403 | The member's groups may not view the board |
| `forbidden` | 403 | The member may not do this |
| `not_found` | 404 | Not found, or not visible to the member |
| `method_not_allowed` | 405 | The path exists, but not for this method |
| `conflict` | 409 | The action conflicts with the current state (for example, already done) |
| `vote_limit` | 409 | The member has used all of their votes for suggestions in this forum |
| `invalid_input` | 422 | Invalid input; `errors` names each field |
| `too_many_requests` | 429 | Rate limit or flood interval; see `Retry-After` |
| `board_closed` | 503 | The board is closed; `reopens_at` says when it expects to reopen, if known |
| `board_updating` | 503 | The board's database is being updated; try again in a few minutes |
| `storage_unavailable` | 503 | The file storage cannot be reached; try again later |
| `server_error` | 500 | Something went wrong on the board; `reference` finds it in the board's log |

New codes may be added; treat an unknown one by its status.

## Limits

Each key may make 300 requests per 5 minutes. Writing is further limited by the
member's flood interval, unless the member's group may bypass it. Searching counts
towards the member's 30 searches a minute, shared with the search page.

# Webhooks

Webhooks tell another server about events on the board, as signed JSON `POST`
requests. Full administrators add them in the Admin control panel under **Webhooks**:
an `https://` address, the events to send and whether it is active. The signing secret
is shown once, when the webhook is created or given a new secret.

Only content that guests may see is sent: threads and replies that are visible, in
forums guests can read. Threads and replies that need approval are sent when a moderator
approves them, as `thread.created` and `post.created`. The titles of thread fields and their
options are sent as administrators wrote them, numbers and dates as the board's default
language writes them, whatever language the author reads.

Whoever keeps a copy elsewhere, such as a search index or a chat channel, should ask for
the `updated` and `deleted` events too, and treat an `updated` thread or post they do not
know as a new one. The changes of one request arrive as one event for each thread or
post, with everything as it was once all of them were made. Numbers that change with
every visit or reaction (`view_count`, `reactions`, `votes`) cause no event.

| Event | Sent when | `data` |
| --- | --- | --- |
| `thread.created` | a thread is started | `thread`, `post` (its first post), as in the REST API |
| `post.created` | a reply is posted | `thread`, `post` |
| `thread.updated` | something about a thread changes, or it can be read again after it was hidden or deleted | `thread`, and `changes`, what is different: `title`, `forum_id`, `type`, `prefix_id`, `tags`, `fields`, `suggestion` (its status), `is_locked`, `is_sticky`, `is_sunk`, `is_solved`, `posts` (posts were moved into or out of it: read them again), or `state` for one that is back |
| `thread.deleted` | guests can no longer read a thread: it was deleted, merged into another, moved out of sight or held back | `thread` with its `id` and `forum_id` only. Its posts are gone with it |
| `post.updated` | a post is edited, or is back | `thread`, `post` |
| `post.deleted` | guests can no longer read a post, while its thread stays | `post` with its `id` and `thread_id` only |
| `member.joined` | a new account becomes active (after e-mail confirmation and approval, where required) | `member`: `id`, `username`, `joined_at`, `url` |
| `member.deleted` | the account of a member is deleted | `member` with its `id` only. Their posts stay under another name or are deleted, as the board's privacy setting says; deleted ones are sent as such |
| `ping` | an administrator presses "Send test" | `message` |

## Requests

```http
POST /hooks/inferno HTTP/1.1
Content-Type: application/json
User-Agent: InfernoForum-Webhooks
X-Inferno-Event: thread.created
X-Inferno-Delivery: 5b0e4a1c-0f4e-4d0a-9b6e-2f3c8d7a1e90
X-Inferno-Signature: t=1795629845,v1=4f6c…

{"event":"thread.created","delivery":"5b0e4a1c-…","created_at":"2026-11-25T18:04:05Z","data":{…}}
```

`X-Inferno-Delivery` identifies a delivery and stays the same when it is retried, so a
receiver can ignore duplicates.

## Checking the signature

`v1` is the hex HMAC-SHA256 of `"<t>.<body>"` with the secret, where `t` is the Unix
time of the attempt. Compare in constant time and reject old timestamps:

```php
function inferno_webhook_is_genuine(string $secret, string $header, string $body): bool
{
    if (preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $header, $m) !== 1 || abs(time() - (int) $m[1]) > 300) {
        return false;
    }
    return hash_equals(hash_hmac('sha256', $m[1] . '.' . $body, $secret), $m[2]);
}
```

```js
import { createHmac, timingSafeEqual } from 'node:crypto';

function isGenuine(secret, header, body) {
  const match = /^t=(\d+),v1=([0-9a-f]{64})$/.exec(header ?? '');
  if (!match || Math.abs(Date.now() / 1000 - Number(match[1])) > 300) return false;
  const expected = createHmac('sha256', secret).update(`${match[1]}.${body}`).digest();
  return timingSafeEqual(expected, Buffer.from(match[2], 'hex'));
}
```

## Delivery

Deliveries go through the job queue, right after the request that caused them. A `2xx`
answer completes a delivery. If the receiver cannot be reached or answers `408`, `429`
or `5xx`, the delivery is tried again after 1, 5, 30, 120 and 720 minutes, so a receiver
that is down for half a day still gets its events. Any other answer is final. Every
attempt is logged with its status and duration on the webhook's page for 30 days. After
10 failed attempts in a row (of any delivery) the board turns the webhook off, says why
on its page and on the system page, and counts afresh once it is turned on again. Requests time out after 10 seconds and do not follow redirects.

Before connecting, the board resolves the address's host name. Every address it
resolves to must be publicly routable, so private, loopback, link-local, multicast and
reserved networks are refused, as are IPv6 forms that embed such an IPv4 address
(NAT64, 6to4). The connection then goes to the address that was checked, so the name
cannot be pointed elsewhere in between. Boards that need to reach their own network can
allow private addresses in `config/local.php`:

```php
'webhooks' => ['allow_private_addresses' => true],
```

Webhooks need PHP's cURL extension.
