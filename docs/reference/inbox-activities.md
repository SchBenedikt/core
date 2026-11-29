# Inbox activities and refusals

The contract of `POST /inbox` and `POST /inbox/shared`. The flow is described in
[inbound federation](../guides/inbound-federation.md); this page is the table
you check while debugging a peer. Both routes apply the same checks; only the
path covered by the signature differs.

## Request

```http
POST /inbox HTTP/1.1
Host: social.example
Date: Wed, 11 Nov 2026 10:00:00 GMT
Digest: SHA-256=…
Signature: keyId="https://remote.example/users/bob#main-key",algorithm="rsa-sha256",
           headers="(request-target) host date digest",signature="…"
Content-Type: application/activity+json

{"@context":"https://www.w3.org/ns/activitystreams",
 "id":"https://remote.example/activities/follow-1",
 "type":"Follow",
 "actor":"https://remote.example/users/bob",
 "object":"https://social.example/@alice"}
```

The signature covers `(request-target) host date digest`. A body without a
signed `Digest` is refused. For the shared inbox, use
`(request-target): post /inbox/shared` and send the request to that path.

## Activity types

| `type` | Required fields | Effect |
| --- | --- | --- |
| `Follow` | `id`, `actor`, `object` = local actor URL | Creates the follower edge when the optional `FollowPolicy` accepts it; queues `Accept` |
| `Move` | `id`, `actor`, `object` = target actor URL | Verifies reciprocal `alsoKnownAs`; re-points follows and accepted followers in resumable batches |
| `Accept` | `id`, `actor`, `object` = embedded outgoing `Follow` or its id | Moves the matching outgoing pending follow to accepted |
| `Reject` | `id`, `actor`, `object` = embedded outgoing `Follow` or its id | Moves the matching outgoing pending follow to rejected |
| `Undo` | `id`, `actor`, `object` = embedded `Follow`, or an `Announce` embedded/by id | Removes the follower edge or soft-deletes the stored boost |
| `Create` | `id`, `actor`, embedded `object` with `id` and `content` | Stores a remote post |
| `Update` | `id`, `actor`, embedded `object` with `id`, `content` and optional `updated` | Replaces the stored post with the author's newer version, or holds it until the `Create` arrives |
| `Delete` | `id`, `actor`, `object` = URI or embedded object with an `id` | Soft-deletes the matching remote post/activity |
| `Announce` | `id`, `actor`, `object` = URI or embedded object with an `id` | Stores a remote boost |
| `ReplyRequest` | `id`, `actor`, `object` = local post URL, `instrument` = reply URI or embedded object | Answers a GoToSocial reply-approval request with `Accept` (authorization URL in `result`) or `Reject`; see [reply policies](../guides/federation.md#reply-policies) |

For `Undo(Follow)`, the embedded Follow must satisfy the same rules as a Follow
and its `actor` must equal the signing actor. For `Undo(Announce)`, the target
must be a stored boost owned by the signing actor; an absent target is a
successful no-op.

For `Accept`/`Reject`, the signing actor must be the actor that the local
account followed. The object is either the exact Follow activity id stored on
the pending row or an embedded Follow whose `actor` is the local actor and
whose `object` is the followed actor. A duplicate, a wrong embedded Follow, a
foreign signer or a response after an Unfollow changes nothing; the duplicate
and late forms are successful no-ops, while a signature-valid foreign signer
is `403 actor_mismatch`.

For `Create`, `Update`, `Delete` and `Announce`, at least one local account must follow
the signing actor. The object's `attributedTo` (when present) must also be the
signing actor for a `Create`; an embedded Announce author is recorded when
present. `Delete` only accepts a target owned by the signing actor. A remote
object is never fetched from the network.

`Create` and `Announce` timestamps must be RFC 3339. A missing timestamp uses
the activity timestamp and then the server clock. An invalid timestamp is
`invalid_activity`.

## JSON-LD forms

The inbox accepts the ActivityStreams spellings real peers emit. It does
**not** run a JSON-LD processor: `@context` is never fetched or interpreted,
and no remote context document is retrieved. Terms are recognized only from
the fixed vocabulary below, so a peer cannot redefine `type`, `actor` or
`to` through its own context — the activity is always read with the standard
meanings.

| Field | Accepted forms |
| --- | --- |
| `@context` | Ignored entirely: string, object or list, any content. It is not validated, expanded or fetched. |
| `type` (activity) | A string or list. Each entry may be a bare name (`Create`), an `as:`/`toot:` compact IRI (`as:Create`, `toot:Emoji` for tags) or a full IRI in an ActivityStreams namespace (`https://www.w3.org/ns/activitystreams#Create`, the `http` variant, or the legacy `http://activitystreams.org/ns/activitystreams` namespace). The first entry that names a dispatched activity type wins. |
| `type` (embedded object) | Same spellings, resolved to `note`, `article`, `page`, `question`, `event`, `audio`, `video`. Object types are more lenient than activity types: any IRI's local name may match (existing behaviour), and an unmatched type falls back to `note`. |
| `actor`, `object`, `attributedTo`, `target`, embedded `actor`/`object` | A string IRI or an object with `id`, `@id` or `href`. Lists are not references. |
| `to`, `cc`, `audience` | Strings, reference objects or lists of either. Public aliases — `https://www.w3.org/ns/activitystreams#Public`, `as:Public`, bare `Public`, the `http` and legacy-namespace variants — all normalize to the canonical Public IRI before the audience check. |

Rejection is fail-closed:

- A `type` that resolves to nothing dispatched — an unknown name, a foreign
  IRI such as `https://example.com/ns#Follow`, or a non-string value — is
  `400 invalid_activity` when no string candidate exists at all, or
  `400 unsupported_activity` when candidates exist but none is a known
  activity type.
- A foreign-namespace `#Public` IRI is **not** the public audience: a `Create`
  or `Announce` addressed only to unrecognized collections is refused
  `400 unsupported_audience`.
- Compact prefixes other than `as:`/`toot:` are not expanded; `schema:Article`
  stays `schema:Article` and matches nothing.
- `@context` cannot rescue an unknown type: since contexts are never read,
  a term a peer defines privately has no effect.

### Peer coverage

| Peer | Fixture | Exercised forms |
| --- | --- | --- |
| Mastodon | `tests/Fixtures/mastodon-*.json` | Full `@context` array with inline term map, `contentMap`, `cc` follower collection, `Emoji`/`Hashtag` tags, embedded `Like`/`Announce` objects |
| Pixelfed | `tests/Fixtures/pixelfed-*.json` | Same context shape, `attachment`/`inReplyTo` fields, story `Add`/`Delete` |
| Misskey | `tests/Fixtures/misskey-create.json` | `contentMap` language detection, `emoji` shortcode→icon map, `_misskey_*` namespaced fields, `_misskey_reaction` on `Like` stored as an emoji reaction |
| PeerTube | `tests/Fixtures/peertube-create-video.json` | `Video` object type with `url` Link lists (`mediaType`/`href`), `icon` thumbnail, ISO-8601 `duration`, `attributedTo` as a reference object |
| Compact/expanded variants | inline in `FederationInteropTest` | `type` as list and `as:`-prefixed, `actor`/`attributedTo` as objects, `as:Public` audience, adversarial `@context` |

Misskey drive `file`/`files` media, PeerTube `commentsEnabled`/licence
metadata and other peer-private fields are parsed past, not imported: they
have no stable contract here.

## Signature interoperability

The only signature scheme accepted and produced is
**draft-cavage-http-signatures-12 with RSA-SHA256** (`algorithm="rsa-sha256"`).

| Capability | Status |
| --- | --- |
| Legacy HTTP signatures (cavage-12) | Supported, both directions. Signed headers are `(request-target) host date` plus `digest` whenever a body is present; the digest must be signed or the request is refused. |
| Signature parameters | `keyId`, `algorithm`, `headers`, `signature` parsed as `name="value"` pairs; unknown extra parameters are ignored. |
| Algorithms | `rsa-sha256` only; a missing `algorithm` parameter is treated as `rsa-sha256`. `hmac-sha256`, `rsa-sha512` and anything else is `invalid_signature`. |
| Freshness | `Date` must be within ±300 s of the server clock (`signature_expired` outside). |
| Key resolution | `keyId` is split at `#`; the actor document is fetched (bounded cache, 300 s TTL) and must advertise exactly that `publicKey.id`/`publicKeyPem`. Only the document's single `publicKey` is honored — `assertionMethod` and multi-key documents are not read. |
| Key rotation | Works when the actor document advertises the new `keyId`: the new fragment resolves on next fetch. The old key stops verifying once the cached document expires (≤ 300 s). A document that rotates its key without changing `keyId` is indistinguishable and keeps working until the PEM itself is checked — the signature simply fails if the PEM changed. |
| Actor binding | The activity's `actor` must equal the actor the `keyId` resolves to (`actor_mismatch` otherwise). |
| Signed GET / authorized fetch | **Not implemented.** Outbound fetches (`RemoteFetcher`, actor documents, media, threads) are unsigned GETs against public documents only; there is no `Signature` header on fetches and no private-content fetch. Peers requiring authorized fetch for followers-only objects will not deliver that content to this inbox — a documented deviation, not a bug. |
| RFC 9421 (HTTP Message Signatures) | **Not implemented.** The `Signature-Input`/`Signature` pair and `@signature` embedded signatures are not recognized; requests carrying only RFC 9421 material are `signature_required`. |
| Body integrity | `Digest: SHA-256=…` is required on every signed POST with a body and must match the raw bytes. |

## Refusals

| Status | Code | When |
| --- | --- | --- |
| 400 | `invalid_json` | Body is not valid JSON or not an object |
| 400 | `invalid_activity` | `id`, `type` or `actor` missing; the object, content, timestamp or content warning has the wrong shape |
| 400 | `unsupported_activity` | A type the inbox does not handle (the table above lists the supported set) |
| 400 | `unsupported_audience` | A `Create`/`Announce` addresses recipients that are neither Public nor a followed author's followers collection |
| 400 | `invalid_target` | A Move object is not an absolute `https` actor URL |
| 400 | `move_target_moved` | The Move target document itself points at another actor |
| 400 | `replayed_activity` | This non-Accept/Reject activity id was already accepted |
| 401 | `signature_required` | No `Signature` header |
| 401 | `invalid_signature` | Malformed header, missing signed header, digest mismatch, wrong key or unsupported algorithm |
| 401 | `signature_expired` | `Date` outside the 300-second window |
| 403 | `actor_mismatch` | Valid signature, but the activity claims another actor, a created or updated object belongs to another actor, or a Delete/Update targets another actor's row |
| 403 | `blocked_actor` | The host's blocked-actor policy refuses this actor |
| 403 | `not_followed` | `Create`/`Update`/`Delete`/`Announce`/`Undo(Announce)` from an actor no local account follows |
| 403 | `follow_not_accepted` | A valid Follow is refused by the host's `FollowPolicy` |
| 403 | `move_not_reciprocated` | The origin or target document does not name the other in `alsoKnownAs` |
| 404 | `unknown_actor` | The `keyid` does not resolve to a usable actor |
| 404 | `unknown_object` | A Follow does not address an actor on this instance |
| 404 | `move_target_unknown` | The Move target actor document could not be fetched or is unusable |
| 503 | `inbox_not_configured` | No actor resolver, HTTP client or signing key configured |
| 503 | `instance_not_configured` | `social/instance.url` is missing while answering |

`403` is used only when the signature is valid and the request is a clear
protocol or policy violation by an authenticated actor. Unknown keys are `404`,
not `403`, so probing cannot distinguish "no such actor" from "cannot fetch".

## Success

```http
HTTP/1.1 202 Accepted
Content-Type: application/json

{"status": "accepted"}
```

`202` means the activity was applied, not merely queued: a Follow's edge or a
Create/Announce's remote-post row is already in the repository. A `Delete` for
an unknown object is also accepted, because the peer's intended state is
already true. An `Accept`/`Reject` for an unknown or already removed outgoing
Follow is likewise a successful no-op. A duplicate `Accept`/`Reject` with the
same activity id is still `202`, because re-applying a conditional transition
cannot change the row twice. Outbound Follow/Undo/Accept delivery remains
asynchronous in the queue.

## Example: Create

```json
{"@context": "https://www.w3.org/ns/activitystreams",
 "id": "https://remote.example/activities/create-1",
 "type": "Create",
 "actor": "https://remote.example/users/bob",
 "published": "2026-11-11T10:01:00Z",
 "object": {
   "id": "https://remote.example/notes/1",
   "type": "Note",
   "attributedTo": "https://remote.example/users/bob",
   "content": "hello from the peer",
   "summary": "optional content warning",
   "published": "2026-11-11T10:01:00Z"
 }}
```

The activity id is the deduplication key. The object id is stored separately
so a later `Delete` of the Note can find exactly that row; an `Announce` with
its own activity id is stored as a boost of the same object.

## Answering a Follow

The queued `Accept` embeds the original Follow unchanged:

```json
{"@context": "https://www.w3.org/ns/activitystreams",
 "id": "https://social.example/api/v1/followers/…/accept",
 "type": "Accept",
 "actor": "https://social.example/@alice",
 "object": {"id": "https://remote.example/activities/follow-1", "type": "Follow", "…": "…"},
 "to": ["https://remote.example/users/bob"]}
```

It is signed with the local actor's key and delivered to the inbox from the
resolved actor document, not to an inbox taken from the request body.
