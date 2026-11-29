# Federation

The core speaks ActivityPub over signed HTTP POSTs, serves its actor
documents and resolves handles through WebFinger. It also accepts inbound
`Follow`, `Move`, `Undo(Follow)`, `Create`, `Delete`, `Announce` and
`Undo(Announce)` activities.

## Ids

Everything is derived from `social/instance.url`, so the same post always
produces the same document id — which is what makes a retry idempotent for the
receiver.

| Thing | Shape |
| --- | --- |
| Actor | `{base}/@{urlencoded user id}` |
| Key | `{actor}#main-key` |
| Followers collection | `{actor}/followers` |
| Note | `{base}/api/v1/posts/{urlencoded post id}` |
| Create activity | `{note}/activity` |
| Delete activity | `{note}/delete` |

## Documents

`Create` wraps a `Note`; `Delete` wraps a `Tombstone`. Content is declared as
`text/plain` — the core does not render HTML, and claiming `text/html` over an
unescaped string would be a cross-server XSS. A reply adds the parent URL as
`inReplyTo`.

A `Block` has the blocked actor URL as its `object` and `to: [actor]`.

## Typed remote objects

Not every remote object is a plain Note. The remote store keeps a bounded
`object_type` — `note`, `article`, `page`, `question`, `event`, `audio` or
`video` — separately from the boost kind, so an `Announce` of an Event stays a
boost and a media-only Video is still a Video. The neutral projection returns
`object_type` and an optional `metadata` object; clients should prefer it over
sniffing the body.

| Type | Preserved metadata |
| --- | --- |
| `article`, `page`, `event` | plain-text `title` |
| `event` | `name`, `starts_at`, `ends_at`, `location`, `participation_url`, `status` |
| `audio`, `video` | `duration_seconds`, `thumbnail_url`, keyed `sources` |
| `question` | `title`; the vote lifecycle itself is tracked separately |

An object may arrive with an empty body when it has typed metadata: a
Mobilizon or Gancio Event, an Article and a PeerTube Video are all renderable
without text. An object with neither body nor metadata is still refused.

Validation happens in `RemotePostFactory`, shared by the inbox and outbox
backfill: titles and locations are stripped of HTML, event timestamps must be
RFC 3339 and an end before the start is refused, and every URL — including a
Mobilizon `externalParticipationUrl` — must be absolute `http(s)` with no
credentials. A `javascript:` link therefore cannot reach a participation
button. An unknown `eventStatus` is ignored (the card simply shows no status)
and a cancelled event stays a stored post: cancellation is metadata, not a
`Delete`. Durations are parsed from ISO 8601 and an out-of-range or malformed
one is dropped rather than failing the delivery. An edit keeps the stored
type and metadata and applies only the updated text; a boost without an
embedded object inherits the target's type and metadata.
`Undo(Block)` wraps that activity. Both use the same signed delivery queue as
posts, but no post audience is involved.

Audience mapping:

| Visibility | `to` | `cc` |
| --- | --- | --- |
| `public` | `as:Public` | followers collection |
| `unlisted` | followers collection | `as:Public` |
| `followers` | followers collection | — |
| `direct` | local recipient actor URLs | — |

Direct posts are not delivered over the network; their `to` field is built for
an outbox reader and names the local recipients. The write path skips remote
delivery entirely.

## Signatures

`HttpSignature` implements draft-cavage HTTP signatures:

- the signing string is `(request-target) host date` and, for a body,
  `digest`;
- the digest is `SHA-256=` + base64 of the raw body;
- verification requires a signed digest whenever a body is present — a
  signature over headers alone would let anyone swap the payload;
- a `Date` outside the allowed window is refused;
- the key id must match the actor the host expects.

Verification never weakens to make a peer pass. If a peer signs differently,
log the signing string and look at the peer first.

## Delivery

Writing a post queues one job per **effective** inbox. When a follower
advertised a shared inbox, that URL replaces the individual one; followers on
the same server are de-duplicated:

```json
{
  "inbox": "https://remote.example/inbox/shared",
  "activity": { "type": "Create", "...": "..." },
  "key_id": "https://local.example/@alice#main-key"
}
```

The activity is built **at write time** and stored in the job. An edit between
queueing and sending must not change what a retry sends. Before signing, the
worker passes the inbox through `FederationTargetGuard`: only a public http(s)
target is accepted, and a bounded client pins the addresses that were checked.
The worker signs each request and classifies the answer: transport errors,
408/425/429 (honouring `Retry-After`) and 5xx are retried with jittered
backoff, while a 3xx or any other 4xx dead-letters at once as
`delivery_rejected`. Outbound interaction jobs also carry a freshness guard
re-checked at dispatch, so a superseded Like/Announce/EmojiReact or Undo is
skipped instead of resurrecting stale state.

A local `Follow`/`Undo` is queued as `federation.follow`. The endpoint stores
the pending state or removes the edge, and the worker sends the signed activity
through the same `FederationDeliveryHandler`; a failed attempt is retried with
the queue backoff. Before sending a Follow the worker re-reads the row, so an
Unfollow removes the edge and the stale Follow job becomes a no-op. A signed
`Accept`/`Reject` from the followed actor completes the pending request. See
the [following collection](following-collection.md).

### Per-peer video serialization

A video-only post is serialized per inbox. Peers whose cached NodeInfo answer
identifies them as PeerTube receive the object as an ActivityStreams `Video`;
Pixelfed and unclassified peers receive the usual `Note` with a media
attachment. The choice reads a bounded cache (`social_peer_capability`, seven
day freshness, 256 rows) and never fetches on the publish path: each delivery
job carries its final body, so a queue retry signs exactly what was promised.
The object id, activity id and audience are identical in both shapes, so a
peer never sees two objects. Peers whose capability is missing or stale fall
back to the `social/federation.publish_video_objects` config default, and a
post that cannot satisfy the strict `Video` shape — not exactly one video, no
playable duration, no poster — stays a `Note` for every peer.

Refreshing the cache is explicit and off-path: the host schedules
`$app->peerCapabilityRefresher->refresh($host)` (cron, worker, or after an
inbox interaction). It is `null` unless the assembly was given a
`BoundedHttpClient`. A failed fetch still stores a fresh "software unknown"
row, so a dead peer is not re-asked on every pass.

### Remote engagement totals

A remote post's like and share totals are the peer's own reported numbers,
not the observed local count. The core never asks a peer for them on a read:
`ReactionService::remoteInteractionsForObjects` reports the cached answer as
`reported_counts` — `likes`, `boosts`, `fetched_at` and a `stale` flag — or
`null` when nothing is cached, so a reader never mistakes the observed-only
lower bound for the peer's total. Mastodon integer counts keep their observed
meaning; the native `interaction` payload carries the provenance instead.

Refreshing is explicit and off-path: the host schedules
`$app->remoteEngagementTotalsRefresher->refresh($remotePost)` (cron, worker,
or after an inbox interaction). It fetches only stored `Post` rows whose
verified audience is public or unlisted, through the same SSRF-guarded
`RemoteFetcher`, and stores even an answer that reports no totals so a
checked peer is not re-asked on every pass. A failed fetch stores nothing.
The cache (`social_remote_engagement_totals`) holds at most 2,048 rows and
answers go stale after one hour.

## Account moves

A signed `Move` is accepted only when the signing origin actor names the target
in `alsoKnownAs` and the target document names the origin back the same way.
The target must be HTTPS, pass the outbound target guard, identify itself as
the requested actor and must not itself have moved. The activity's `object`
must be that same target. A foreign `object`, an unreciprocated alias or a
moved target is refused; an unreachable target is `404 move_target_unknown`.

Accepted outgoing follows are re-created against the target with their state
preserved (pending stays pending), and accepted incoming followers are moved
to the target's inbox while pending requests from the old actor are dropped
rather than auto-accepted. The move runs in batches of 20 and stores the
processed edge ids on the move row, so an interrupted worker resumes instead
of repeating work; a duplicate Move activity is idempotent. Actor id, key id
and post URLs never change. The local actor document advertises `movedTo` and
`alsoKnownAs` after `$app->accountMoves->moveLocalAccount()`. Authenticated
clients can start a move with `POST /api/v1/accounts/me/move` and
`{"target_actor_id":"https://new.example/@alice"}`; `GET` on the same path
returns the signed-in account's move status. The target must already list the
old actor in its `alsoKnownAs`. Repeating the same request requeues the stable
Move id after a partial queue failure, while a different second target is
refused. Once a move is recorded, Core rejects new posts from the old account.
See the [inbox refusals](../reference/inbox-activities.md).

Per-user blocks are queued asynchronously instead. The local block is stored
before the actor document is resolved; when the actor's inbox is known, a
signed `Block` or `Undo(Block)` job is added. See [blocks](blocks.md).

## Inbound

The other direction is implemented too: `POST /inbox` and `POST /inbox/shared`
verify the signature of a remote actor, apply `Follow`/`Undo(Follow)` and
`Undo(Announce)`, and store `Create`, `Delete` and `Announce` from actors
followed by at least one local
account. The actor document advertises the shared route under
`endpoints.sharedInbox`; see [shared inboxes](shared-inboxes.md).
Rich objects are imported with their typed metadata as described above.
The home timeline reads those remote rows through the outgoing follow graph
and applies each reader's private block list; see [blocks](blocks.md).
See [inbound federation](inbound-federation.md) for the order of checks and
[inbox activities](../reference/inbox-activities.md) for the refusal table.

## Quote posts and FEP-044f

A quote is stored on the post itself: `quoted_object_id`, `quote_state`
(`pending`, `accepted`, `rejected`, `revoked`), the authorization URI and the
request id. Only a live public or unlisted target may be quoted, and a blocked
remote author is refused before anything is written.

Two local posts are granted synchronously. The grant lives in
`social_quote_grant` and its id is derived from the quoted and quoting object,
so the same quote can never hold two grants. The document at
`GET /api/v1/quote-authorizations/{id}` is the dereferenceable
`QuoteAuthorization`; `DELETE` on the same route lets the quoted author revoke
it, while a second revoke is a successful no-op. After a revoke, or once the
target is deleted or no longer public, the document answers 404 and the status
renders a null preview — the original content is never shown from a withdrawn
grant.

A quote of a stored remote post starts pending. A signed `QuoteRequest` with
`object` and `instrument` is delivered to the quoted author; their `Accept`
(with the embedded request and a `result` authorization) or `Reject` updates
the stored state. Only the author of the quoted remote post can answer. An
inbound `QuoteRequest` for a local public or unlisted post is answered by
policy, not by a human: a grant is stored and an `Accept` is delivered; a
private target, a block or an already revoked grant produces a signed
`Reject`. A foreign `QuoteRequest` that does not name one of our posts is
refused.

Incoming Notes carry `quote` (FEP-044f, string or object id) or the legacy
`quoteUrl`; the reference is preserved for display but a peer's claim is never
trusted as a grant. The outgoing Note includes `quote`, the legacy `quoteUrl`
and `quoteAuthorization` only while the local quote is accepted. The Mastodon
projection (`quoted_status_id` on create, `quote` object on a status) exposes
the state and nests the target only when it is publicly visible.

## Reply policies

A post carries the author's reply rule in `reply_policy`: `everyone` (the
default), `nobody`, or a comma-separated combination of `followers`,
`following`, `mentioned` and up to five `list:<id>` parts naming the author's
own account lists. The parts are alternatives — any one admits the replier —
and the author always may reply to their own post. `POST /api/v1/posts` and
`PATCH /api/v1/posts/{id}` accept `reply_policy`; an unknown rule is refused
or normalized to `nobody` rather than silently widening.

Enforcement is symmetric. A local reply is refused with the rule's reason. A
signed remote reply is kept only when `ReplyPolicyService` admits the
verified signer; a restricted parent otherwise rejects the reply activity
with `reply_not_allowed`. A local reply to a remote post consults the remote
`interactionPolicy.canReply` the peer published: `automaticApproval` entries
naming the public collection, the actor or a followers/following collection
grant; `manualApproval` grants nothing because this core cannot answer it.

Publication carries the rule twice. The ActivityPub Note embeds
`interactionPolicy.canReply.automaticApproval` with the snapshot of grantees
taken when the rule was set (`reply_grantees`, capped at 200 actor ids), so a
later follow does not retroactively widen an old post. An AT Protocol mirror
adds an `app.bsky.feed.threadgate` record under the post's record key:
`followers`, `following` and `mentioned` map to the lexicon's
`followerRule`/`followingRule`/`mentionRule`, `nobody` writes `allow: []`,
and `everyone` deletes any gate. `list:<id>` parts have no threadgate
equivalent — core publishes no `app.bsky.graph.list` a remote gate could
name — so they are dropped and a rule made only of lists closes the gate:
narrower than intended, never wider. A post delete removes both records.

A GoToSocial `ReplyRequest` (`type: ReplyRequest`, `object` the target post,
`instrument` the reply) is answered for local public or unlisted posts only
when the request's `to`/`cc`/`bcc` names the post's author, the embedded
reply object's `attributedTo` is the signing actor, its `inReplyTo` is the
target and its type is `Note`, `Article` or `Page`. A URI-only instrument
cannot be verified and is rejected. An admitted actor gets a stored grant in
`social_reply_grant` (id derived from target and reply object) and an `Accept`
whose `result` is the authorization URL; anything else — a private target, a
block, a rule that does not admit the actor — gets a signed `Reject`. The
document at `GET /api/v1/reply-authorizations/{id}` is the dereferenceable
`ReplyAuthorization`; it re-checks the post on every read, so a tightened
rule, a deleted post or a policy mismatch answers 404 and withdraws the
authorization without touching the grant row.

## Remote polls

An ActivityPub `Question` is imported beside its `Create` activity. The store
keeps the peer's option titles and counts, whether the question is `oneOf`
(single choice) or `anyOf` (multiple choice), the `endTime` and an explicit
`closed` timestamp. Option counts come from `replies.totalItems`; our own
votes live in a separate table and are added when the poll is presented, so a
later peer update cannot double-count them.

The neutral API is `GET /api/v1/remote-polls/{id}` and
`POST /api/v1/remote-polls/{id}/votes` with `choices` as option positions.
Reading and voting follow the same audience rule as remote posts: the
imported Question keeps the audience its post row was verified with, so a
public poll is open to everyone, a followers-only or unknown-audience poll
requires an accepted follow of its author, a block in either direction
hides it, and a refused viewer gets `not_found` rather than a hint that the
poll exists. A vote is refused after `endTime` or `closed`, for an unknown option, for more
than one option in a single-choice poll and for a second, different vote by
the same account. An identical retry is idempotent. The stored vote is
optimistic: `delivery` is `queued` once one signed `Create(Note)` per choice
has been handed to the delivery queue, or `failed` when queueing did not work
and the retry path may try again.

Inbound votes on local polls use the Mastodon convention: a signed
`Create(Note)` whose `inReplyTo` is the local post URL and whose `name` is one
of the option titles. The activity is recorded in the local vote table and
is not imported as a reply; a replay of the same choice is a no-op and a
different choice is refused. A scheduled `poll.close` job marks an imported
Question closed at its end time, while a local poll derives its expired state
from its own stored expiry.

## Discovery

A local account is described by its [actor document](../reference/actor-document.md)
at `/@{handle}`, including the public key and the inbox. A peer finds it from
`@handle@host` through [WebFinger](webfinger.md), which returns the document
URL as a `self` link. The [followers](followers-collection.md) and
[following](following-collection.md) collections and the [outbox](outbox.md)
are served next to it; the outbox lists the account's public posts as the same
`Create` activities delivery sends.

## Not implemented yet

The local federation path is complete for the features in the roadmap: outbox
backfill, thread/context fetching, remote media and shared-inbox batching are
implemented. The resumable backfill job (`RemoteBackfillScheduler` +
`federation.outbox.backfill` with durable checkpoints) and the `cleanup` job's
schedule remain host operations; the thread-retention rules themselves are now implemented. The AT Protocol publishing foundation is now in
the core, while account linking/OAuth and the full repository/AppView stack
remain external. The local Mastodon-compatible subset is implemented under its
own disabled-by-default prefix; only its remote server remainder is external.
The seams are named in [the architecture](../architecture.md#what-is-not-here-yet),
so each is an addition, not a rewrite. See
[AT Protocol publishing](atproto.md).
