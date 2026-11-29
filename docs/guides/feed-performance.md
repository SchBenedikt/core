# Feed performance benchmark and budgets

The feed paths are measured, not guessed. `bin/benchmark-feed` seeds a
deterministic corpus into an in-memory SQLite database, wires the production
`Application::forHost` assembly on top of it and times each feed path. The
same fixture backs `tests/Api/FeedPerformanceBudgetTest.php`, which is the CI
gate: it fails when a path exceeds its query, row or latency budget.

## Running it

```sh
composer benchmark:feed                      # default corpus, 25 iterations
php bin/benchmark-feed --iterations=40       # more samples for p99
php bin/benchmark-feed --explain              # add EXPLAIN QUERY PLAN per path
php bin/benchmark-feed --media-heavy          # attachment-heavy corpus
php bin/benchmark-feed --local-posts=100000 --remote-posts=50000 --iterations=10
php bin/benchmark-feed --seed=7 --json=report.json
```

Useful options: `--seed`, `--local-posts`, `--remote-posts`, `--remote-actors`,
`--follows`, `--local-boosts`, `--iterations`, `--warmup`, `--media-heavy`,
`--explain`, `--json=PATH`. Larger corpora are for manual or nightly runs;
the CI gate always uses the default corpus because its budgets are
deterministic.

## The corpus

`tests/Support/FeedCorpus.php` writes through the same Pdo repositories
production reads hydrate from, driven by `SeededRandom` — the same seed always
produces byte-identical data. The default corpus (seed `170`) contains:

- 1,200 local posts across 4 authors (~8% unlisted, ~4% direct, ~20% replies,
  ~15% with an attachment, hashtags and links throughout)
- 800 remote posts from 96 actors on 8 `r*.example` domains (~15% boosts,
  ~20% replies, ~5% content warnings)
- 48 accepted outgoing follows for the reader `alice`, 120 local boosts,
  2 blocked and 4 muted remote actors, 1 muted local author
- `alice` follows the `devops` and `photos` hashtags

`tests/Support/FeedBenchmark.php` wraps the database in
`tests/Support/CountingConnection.php`, which counts statements and returned
rows per request — the hardware-independent half of the report.

## Baseline

Measured with `php bin/benchmark-feed --iterations=40` on PHP 8.5.9
(NTS, aarch64, 8 cores), in-memory SQLite, warm cache. Latencies are
developer-workstation numbers; treat them as a trend line, not an SLO — the
query and row columns are exact on any hardware.

| Path | p50 ms | p95 ms | p99 ms | Queries | Rows |
| --- | ---: | ---: | ---: | ---: | ---: |
| `timelines/home` (page 1) | 2.41 | 2.99 | 3.83 | 156 | 142 |
| `timelines/home` (cursor page) | 2.78 | 4.02 | 8.85 | 146 | 145 |
| `timelines/public` | 1.04 | 1.20 | 1.37 | 96 | 101 |
| `timelines/tag/{tag}` | 1.18 | 1.47 | 1.55 | 95 | 98 |
| `timelines/followed_tags` | 1.11 | 1.29 | 1.38 | 97 | 106 |
| `remote-posts/{id}` | 0.09 | 0.21 | 0.23 | 9 | 2 |

Seed + corpus build: ~0.11 s.

## Budgets and the CI gate

`FeedPerformanceBudgetTest` runs inside `composer check` on every CI job.
Budgets sit ~25% above the measured query/row counts — tight enough that an
N+1 or an unbounded scan fails immediately, loose enough that a legitimate
query change does not. Latency is capped at 1 s per request purely as a
blowup detector.

| Path | Max queries | Max rows | Max latency |
| --- | ---: | ---: | ---: |
| home | 200 | 220 | 1 s |
| home-cursor | 190 | 220 | 1 s |
| public | 130 | 160 | 1 s |
| tag | 130 | 160 | 1 s |
| followed-tags | 130 | 160 | 1 s |
| remote-post | 15 | 10 | 1 s |

The home scan itself is also bounded: `TimelineService::homePage` on the
corpus scans 20 raw rows for a 20-entry page, far under
`timeline.home_scan_limit` (default 200; see
[TimelinePageBudget](../../src/Service/TimelinePageBudget.php)).

## What the baseline shows

Two findings worth tracking, both bounded today but worth attention before
the corpus grows:

1. **The home union's remote arm full-scans `social_remote_post`.**
   `EXPLAIN QUERY PLAN` on the `PdoHomeTimelineRepository::forUser` union
   shows `SCAN r` for the remote branch: the `EXISTS` follow/mute/block
   predicates cannot drive `social_remote_post_timeline (actor_id,
   published_at)`, so every home page walks all remote rows. At 800 remote
   posts this costs ~2 ms; at 100k it is the first thing to fix — likely by
   rewriting the follow predicate as an `IN (SELECT …)` over the follow
   tables so the actor index can drive the scan.
2. **Per-entry moderation and filter lookups amplify query counts.**
   Presentation runs `StoredModerationPolicy::allowsActor` and
   `FilterService::activeFor` per timeline entry, each a SQL round-trip on
   the Pdo adapters: roughly 5–7 queries per presented post (home: 156
   queries for 20 posts). The count is bounded by page size, but memoizing
   rules and moderation answers per request would cut it to a constant.

A `SCAN` also appears once on `social_follower` during follower-visibility
checks; `FollowerSchema` has no index covering `(actor_id, is_local,
state)`.

None of these are regressions — they are the measured cost the budgets now
pin. Fixing them is a separate change with its own failing-first tests.
