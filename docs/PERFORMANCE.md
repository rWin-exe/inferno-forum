# Performance

All numbers below were measured on the code in this repository, with the production
configuration from `deploy/`. They show orders of magnitude and the relative effect of
the tuning options. They are not a promise for your hardware.

## Setup

| | |
| --- | --- |
| Machine | 4 vCPU (Intel Xeon @ 2.80 GHz), 16 GB RAM, Linux virtual machine |
| PHP | 8.6.0 NTS, OPcache on, `validate_timestamps=0`, JIT off, no preloading |
| Web | nginx 1.24 (1 worker) → PHP-FPM, `pm = static`, 4 workers, Unix socket |
| Databases | SQLite 3.45.1 (WAL); PostgreSQL 16.16 and MariaDB 10.11.14, each over local TCP; MariaDB with 2 GB of memory for its tables (`innodb_buffer_pool_size`), everything else as installed |
| Load | One client that asks for one page after the other for the times; `wrk -t2 -c16` for pages per second. Both run **on the same 4 vCPUs**, so the figures include the load generator's own CPU use. |

**Large dataset**: 20,000 members, 50,000 threads and 645,765 posts, all in the search
index. Posts are spread over three years, and the busiest thread has 2,955 replies. `bin/inferno bench:seed --members=20000 --threads=50000 --replies=10` builds this
board on any of the three databases (it is refused in production).

The next table is from December 2026. Sections further down that show what a single change
brought were measured when it was made, some of them on other data and with fewer
features; compare the numbers within a table, not between tables.

## Results: large dataset

Median time of a page in milliseconds, from the request to the last byte:

| Page, signed in | PostgreSQL | MariaDB | SQLite |
| --- | ---: | ---: | ---: |
| Forum index | 17.9 | 15.8 | 14.2 |
| Forum, page 1 (7,228 threads) | 14.9 | 12.9 | 12.3 |
| Forum, page 144 | 13.9 | 13.0 | 11.0 |
| Thread, 20 posts | 16.1 | 14.7 | 12.4 |
| Thread with 2,955 replies, page 1 | 15.2 | 13.9 | 11.6 |
| Same thread, page 148 | 15.3 | 15.0 | 12.0 |
| What's new | 10.1 | 10.9 | 10.1 |
| Member list | 6.7 | 6.8 | 7.5 |
| Member list, the middle | 10.9 | 14.8 | 13.1 |
| Profile | 10.6 | 10.6 | 9.6 |
| Who's online | 7.3 | 7.0 | 7.2 |

Guests get all of these pages in 1.1 to 1.6 ms on every database: each page is made at most
once a minute and kept for the others (see [below](#page-cache-for-guests)). Only "Who's
online" is always made anew, in 6.2 to 6.6 ms.

Thread pages look up posts by their stored position, so the last page of the longest
thread costs the same as its first. Deep pages of forums and of the member list take longer
the nearer they are to the middle, see [below](#deep-pages-of-long-lists).

Pages per second, 16 connections at a time, with the load generator on the same processors:

| Page | PostgreSQL, member | guest | MariaDB, member | guest | SQLite, member | guest |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Forum index | 376 | 2,784 | 418 | 2,216 | 504 | 1,274 |
| Forum, page 1 | 306 | 2,388 | 280 | 1,828 | 381 | 1,229 |
| Thread with 2,955 replies | 268 | 1,771 | 253 | 1,476 | 352 | 923 |

## What made the difference

The first run on a large dataset (588,672 posts, November 2026) found these problems, all
fixed and re-measured then:

| Problem | Before | After | Fix |
| --- | ---: | ---: | --- |
| "Latest posts" on the forum index sorted every post in visible forums | 1,251 ms | 5.2 ms | Only the K most recently active threads can contain the K newest posts, and none of those posts is older than the K-th thread's last post. Both bounds come from indexes. |
| What's new sorted all 50,000 threads | 52 ms | 7.0 ms | SQLite never gathers planner statistics by itself; `ANALYZE` (sampled) now runs after migrations and every 6 hours from cron. |
| Forum pagination counted 7,000 rows on every view | +8–11 ms | 0.05 ms | Uses the maintained per-forum thread counter (an exact count is still used for staff who also see hidden threads). |
| PostgreSQL hash-joined all 20,000 users to load one page of post authors | 25 ms DB time | 5 ms | Authors are loaded by primary key in a second query, so a misestimated row count cannot change the plan. |
| Every guest page view wrote "who's online" to the database (~1.1 ms of a SQLite write), and an ICU transliterator was built for every slug (10 ms in a new worker) | 7.3 ms | 5.0 ms (index, demo dataset, both changes together) | At most one activity write per visitor per 30 s, checked with a primary-key read. The transliterator is created only for non-ASCII text. |
| `[`/`<` scanners in the formatter were quadratic | 200 KB in 1.1 s | 0.06 s | Literal prefix check before the regex, and matching against a bounded window. |

### Pages of signed-in members

In December 2026, with many more features on each page, a round of profiling made members'
pages 12 to 70 % faster. Both versions ran side by side on the large dataset and got
their requests in turn; medians of 100 requests each, in milliseconds:

| Page | PostgreSQL, before | after | MariaDB, before | after | SQLite, before | after |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Forum index | 14.8 | 11.6 | 12.8 | 11.0 | 20.8 | 9.2 |
| Forum, page 1 | 20.4 | 14.4 | 15.7 | 13.2 | 12.6 | 10.9 |
| Thread with 2,955 replies | 52.5 | 15.7 | 24.2 | 14.7 | 18.4 | 12.4 |
| What's new | 14.3 | 11.2 | 12.7 | 10.9 | 10.8 | 9.5 |
| Member list | 10.0 | 7.5 | 8.7 | 7.1 | 8.1 | 7.1 |

- **One message instead of three.** With PostgreSQL, a prepared statement that is used once
  travels three times: to be prepared, to be run, to be forgotten. What a request asks for
  the first time now goes with its values, still apart from the SQL, in one message
  (0.17 ms instead of 0.31 ms for a small question here).
- **Only what a page needs is built.** What a service asks for is built when it is first
  used. A page loads about 70 PHP files fewer.
- **Nothing is asked in vain.** Most threads have no reply bans, planned changes or events,
  and most members no unseen alerts; pages now find that out first, or know it already.
- **What seldom changes is kept:** notices, prefixes, and the patterns dates are written in,
  which took ICU half a millisecond or more to work out for every page.
- **Small tables that databases take for large ones.** SQLite knows nothing of an empty
  table's size, and went through all threads of the visible forums to find that none is
  featured (1.2 ms with 5,000 threads, and growing with them). PostgreSQL never looks at a
  table with fewer than fifty changes, assumes a thousand rows, and read all 50,000 threads
  of a board to go with two featured ones (7.8 ms). The query now starts with the featured
  threads on every database (0.02 to 0.03 ms), and cron has PostgreSQL look at its small
  tables, too.
- **How many threads a forum has.** SQLite's sampled statistics stop counting at a
  thousand. It therefore took 7,000 threads for 1,000, and found the newest threads of the
  board by sorting all 50,000 (24 ms on every forum index). It now looks at this one table
  in full, which takes 0.06 s every six hours, and walks back through the index by time
  (under 1 ms).
- **The first post of a page.** To put a thread's events between its posts, the board asked
  for the smallest id after a position; PostgreSQL looked for it among all posts of the
  board (29 ms). The thread's own index has it at once.
- **No database for kept pages.** The connection is opened when something is first asked.
  Guests' pages from the cache go out before that, which on SQLite saves reading the schema
  (1.7 ms).

Counting every member's messages anew (**Tools & logs → Rebuild data**) looked for solutions
in all question threads for every single member. It now starts with the member's posts:
20,000 members with 646,000 posts take 6 s on PostgreSQL.

## PostgreSQL: use persistent connections

Opening a PostgreSQL connection over TCP with SCRAM-SHA-256 authentication took **15.5 ms**
here, more than rendering a page. Reusing a connection took 0.18 ms. Measured through
nginx + PHP-FPM on the large dataset:

| Page | `persistent = false` | `persistent = true` |
| --- | ---: | ---: |
| Forum index | 27.2 ms | 9.5 ms |
| Forum, page 1 | 27.7 ms | 11.3 ms |
| Thread, 2,856 replies | 25.5 ms | 10.8 ms |
| What's new | 25.7 ms | 10.0 ms |
| Member list | 21.1 ms | 5.8 ms |

The installer therefore sets `'persistent' => true` for PostgreSQL. Each PHP-FPM worker
keeps one connection, so PostgreSQL's `max_connections` must exceed `pm.max_children`.
When a persistent connection is reused, any transaction a previous request left open is
rolled back first. This was verified by reusing a connection within one PHP process.
Alternatives are PgBouncer, or a Unix socket with `peer` authentication.

MariaDB's connection handshake took 0.43 ms, so persistent connections are optional there.
SQLite opens its file in about 0.6 ms (mapping the WAL index) and always connects per
request.

## Page cache for guests

Pages that look the same for every guest (the forum index, forums, threads, tags,
What's new, member pages, trophies and the legal pages) are kept for 60 seconds by
default and handed to the next guests without routing, database work or rendering. Only
the form token and the script nonce are put in afresh for each visitor. Visitors with a
session or a "stay signed in" cookie, and therefore every member, always get their own
pages. Settings changes and every action of administrators and moderators make the kept
pages stale at once; new posts reach guests within the lifetime, which **Settings →
Performance** sets (0 switches the cache off).

Measured in-process (PHP 8.6, OPcache on, production mode, no HTTP server) on the demo
board with SQLite, 300 requests of the same thread page by a guest:

| | Median | p95 |
| --- | --- | --- |
| Rendered | 4.2–4.4 ms | 7.8–9.2 ms |
| From the page cache | 0.9–1.1 ms | 1.2–1.3 ms |

The "who's online" record and the thread's view count are still written for a page from
the cache, after the response has gone out (about 0.1 ms). A kept page shows the
readers of a thread or forum and the day's birthdays as they were when it was made, so
guests may see them up to the lifetime late. The kept pages are plain files
in `storage/cache/pages`; cron deletes old ones. The gain grows with the database work a
page needs, so it is larger with PostgreSQL or MariaDB over the network than with SQLite.

## Redis

The data cache can live in Redis instead of files (`config/cache.php`), which matters
when several web servers share one board (see
[DEPLOYMENT.md](DEPLOYMENT.md#11-several-web-servers)). On one server it costs time:
measured in-process on the demo board with SQLite and a local Redis 7.0 with a password,
330 requests of a thread page by a signed-in member (the first 30 not counted):

| Data cache | Median | p95 |
| --- | --- | --- |
| Files (`storage/cache/data`) | 5.9 ms | 11.1–12.1 ms |
| Redis on the same machine | 7.0–7.4 ms | 12.8–12.9 ms |

Each request opens a connection, signs in and asks Redis for a handful of entries, while
cached files come straight from OPcache. Keep the file cache on a single server.

## Similar threads and the catch-up page

Both were measured by their queries alone, with warm caches, on generated data in the
development container:

| Query | SQLite | PostgreSQL 16 | MariaDB 10.11 |
| --- | ---: | ---: | ---: |
| Similar threads for a title, 100,000 threads, usual word frequencies | 15–21 ms | not timed | not timed |
| Same, titles made of very common words | 73–100 ms | not timed | not timed |
| Catch-up page, member who watches 20,000 of 50,000 threads (525,000 posts), about 1,800 of them with unread replies; page 1 or page 50 | 17 ms | 45–57 ms | 41–74 ms |

On PostgreSQL and MariaDB the similar-threads query uses the new title index (checked
with `EXPLAIN`); its time there has not been measured at this size. For the catch-up
page, writing the comparisons of the three read marks as one `GREATEST(...)` made no
difference on either engine.

Creating the title index during the update took 0.5 s on PostgreSQL and 3 s on MariaDB
for 600,000 rows of the search index with 50,000 titles; new posts wait meanwhile.

## Searching one thread

Measured by the queries alone (the count and the first page of results), with warm
caches, on a generated search index of 300,000 entries in 3,000 threads of 100, in the
development container. "Common" is a word in a third of all entries; "rare" is in 0.1 %:

| Query | SQLite | PostgreSQL 16 | MariaDB 10.11 |
| --- | ---: | ---: | ---: |
| Whole board, common word (count + page) | 132 ms (page) | 0.9 + 128 ms | 87 + 584 ms |
| One thread, common word, without the thread index | 42 + 43 ms | 120 + 99 ms | 525 + 550 ms |
| One thread, common word, with the thread index | unchanged | 0.2 + 0.2 ms | unchanged |
| Rare word, whole board or one thread | a few ms | under 1 ms | a few ms |

PostgreSQL starts from the thread's entries once the index exists. SQLite and MariaDB
start from the full-text index either way and then keep the thread's entries, so a very
common word costs about as much as, or on MariaDB more than, searching the whole board.

## Searching a large board, and MariaDB's memory

Measured by the query for the first page of results alone, the best of three runs, on the
large dataset (645,765 entries in the search index):

| A word in … of all posts | SQLite | PostgreSQL 16 | MariaDB 10.11 |
| --- | ---: | ---: | ---: |
| 14 % | 163 ms | 286 ms | 332 ms |
| 88 % | 0.6 s | 0.6 s | 2.2 s |

MariaDB and MySQL keep their tables in memory of their own, 128 MB unless
`innodb_buffer_pool_size` says otherwise. The search index of this board has 610 MB. With
128 MB instead of 2 GB, the same two searches took **3.2 and 21 seconds**, and the similar
threads below a thread, looked up once per thread, 3 s instead of 0.1 s. Give the database
room for the table `search_index`; **System status** says when it has less.

## Unanswered and popular threads

Measured by the queries alone, with warm caches, on generated data in the development
container: 300,000 threads in 20 forums over a year, 1.5 million posts (10 % of the
threads without replies) and 1.5 million reactions. Times are medians of seven runs for
the unanswered list and the best of three for the ranking.

| Query | SQLite 3.45 | PostgreSQL 16 | MariaDB 10.11 |
| --- | ---: | ---: | ---: |
| Unanswered, page 1, without the new index | 20 ms | 17 ms | 49 ms |
| Unanswered, page 1 or 20, with it | under 1 ms | under 1 ms | 1 ms |
| Popular ranking, last 24 hours | 22 ms | 78 ms | 66 ms |
| Popular ranking, last 7 days | 72 ms | 113 ms | 138 ms |
| Popular ranking, last 30 days | 348 ms | 217 ms | 385 ms |

The popular ranking is worked out once per period and kept for 15 minutes, so a visitor
waits for it at most once in that time; every other view filters the kept list (a few
milliseconds). Two choices made it this fast. Replies are counted only in threads whose
last post falls into the period, through the index of posts by thread and date; counting
them by the date of the posts alone read every post on MariaDB for 30 days (1.1 s).
Every date range is given with both ends, because SQLite otherwise estimated that a
one-sided range matches a quarter of the table and went through every post instead
(950 ms instead of 22 ms for a day).

## Best posts

Measured by the query alone, with warm caches, on 100,000 posts of 208 days, nearly all
with a reaction; medians of seven runs.

| Posts of | PostgreSQL 16, before | with the index | MariaDB 10.11, before | with the index |
| --- | ---: | ---: | ---: | ---: |
| The last 7 days | 3 ms | 2 ms | 9 ms | 7 ms |
| The last 30 days | 14 ms | 2 ms | 73 ms | 2 ms |
| A year, or all time | 75 ms | 2 ms | 670–750 ms | 3 ms |

"Before" sorts all posts of the time by reactions and helpful votes together. Now each
of the two has an index with the date, the page reads the first thousand posts from
each, and adds up afterwards. The time no longer grows with the number of posts. The
ranking is kept for 15 minutes to 6 hours, depending on the period; PostgreSQL and SQLite
index only posts that have a reaction or a helpful vote.

## Deep pages of long lists

Skipping rows costs a database as much as reading them, so page 10,000 of a forum took a
thousand times as long as page 1. Page numbers stay, because addresses with them can be
shared and found again. What changed is how a page is found (`Database\Query::page()`):

- It is counted off from the end of the list that is nearer. The last pages are as fast as
  the first, and the slowest is in the middle.
- Only ids are skipped, in an index that has everything the decision takes: the order, the
  id that settles ties, and the state. The rows of the page are read by id afterwards.

Measured by the queries alone, with warm caches, on 300,000 threads in one forum and
100,000 members, in the development container; medians, each on a connection of its own:

| Page | SQLite 3.45, before | after | PostgreSQL 16, before | after | MariaDB 10.11, before | after |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Forum by last post, a tenth in | 48 ms | 2 ms | 44 ms | 4 ms | 108 ms | 8 ms |
| Forum by last post, the middle | 236 ms | 9 ms | 160 ms | 13 ms | 284 ms | 33 ms |
| Forum by last post, the last page | 500 ms | under 1 ms | 306 ms | 1 ms | 576 ms | 1 ms |
| Members by messages, the middle | 181 ms | 2 ms | 75 ms | 5 ms | 194 ms | 9 ms |
| Members by messages, the last page | 177 ms | under 1 ms | 154 ms | 1 ms | 194 ms | under 1 ms |
| Members by name, the last page | 237 ms | under 1 ms | 87 ms | 1 ms | 236 ms | under 1 ms |

Pages near the end need the exact number of rows. Forums keep theirs; the member list
counts beyond page 5, which takes 12 to 22 ms at 100,000 members. A forum sorted by
replies, views or title still sorts all of its threads for every page, as no index has
that order: 50 to 450 ms at 300,000 threads.

## Options that did not help

- **Tracing JIT** (`opcache.jit=tracing`, 64 MB buffer): within ±5% of JIT off on the
  index, thread and forum pages, in both latency and throughput. The time goes into I/O,
  ICU and string handling rather than hot loops. `deploy/php.ini` leaves it off.
- **OPcache preloading** of every class: members' pages about 6 % faster (index, forum,
  thread and member list on the large dataset with SQLite, both ways in turn), guests' pages
  no different. PHP-FPM would have to serve this board alone for it, so the configuration
  leaves it out.

## Tuning checklist

1. Use `deploy/php.ini`: OPcache on, `validate_timestamps=0`, and reload PHP-FPM on
   deploy.
2. Run `bin/inferno views:warm` after each deploy, so no request compiles templates.
3. Schedule `bin/inferno cron` (it also keeps the statistics SQLite and PostgreSQL plan
   queries by).
4. PostgreSQL: persistent connections or PgBouncer (see above).
5. Size `pm.max_children` to your CPU count and memory. A member's page takes 6 to 10 ms of
   processor time in PHP; the rest is waiting for the database.
6. Serve `/assets` with long-lived immutable caching, which `deploy/nginx.conf` does.
   Asset URLs and ES module imports are fingerprinted.
7. Keep the page cache for guests on (**Settings → Performance**). Raise its lifetime on
   boards where guests may see new posts a few minutes late.

## Known limitations

- Forums sorted by replies, views or title sort all of their threads for every page (see
  above). What's new is capped at 20 pages, search at 500 results.
- Throughput was measured with the load generator sharing the CPUs, on a single machine.
  Multi-server behaviour (shared storage, database over the network) has not been
  benchmarked.
- Searching one thread for a very common word is as slow as searching the whole board on
  SQLite and MariaDB (see above).
