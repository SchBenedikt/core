# Peer discovery

What a remote server does with this instance, in order.

## 1. Resolve the handle

A peer resolves `@alice@social.example` with WebFinger:

```http
GET https://social.example/.well-known/webfinger?resource=acct%3Aalice%40social.example
Accept: application/jrd+json
```

The JRD contains a `self` link of type `application/activity+json`;
its href is the actor document. When the host configures a follow-intent URL,
a second link carries the FEP-3b86 `Follow` relation pointing at the
confirmation page — opening it follows nobody until a signed-in person
confirms. Details and errors: [WebFinger](webfinger.md).
A peer that already knows the actor URL can skip this step.

The resolved URL is the [actor document](../reference/actor-document.md).

## 2. Read the key and the inbox

From the document a peer takes three things:

- `publicKey.id` — the key id it must put in a signature;
- `publicKey.publicKeyPem` — the key it verifies the instance's signatures with;
- `inbox` — where it delivers actor-specific activities such as Follow and
  Undo;
- `endpoints.sharedInbox` — where it may deliver content once for all local
  actors.

The same document advertises the `followers`, `following` and `outbox`
collections.

## 3. Deliver a Follow

```http
POST https://social.example/inbox
Signature: keyId="https://remote.example/users/bob#main-key",algorithm="rsa-sha256",
           headers="(request-target) host date digest",signature="…"

{"id":"https://remote.example/activities/follow-1",
 "type":"Follow",
 "actor":"https://remote.example/users/bob",
 "object":"https://social.example/@alice"}
```

The instance resolves the peer's key id through `HttpActorResolver` (a GET of
the actor document named by the key id), verifies the signature, checks that
the activity actor owns the key, and only then stores the edge. Details and
refusals: [inbound federation](inbound-federation.md) and
[inbox activities](../reference/inbox-activities.md).

## 4. Receive the Accept

The instance queues an `Accept` of the embedded Follow to the peer's inbox,
signed with the local actor's key. The peer matches it by the Follow id.

## 5. Read the outbox

The document's `outbox` is a real route, not a placeholder. A peer fetches it
for the account's public posts, then follows `first` and each page's `next`:

```http
GET https://social.example/@alice/outbox
GET https://social.example/@alice/outbox?page=1
```

Every item is a `Create` whose `object` is the Note. The activity id is the
same one delivery posts to an inbox, so a peer that saw both can deduplicate
by id instead of by content. Details: [outbox](outbox.md).

## The circle closes

The same `ActivityFactory` builds the actor id, the key id and every outbound
signature, and `HttpActorResolver` compares what it fetches with what the
signature claimed:

```
document.publicKey.id  ==  signature keyId  ==  ActorFactory::keyId(handle)
document.id            ==  activity.actor ==  ActorFactory::actorId(handle)
document.inbox         ==  the route POST /inbox
document.endpoints.sharedInbox == the route POST /inbox/shared
```

The test `ActorDocumentTest::testAPeerCanFetchTheDocumentAndSignAnAcceptedFollow`
walks exactly this path with the document served over a fake HTTP client: a
Follow signed with the published key id is accepted, proving the values agree.

## What a peer cannot do yet

- fetch a single post over ActivityPub (objects are embedded in the `Create`;
  the JSON API is for local clients);
- follow a remote actor through the Mastodon-compatible prefix (the core
  `/api/v1/following` route is the federation path);
- use a remote `Like`, `Boost`, `Block` or streaming subscription through this
  core (those remain external).

The inbox does accept signed `Create`, `Delete` and `Announce` from followed
actors, in addition to `Follow` and `Undo(Follow)`; see
[inbound federation](inbound-federation.md).
