# Routes

The manifest in [`src/Contract/Routes.php`](../../src/Contract/Routes.php) is the
source of truth; `php bin/export-routes` prints it as JSON and
`php bin/export-openapi` renders the same routes as OpenAPI 3.1. Paths are absolute
and versioned under `/api/v1` except the liveness probe, the protocol
endpoints (`/inbox`, `/inbox/shared`, `/@{handle}`, `/@{handle}/featured`,
`/@{handle}/collections`, `/@{handle}/{token}/replies|likes|shares`,
`/.well-known/webfinger`)
and the optional, disabled-by-default Mastodon compatibility prefix (which
defaults to `/api/mastodon/v1`, with grouped notifications under the sibling
`/api/mastodon/v2`). There are 389 routes in total; 94 use the
compatibility prefix.

The top-level `version` in the JSON export is the **export format** version
(`RouteManifest::VERSION`, currently `1`), not the core package version. The
package version is `Version::CURRENT` in [`src/Version.php`](../../src/Version.php);
see the [compatibility matrix](../guides/host-integration.md#compatibility).

| Name | Method | Path | Auth | Rate limit |
| --- | --- | --- | --- | --- |
| `health` | `GET` | `/healthz` | no | — |
| `instance.get` | `GET` | `/api/v1/instance` | no | — |
| `capabilities.get` | `GET` | `/api/v1/capabilities` | no | 120 / 60 s |
| `media.upload` | `POST` | `/api/v1/media` | yes | 20 / 900 s |
| `media.get` | `GET` | `/api/v1/media/{id}` | no | 240 / 60 s |
| `media.status` | `GET` | `/api/v1/media/{id}/status` | no | 240 / 60 s |
| `media.playlist` | `GET` | `/api/v1/media/{id}/playlist` | no | 240 / 60 s |
| `media.rendition` | `GET` | `/api/v1/media/{id}/renditions/{ordinal}` | no | 240 / 60 s |
| `media.rendition.media` | `GET` | `/api/v1/media/{id}/renditions/{ordinal}/media` | no | 240 / 60 s |
| `media.captions` | `GET` | `/api/v1/media/{id}/captions` | no | 240 / 60 s |
| `media.processing.retry` | `POST` | `/api/v1/media/{id}/processing/retry` | yes | 20 / 900 s |
| `media.processing.cancel` | `DELETE` | `/api/v1/media/{id}/processing` | yes | 20 / 900 s |
| `emoji.catalog` | `GET` | `/api/v1/custom_emojis` | no | 120 / 60 s |
| `emoji.image` | `GET` | `/api/v1/emoji/{shortcode}` | no | 240 / 60 s |
| `gif.catalog` | `GET` | `/api/v1/gifs` | yes | 120 / 60 s |
| `gif.image` | `GET` | `/api/v1/gif/{slug}` | no | 240 / 60 s |
| `media.from-gif` | `POST` | `/api/v1/media/from-gif` | yes | 30 / 900 s |
| `posts.create` | `POST` | `/api/v1/posts` | yes | 30 / 900 s |
| `teams.list` | `GET` | `/api/v1/teams` | yes | 60 / 60 s |
| `compose.tag` | `POST` | `/api/v1/compose/tag` | yes | 30 / 900 s |
| `compose.untagme` | `POST` | `/api/v1/compose/tag/untagme` | yes | 60 / 900 s |
| `posts.archived` | `GET` | `/api/v1/posts/archived` | yes | 120 / 60 s |
| `posts.archive` | `POST` | `/api/v1/posts/{id}/archive` | yes | 60 / 900 s |
| `posts.unarchive` | `DELETE` | `/api/v1/posts/{id}/archive` | yes | 60 / 900 s |
| `pins.list` | `GET` | `/api/v1/pins` | yes | — |
| `pins.create` | `PUT` | `/api/v1/pins/{postId}` | yes | 60 / 900 s |
| `pins.delete` | `DELETE` | `/api/v1/pins/{postId}` | yes | 60 / 900 s |
| `collections.list` | `GET` | `/api/v1/collections` | yes | — |
| `collections.create` | `POST` | `/api/v1/collections` | yes | 30 / 900 s |
| `collections.get` | `GET` | `/api/v1/collections/{id}` | no | — |
| `collections.update` | `PATCH` | `/api/v1/collections/{id}` | yes | 60 / 900 s |
| `collections.delete` | `DELETE` | `/api/v1/collections/{id}` | yes | — |
| `collections.items.create` | `POST` | `/api/v1/collections/{id}/items` | yes | 120 / 900 s |
| `collections.items.delete` | `DELETE` | `/api/v1/collections/{id}/items/{postId}` | yes | 120 / 900 s |
| `posts.get` | `GET` | `/api/v1/posts/{id}` | no | — |
| `posts.update` | `PATCH` | `/api/v1/posts/{id}` | yes | 30 / 900 s |
| `posts.history` | `GET` | `/api/v1/posts/{id}/history` | no | — |
| `posts.source` | `GET` | `/api/v1/posts/{id}/source` | no | — |
| `posts.delivery` | `GET` | `/api/v1/posts/{id}/delivery` | no | — |
| `posts.replies` | `GET` | `/api/v1/posts/{id}/replies` | no | — |
| `posts.likes` | `GET` | `/api/v1/posts/{id}/likes` | no | — |
| `posts.boosts` | `GET` | `/api/v1/posts/{id}/boosts` | no | — |
| `posts.quotes` | `GET` | `/api/v1/posts/{id}/quotes` | no | — |
| `quote-authorizations.get` | `GET` | `/api/v1/quote-authorizations/{id}` | no | 120 / 60 s |
| `quote-authorizations.revoke` | `DELETE` | `/api/v1/quote-authorizations/{id}` | yes | 30 / 900 s |
| `reply-authorizations.get` | `GET` | `/api/v1/reply-authorizations/{id}` | no | 120 / 60 s |
| `posts.boost` | `POST` | `/api/v1/posts/{id}/boost` | yes | 30 / 900 s |
| `posts.unboost` | `DELETE` | `/api/v1/posts/{id}/boost` | yes | 60 / 900 s |
| `posts.poll_vote` | `POST` | `/api/v1/posts/{id}/poll/votes` | yes | 30 / 900 s |
| `posts.favourite` | `POST` | `/api/v1/posts/{id}/favourite` | yes | 30 / 900 s |
| `posts.unfavourite` | `DELETE` | `/api/v1/posts/{id}/favourite` | yes | 60 / 900 s |
| `posts.bookmark` | `POST` | `/api/v1/posts/{id}/bookmark` | yes | 30 / 900 s |
| `posts.unbookmark` | `DELETE` | `/api/v1/posts/{id}/bookmark` | yes | 60 / 900 s |
| `atproto.publish` | `POST` | `/api/v1/posts/{id}/atproto` | yes | 10 / 900 s |
| `atproto.publication` | `GET` | `/api/v1/posts/{id}/atproto` | yes | 120 / 60 s |
| `atproto.feeds.list` | `GET` | `/api/v1/atproto/feeds` | yes | 120 / 60 s |
| `atproto.feeds.subscribe` | `POST` | `/api/v1/atproto/feeds` | yes | 30 / 900 s |
| `atproto.feeds.unsubscribe` | `DELETE` | `/api/v1/atproto/feeds` | yes | 30 / 900 s |
| `atproto.feeds.suggested` | `GET` | `/api/v1/atproto/feeds/suggested` | yes | 120 / 60 s |
| `atproto.feeds.timeline` | `GET` | `/api/v1/atproto/feeds/timeline` | yes | 120 / 60 s |
| `atproto.feedGenerators.get` | `GET` | `/api/v1/atproto/feed-generators` | yes | 120 / 60 s |
| `atproto.search` | `GET` | `/api/v1/atproto/search` | yes | 120 / 60 s |
| `atproto.migrations.list` | `GET` | `/api/v1/atproto/migrations` | yes | 60 / 60 s |
| `atproto.migrations.moveIn` | `POST` | `/api/v1/atproto/migrations/move-in` | yes | 6 / 3600 s |
| `atproto.migrations.moveOut` | `POST` | `/api/v1/atproto/migrations/move-out` | yes | 6 / 3600 s |
| `atproto.migrations.show` | `GET` | `/api/v1/atproto/migrations/{id}` | yes | 120 / 60 s |
| `atproto.migrations.confirm` | `POST` | `/api/v1/atproto/migrations/{id}/confirm` | yes | 6 / 3600 s |
| `atproto.migrations.plcOperation` | `POST` | `/api/v1/atproto/migrations/{id}/plc-operation` | yes | 12 / 3600 s |
| `atproto.migrations.resume` | `POST` | `/api/v1/atproto/migrations/{id}/resume` | yes | 30 / 60 s |
| `atproto.migrations.cancel` | `POST` | `/api/v1/atproto/migrations/{id}/cancel` | yes | 12 / 3600 s |
| `atproto.migrations.complete` | `POST` | `/api/v1/atproto/migrations/{id}/complete` | yes | 6 / 3600 s |
| `atproto.labelers.list` | `GET` | `/api/v1/atproto/labelers` | yes | 120 / 60 s |
| `atproto.labelers.subscribe` | `POST` | `/api/v1/atproto/labelers` | yes | 30 / 900 s |
| `atproto.labelers.unsubscribe` | `DELETE` | `/api/v1/atproto/labelers` | yes | 30 / 900 s |
| `atproto.labelPreferences.list` | `GET` | `/api/v1/atproto/label-preferences` | yes | 120 / 60 s |
| `atproto.labelPreferences.set` | `PUT` | `/api/v1/atproto/label-preferences` | yes | 30 / 900 s |
| `atproto.labelPreferences.remove` | `DELETE` | `/api/v1/atproto/label-preferences` | yes | 30 / 900 s |
| `threads.get` | `GET` | `/api/v1/remote-posts/{id}/thread` | yes | 60 / 60 s |
| `remote-posts.get` | `GET` | `/api/v1/remote-posts/{id}` | yes | 120 / 60 s |
| `remote-posts.likes` | `GET` | `/api/v1/remote-posts/{id}/likes` | yes | 120 / 60 s |
| `remote-posts.boosts` | `GET` | `/api/v1/remote-posts/{id}/boosts` | yes | 120 / 60 s |
| `remote-posts.quotes` | `GET` | `/api/v1/remote-posts/{id}/quotes` | yes | 120 / 60 s |
| `remote-posts.calendar` | `GET` | `/api/v1/remote-posts/{id}/calendar` | no | 120 / 60 s |
| `remote-polls.get` | `GET` | `/api/v1/remote-polls/{id}` | yes | 120 / 60 s |
| `remote-polls.vote` | `POST` | `/api/v1/remote-polls/{id}/votes` | yes | 30 / 900 s |
| `remote-posts.like` | `POST` | `/api/v1/remote-posts/{id}/like` | yes | 30 / 900 s |
| `remote-posts.unlike` | `DELETE` | `/api/v1/remote-posts/{id}/like` | yes | 60 / 900 s |
| `remote-posts.react` | `POST` | `/api/v1/remote-posts/{id}/reactions` | yes | 30 / 900 s |
| `remote-posts.unreact` | `DELETE` | `/api/v1/remote-posts/{id}/reactions/{emoji}` | yes | 60 / 900 s |
| `reports.create` | `POST` | `/api/v1/reports` | yes | 20 / 900 s |
| `posts.delete` | `DELETE` | `/api/v1/posts/{id}` | yes | — |
| `scheduled-posts.list` | `GET` | `/api/v1/scheduled-posts` | yes | 60 / 60 s |
| `scheduled-posts.create` | `POST` | `/api/v1/scheduled-posts` | yes | 30 / 900 s |
| `scheduled-posts.get` | `GET` | `/api/v1/scheduled-posts/{id}` | yes | 120 / 60 s |
| `scheduled-posts.update` | `PATCH` | `/api/v1/scheduled-posts/{id}` | yes | 30 / 900 s |
| `scheduled-posts.delete` | `DELETE` | `/api/v1/scheduled-posts/{id}` | yes | 30 / 900 s |
| `filters.list` | `GET` | `/api/v1/filters` | yes | 60 / 60 s |
| `filters.create` | `POST` | `/api/v1/filters` | yes | 30 / 900 s |
| `filters.get` | `GET` | `/api/v1/filters/{id}` | yes | 120 / 60 s |
| `filters.update` | `PATCH` | `/api/v1/filters/{id}` | yes | 30 / 900 s |
| `filters.delete` | `DELETE` | `/api/v1/filters/{id}` | yes | 30 / 900 s |
| `timelines.public` | `GET` | `/api/v1/timelines/public` | no | — |
| `timelines.tag` | `GET` | `/api/v1/timelines/tag/{tag}` | no | — |
| `timelines.link` | `GET` | `/api/v1/timelines/link` | no | 60 / 60 s |
| `tags.related` | `GET` | `/api/v1/tags/{tag}/related` | no | 60 / 60 s |
| `timelines.followed_tags` | `GET` | `/api/v1/timelines/followed_tags` | yes | — |
| `timelines.home` | `GET` | `/api/v1/timelines/home` | yes | — |
| `timelines.direct` | `GET` | `/api/v1/timelines/direct` | yes | — |
| `feed.preferences.get` | `GET` | `/api/v1/feed/preferences` | yes | — |
| `feed.preferences.update` | `PATCH` | `/api/v1/feed/preferences` | yes | — |
| `preferences.get` | `GET` | `/api/v1/preferences` | yes | — |
| `preferences.update` | `PUT` | `/api/v1/preferences` | yes | — |
| `social.ai_content.get` | `GET` | `/api/v1/social/ai-content` | yes | — |
| `social.ai_content.update` | `PATCH` | `/api/v1/social/ai-content` | yes | — |
| `social.counts.get` | `GET` | `/api/v1/social/counts` | yes | — |
| `social.counts.update` | `PATCH` | `/api/v1/social/counts` | yes | — |
| `markers.show` | `GET` | `/api/v1/markers/{feed}` | yes | — |
| `markers.update` | `PUT` | `/api/v1/markers/{feed}` | yes | — |
| `conversations.read` | `POST` | `/api/v1/conversations/{id}/read` | yes | — |
| `conversations.dismiss` | `POST` | `/api/v1/conversations/{id}/dismiss` | yes | — |
| `conversations.list` | `GET` | `/api/v1/conversations` | yes | 60 / 60 s |
| `conversations.unread_count` | `GET` | `/api/v1/conversations/unread_count` | yes | 60 / 60 s |
| `conversations.read_all` | `POST` | `/api/v1/conversations/read_all` | yes | 30 / 900 s |
| `conversations.show` | `GET` | `/api/v1/conversations/{id}` | yes | 60 / 60 s |
| `conversations.delete` | `DELETE` | `/api/v1/conversations/{id}` | yes | 30 / 900 s |
| `followed_tags.list` | `GET` | `/api/v1/followed_tags` | yes | — |
| `followed_tags.follow` | `POST` | `/api/v1/followed_tags` | yes | — |
| `followed_tags.unfollow` | `DELETE` | `/api/v1/followed_tags/{tag}` | yes | — |
| `domain_hides.list` | `GET` | `/api/v1/domain_hides` | yes | — |
| `domain_hides.hide` | `POST` | `/api/v1/domain_hides` | yes | — |
| `domain_hides.unhide` | `DELETE` | `/api/v1/domain_hides/{domain}` | yes | — |
| `recommendations.get` | `GET` | `/api/v1/recommendations` | yes | — |
| `recommendations.preferences.get` | `GET` | `/api/v1/recommendations/preferences` | yes | — |
| `recommendations.preferences.update` | `PATCH` | `/api/v1/recommendations/preferences` | yes | — |
| `recommendations.feedback.create` | `POST` | `/api/v1/recommendations/feedback` | yes | 120 / 900 s |
| `recommendations.signals.create` | `POST` | `/api/v1/recommendations/signals` | yes | 300 / 900 s |
| `recommendations.export` | `GET` | `/api/v1/recommendations/export` | yes | — |
| `recommendations.data.delete` | `DELETE` | `/api/v1/recommendations/data` | yes | — |
| `account.export` | `GET` | `/api/v1/account/export` | yes | — |
| `accounts.move.status` | `GET` | `/api/v1/accounts/me/move` | yes | — |
| `accounts.move.start` | `POST` | `/api/v1/accounts/me/move` | yes | 10 / 900 s |
| `account.data.delete` | `DELETE` | `/api/v1/account/data` | yes | — |
| `account.deletion.status` | `GET` | `/api/v1/account/deletion` | yes | — |
| `stories.list` | `GET` | `/api/v1/stories` | yes | — |
| `stories.create` | `POST` | `/api/v1/stories` | yes | 30 / 900 s |
| `stories.get` | `GET` | `/api/v1/stories/{id}` | yes | — |
| `stories.delete` | `DELETE` | `/api/v1/stories/{id}` | yes | — |
| `stories.media` | `GET` | `/api/v1/stories/{id}/media` | yes | — |
| `stories.views.create` | `POST` | `/api/v1/stories/{id}/views` | yes | 240 / 60 s |
| `stories.viewers` | `GET` | `/api/v1/stories/{id}/viewers` | yes | — |
| `stories.reactions.create` | `POST` | `/api/v1/stories/{id}/reactions` | yes | 120 / 900 s |
| `stories.reactions.list` | `GET` | `/api/v1/stories/{id}/reactions` | yes | — |
| `stories.reactions.unreact` | `DELETE` | `/api/v1/stories/{id}/reactions/{emoji}` | yes | 60 / 900 s |
| `stories.replies.create` | `POST` | `/api/v1/stories/{id}/replies` | yes | 120 / 900 s |
| `stories.replies.list` | `GET` | `/api/v1/stories/{id}/replies` | yes | — |
| `followers.list` | `GET` | `/api/v1/followers` | yes | 120 / 60 s |
| `followers.follow` | `POST` | `/api/v1/followers` | yes | 30 / 900 s |
| `followers.unfollow` | `DELETE` | `/api/v1/followers/{id}` | yes | 60 / 900 s |
| `follow_requests.list` | `GET` | `/api/v1/follow-requests` | yes | 120 / 60 s |
| `follow_requests.accept` | `POST` | `/api/v1/follow-requests/{id}/accept` | yes | 60 / 900 s |
| `follow_requests.reject` | `POST` | `/api/v1/follow-requests/{id}/reject` | yes | 60 / 900 s |
| `following.follow` | `POST` | `/api/v1/following` | yes | 30 / 900 s |
| `following.unfollow` | `DELETE` | `/api/v1/following/{id}` | yes | 60 / 900 s |
| `following.retry` | `POST` | `/api/v1/following/{id}/retry` | yes | 30 / 900 s |
| `federation.deliveries.list` | `GET` | `/api/v1/federation/deliveries` | yes | 120 / 60 s |
| `federation.deliveries.retry` | `POST` | `/api/v1/federation/deliveries/{id}/retry` | yes | 30 / 900 s |
| `blocks.list` | `GET` | `/api/v1/blocks` | yes | 120 / 60 s |
| `blocks.block` | `POST` | `/api/v1/blocks` | yes | 30 / 900 s |
| `blocks.unblock` | `DELETE` | `/api/v1/blocks/{id}` | yes | 60 / 900 s |
| `accounts.show` | `GET` | `/api/v1/accounts/{id}` | no; an optional token adds the viewer relationship | 120 / 60 s |
| `accounts.statuses` | `GET` | `/api/v1/accounts/{id}/statuses` | no; followers-only and direct posts need the matching viewer | 120 / 60 s |
| `accounts.tagged` | `GET` | `/api/v1/accounts/{id}/tagged` | yes; each post is read with the viewer's own visibility | 120 / 60 s |
| `accounts.follow` | `POST` | `/api/v1/accounts/{id}/follow` | yes | 30 / 900 s |
| `accounts.unfollow` | `DELETE` | `/api/v1/accounts/{id}/follow` | yes | 60 / 900 s |
| `notifications.list` | `GET` | `/api/v1/notifications` | yes | 60 / 60 s |
| `notifications.unread_count` | `GET` | `/api/v1/notifications/unread_count` | yes | 60 / 60 s |
| `notifications.dismiss` | `POST` | `/api/v1/notifications/{id}/dismiss` | yes | 30 / 900 s |
| `notifications.clear` | `POST` | `/api/v1/notifications/clear` | yes | 30 / 900 s |
| `notifications.policy` | `GET` | `/api/v1/notifications/policy` | yes | 60 / 60 s |
| `notifications.policy.update` | `PATCH` | `/api/v1/notifications/policy` | yes | 30 / 900 s |
| `notifications.requests` | `GET` | `/api/v1/notifications/requests` | yes | 60 / 60 s |
| `notifications.requests.accept` | `POST` | `/api/v1/notifications/requests/{id}/accept` | yes | 30 / 900 s |
| `notifications.requests.dismiss` | `POST` | `/api/v1/notifications/requests/{id}/dismiss` | yes | 30 / 900 s |
| `notifications.requests.revoke` | `DELETE` | `/api/v1/notifications/requests/{id}` | yes | 30 / 900 s |
| `search` | `GET` | `/api/v1/search` | no; an optional token applies the viewer's blocks and mutes | 60 / 60 s |
| `trends` | `GET` | `/api/v1/trends` | no | 60 / 60 s |
| `trends.links` | `GET` | `/api/v1/trends/links` | no | 60 / 60 s |
| `trends.federated` | `GET` | `/api/v1/trends/federated` | no | 60 / 60 s |
| `directory` | `GET` | `/api/v1/directory` | no | 60 / 60 s |
| `suggestions` | `GET` | `/api/v1/suggestions` | yes | 60 / 60 s |
| `suggestions.dismiss` | `DELETE` | `/api/v1/suggestions/{id}` | yes | 120 / 900 s |
| `conversations.mute` | `POST` | `/api/v1/conversations/{id}/mute` | yes | 30 / 900 s |
| `conversations.unmute` | `DELETE` | `/api/v1/conversations/{id}/mute` | yes | 60 / 900 s |
| `conversations.mute.status` | `GET` | `/api/v1/conversations/{id}/mute` | yes | 120 / 60 s |
| `inbox` | `POST` | `/inbox` | signature | 120 / 60 s |
| `inbox.shared` | `POST` | `/inbox/shared` | signature | 120 / 60 s |
| `actors.get` | `GET` | `/@{handle}` | no | 120 / 60 s |
| `actors.followers` | `GET` | `/@{handle}/followers` | no | 120 / 60 s |
| `actors.following` | `GET` | `/@{handle}/following` | no | 120 / 60 s |
| `actors.featured` | `GET` | `/@{handle}/featured` | no | 120 / 60 s |
| `actors.collections` | `GET` | `/@{handle}/collections` | no | 120 / 60 s |
| `actors.outbox` | `GET` | `/@{handle}/outbox` | no | 120 / 60 s |
| `actors.post.replies` | `GET` | `/@{handle}/{token}/replies` | no | 120 / 60 s |
| `actors.post.likes` | `GET` | `/@{handle}/{token}/likes` | no | 120 / 60 s |
| `actors.post.shares` | `GET` | `/@{handle}/{token}/shares` | no | 120 / 60 s |
| `webfinger` | `GET` | `/.well-known/webfinger` | no | 120 / 60 s |
| `xrpc.identity.createDid` | `POST` | `/xrpc/com.atproto.identity.createDid` | yes | 10 / 3600 s |
| `xrpc.identity.resolveDid` | `GET` | `/xrpc/com.atproto.identity.resolveDid` | no | 120 / 60 s |
| `xrpc.identity.resolveHandle` | `GET` | `/xrpc/com.atproto.identity.resolveHandle` | no | 120 / 60 s |
| `xrpc.identity.resolveIdentity` | `GET` | `/xrpc/com.atproto.identity.resolveIdentity` | no | 120 / 60 s |
| `xrpc.identity.rotateKeys` | `POST` | `/xrpc/com.atproto.identity.rotateKeys` | yes | 5 / 3600 s |
| `xrpc.identity.submitPlcOperation` | `POST` | `/xrpc/com.atproto.identity.submitPlcOperation` | yes | 10 / 3600 s |
| `xrpc.repo.createRecord` | `POST` | `/xrpc/com.atproto.repo.createRecord` | yes | 120 / 60 s |
| `xrpc.repo.putRecord` | `POST` | `/xrpc/com.atproto.repo.putRecord` | yes | 120 / 60 s |
| `xrpc.repo.deleteRecord` | `POST` | `/xrpc/com.atproto.repo.deleteRecord` | yes | 120 / 60 s |
| `xrpc.repo.applyWrites` | `POST` | `/xrpc/com.atproto.repo.applyWrites` | yes | 60 / 60 s |
| `xrpc.repo.uploadBlob` | `POST` | `/xrpc/com.atproto.repo.uploadBlob` | yes | 60 / 60 s |
| `xrpc.repo.importRepo` | `POST` | `/xrpc/com.atproto.repo.importRepo` | yes | 5 / 3600 s |
| `xrpc.repo.getRecord` | `GET` | `/xrpc/com.atproto.repo.getRecord` | no | 120 / 60 s |
| `xrpc.repo.listRecords` | `GET` | `/xrpc/com.atproto.repo.listRecords` | no | 120 / 60 s |
| `xrpc.repo.listMissingBlobs` | `GET` | `/xrpc/com.atproto.repo.listMissingBlobs` | yes | 120 / 60 s |
| `xrpc.repo.describeRepo` | `GET` | `/xrpc/com.atproto.repo.describeRepo` | no | 120 / 60 s |
| `xrpc.server.describeServer` | `GET` | `/xrpc/com.atproto.server.describeServer` | no | 120 / 60 s |
| `xrpc.sync.getRepo` | `GET` | `/xrpc/com.atproto.sync.getRepo` | no | 60 / 60 s |
| `xrpc.sync.getBlocks` | `GET` | `/xrpc/com.atproto.sync.getBlocks` | no | 120 / 60 s |
| `xrpc.sync.subscribeRepos` | `GET` | `/xrpc/com.atproto.sync.subscribeRepos` | no | 10 / 60 s |
| `xrpc.sync.getLatestCommit` | `GET` | `/xrpc/com.atproto.sync.getLatestCommit` | no | 120 / 60 s |
| `xrpc.sync.getRecord` | `GET` | `/xrpc/com.atproto.sync.getRecord` | no | 120 / 60 s |
| `xrpc.sync.getRepoStatus` | `GET` | `/xrpc/com.atproto.sync.getRepoStatus` | no | 120 / 60 s |
| `xrpc.sync.listRepos` | `GET` | `/xrpc/com.atproto.sync.listRepos` | no | 60 / 60 s |
| `xrpc.sync.getBlob` | `GET` | `/xrpc/com.atproto.sync.getBlob` | no | 120 / 60 s |
| `xrpc.sync.listBlobs` | `GET` | `/xrpc/com.atproto.sync.listBlobs` | no | 120 / 60 s |
| `mastodon.instance` | `GET` | `/api/mastodon/v1/instance` | no | 120 / 60 s |
| `mastodon.custom_emojis` | `GET` | `/api/mastodon/v1/custom_emojis` | no | 120 / 60 s |
| `mastodon.instance.custom_emojis` | `GET` | `/api/mastodon/v1/instance/custom_emojis` | no | 120 / 60 s |
| `mastodon.instance.translation_languages` | `GET` | `/api/mastodon/v1/instance/translation_languages` | no | 120 / 60 s |
| `mastodon.media.upload` | `POST` | `/api/mastodon/v1/media` | yes, `write:media` | 20 / 900 s |
| `mastodon.media.update` | `PUT` | `/api/mastodon/v1/media/{id}` | yes, `write:media` | 30 / 900 s |
| `mastodon.media.delete` | `DELETE` | `/api/mastodon/v1/media/{id}` | yes, `write:media` | 30 / 900 s |
| `mastodon.statuses.show` | `GET` | `/api/mastodon/v1/statuses/{id}` | no | 120 / 60 s |
| `mastodon.statuses.context` | `GET` | `/api/mastodon/v1/statuses/{id}/context` | no | 60 / 60 s |
| `mastodon.statuses.rebloggers` | `GET` | `/api/mastodon/v1/statuses/{id}/rebloggers` | no | 60 / 60 s |
| `mastodon.statuses.favouriters` | `GET` | `/api/mastodon/v1/statuses/{id}/favourited_by` | no | 60 / 60 s |
| `mastodon.statuses.translate` | `POST` | `/api/mastodon/v1/statuses/{id}/translate` | yes | 30 / 60 s |
| `mastodon.polls.show` | `GET` | `/api/mastodon/v1/polls/{id}` | no | 120 / 60 s |
| `mastodon.polls.vote` | `POST` | `/api/mastodon/v1/polls/{id}/votes` | yes, `write:statuses` | 30 / 900 s |
| `mastodon.statuses.create` | `POST` | `/api/mastodon/v1/statuses` | yes, `write:statuses` | 30 / 900 s |
| `mastodon.statuses.update` | `PUT` | `/api/mastodon/v1/statuses/{id}` | yes, `write:statuses` | 30 / 900 s |
| `mastodon.timelines.home` | `GET` | `/api/mastodon/v1/timelines/home` | yes, `read:statuses` | 60 / 60 s |
| `mastodon.timelines.public` | `GET` | `/api/mastodon/v1/timelines/public` | no | 60 / 60 s |
| `mastodon.timelines.tag` | `GET` | `/api/mastodon/v1/timelines/tag/{tag}` | no | 60 / 60 s |
| `mastodon.trends.tags` | `GET` | `/api/mastodon/v1/trends/tags` | no | 60 / 60 s |
| `mastodon.featured_tags.list` | `GET` | `/api/mastodon/v1/featured_tags` | yes, `read:accounts` | 60 / 60 s |
| `mastodon.featured_tags.create` | `POST` | `/api/mastodon/v1/featured_tags` | yes, `write:accounts` | 30 / 900 s |
| `mastodon.featured_tags.delete` | `DELETE` | `/api/mastodon/v1/featured_tags/{id}` | yes, `write:accounts` | 30 / 900 s |
| `mastodon.featured_tags.suggestions` | `GET` | `/api/mastodon/v1/featured_tags/suggestions` | yes, `read:accounts` | 60 / 60 s |
| `mastodon.accounts.featured_tags` | `GET` | `/api/mastodon/v1/accounts/{id}/featured_tags` | no | 60 / 60 s |
| `mastodon.accounts.note` | `POST` | `/api/mastodon/v1/accounts/{id}/note` | yes, `write:accounts` | 30 / 900 s |
| `mastodon.accounts.pin` | `POST` | `/api/mastodon/v1/accounts/{id}/pin` | yes, `write:accounts` | 30 / 900 s |
| `mastodon.accounts.unpin` | `POST` | `/api/mastodon/v1/accounts/{id}/unpin` | yes, `write:accounts` | 30 / 900 s |
| `mastodon.endorsements.list` | `GET` | `/api/mastodon/v1/endorsements` | yes, `read:accounts` | 60 / 60 s |
| `mastodon.accounts.familiar_followers` | `GET` | `/api/mastodon/v1/accounts/familiar_followers` | yes, `read:accounts` | 60 / 60 s |
| `mastodon.statuses.delete` | `DELETE` | `/api/mastodon/v1/statuses/{id}` | yes, `write:statuses` | 30 / 900 s |
| `mastodon.scheduled_statuses.list` | `GET` | `/api/mastodon/v1/scheduled_statuses` | yes, `read:statuses` | 60 / 60 s |
| `mastodon.scheduled_statuses.show` | `GET` | `/api/mastodon/v1/scheduled_statuses/{id}` | yes, `read:statuses` | 120 / 60 s |
| `mastodon.scheduled_statuses.update` | `PUT` | `/api/mastodon/v1/scheduled_statuses/{id}` | yes, `write:statuses` | 30 / 900 s |
| `mastodon.scheduled_statuses.delete` | `DELETE` | `/api/mastodon/v1/scheduled_statuses/{id}` | yes, `write:statuses` | 30 / 900 s |
| `mastodon.filters.list` | `GET` | `/api/mastodon/v1/filters` | yes, `read:filters` | 60 / 60 s |
| `mastodon.filters.create` | `POST` | `/api/mastodon/v1/filters` | yes, `write:filters` | 30 / 900 s |
| `mastodon.filters.show` | `GET` | `/api/mastodon/v1/filters/{id}` | yes, `read:filters` | 120 / 60 s |
| `mastodon.filters.update` | `PUT` | `/api/mastodon/v1/filters/{id}` | yes, `write:filters` | 30 / 900 s |
| `mastodon.filters.delete` | `DELETE` | `/api/mastodon/v1/filters/{id}` | yes, `write:filters` | 30 / 900 s |
| `mastodon.follow_requests.list` | `GET` | `/api/mastodon/v1/follow_requests` | yes, `read:follows` | 60 / 60 s |
| `mastodon.follow_requests.authorize` | `POST` | `/api/mastodon/v1/follow_requests/{id}/authorize` | yes, `write:follows` | 30 / 900 s |
| `mastodon.follow_requests.reject` | `POST` | `/api/mastodon/v1/follow_requests/{id}/reject` | yes, `write:follows` | 30 / 900 s |
| `mastodon.statuses.reblog` | `POST` | `/api/mastodon/v1/statuses/{id}/reblog` | yes, `write:statuses` | 30 / 900 s |
| `mastodon.statuses.unreblog` | `POST` | `/api/mastodon/v1/statuses/{id}/unreblog` | yes, `write:statuses` | 30 / 900 s |
| `mastodon.statuses.favourite` | `POST` | `/api/mastodon/v1/statuses/{id}/favourite` | yes, `write:favourites` | 30 / 900 s |
| `mastodon.statuses.unfavourite` | `POST` | `/api/mastodon/v1/statuses/{id}/unfavourite` | yes, `write:favourites` | 30 / 900 s |
| `mastodon.statuses.bookmark` | `POST` | `/api/mastodon/v1/statuses/{id}/bookmark` | yes, `write:bookmarks` | 30 / 900 s |
| `mastodon.statuses.unbookmark` | `POST` | `/api/mastodon/v1/statuses/{id}/unbookmark` | yes, `write:bookmarks` | 30 / 900 s |
| `mastodon.bookmarks` | `GET` | `/api/mastodon/v1/bookmarks` | yes, `read:bookmarks` | 60 / 60 s |
| `mastodon.accounts.relationships` | `GET` | `/api/mastodon/v1/accounts/relationships` | yes, `read:follows` | 60 / 60 s |
| `mastodon.accounts.lookup` | `GET` | `/api/mastodon/v1/accounts/lookup` | yes, `read:accounts` | 60 / 60 s |
| `mastodon.accounts.follow` | `POST` | `/api/mastodon/v1/accounts/{id}/follow` | yes, `write:follows` | 30 / 900 s |
| `mastodon.accounts.unfollow` | `POST` | `/api/mastodon/v1/accounts/{id}/unfollow` | yes, `write:follows` | 30 / 900 s |
| `mastodon.accounts.mute` | `POST` | `/api/mastodon/v1/accounts/{id}/mute` | yes, `write:mutes` | 30 / 900 s |
| `mastodon.accounts.unmute` | `POST` | `/api/mastodon/v1/accounts/{id}/unmute` | yes, `write:mutes` | 30 / 900 s |
| `mastodon.mutes` | `GET` | `/api/mastodon/v1/mutes` | yes, `read:mutes` | 60 / 60 s |
| `mastodon.accounts.block` | `POST` | `/api/mastodon/v1/accounts/{id}/block` | yes, `write:blocks` | 30 / 900 s |
| `mastodon.accounts.unblock` | `POST` | `/api/mastodon/v1/accounts/{id}/unblock` | yes, `write:blocks` | 30 / 900 s |
| `mastodon.blocks` | `GET` | `/api/mastodon/v1/blocks` | yes, `read:blocks` | 60 / 60 s |
| `mastodon.accounts.update_credentials` | `PUT` | `/api/mastodon/v1/accounts/update_credentials` | yes, `write:accounts` | 30 / 900 s |
| `mastodon.lists.list` | `GET` | `/api/mastodon/v1/lists` | yes, `read:lists` | 60 / 60 s |
| `mastodon.lists.create` | `POST` | `/api/mastodon/v1/lists` | yes, `write:lists` | 30 / 900 s |
| `mastodon.lists.show` | `GET` | `/api/mastodon/v1/lists/{id}` | yes, `read:lists` | 60 / 60 s |
| `mastodon.lists.update` | `PUT` | `/api/mastodon/v1/lists/{id}` | yes, `write:lists` | 30 / 900 s |
| `mastodon.lists.delete` | `DELETE` | `/api/mastodon/v1/lists/{id}` | yes, `write:lists` | 30 / 900 s |
| `mastodon.lists.accounts` | `GET` | `/api/mastodon/v1/lists/{id}/accounts` | yes, `read:lists` | 60 / 60 s |
| `mastodon.lists.accounts.add` | `POST` | `/api/mastodon/v1/lists/{id}/accounts` | yes, `write:lists` | 30 / 900 s |
| `mastodon.lists.accounts.remove` | `DELETE` | `/api/mastodon/v1/lists/{id}/accounts` | yes, `write:lists` | 30 / 900 s |
| `mastodon.timelines.list` | `GET` | `/api/mastodon/v1/timelines/list/{list_id}` | yes, `read:lists` | 60 / 60 s |
| `mastodon.accounts.statuses` | `GET` | `/api/mastodon/v1/accounts/{id}/statuses` | no; an optional token adds viewer-scoped rows | 60 / 60 s |
| `mastodon.accounts.show` | `GET` | `/api/mastodon/v1/accounts/{id}` | no | 120 / 60 s |
| `mastodon.accounts.followers` | `GET` | `/api/mastodon/v1/accounts/{id}/followers` | no | 60 / 60 s |
| `mastodon.accounts.following` | `GET` | `/api/mastodon/v1/accounts/{id}/following` | no | 60 / 60 s |
| `mastodon.accounts.verify_credentials` | `GET` | `/api/mastodon/v1/accounts/verify_credentials` | yes, `read:accounts` | 60 / 60 s |
| `mastodon.preferences.get` | `GET` | `/api/mastodon/v1/preferences` | yes, `read:accounts` | 60 / 60 s |
| `mastodon.preferences.update` | `PUT` | `/api/mastodon/v1/preferences` | yes, `write:accounts` | 60 / 60 s |
| `mastodon.notifications.list` | `GET` | `/api/mastodon/v1/notifications` | yes, `read:notifications` | 60 / 60 s |
| `mastodon.notifications.grouped` | `GET` | `/api/mastodon/v2/notifications` | yes, `read:notifications` | 60 / 60 s |
| `mastodon.notifications.grouped_unread_count` | `GET` | `/api/mastodon/v2/notifications/unread_count` | yes, `read:notifications` | 60 / 60 s |
| `mastodon.notifications.grouped_show` | `GET` | `/api/mastodon/v2/notifications/{group_key}` | yes, `read:notifications` | 60 / 60 s |
| `mastodon.notifications.grouped_dismiss` | `POST` | `/api/mastodon/v2/notifications/{group_key}/dismiss` | yes, `write:notifications` | 30 / 900 s |
| `mastodon.notifications.grouped_clear` | `POST` | `/api/mastodon/v2/notifications/clear` | yes, `write:notifications` | 30 / 900 s |
| `mastodon.notifications.unread_count` | `GET` | `/api/mastodon/v1/notifications/unread_count` | yes, `read:notifications` | 60 / 60 s |
| `mastodon.notifications.dismiss` | `POST` | `/api/mastodon/v1/notifications/{id}/dismiss` | yes, `write:notifications` | 30 / 900 s |
| `mastodon.notifications.clear` | `POST` | `/api/mastodon/v1/notifications/clear` | yes, `write:notifications` | 30 / 900 s |
| `mastodon.markers.list` | `GET` | `/api/mastodon/v1/markers` | yes | 60 / 60 s |
| `mastodon.markers.update` | `PUT` | `/api/mastodon/v1/markers` | yes | 30 / 60 s |
| `mastodon.conversations.list` | `GET` | `/api/mastodon/v1/conversations` | yes, `read:conversations` | 60 / 60 s |
| `mastodon.conversations.unread_count` | `GET` | `/api/mastodon/v1/conversations/unread_count` | yes, `read:conversations` | 60 / 60 s |
| `mastodon.conversations.read_all` | `POST` | `/api/mastodon/v1/conversations/read_all` | yes, `write:conversations` | 30 / 900 s |
| `mastodon.conversations.read` | `POST` | `/api/mastodon/v1/conversations/{id}/read` | yes, `write:conversations` | 30 / 900 s |
| `mastodon.conversations.delete` | `DELETE` | `/api/mastodon/v1/conversations/{id}` | yes, `write:conversations` | 30 / 900 s |
| `mastodon.search` | `GET` | `/api/mastodon/v1/search` | yes, `read:search` | 60 / 60 s |

| `compat.mastodon.media.update` | `PUT` | `/api/v1/media/{id}` | yes, `write:media` | 30 / 900 s |
| `compat.mastodon.media.delete` | `DELETE` | `/api/v1/media/{id}` | yes, `write:media` | 30 / 900 s |
| `compat.mastodon.statuses.show` | `GET` | `/api/v1/statuses/{id}` | no | 120 / 60 s |
| `compat.mastodon.statuses.context` | `GET` | `/api/v1/statuses/{id}/context` | no | 60 / 60 s |
| `compat.mastodon.statuses.rebloggers` | `GET` | `/api/v1/statuses/{id}/rebloggers` | no | 60 / 60 s |
| `compat.mastodon.statuses.favouriters` | `GET` | `/api/v1/statuses/{id}/favourited_by` | no | 60 / 60 s |
| `compat.mastodon.statuses.translate` | `POST` | `/api/v1/statuses/{id}/translate` | yes | 30 / 60 s |
| `compat.mastodon.instance.translation_languages` | `GET` | `/api/v1/instance/translation_languages` | no | 120 / 60 s |
| `compat.mastodon.instance.custom_emojis` | `GET` | `/api/v1/instance/custom_emojis` | no | 120 / 60 s |
| `compat.mastodon.statuses.create` | `POST` | `/api/v1/statuses` | yes, `write:statuses` | 30 / 900 s |
| `compat.mastodon.statuses.update` | `PUT` | `/api/v1/statuses/{id}` | yes, `write:statuses` | 30 / 900 s |
| `compat.mastodon.statuses.delete` | `DELETE` | `/api/v1/statuses/{id}` | yes, `write:statuses` | 30 / 900 s |
| `compat.mastodon.scheduled_statuses.list` | `GET` | `/api/v1/scheduled_statuses` | yes, `read:statuses` | 60 / 60 s |
| `compat.mastodon.scheduled_statuses.show` | `GET` | `/api/v1/scheduled_statuses/{id}` | yes, `read:statuses` | 120 / 60 s |
| `compat.mastodon.scheduled_statuses.update` | `PUT` | `/api/v1/scheduled_statuses/{id}` | yes, `write:statuses` | 30 / 900 s |
| `compat.mastodon.scheduled_statuses.delete` | `DELETE` | `/api/v1/scheduled_statuses/{id}` | yes, `write:statuses` | 30 / 900 s |
| `compat.mastodon.filters.update` | `PUT` | `/api/v1/filters/{id}` | yes, `write:filters` | 30 / 900 s |
| `compat.mastodon.statuses.reblog` | `POST` | `/api/v1/statuses/{id}/reblog` | yes, `write:statuses` | 30 / 900 s |
| `compat.mastodon.statuses.unreblog` | `POST` | `/api/v1/statuses/{id}/unreblog` | yes, `write:statuses` | 30 / 900 s |
| `compat.mastodon.statuses.favourite` | `POST` | `/api/v1/statuses/{id}/favourite` | yes, `write:favourites` | 30 / 900 s |
| `compat.mastodon.statuses.unfavourite` | `POST` | `/api/v1/statuses/{id}/unfavourite` | yes, `write:favourites` | 30 / 900 s |
| `compat.mastodon.statuses.bookmark` | `POST` | `/api/v1/statuses/{id}/bookmark` | yes, `write:bookmarks` | 30 / 900 s |
| `compat.mastodon.statuses.unbookmark` | `POST` | `/api/v1/statuses/{id}/unbookmark` | yes, `write:bookmarks` | 30 / 900 s |
| `compat.mastodon.bookmarks` | `GET` | `/api/v1/bookmarks` | yes, `read:bookmarks` | 60 / 60 s |
| `compat.mastodon.markers.list` | `GET` | `/api/v1/markers` | yes | 60 / 60 s |
| `compat.mastodon.markers.update` | `PUT` | `/api/v1/markers` | yes | 30 / 60 s |
| `compat.mastodon.lists.list` | `GET` | `/api/v1/lists` | yes, `read:lists` | 60 / 60 s |
| `compat.mastodon.lists.create` | `POST` | `/api/v1/lists` | yes, `write:lists` | 30 / 900 s |
| `compat.mastodon.lists.show` | `GET` | `/api/v1/lists/{id}` | yes, `read:lists` | 60 / 60 s |
| `compat.mastodon.lists.update` | `PUT` | `/api/v1/lists/{id}` | yes, `write:lists` | 30 / 900 s |
| `compat.mastodon.lists.delete` | `DELETE` | `/api/v1/lists/{id}` | yes, `write:lists` | 30 / 900 s |
| `compat.mastodon.lists.accounts` | `GET` | `/api/v1/lists/{id}/accounts` | yes, `read:lists` | 60 / 60 s |
| `compat.mastodon.lists.accounts.add` | `POST` | `/api/v1/lists/{id}/accounts` | yes, `write:lists` | 30 / 900 s |
| `compat.mastodon.lists.accounts.remove` | `DELETE` | `/api/v1/lists/{id}/accounts` | yes, `write:lists` | 30 / 900 s |
| `compat.mastodon.timelines.list` | `GET` | `/api/v1/timelines/list/{list_id}` | yes, `read:lists` | 60 / 60 s |
| `compat.mastodon.follow_requests.list` | `GET` | `/api/v1/follow_requests` | yes, `read:follows` | 60 / 60 s |
| `compat.mastodon.follow_requests.authorize` | `POST` | `/api/v1/follow_requests/{id}/authorize` | yes, `write:follows` | 30 / 900 s |
| `compat.mastodon.follow_requests.reject` | `POST` | `/api/v1/follow_requests/{id}/reject` | yes, `write:follows` | 30 / 900 s |
| `compat.mastodon.polls.show` | `GET` | `/api/v1/polls/{id}` | no | 120 / 60 s |
| `compat.mastodon.polls.vote` | `POST` | `/api/v1/polls/{id}/votes` | yes, `write:statuses` | 30 / 900 s |
| `compat.mastodon.accounts.relationships` | `GET` | `/api/v1/accounts/relationships` | yes, `read:follows` | 60 / 60 s |
| `compat.mastodon.accounts.lookup` | `GET` | `/api/v1/accounts/lookup` | yes, `read:accounts` | 60 / 60 s |
| `compat.mastodon.accounts.unfollow` | `POST` | `/api/v1/accounts/{id}/unfollow` | yes, `write:follows` | 30 / 900 s |
| `compat.mastodon.accounts.mute` | `POST` | `/api/v1/accounts/{id}/mute` | yes, `write:mutes` | 30 / 900 s |
| `compat.mastodon.accounts.unmute` | `POST` | `/api/v1/accounts/{id}/unmute` | yes, `write:mutes` | 30 / 900 s |
| `compat.mastodon.mutes` | `GET` | `/api/v1/mutes` | yes, `read:mutes` | 60 / 60 s |
| `compat.mastodon.accounts.block` | `POST` | `/api/v1/accounts/{id}/block` | yes, `write:blocks` | 30 / 900 s |
| `compat.mastodon.accounts.unblock` | `POST` | `/api/v1/accounts/{id}/unblock` | yes, `write:blocks` | 30 / 900 s |
| `compat.mastodon.accounts.update_credentials` | `PUT` | `/api/v1/accounts/update_credentials` | yes, `write:accounts` | 30 / 900 s |
| `compat.mastodon.accounts.followers` | `GET` | `/api/v1/accounts/{id}/followers` | no | 60 / 60 s |
| `compat.mastodon.accounts.following` | `GET` | `/api/v1/accounts/{id}/following` | no | 60 / 60 s |
| `compat.mastodon.accounts.verify_credentials` | `GET` | `/api/v1/accounts/verify_credentials` | yes, `read:accounts` | 60 / 60 s |
| `compat.mastodon.trends.tags` | `GET` | `/api/v1/trends/tags` | no | 60 / 60 s |
| `compat.mastodon.featured_tags.list` | `GET` | `/api/v1/featured_tags` | yes, `read:accounts` | 60 / 60 s |
| `compat.mastodon.featured_tags.create` | `POST` | `/api/v1/featured_tags` | yes, `write:accounts` | 30 / 900 s |
| `compat.mastodon.featured_tags.delete` | `DELETE` | `/api/v1/featured_tags/{id}` | yes, `write:accounts` | 30 / 900 s |
| `compat.mastodon.featured_tags.suggestions` | `GET` | `/api/v1/featured_tags/suggestions` | yes, `read:accounts` | 60 / 60 s |
| `compat.mastodon.accounts.featured_tags` | `GET` | `/api/v1/accounts/{id}/featured_tags` | no | 60 / 60 s |
| `compat.mastodon.accounts.note` | `POST` | `/api/v1/accounts/{id}/note` | yes, `write:accounts` | 30 / 900 s |
| `compat.mastodon.accounts.pin` | `POST` | `/api/v1/accounts/{id}/pin` | yes, `write:accounts` | 30 / 900 s |
| `compat.mastodon.accounts.unpin` | `POST` | `/api/v1/accounts/{id}/unpin` | yes, `write:accounts` | 30 / 900 s |
| `compat.mastodon.endorsements.list` | `GET` | `/api/v1/endorsements` | yes, `read:accounts` | 60 / 60 s |
| `compat.mastodon.accounts.familiar_followers` | `GET` | `/api/v1/accounts/familiar_followers` | yes, `read:accounts` | 60 / 60 s |
Auth and rate limits are **declared** here and enforced by the host. A host that
ignores the declaration is a host bug; the manifest is what both hosts are
checked against.

`GET /api/v1/accounts/{id}/statuses` accepts `limit` and an optional `before`
cursor. Pass the returned `next_before` value back unchanged. New cursors encode
both the publication timestamp and post ID, preserving the stable descending
`(published_at, id)` order when multiple posts share a timestamp. Legacy
timestamp-only cursors remain accepted for existing clients.

## Health

```http
GET /healthz
```

```json
{"status": "ok"}
```

Does not touch the database; a failing probe means the process is gone, not that
a dependency is slow.

## Instance

```http
GET /api/v1/instance
```

```json
{"instance": {
  "name": "Aloha Social",
  "description": "A small instance",
  "version": "0.1.0",
  "api": "v1",
  "federation": true,
  "email": "admin@social.example",
  "contact_account": "alice",
  "registrations": false,
  "approval_required": true,
  "invites_enabled": false,
  "languages": ["de", "en"],
  "thumbnail": "https://social.example/thumbnail.png",
  "stats": {"user_count": 2, "status_count": 5, "domain_count": 3}
}}
```

The metadata comes from the optional `social/instance.*` keys documented in
[configuration](configuration.md#keys); unset values use the
defaults shown there. `stats` uses the optional `LocalActorCount`, `PostCount`
and `RemoteDomainCount` capabilities on the existing directory and post
repositories. A missing capability reports `0`; there is no statistics table,
migration or cleanup job. The Mastodon compatibility prefix projects the same
description and stats with its own field names; see
[Mastodon-compatible API](../guides/mastodon-api.md#instance-metadata).

## Upload media

```http
POST /api/v1/media
Content-Type: multipart/form-data; boundary=…

file=@cat.png;type=image/png
alt_text=A cat on a keyboard
```

The only file field is `file`; `alt_text` is optional. JPEG, PNG and WebP are
accepted up to 5 MiB and 40 megapixels. The original is stored unchanged and a
bounded thumbnail is generated next to it. A successful upload answers `201`:

```json
{"attachment": {"id": "…", "media_type": "image", "mime_type": "image/png",
  "width": 1200, "height": 800, "byte_size": 18342,
  "alt_text": "A cat on a keyboard", "created_at": "2026-11-11T10:00:00Z",
  "url": "https://social.example/api/v1/media/…",
  "thumbnail_url": "https://social.example/api/v1/media/…?variant=thumbnail"}}
```

Errors: `400 invalid_multipart`, `413 payload_too_large`, `422
validation_failed`, `503 media_not_configured` or `503
media_storage_unavailable`. A rejected upload leaves neither a blob nor a
metadata row. See [media](../guides/media.md).

## Fetch media

```http
GET /api/v1/media/{id}
GET /api/v1/media/{id}?variant=thumbnail
```

`200` with the exact stored bytes and the stored MIME type. The route needs no
session for media a post publishes (`public` or `unlisted`), so a remote server
can fetch a URL referenced by a published note; the id is random. Those
responses are immutable and cacheable for a year. Every answer carries
`Accept-Ranges: bytes`, and a single `Range: bytes=…` request is honored with
`206` and `Content-Range` — or `416` with a `Content-Range` of `bytes */` plus
the total size — so video and audio clients can seek.

The audience of the linking post decides everything else. Media of a
`followers` post is served to its author and accepted local followers, media of
a `direct` post to its author and local recipients; `Cache-Control: private,
no-store` keeps a restricted copy out of shared caches. Everybody else —
anonymous clients included — gets the same `404 not_found` as an unknown id, so
the answer never confirms that the attachment exists. An attachment no post
links yet stays readable (composer preview of a fresh upload), and after a post
is deleted only its author may read its media.

A missing id or blob is `404 not_found`; an unknown variant is `400
invalid_media_variant`; an instance without a configured `BlobStore` is `503
media_not_configured`. The rule lives in `Service\\MediaAccess`.

## Media processing

```http
GET    /api/v1/media/{id}/status
GET    /api/v1/media/{id}/playlist
GET    /api/v1/media/{id}/renditions/{ordinal}
GET    /api/v1/media/{id}/renditions/{ordinal}/media
GET    /api/v1/media/{id}/captions
POST   /api/v1/media/{id}/processing/retry
DELETE /api/v1/media/{id}/processing
```

A video uploaded while the host supplies a `MediaProcessor` starts `pending`:
the original is already stored and playable, and a `media.process` job fills in
the poster, adaptive renditions and captions. `GET …/status` is the polling
surface — `{processing: {state, error, attempts, renditions, playlist_url,
captions_url}}` with `state` one of `pending`, `processing`, `ready`, `failed`,
`cancelled`. It follows the same `MediaAccess` rule as the media route, so a
private video's processing state answers the same `404` as its bytes.

Once `ready`, `…/playlist` serves the HLS master playlist derived from the
stored rendition rows, `…/renditions/{ordinal}` the media playlist of one rung
(its `{media}` placeholder resolved to the authorized media URL) and
`…/renditions/{ordinal}/media` the rung bytes with single-range `206`/`416`
answers. `…/captions` serves the WebVTT track as `text/vtt`. Every derived
object is `404` while the attachment is not `ready` or never had one — a host
without a processor simply finishes `ready` with an empty ladder.

`POST …/processing/retry` (owner only) returns a `failed` or `cancelled`
attachment to `pending` and re-queues the job; any other state is `422
invalid_media_state`. `DELETE …/processing` (owner only) cancels queued or
running work and removes already-written derived objects; terminal states are
`422` as well. Non-owners get `404`, indistinguishable from an unknown id.

## Write a post

```http
POST /api/v1/posts
Content-Type: application/json

{"content": "hello", "visibility": "public", "content_warning": null,
 "attachment_ids": ["…"], "recipient_ids": ["bob"],
 "in_reply_to_id": "…"}
```

`attachment_ids` is optional and limited to four ids, each uploaded by the
author. The post and its attachment links are written in one transaction; an
id that does not belong to the caller is `422 validation_failed` and creates
no post. `recipient_ids` is a list of known local accounts and is only accepted
for `direct`; `in_reply_to_id` must name a live parent the author can read. A
reply cannot be more public than its parent; a direct reply inherits the
parent participants. Direct posts stay local and queue no remote delivery;
other posts queue delivery after the write.

`201` with a `Location` header:

```json
{"post": {"id": "…", "author_id": "alice", "content": "hello",
  "content_warning": null, "visibility": "public",
  "published_at": "2026-11-11T10:00:00Z", "deleted_at": null,
  "in_reply_to_id": null, "recipient_ids": [],
  "attachments": [{"id": "…", "media_type": "image", "mime_type": "image/png",
    "width": 1200, "height": 800, "byte_size": 18342,
    "alt_text": "A cat on a keyboard", "created_at": "2026-11-11T10:00:00Z",
    "url": "https://social.example/api/v1/media/…",
    "thumbnail_url": "https://social.example/api/v1/media/…?variant=thumbnail"}]}}
```

`attachments` is omitted for a post without attachments, so existing shapes do
not change. Errors: `400 invalid_json`, `401 authentication_required`,
`422 validation_failed` with `error.fields`.

## Publish to AT Protocol

```http
POST /api/v1/posts/{id}/atproto
Authorization: Bearer …
```

Mirrors one public, attachment-free local text post to the account's PDS with
`com.atproto.repo.putRecord`. The request has no body; the post is identified
by the path. `200` with the stored publication:

```json
{"publication": {"post_id": "…", "rkey": "3mabcdefghijk",
  "uri": "at://did:plc:alice/app.bsky.feed.post/3mabcdefghijk",
  "published_at": "2026-11-11T10:00:00Z"}}
```

A repeat returns the same row and makes no second PDS request. Errors:
`401 authentication_required`; `404 not_found` for a missing/deleted post or
another account's post; `409 atproto_account_not_connected`;
`422 atproto_post_unsupported` with `error.fields.reason` equal to
`not_public`, `attachments_unsupported` or `text_too_long`;
`502 atproto_publish_failed`; `503 atproto_publish_disabled` when
`social/atproto.publish` is off; `503 atproto_not_configured` when no
resolver/publisher is assembled. No refusal writes a publication row. See
[AT Protocol publishing](../guides/atproto.md).

`GET /api/v1/posts/{id}/atproto` reads the stored state of the caller's own
post. It returns the local idempotency row, not a PDS response:

```json
{"publication": null}
```

before the first publication, and the object shown above after it. The route
stays available when publishing is disabled, so a client can still display an
existing mirror. A missing, deleted or foreign post is `404 not_found`; an
anonymous request is `401 authentication_required`.

## Report a post, actor or domain

POST /api/v1/reports

```json
{
  "target_type": "post",
  "target_id": "post-id",
  "reason": "spam",
  "comment": "Repeated unsolicited links",
  "evidence": ["https://remote.example/notes/1"]
}
```

The target types are `post`, `actor` and `domain`; reasons are `spam`,
`harassment`, `hate`, `csam`, `violence`, `misinformation` and `other`. The
target must be visible or known to the reporter, a post owned by the reporter is
refused, and at most 20 evidence entries of 500 characters each are stored. An
offer of the same target, reason and reporter while the first report is open
returns the existing report instead of opening a duplicate.

A report is created with status `pending` and never changes the reported post
by itself. Review is not an HTTP route: a host passes its own
`Platform\Moderation\AdminAuthorization` to the application and calls
`ModerationService::queue()`, `resolve()` or `reject()`. Resolving applies one
of `suspend_actor`, `silence_actor`, `block_domain` or `no_action`;
`suspend_actor`, `silence_actor` and `block_domain` create an auditable action
that can be reversed by its id. `silence_actor` hides local posts from public
and tag timelines, while `suspend_actor` additionally refuses inbox activities
from the actor and outbound delivery to it. A domain block covers the exact
host; subdomains are not implied.

Inbound ActivityPub `Flag` activities are accepted over the signed inbox and
become reports with reason `other`, the flagging actor as reporter and a
bounded excerpt of the activity content as evidence. A replayed activity id is
acknowledged without creating a second report. A blocked reporter is refused
with `403 moderation_blocked`.

## Read a post

```http
GET /api/v1/posts/{id}
```

`200` with `{"post": …}`, including the same `attachments` array as the
write response. A missing, deleted or non-public post answers `404`, except
that a followers-only post is also readable by an accepted local follower; see
[posts and timelines](../guides/posts-and-timelines.md).

## Edit a post

```http
PATCH /api/v1/posts/{id}
```

A patch: an absent field is left alone, `content_warning: null` clears the
warning. `content`, `content_warning`, `attachment_ids` and `visibility` are
accepted; send `revision` (the value a read returned) to get `409
post_revision_conflict` instead of overwriting a concurrent edit. `200` with
the updated `{"post": …}`, its new `revision` and a non-null `edited_at`.
Errors: `401 authentication_required`, `403 forbidden` for somebody else's
post, `404 not_found` for a missing or deleted one, `422 validation_failed`
with `error.fields` when the new text, warning, attachment ids or visibility
are refused. An edit can narrow an audience but never widen it, and a direct
post keeps its recipients. The replaced version is kept in
`social_post_revision`; every read sees the current one, and a non-direct post
with remote followers gets an ActivityPub `Update` carrying exactly the note a
`Create` would. See [posts and timelines](../guides/posts-and-timelines.md).

## Read a post's history

```http
GET /api/v1/posts/{id}/history
```

`200` with `{"history": […]}`: every version the post has been through,
oldest first, ending with the version that is live now (`current: true`).
Each entry carries the revision number, `content`, `content_warning`,
`language`, `visibility`, `attachment_ids`, the `edited_at` of that version
and `media_attachments` — the attachments as they were in that revision, in
their own order. A post that was never edited answers with its one current
version. Visibility is checked against the live post exactly like
`GET /api/v1/posts/{id}`: a post the viewer may not read answers `404` before
any revision is looked at, so an old revision cannot widen an audience that
has since narrowed. A missing or deleted post is the same `404`.

## Read a post's delivery state

```http
GET /api/v1/posts/{id}/delivery
```

`200` with `{"delivery": {…}}` for one of the viewer's own posts: per-state
counts (`delivered`, `sending`, `waiting`, `failing`, `abandoned`, `total`)
and one `instances` entry per remote host — most recent state, attempt
count and last update — ordered worst first. The state comes from
`social_post_delivery`, which the
worker's lifecycle observer advances — so a completed delivery still counts
even though the queue deleted its job. Rows older than seven days are not
reported. Anybody else's post, an anonymous caller and a deleted post all
answer `404`.

## Read a post's source

```http
GET /api/v1/posts/{id}/source
```

`200` with `{"source": {"id", "text", "spoiler_text"}}` for one of the
viewer's own posts — the stored text and content warning, which is what
editing clients need before they offer their edit button. Anybody else's
post, an anonymous caller and a deleted post all answer `404`, the same as a
post that does not exist.

## Delete a post

```http
DELETE /api/v1/posts/{id}
```

`204` on success, `403 forbidden` when the post belongs to somebody else, `404`
when it does not exist.

## Remote reactions

```http
GET    /api/v1/remote-posts/{id}
POST   /api/v1/remote-posts/{id}/like
DELETE /api/v1/remote-posts/{id}/like
POST   /api/v1/remote-posts/{id}/reactions        {"emoji": "❤"}
DELETE /api/v1/remote-posts/{id}/reactions/{emoji}
```

`{id}` is the stored remote object id, URL-encoded as one path segment. The
post must be a live row from an actor the caller follows; otherwise the answer
is `404 remote_post_not_found`. The local reaction is stored before the signed
`Like`, `Undo(Like)`, `EmojiReact`, `Undo(EmojiReact)`, `Announce` or
`Undo(Announce)` is queued, so the read model changes even when delivery is
retried. A repeated call is idempotent and queues no second activity. Remote
boosts get a fresh activity id after each unboost/reboost cycle, and Undo
embeds the exact Announce it reverses. `EmojiReact` accepts Unicode emoji only; a custom
emoji shortcode is refused because the core has no verified local emoji source.

```json
{"interaction": {
  "favourites_count": 1,
  "reblogs_count": 1,
  "emoji_reactions": [{"emoji": "❤", "count": 1}],
  "reported_counts": {"likes": 9, "boosts": 2, "fetched_at": "2026-11-29T09:00:00Z", "stale": false},
  "viewer": {"favourited": true, "reblogged": true, "reactions": ["❤"]}
}}
```

The `favourites_count`/`reblogs_count` integers count only what this instance
observed — its own outbound reactions and stored inbound rows — so they are a
lower bound on the peer's totals, never the peer's number. `reported_counts`
carries the peer's own reported like/share totals when a scheduled
`RemoteEngagementTotalsRefresher` pass cached them, with `fetched_at` and a
`stale` flag marking answers older than one hour; it is `null` when nothing is
cached, so observed-only never masquerades as the peer's total. Inbound
reactions on local posts are counted in the neutral post detail
(`post.interactions`) and in the Mastodon `favourites_count`; emoji reactions
stay a separate list.

## Per-post engagement collections

```http
GET /api/v1/posts/{id}/likes|boosts|quotes
GET /api/v1/remote-posts/{id}/likes|boosts|quotes
GET /api/v1/posts/{id}/replies
GET /api/mastodon/v1/statuses/{id}/favourited_by
GET /api/mastodon/v1/statuses/{id}/rebloggers
```

Every collection pages newest first with `limit` (default 20, max 40) plus a
stable `before`/`before_id` cursor; `has_more`, `next_before` and
`next_before_id` describe the continuation, and a malformed cursor answers
`400 invalid_cursor`. The replies collection instead follows the reader's
stored `thread_sort` feed preference (`oldest` by default; `newest`,
`most-likes` and `random` are the other orders, `hotness` falls back to
`oldest`): non-chronological orders page by an offset carried in
`before_id` while `next_before` stays `null`. The parent must be visible to
the reader — a hidden or
restricted post answers `404` like the detail read — and quote members pass
the same per-viewer check as replies, so a collection never confirms what the
reader could not open.

Likes and boosts answer `{"members": [{"account": …, "at": …}], …}`; quotes
answer `{"posts": […], …}` in the same post projection as the detail read.
Local stores merge with observed remote rows: a local post's likes include
inbound federated reactions and remote actors' stored `Announce` boosts, and a
remote object's collections include this instance's outbound reactions and
stored remote quotes. Only **observed** engagement is listed — peer-reported
totals are never fetched or fabricated, and a remote actor's likes on a remote
object are not stored anywhere, so they cannot appear. The Mastodon
`favourited_by` and `rebloggers` collections are the same observed sets in
account shape: they page newest first with `limit` (default 20, max 40)
plus the Mastodon cursors `max_id`, `since_id` and `min_id` (alias of
`since_id`), where the cursor is the account id in the newest-first order;
`max_id` and `since_id`/`min_id` cannot be combined (`422`), an unknown
cursor answers `404`, and the response carries a `Link` header whose
`max_id` continues the list.

## Per-post ActivityPub collections

```http
GET /@{handle}/{token}/replies
GET /@{handle}/{token}/likes
GET /@{handle}/{token}/shares
```

The ActivityPub projection of the per-post engagement collections, addressed
under the author's actor path like the reference's `/@{username}/{token}/…`
routes. `{token}` is the post id and `{handle}` must be its author — a post
that exists under a different actor's path answers the same `404` as a
missing one. Every local `Note` advertises the three collection URLs in its
`replies`, `likes` and `shares` link properties, so a peer can resolve the
membership without guessing paths.

The bare path answers an `OrderedCollection` root (`id`, `type`, `first`,
and a `summary` stating the observed-only semantics — no `totalItems` is
claimed because the exact total is not knowable without scanning every
source). `?limit=` alone answers the first `OrderedCollectionPage`;
`before`/`before_id` continue it with the same cursor pair the REST
collections use, and a full page's `next` is the canonical continuation URL.
There is no `prev`: the cursor only walks forward.

`replies` items are the replies' note ids (newest first, the same set the
REST replies collection serves — remote replies are not enumerated);
`likes` and `shares` items are the actors' canonical actor ids, local
members as `…/@{user}` and remote members as their own actor URL. The
parent must be visible to the reader — a hidden or restricted post answers
`404` like the detail read — and every member passes the same check, so an
anonymous peer sees only public and unlisted content. An unknown handle or
post is `404 not_found`; a malformed cursor is `400 invalid_cursor`;
an instance without a configured URL is `503 instance_not_configured`.

## Remote event calendar

```http
GET /api/v1/remote-posts/{id}/calendar
```

`{id}` is the stored remote object id, URL-encoded as one path segment. When
the row is a live remote `Event`, the answer is `200` with
`Content-Type: text/calendar` and `Content-Disposition: attachment;
filename="event.ics"`: a single VEVENT whose UID is the object id, whose
DTSTART/DTEND are UTC instants or `VALUE=DATE` for all-day events, and whose
STATUS, LOCATION, DESCRIPTION and URL carry only what the peer published —
the export never implies an RSVP or adds a location. LAST-MODIFIED and
DTSTAMP track the last applied `Update`, so a moved start or a cancellation
reaches the download. Public and unlisted events download for guests too;
followers-only, blocked, deleted and non-Event objects all answer the same
`404 not_found` as the detail read, and an unwired export answers `503
calendar_not_configured`.

## Remote thread/context

```http
GET /api/v1/remote-posts/{id}/thread
```

`{id}` is the remote **activity id**, URL-encoded as one path segment, for
 example `https%3A%2F%2Fremote.example%2Factivities%2Fcreate-1`. The target row
must be a live `social_remote_post` from an actor the caller follows and does
not block; otherwise the answer is `404 not_found`, identical to a missing row.

```json
{"thread": {
  "post": {"object_id": "https://remote.example/notes/target",
    "author_id": "https://remote.example/users/bob", "content": "target",
    "content_warning": null, "published_at": "2026-11-11T10:02:00Z",
    "in_reply_to_id": "https://remote.example/notes/parent"},
  "ancestors": [ … ],
  "replies": [ … ]
}}
```

`ancestors` is ordered root first, directly before the target, up to
`thread.max_depth` (default 5). `replies` contains only direct children whose
`in_reply_to_id` is the target object, oldest first, up to
`thread.max_replies` (default 20); it does not walk reply chains. Both arrays
omit nodes whose author the caller blocks. `post` is always the freshly
fetched target; `fetched_at` is cached by the service but not exposed in this
response.

Errors: `401 authentication_required`; `404 not_found` for a missing, deleted,
unfollowed or blocked target; `503 thread_fetch_disabled` when
`social/thread.fetch` is off; `503 thread_not_configured` when no bounded HTTP
client/service is assembled; `502 thread_fetch_failed` when the target itself
cannot be fetched or parsed. Ancestor or reply failures do **not** fail the
request: they are logged with a stable `thread_*` reason and omitted. See
[remote threads](../guides/remote-threads.md).

## Timelines

```http
GET /api/v1/timelines/public?limit=20&before=2026-11-11T10:00:00Z&before_id=post-id
GET /api/v1/timelines/home
GET /api/v1/timelines/direct?limit=20&before=2026-11-11T10:00:00Z&before_id=post-id
POST /api/v1/conversations/{direct_post_id}/read
POST /api/v1/conversations/{direct_post_id}/dismiss
```

```json
{"posts": [ … ], "has_more": false, "next_before": null, "next_before_id": null}
```

Public, tag and followed-tag timeline responses return `posts`, `has_more`,
`next_before` and `next_before_id`. Continue with both `next_before` values; a
page can contain fewer than `limit` visible posts when reader filters hide
entries and still have more results. The cursor advances past scanned hidden
entries without skipping visible posts.

Each of the three timelines accepts `scope=local|federated|all` (default
`local`). `local` lists only this instance's own posts, the historical
behaviour. `federated` lists only remote posts this instance already imported
— reading a timeline never contacts a peer, so the federated-known scope can
only show what federation previously delivered. `all` merges both stores into
one `(published_at, key)`-ordered page; the cursor works across the mixed
page unchanged. Remote rows appear only when their stored audience is
`public` — followers-only, direct, unlisted and never-verified rows never
do — and the reader's blocks, mutes, moderation and domain hides apply to
them exactly like local rows. A `media=` filter excludes remote rows because
they carry no local attachment kind. Every post carries `source` (`local` or
`remote`); a remote row's `id` is its activity id and `next_before_id` may
name either namespace. An unknown `scope` value is a `422 validation_failed`
field error, like an unknown `media` value.

Direct posts also carry `conversation_id`, `unread` and `dismissed`. The
conversation ID is the direct thread root. Marking a visible direct post as
read advances that account's read watermark through the selected message.
Dismissing it hides the thread through the selected message; a newer reply
makes the thread visible again. Both actions return `404 not_found` for a
missing, foreign or non-direct post. Marker state is private to the account.

`limit` defaults to 20 and is clamped to 1–40. `before` is exclusive. Pass
`before_id` with it to break ties between posts published in the same second.
A cursor that is not a canonical timestamp, or an ID without a timestamp, is
`400 invalid_cursor`. `GET
/api/v1/timelines/tag/{tag}` uses the same limit and cursor rules, normalizes
the tag by stripping one leading `#` and lowercasing it, and returns
the normalized tag alongside the same page metadata. `GET
/api/v1/timelines/link?url=…` uses the same limit and cursor rules over the
normalized links stored with each post: the `url` parameter is normalized the
same way (scheme and host lowercased, default ports dropped) and matched
exactly, so two spellings of one page are two links. A missing, malformed or
unknown URL is an empty page, never an error; the response echoes the
normalized URL as `url`. Tags are extracted from post content when
the post is stored; matching is exact, so `#devops` does not match `#devops_extra`.
Only `public` posts appear; unlisted posts are readable by link but never
listed. A tag that is empty or contains anything
other than letters, digits or underscores is `400 invalid_tag`. The public
timeline's `local` scope contains local posts; the home timeline contains
the caller's own local posts,
remote posts and boosts from followed remote actors, and live local posts from
followed local accounts, with `kind`, `object_id`, `object_author_id` and
`boosted_by` on each entry. The private followed-hashtag page is described
below. A blocked followed local account is omitted until
it is unblocked. `direct` posts are not part of the local half. Local posts carry the same
`attachments` array as the single-post response. A remote entry carries the
same local-original/thumbnail shape for successfully imported federated
images, and omits the key when it has none. See
[posts and timelines](../guides/posts-and-timelines.md) and
[media](../guides/media.md#remote-attachments-from-incoming-posts).

### Feed preferences

```http
GET   /api/v1/feed/preferences
PATCH /api/v1/feed/preferences
Content-Type: application/json

{"hide_replies": false, "hide_boosts": true}
```

`GET` answers `{"preference": {"hide_replies": true, "hide_boosts": false,
"thread_sort": "oldest", "reply_mode": "none", "sources": ["local",
"remote"], "languages": [], "updated_at": "…"}}` — the
defaults preserve the historical behaviour and a reader who never saved a row
gets them back. `reply_mode` is the source of truth for reply filtering:
`none` removes replies inside the storage queries (and reports
`hide_replies: true`), `all` shows every reply (`hide_replies: false`), and
`followed` keeps only replies whose author the reader follows on the local,
ActivityPub or AT Protocol graph — applied per entry inside the page-fill
loops so cursors and `has_more` stay consistent. `sources` selects which row
origins a timeline may show: `local` for this instance's posts, `remote` for
stored federated objects (the two protocol families are not distinguishable
on those rows). `languages` is a list of BCP 47 tags matched on the primary
subtag of the language recorded at ingest; an empty list shows every
language, and a row without a recorded language never matches an active
filter. `PATCH` accepts `reply_mode`, either legacy boolean,
`thread_sort`, `sources` or `languages`, keeps every other field at its
current value and answers the stored preference; an unknown mode, source or
language tag is a `422`, and `sources` may not be emptied. Writing
`hide_replies` maps onto the mode (`true` → `none`, `false` → `all`)
so older clients keep working. The values are per-account display choices
persisted in `social_feed_preference`; they are exported and erased with the
rest of the account data. They steer filtering only — visibility, blocks and
content warnings still apply to every entry.

On `GET /api/v1/timelines/home`, `/api/v1/timelines/public`,
`/api/v1/timelines/tag/{tag}`, `/api/v1/timelines/followed_tags` and
`/api/v1/timelines/link` an explicit
`reply_mode` (or legacy `hide_replies`) query parameter wins over the stored
preference; when the parameter is absent the stored value applies, and an
unknown mode is a `422`. The same timelines accept `sources` (a
comma-separated subset of `local,remote`) and `lang` (a comma-separated list
of language tags) query parameters with the same precedence; an unrecognized
value is a `422`. Anonymous readers have no follow graph: `followed`
cannot apply to them and resolves to `all` — the historical anonymous
behaviour. `grouped=1` on the home timeline switches the page to
conversation grouping: verified reply chains collapse into a `conversation`
payload on the newest member (canonical parent context or a neutral
placeholder, participants, at most five member replies plus
`collapsed_count`), and replies are always fetched for that request.

Timeline cursors carry a filter-generation version alongside the post id
(`next_before_id` is `fv1.<tag>.<id>`). A stored-preference or query-filter
change between page requests makes the previous cursor a different
generation, so the reader restarts at the first page instead of silently
mixing two filter sets; unversioned cursors from older clients keep the
historical pass-through behaviour. The Mastodon compatibility surface uses
status-id cursors that cannot carry the version, so there a preference
change applies from the next request without resetting an in-flight
pagination.

### Preferences and reading controls

```http
GET /api/v1/preferences
PUT /api/v1/preferences
Content-Type: application/json

{"default_visibility": "followers", "default_language": "de",
 "default_sensitive": true, "expand_media": "hide_all",
 "hide_ai": true, "hide_counts": false}
```

`GET` answers `{"preference": {"posting": {...}, "reading": {...}}}`. The
`posting` defaults (`default_visibility`, `default_language`,
`default_sensitive`) are `null`/`false` until the reader chooses — a composer
that omits the field then falls back to the historical public, unlabelled
start, and an explicit request value always wins over the stored default.
`PUT` accepts any subset of those fields; an unknown visibility, a malformed
language tag or a non-boolean is a `422`.

The `reading` block reports the media policy in force. `expand_media` is the
effective policy — the reader's `media_choice` when one is stored, the
instance's `reading.media_policy` configuration otherwise — while
`media_choice` echoes the stored choice (`""` for following the instance)
and `media_instance` the configured default. `PUT`'s `expand_media` accepts
`show_all`, `default`, `hide_all` or `""`: the empty string is not a fourth
policy, it puts the account back to following the instance, so a later
administrator change still reaches that reader. Anything else is a `422`.
`hide_ai` and `hide_counts` are the same switches the two routes below
answer.

```http
GET   /api/v1/social/ai-content
PATCH /api/v1/social/ai-content
PATCH /api/v1/social/counts
```

`GET /api/v1/social/ai-content` answers `{"hide": false}` until the reader
turns it on; `PATCH` takes `{"hide": …}` with the boolean spellings
`true`/`false`, `1`/`0`, `on`/`off`, `yes`/`no` and answers the new state —
a missing or unclear value is a `422` and flips nothing. The switch hides
posts that carry a declared AI label; it never inspects content itself.
`GET`/`PATCH /api/v1/social/counts` is the same shape for the
like/boost/follower numbers, hidden by default for every account.

All six routes persist one row per reader in `social_user_preference`
(`UserPreferenceSchema`), exported and erased with the rest of the account
data. `PATCH /api/v1/feed/preferences` additionally accepts `thread_sort`
(`oldest` default, `newest`, `most-likes`, `random`, `hotness` — the last
currently falls back to `oldest`), persisted as the `thread_sort` column of
`social_feed_preference` and applied by `GET /api/v1/posts/{id}/replies`.

### Followed hashtags

```http
GET /api/v1/followed_tags?limit=20&before=2026-11-11T10:00:00Z&before_tag=devops
POST /api/v1/followed_tags
Content-Type: application/json

{"tag": "#DevOps"}

DELETE /api/v1/followed_tags/devops
GET /api/v1/timelines/followed_tags?limit=20&before=2026-11-11T10:00:00Z&before_id=post-id
```

Follows are private to the signed-in account and persist in
`social_followed_hashtag`. `POST` normalizes the tag (one optional leading
`#`, lower case, letters/digits/underscores) and answers `201` for a new row
or `200` for an existing one with its original `created_at`; both carry
`{"tag": "devops", "created_at": "…"}`. `DELETE` is idempotent and answers
`{"tag": "devops"}`. `GET /api/v1/followed_tags` returns the caller's tags
newest first in `{"tags": [{"tag": "…", "created_at": "…"}]}`; `limit`
defaults to 20 and is clamped to 1–40, `before` is the exclusive `created_at`
and `before_tag` breaks an equal-timestamp tie. An account may follow at most
100 tags; the next new follow is `400 followed_tag_limit`.

`GET /api/v1/timelines/followed_tags` returns the tags and page metadata
alongside every `public` post
carrying any followed tag. It uses the same `limit` (1–40) and exclusive
`before` timestamp cursor as the public tag timeline, and a post carrying two
followed tags appears once. Followers-only, direct and deleted posts never
appear. With no followed tags the page is empty rather than an error. A
malformed `before` is `400 invalid_cursor`; a malformed tag or `before_tag` is
`400 invalid_tag`.

### Domain hides

```http
GET /api/v1/domain_hides?limit=50&before=2026-11-11T10:00:00Z&before_domain=bad.example
POST /api/v1/domain_hides
Content-Type: application/json

{"domain": "https://Bad.Example./"}

DELETE /api/v1/domain_hides/bad.example
```

A domain hide is a private per-reader rule persisted in `social_domain_hide`:
content authored on the domain disappears from the owner's home timeline,
including as the author of a boosted post. It is not an instance moderation
block — federation, other readers and public surfaces are unaffected, and
subdomains are not implied (`bad.example` does not hide `sub.bad.example`).
`POST` normalizes the input (bare host or URL, lower case, no port or
trailing dot) and answers `201` for a new row or `200` for an existing one;
a malformed domain is `422 validation_failed`. `DELETE` is idempotent and
answers `{"removed": true|false}`. `GET` returns the caller's hides newest
first in `{"hides": [{"domain": "…", "created_at": "…"}]}`; `limit`
defaults to 50 and is clamped to 1–200, `before` is the exclusive
`created_at` and `before_domain` breaks an equal-timestamp tie.

## Followers

```http
POST /api/v1/followers
Content-Type: application/json

{"actor": "https://remote.example/users/bob",
 "inbox": "https://remote.example/users/bob/inbox",
 "shared_inbox": "https://remote.example/inbox/shared"}
```

`shared_inbox` is optional and may be omitted or `null`; when present it must
be an absolute http(s) URL of at most 512 characters. It is stored for batched
delivery but is not echoed in the response. `201` with
`Location: /api/v1/followers/{id}` when the follower is new, `200` when the
actor was already a follower and only the individual or shared inbox changed:

```json
{"follower": {"id": "…", "actor": "https://remote.example/users/bob",
  "inbox": "https://remote.example/users/bob/inbox",
  "followed_at": "2026-11-11T10:00:00Z"}}
```

```http
GET /api/v1/followers?limit=20&before=2026-11-11T10:00:00Z
```

```json
{"followers": [ … ], "total": 1}
```

```http
DELETE /api/v1/followers/{id}
```

`204`, or `404` when the follower does not exist **or belongs to another
account** — the answer must not reveal the difference.

## Following

```http
POST /api/v1/following
Content-Type: application/json

{"actor": "https://remote.example/users/bob",
 "inbox": "https://remote.example/users/bob/inbox"}
```

`201` with `Location: /api/v1/following/{id}` when the outgoing edge is new,
`200` when the actor was already followed or still pending:

```json
{"following": {"id": "…", "actor": "https://remote.example/users/bob",
  "inbox": "https://remote.example/users/bob/inbox",
  "followed_at": "2026-11-11T10:00:00Z", "state": "pending",
  "delivery": {"state": "waiting", "attempts": 0, "last_error": null,
    "updated_at": "2026-11-11T10:00:00Z"},
  "retryable": false}}
```

`delivery` reports the transport side of the edge separately from the
relationship `state`: `waiting`/`sending`/`failing` while the queue still
owns the Follow, `delivered` once the inbox accepted it (the edge then only
awaits the peer's decision), and `abandoned` when the bounded retries ran
out. `last_error` carries the queue's sanitized reason, never a response
body. `retryable` is true only while the edge is pending and its delivery
was abandoned or never recorded.

The endpoint stores a `pending` edge and queues a `federation.follow` job. The
worker delivers the signed ActivityPub `Follow`; a failed delivery stays
queued and is retried, and a repeated `POST` queues nothing. A signed
`Accept`/`Reject` from the target actor moves the row to `accepted`/`rejected`;
the public following collection and home timeline read accepted rows only.

```http
DELETE /api/v1/following/{id}
```

`204` after the edge was removed and the `Undo` of the embedded `Follow` was
queued. The worker retries a failed `Undo`; the edge stays gone, and an
`Accept`/`Reject` arriving later is a no-op. An id of another account is `404
not_found`; a write without an HTTP client or signing key is `503
federation_not_configured`. See the
[following collection guide](../guides/following-collection.md).

```http
POST /api/v1/following/{id}/retry
```

`200` with the edge after its abandoned delivery was queued again. The
retried job carries the identical activity id, so a Follow that reached the
peer despite the recorded failure is deduplicated there, and a late
`Accept`/`Reject` still matches. `409 follow_not_retryable` while the edge
is decided or its delivery is still live, `404 not_found` for an id of
another account.

## Blocks

```http
POST /api/v1/blocks
Content-Type: application/json

{"actor": "https://remote.example/users/bob"}
```

`201` with `Location: /api/v1/blocks/{id}` when the actor is newly blocked,
`200` with the existing block when the caller already blocked it:

```json
{"block": {"id": "…", "actor": "https://remote.example/users/bob",
  "blocked_at": "2026-11-11T10:00:00Z"}}
```

```http
GET /api/v1/blocks?limit=20&before=2026-11-11T10:00:00Z
```

```json
{"blocks": [ … ], "total": 1}
```

`limit` defaults to 20 and is clamped to 1–100. `before` is exclusive; a value
that is not a canonical timestamp is `400 invalid_cursor`. A block hides the
actor's remote posts and boosts, and a followed local actor's local posts,
from this caller's home timeline only; it does not remove the shared remote
rows, the local follow edge or another account's view. Delete it with
`DELETE /api/v1/blocks/{id}` (`204`, or `404` when it is not the caller's).
See [blocks](../guides/blocks.md).

## Local accounts

```http
GET /api/v1/accounts/{id}
```

A public local profile. When the request carries an authenticated local user,
`relationship` is that viewer's relationship; an anonymous request gets
`null` rather than a guessed viewer.

```json
{"account": {
  "id": "alice",
  "handle": "alice",
  "display_name": "alice",
  "url": "https://social.example/@alice",
  "followers_count": 3,
  "following_count": 5,
  "relationship": {
    "following": false,
    "followed_by": true,
    "blocking": false,
    "muting": false
  }
}}
```

An unknown, empty or non-local id is `404 not_found`. A host that did not
supply a `LocalActorDirectory` answers `503 accounts_not_configured`.
`display_name` is the local handle in this slice because profile detail fields
remain host-owned; a host may render its own profile header around the shared
component.

```http
POST /api/v1/accounts/{id}/follow
DELETE /api/v1/accounts/{id}/follow
```

Both return the resulting relationship and are idempotent: repeating a follow
creates no second edge, and unfollowing an absent edge is a successful no-op.

```json
{"relationship": {"following": true, "followed_by": false,
  "blocking": false, "muting": false}}
```

A self-follow is `422 validation_failed` with an `id` field; an unknown target
is `404`; a write without a local directory is `503`; an anonymous write is
`401`. Local follows stay in the existing follower graph and are not delivered
to a remote inbox. See [federation](../guides/federation.md).

## Notifications

```http
GET /api/v1/notifications?limit=20&before=notification-…
```

One page of the caller's unread local events, newest first, plus the current
unread count.

```json
{"notifications": [{
  "id": "notification-…",
  "type": "mention",
  "actor_id": "alice",
  "post_id": "post-…",
  "created_at": "2026-11-13T10:00:00Z",
  "read": false
}], "unread_count": 1}
```

`type` is `favourite`, `follow`, `mention` or `reblog`. `actor_id` is a local
account id or, for a remote follower, its actor URL. `post_id` is `null` for a
follow and the reply/post id for the other types. `limit` defaults to 20 and is
clamped to 1–40. `before` is a notification id owned by the caller; an unknown
or foreign id is `422 validation_failed` with a `before` field, so the cursor
cannot probe another account's events. An unavailable notification table is
`503 notifications_unavailable`.

```http
GET /api/v1/notifications/unread_count
```

```json
{"count": 3}
```

```http
POST /api/v1/notifications/{id}/dismiss
POST /api/v1/notifications/clear
```

Dismiss marks one notification read and answers `{"dismissed": true}`. It is
idempotent for the caller's own already-read row; a missing or foreign id is
`404 not_found`. Clear marks every unread notification of the caller read and
answers `{"cleared": 3}`; repeating it returns `0`. Read rows stay stored and
become eligible for the cleanup job after the configured retention;
`GET /api/v1/notifications` returns unread visible rows only. The core records a local
follow, favourite, mention/reply and reblog; recording is best-effort and never
fails the primary interaction.

## Notification policy and requests

```http
GET|PATCH /api/v1/notifications/policy

{
  "actions": {
    "mutual": "allow", "following": "allow", "follower": "allow",
    "new": "hold", "stranger": "hold"
  },
  "new_account_days": 7
}
```

The five categories are `mutual`, `following`, `follower`, `new` and
`stranger`. An action is `allow`, `hold` or `drop`. The core's protective
default holds `new` and `stranger`; existing installations keep the permissive
all-allow policy unless a host opts into the protective default. A patch changes
only the categories it names, and existing stored events keep the status they
were recorded with. `new_account_days` accepts 0–3650. An invalid category or
action is `422 validation_failed`.

```http
GET  /api/v1/notifications/requests
POST /api/v1/notifications/requests/{id}/accept
POST /api/v1/notifications/requests/{id}/dismiss
DELETE /api/v1/notifications/requests/{id}
```

A `hold` stores the event as `held`, creates one sender request and leaves it out
of the notification list and unread count. Accepting releases every held event
from that sender as visible without re-invoking the downstream event sink;
dismissing keeps the events for audit and drops them from the visible list;
revoking removes the sender decision so the category policy applies again. These
transitions never change the follow, favourite, boost or post that caused the
event. Request ids are scoped to the caller, so a foreign id is `404`.

```http
GET    /api/v1/conversations/{id}/mute
POST   /api/v1/conversations/{id}/mute
DELETE /api/v1/conversations/{id}/mute
```

The GET reports whether the signed-in account muted the resolved thread root;
it never reveals another account's mute.

A conversation mute is keyed by the resolved thread root, local or remote. It
suppresses alerts for that thread only; the posts stay visible. An unknown root
is stored against the submitted id rather than guessed into another thread. A
missing mute on delete is a successful no-op. The notification list and unread
count apply the visible status before pagination, filters and Mastodon
notification projections; held and dropped rows stay available to the policy
audit and cleanup.

## Conversations

```http
GET    /api/v1/conversations?limit=20&before=…&before_id=…
GET    /api/v1/conversations/unread_count
POST   /api/v1/conversations/read_all
GET    /api/v1/conversations/{id}?limit=20&before=…&before_id=…
DELETE /api/v1/conversations/{id}
POST   /api/v1/conversations/{id}/read
POST   /api/v1/conversations/{id}/dismiss
```

A conversation is the thread of direct posts rooted at one post; its id is the
root id and stays stable across replies. The list returns the signed-in
account's threads, newest message first, each with `id`, `unread`, `muted`,
the sorted `participants` (thread authors and explicit recipients, never
anyone only mentioned in public text), `e2ee` (always `false`: direct
messages are not end-to-end encrypted on this surface), `last_message` and
`last_message_at`. Dismissed threads are excluded until a newer message
arrives. Paging continues with `next_before`/`next_before_id`, the newest
message of the last returned thread; `before`/`before_id` page backwards the
same way.

`GET /api/v1/conversations/{id}` accepts the root id or any message id of the
thread and returns `conversation`, a newest-first page of `messages`, and the
same `has_more`/`next_*` cursor fields. A missing, foreign or non-direct id is
`404 not_found`. `unread_count` returns `{count}` capped at 99;
`read_all` returns `{count}` of threads marked read. `DELETE` removes the
thread from the account's list only — it answers `{conversation_id,
dismissed: true}` and no message is deleted, so a later reply restores the
thread. These are local dismiss semantics, distinct from deleting a post.

## Search and trends

```http
GET /api/v1/search?q=hello&type=statuses&limit=20&cursor=…
GET /api/v1/trends?limit=20&window=604800
GET /api/v1/trends/links?limit=20&offset=0&window=604800
GET /api/v1/trends/federated?kind=hashtags&limit=20&offset=0&window=604800&lang=en&q=fediverse
```

Search reads the bounded discovery index, never the post or actor tables.
`type` is `accounts`, `statuses` or `hashtags`; an omitted type returns accounts
and statuses together. Only public records are indexed. A handle query may make
one WebFinger and one actor request through the SSRF-guarded federation
fetcher; the remote profile is then cached in the index. A remote failure is
reported as `partial: true` with a stable `remote_error`, while local and
cached results stay available. The opaque cursor is bound to the query and
rejected with `400 invalid_cursor` when it is stale or belongs to another
query.

`trends` aggregates `social_search_trend` rows over `window` seconds, capped at
30 days, and returns `{hashtag, count}` entries. It never scans post content.
`trends/links` reads the `social_post_link` index instead: links most attached
to live public posts in the same bounded window, each counted once per post,
returned as `{window_seconds, links: [{url, shares}]}`. Hosts the moderation
policy disallows are dropped from the list. `offset` pages the ranking.
The Mastodon `GET /api/v1/search?type=hashtags` projection uses the same
records; its `history` array stays empty because the core does not claim
per-day account counts it does not store.

`trends/federated` ranks hashtags, links or accounts over a bounded scan of
live public posts — local posts and stored remote posts together — instead of
the discovery index. `kind` is `hashtags` (default), `links` or `accounts`;
`window` is capped at 30 days like `trends`. Only public, undeleted,
unsensitised posts contribute: content-warning posts are excluded and counted,
unlisted/followers-only remote audiences fail closed, boosts never count as
posts, and remote objects are deduplicated by object id. Scores weight each
author domain by its distinct actors (capped per domain) so a spam burst from
one account or domain cannot dominate. The response reports its scope —
`{kind, window_seconds, generated_at, scope: {sources, local_posts_scanned,
remote_posts_scanned, scan_limit_per_source, truncated, content_warnings_excluded,
weighting}, sample: {posts, sufficient}, trends: [...]}` — so callers can see
when the sample is thin; `sample.sufficient` requires at least 10 posts.
Viewer blocks, mutes, hidden domains and the moderation policy hide actors and
domains; `lang` filters by BCP 47 primary subtag and `q` narrows entries by
substring. Deleted and restricted content disappears on the next read because
live tables are scanned, not a cache. Ranking weights and refresh scheduling
are host-side concerns; the core performs no synchronous network fan-out.

## Directory and suggestions

```http
GET    /api/v1/directory?limit=40&offset=0
GET    /api/v1/suggestions?limit=40
DELETE /api/v1/suggestions/{id}
```

The directory lists local accounts that opted in to discovery, in the order
the host's `DiscoverableAccountSource` ranks them, as `{accounts, total}`.
It is public and fails closed to an empty page when the host has no local
actor directory. `suggestions` is the same pool filtered per reader: the
reader, their follows, blocks, mutes and dismissed targets are removed, and
each entry is `{account, reason}` where `reason` is the host-provided
explanation or null. `DELETE` stores the dismissal permanently for the
reader — it is idempotent and answers `{dismissed: true}` whether or not
the account was ever suggested. Dismissals live in
`social_suggestion_dismissal`, are covered by account export and erasure,
and suppress only that reader's suggestions, never the directory.

## For You recommendations

```http
GET    /api/v1/recommendations?limit=20&cursor=…
GET    /api/v1/recommendations/preferences
PATCH  /api/v1/recommendations/preferences
POST   /api/v1/recommendations/feedback
POST   /api/v1/recommendations/signals
GET    /api/v1/recommendations/export
DELETE /api/v1/recommendations/data
```

Every route is authenticated and private (`Cache-Control: private, no-store`).
With `social.recommendations.enabled` off they answer `503
recommendations_disabled`; the chronological home, public and hashtag
timelines are unaffected. The feed candidate pool is bounded; it reads only
public local posts and cached remote posts and never makes a network request.
Blocks, mutes, instance moderation, content warnings and the reader's language
selection are applied before ranking and again to a cached page. The response
contains `items` with `candidate`, `score`, `reasons` and `algorithm_version`,
plus `next_cursor`, `snapshot_id`, `expires_at` and `underfilled`. Reasons use
a bounded vocabulary: `interest:<tag>`, `fresh`, `engagement`,
`signal:<kind>`, `feedback:<kind>`, `language:<tag>` or `language:unknown`,
`recency`, and `diversity:author|domain|protocol|topic` when the diversity
pass held the item back. Cursors are
opaque and bound to a 300-second snapshot; an expired or malformed cursor is
`400 invalid_cursor` rather than a restarted feed.

`PATCH preferences` accepts `enabled`, `behavioral_consent`, `interests` and
`languages`. Behavioral signals default off: without consent `POST signals`
answers `403 recommendation_consent_required`; `GET export` and `DELETE data`
only ever address the authenticated reader's own rows.

## Stories

```http
GET    /api/v1/stories?limit=20
POST   /api/v1/stories
GET    /api/v1/stories/{id}
DELETE /api/v1/stories/{id}
GET    /api/v1/stories/{id}/media
POST   /api/v1/stories/{id}/views
GET    /api/v1/stories/{id}/viewers
POST   /api/v1/stories/{id}/reactions
GET    /api/v1/stories/{id}/reactions
POST   /api/v1/stories/{id}/replies
GET    /api/v1/stories/{id}/replies
```

Stories are always followers-only and short-lived; they are not posts and never
appear in a post timeline or the outbox. Every route is authenticated and
answers `Cache-Control: private, no-store`. With `social.stories.enabled` off
they answer `503 stories_disabled`.

A story has exactly one image or video attachment and a default 24-hour TTL
(`social.stories.ttl_hours`, clamped to 1-24). The owner, or a local reader with
an accepted follow, may read it; anyone else gets the same `404` as for an
unknown id. `GET media` performs the same check before reading one byte. Views
are one row per viewer, reactions and replies are private receipts and are
never federated as posts; only the owner may read `viewers`.

Delivery uses ActivityPub `Add` with an embedded `Story` object addressed to
the owner's followers, and withdrawal uses `Delete` with a `Tombstone`. Inbound
`Add` is accepted only from an actor a local account follows and is rejected if
its audience includes `#Public`; `Delete` is matched by object id. Expired rows
are soft-deleted by the idempotent `story.expire` worker job and local media is
removed when no post links it.

## Federation deliveries

```http
GET /api/v1/federation/deliveries?state=waiting&limit=50
```

`200` with `{"deliveries": […]}`: the signed-in account's recorded outbound
interaction deliveries — Likes, EmojiReacts, Announces and their Undos —
most recently touched first. Each entry carries the job `id` (the same id
`POST /api/v1/federation/deliveries/{id}/retry` takes), the activity `type`,
`state`, `attempts`, the sanitized `error`, the remote `host`, the `actor`
and `object` URLs, the stable `activity` id and `created`/`updated`
timestamps. The state comes from `social_interaction_delivery`, which the
worker's lifecycle observer advances, so a completed delivery still lists
and a dead letter stays visible until the seven-day retention prunes it.
Only the caller's own rows are listed; `state` accepts one of `waiting`,
`sending`, `failing`, `delivered`, `abandoned`, `dropped` (`422` otherwise)
and `limit` defaults to 50, capped at 200. Payloads, inbox URLs and
signatures are never part of the response.

```http
POST /api/v1/federation/deliveries/{id}/retry
```

`200` revives one dead-lettered delivery job: the same job row returns to
the queue with a fresh attempt budget, so its delivery record and stable
activity id survive and the peer deduplicates a re-send. `404` for an
unknown id, another account's delivery or a non-delivery job; `409
delivery_not_retryable` when the owner may not retry it — a follow edge
that already left pending, for example. See
[jobs and delivery](../guides/jobs-and-delivery.md).

## Inbox

```http
POST /inbox
Signature: keyId="…",algorithm="rsa-sha256",headers="(request-target) host date digest",signature="…"

{"id":"https://remote.example/activities/follow-1","type":"Follow",
 "actor":"https://remote.example/users/bob","object":"https://social.example/@alice"}
```

`202 {"status": "accepted"}`. The signature is the authentication. Supported
activities and every refusal are listed in
[inbox activities](inbox-activities.md). `503 inbox_not_configured` means the
host did not provide an actor resolver, an HTTP client and a signing key.

## Shared inbox

```http
POST /inbox/shared
Signature: keyId="…",algorithm="rsa-sha256",headers="(request-target) host date digest",signature="…"

{"id":"https://remote.example/activities/create-1","type":"Create",
 "actor":"https://remote.example/users/bob","object":{"id":"…","content":"…"}}
```

`202 {"status": "accepted"}`. The route applies exactly the same signature,
actor, policy, replay and ownership checks as `POST /inbox`; it exists so a
peer can address one endpoint for every local actor. The signature must cover
`/inbox/shared` as its `(request-target)`. A signed `Follow` delivered here
still stores the remote actor's advertised shared inbox and answers on its
individual inbox. See [shared inboxes](../guides/shared-inboxes.md).

## Actor document

```http
GET /@alice
Accept: application/activity+json
```

`200` with the ActivityStreams document, `Content-Type:
application/activity+json; charset=utf-8`. Every field is described in
[the actor document reference](actor-document.md). An unknown handle is
`404 actor_not_found`; an instance without a key or a local directory is
`503 actor_not_configured`.

## Followers collection

```http
GET /@alice/followers
GET /@alice/followers?page=1&limit=20
```

The root is an `OrderedCollection` with `totalItems` and `first`; `page=1`
returns an `OrderedCollectionPage` with `partOf`, `orderedItems` and
`next`/`prev` where applicable. It reflects accepted Follows and Undos
immediately; see the
[followers collection guide](../guides/followers-collection.md).

## Following collection

```http
GET /@alice/following
```

`200` with a paged `OrderedCollection` whose `id` is exactly the `following`
URL of the actor document. Add `?page=1` for an `OrderedCollectionPage`. It
reads the outgoing follow repository; `POST` and `DELETE /api/v1/following`
write it, while `POST /api/v1/followers` and inbound Follows do not change it.
See the [following collection guide](../guides/following-collection.md). An
unknown handle is `404 actor_not_found`; an instance without a key or
directory is `503 actor_not_configured`.

## Outbox

```http
GET /@alice/outbox
```

`200` with a paged `OrderedCollection` whose `id` is exactly the `outbox` URL
of the [actor document](actor-document.md). Add `?page=1` for an
`OrderedCollectionPage`; items are the same `Create` activities outbound
delivery sends, newest first, and only `public` posts appear: unlisted stays
out of the enumerable collection. See
the [outbox guide](../guides/outbox.md). An unknown handle is `404
actor_not_found`; an instance without a key or a local directory is `503
actor_not_configured`.

## WebFinger

```http
GET /.well-known/webfinger?resource=acct:alice@social.example
Accept: application/jrd+json
```

`200` with the JRD, `Content-Type: application/jrd+json; charset=utf-8`. Its
single `self` link points at the URL the actor document is really served
under. See [WebFinger](../guides/webfinger.md). A missing or malformed
`resource` is `400 invalid_resource`; a foreign host or unknown handle is
`404 actor_not_found`; an instance without a key or directory is
`503 actor_not_configured`.

## Boost and unboost a post

```http
POST /api/v1/posts/{id}/boost
Authorization: Bearer …
```

Shares a visible public or unlisted post. `201` returns
`{"boost": {"id", "user_id", "post_id", "created_at"}}`; repeating the call
returns the existing boost with `200`. A followers-only or direct post is `422
validation_failed`, and a post the caller cannot see is `404 not_found`. The
local row is written before one `Announce` per follower inbox is queued, so a
queue outage does not undo the share; a `reblog` notification is recorded for
the author unless the booster is the author. `DELETE` removes only the caller's
boost, queues `Undo(Announce)`, and answers `204` even when no boost existed.

## Mastodon-compatible API

The forty-three routes above are additive and disabled by default. Their paths use
`social/mastodon.prefix` (default `/api/mastodon/v1`); the table shows the
default. With `social/mastodon.api` off, every one answers `404
mastodon_api_disabled` before auth and scope checks. They never shadow
`/api/v1`. See [the compatibility guide](../guides/mastodon-api.md).

```http
GET /api/mastodon/v1/instance
GET /api/mastodon/v1/timelines/public?limit=20&max_id=…
GET /api/mastodon/v1/statuses/{id}
GET /api/mastodon/v1/statuses/{id}/context
GET /api/mastodon/v1/polls/poll-{postId}
POST /api/mastodon/v1/polls/poll-{postId}/votes
Content-Type: application/x-www-form-urlencoded

choices[]=0
POST /api/mastodon/v1/statuses/{id}/favourite
POST /api/mastodon/v1/statuses/{id}/unfavourite
POST /api/mastodon/v1/statuses/{id}/bookmark
POST /api/mastodon/v1/statuses/{id}/unbookmark
GET /api/mastodon/v1/bookmarks?limit=20&max_id=…
POST /api/mastodon/v1/statuses/{id}/reblog
POST /api/mastodon/v1/statuses/{id}/unreblog
GET /api/mastodon/v1/accounts/relationships?id[]=bob&id[]=carol
POST /api/mastodon/v1/accounts/bob/follow
POST /api/mastodon/v1/accounts/bob/unfollow
POST /api/mastodon/v1/accounts/bob/mute
Content-Type: application/x-www-form-urlencoded

notifications=1&duration=86400
POST /api/mastodon/v1/accounts/bob/unmute
GET /api/mastodon/v1/mutes?limit=40&max_id=bob
GET /api/mastodon/v1/lists
POST /api/mastodon/v1/lists
Content-Type: application/x-www-form-urlencoded

title=Close%20friends&replies_policy=list&exclusive=true
GET /api/mastodon/v1/lists/list-abc
PUT /api/mastodon/v1/lists/list-abc
Content-Type: application/x-www-form-urlencoded

title=Family&replies_policy=none&exclusive=false
DELETE /api/mastodon/v1/lists/list-abc
GET /api/mastodon/v1/lists/list-abc/accounts?limit=40&max_id=carol
POST /api/mastodon/v1/lists/list-abc/accounts
Content-Type: application/x-www-form-urlencoded

account_ids[]=bob&account_ids[]=carol
DELETE /api/mastodon/v1/lists/list-abc/accounts
Content-Type: application/x-www-form-urlencoded

account_ids[]=bob
GET /api/mastodon/v1/timelines/list/list-abc?limit=20&max_id=status-id
GET /api/mastodon/v1/accounts/bob/statuses?limit=20
GET /api/mastodon/v1/accounts/bob
GET /api/mastodon/v1/accounts/bob/followers
GET /api/mastodon/v1/accounts/bob/following
GET /api/mastodon/v1/search?q=hello&type=statuses
GET /api/mastodon/v1/notifications?limit=20&types[]=favourite
GET /api/mastodon/v1/notifications/unread_count?limit=100
POST /api/mastodon/v1/notifications/{id}/dismiss
POST /api/mastodon/v1/notifications/clear
POST /api/mastodon/v1/statuses
Idempotency-Key: client-key-1
Content-Type: application/json

{"status": "hello", "visibility": "public",
 "poll": {"options": ["Yes", "No"], "expires_in": 3600}}
```

A status response is the usual Mastodon shape (`id`, `content`,
`spoiler_text`, `sensitive`, `visibility`, `account`, `media_attachments`,
`poll`, `favourites_count`, `favourited`, …). `poll` is `null` without one;
otherwise it carries two to four options, a clock-derived `expired` flag and
the stored vote counts; `voted`/`own_votes` are viewer-specific. `private` maps to
followers-only; `direct` uses `recipient_ids` or `@local-id` mentions, and
`in_reply_to_id` names the local parent. The write goes through `PostService`,
so validation, ownership, soft deletion and delivery are identical to
`/api/v1/posts`. A valid `poll` is
written in the same transaction as its post; invalid options or expiry are
`422 validation_failed` and leave no status. `Idempotency-Key` makes a retry
return the same status, including its poll, instead of inserting a duplicate;
a retry whose payload differs from the stored status is `409
idempotency_conflict`.

The poll routes also accept an imported ActivityPub Question URL as `{id}`
(URL-encoded into one path segment). Remote Questions can be read and voted
only by an account with an accepted follow of the author because their stored
rows do not retain audience metadata. Votes are delivered as signed
`Create(Note)` activities through the federation queue; the Mastodon route does
not fetch Questions itself.

`POST /api/mastodon/v1/statuses/{id}/favourite` and
`POST /api/mastodon/v1/statuses/{id}/unfavourite` require
`write:favourites`. They write only the caller's row in `social_favourite` and
return the projected status; a repeat favourite and an absent unfavourite are
both idempotent. The public count is visible to every reader, while
`favourited` is true only for the authenticated viewer. Missing, deleted or
invisible statuses answer `404 not_found`; an assembly without a
`FavouriteRepository` answers `503 favourites_not_configured`.

`POST /api/mastodon/v1/statuses/{id}/bookmark` and
`POST /api/mastodon/v1/statuses/{id}/unbookmark` require `write:bookmarks` and
write only the caller's row in `social_bookmark`. A bookmark is private: it
has no public count and creates no notification. `GET /api/mastodon/v1/bookmarks`
requires `read:bookmarks` and returns the caller's statuses newest-first with
`limit` (1–40), `max_id`, `since_id`/`min_id` and a `Link` header. The cursor
must be one of the caller's bookmarked status ids; an unknown or foreign id is
`404 not_found`, and combining `max_id` with a newer cursor is `422
validation_failed`. Deleted or newly invisible statuses are omitted. Repeating
a bookmark, or unbookmarking an absent one, is idempotent. An assembly without
`BookmarkRepository` answers `503 bookmarks_not_configured`.

`POST /api/mastodon/v1/accounts/{id}/mute` stores one private mute for a local
account id or remote actor URL and returns the relationship with
`muting: true`. `notifications` defaults to false and additionally filters the
target's notification events; `duration` is a positive seconds value, with
absent/`0` meaning indefinite. Both writes require `write:mutes` and are
idempotent through the `(user_id, actor_id)` key in `social_mute`; a self-mute
is `422` and an unknown bare target is `404`. `GET
/api/mastodon/v1/mutes` requires `read:mutes` and lists active mutes
newest-first with `limit` (1–80), `max_id`, `since_id`/`min_id` and a `Link`;
the cursor is an account id owned by the caller. Active mutes hide the target
from the home timeline and, with `notifications`, from the notification list
and unread count. Expired rows are ignored on read. An assembly without a
`MuteService` answers `503 mutes_not_configured`.

`GET /api/mastodon/v1/lists` returns the caller's private lists newest-first;
`POST` creates one with a required `title` (trimmed, 255 characters),
`replies_policy` (`followed` by default, `list` or `none`) and `exclusive`
(`false` by default). `GET`/`PUT`/`DELETE /lists/{id}` read, partially update
and delete an owned list; an id owned by another account is `404 not_found`.
Membership is written through `POST`/`DELETE /lists/{id}/accounts` with one to
100 `account_ids[]` values: local account ids, followed ActivityPub actor URLs
or followed AT Protocol DIDs. Adding an id the owner cannot place — an unknown
local account, an unfollowed remote actor — refuses the whole write with
`404`, while removal needs no follow; repeats are idempotent.
`GET /lists/{id}/accounts` pages 1–80 members with ownership-checked
`max_id`/`since_id`/`min_id` and the usual `Link`.
`GET /timelines/list/{list_id}` merges member posts and boosts — local and,
while the follow edge is accepted or active, remote — with visibility, block
and mute filtering. Its `replies_policy`
controls replies: `none` omits them, `list` keeps replies to members and
`followed` keeps replies to followed accounts or the viewer. An exclusive
list hides its members from the local-follow home timeline. An assembly
without `AccountListRepository` answers `503 lists_not_configured`.

`POST /api/mastodon/v1/statuses/{id}/reblog` returns the Mastodon reblog
wrapper: the outer status carries the boost id, time and booster account, and
the original status is nested under `reblog`. Repeating it returns the same
wrapper; `unreblog` removes only the caller's row. Both require
`write:statuses`, and only public/unlisted posts can be boosted. The same rows
provide `reblogs_count` and `reblogged`; `GET /statuses/{id}` accepts the boost
id as well. `GET /statuses/{id}/context` returns visible `ancestors` and
`descendants`, walking only rows the viewer may read. A reply or direct
recipient records a `mention` notification and a boost records a `reblog`
notification. `social_boost` from `BoostSchema` is the only new table; a host
without it must not expose these routes.

To upload an image first, send the same multipart envelope as
`/api/v1/media`:

```http
POST /api/mastodon/v1/media
Authorization: Bearer …
Content-Type: multipart/form-data; boundary=…

file=@cat.png;type=image/png
description=A cat on a keyboard
```

`200` with the Mastodon attachment shape (`id`, `type`, `url`, `preview_url`,
`meta`, `description`, …). JPEG, PNG and WebP are accepted up to 5 MiB and 40
megapixels; the `id` can then be used in `media_ids`. `focus` is ignored. An
optional `Idempotency-Key` makes a retry return the same attachment without a
second row or blob. Errors: `400 invalid_multipart`, `413 payload_too_large`,
`422 validation_failed` with `error.fields`, `503 media_not_configured` and
`503 media_storage_unavailable`; a rejected upload leaves no row or blob.

The metadata and lifecycle endpoints stay on the same attachment row and
blobs:

```http
PUT /api/mastodon/v1/media/{id}
Authorization: Bearer …
Content-Type: application/x-www-form-urlencoded

description=A cat on a keyboard&focus=0.0,0.0

DELETE /api/mastodon/v1/media/{id}
Authorization: Bearer …
```

`PUT` accepts JSON, form or multipart and returns `200` with the updated
attachment; an omitted `description` leaves the value unchanged and an empty
one clears it. `file` and `thumbnail` are refused with `422
unsupported_parameter`. Only an owned, unattached attachment can be changed or
deleted; a missing/foreign/attached id is `404 not_found` for `PUT`, while
`DELETE` answers `200 {}` for success and `422 validation_failed` when a status
still references the media. `DELETE` removes the row and both blobs. Both
routes require `write:media` and declare a `30/900` rate limit; no new table or
migration is involved.

`GET /api/mastodon/v1/notifications` returns the signed-in account's unread
local favourite, follow, mention and reblog events, newest first. The `account`
is the local actor id or, for a remote follower, the actor URL projected with a
minimal profile. A favourite, mention and reblog notification carries the
status; a follow notification and a favourite whose post no longer exists omit
`status`. Every returned row
has `"unread": true`. Repeat events use a deterministic id and cannot
duplicate. `types[]`/`exclude_types[]` filter known local types before the
page limit. Pagination accepts `limit` (1–40), `max_id`, `since_id` and
`min_id`; a cursor must belong to the caller. A non-empty page carries a
`Link` with `rel="next"`. `max_id` cannot be combined with
`since_id`/`min_id`, and an unknown cursor is `404 not_found`.

`POST /api/mastodon/v1/notifications/{id}/dismiss` sets `read_at` on one owned
notification and answers `200 {}`. It is idempotent for the caller's own id;
a missing or foreign id is `404 not_found`. `POST
/api/mastodon/v1/notifications/clear` sets `read_at` on every unread row of
the caller and answers `200 {}`; repeating it is also `200 {}`. New events
recorded after a clear are unread. `GET
/api/mastodon/v1/notifications/unread_count` returns `{"count": n}` with a
default cap of 100 and `limit` accepted up to 1000; the list filters,
including `account_id`, apply. The notification routes use the durable
`read_at` column and unread index on `social_notification`; no second table
is needed.
The routes declare scopes in the manifest and OpenAPI (`x-required-scopes`);
the host maps tokens to `Request::$scopes` and enforces the declared rate
limits. Errors: `404 mastodon_api_disabled`, `403 insufficient_scope`, `422
validation_failed`, `422 unsupported_parameter`, `404 not_found`, `503
favourites_not_configured`, `503 bookmarks_not_configured`, `503
mutes_not_configured`, `503 notifications_not_configured`, `503
notifications_unavailable` (missing or unreadable notification table, or a
table without `read_at`).

## Account export and erasure

```http
GET /api/v1/account/export
DELETE /api/v1/account/data
GET /api/v1/account/deletion
```

The export returns one deterministic JSON document for the signed-in local
account. `format` is `alohasocial-account-archive` and `version` is `1`.
`data` is keyed by the existing table names; every row is the row stored by
the repositories, including post revisions, poll rows, interactions, stories,
follows (including AT Protocol graph follows), lists, notifications,
moderation rows, media metadata, recommendations, and the AT Protocol
publication and PDS tables. `blobs` maps every attachment
and PDS object path to its base64 bytes; `missing_blobs` names metadata whose
object was already absent. There is no generated timestamp or random id, so
the same rows and bytes produce the same JSON. Sealed PDS private keys are
omitted: the key row keeps its public metadata, not the server-side seed.

`not_attributable` names tables this repository stores without a reliable
owner column, with the reason. Those rows cannot be exported or deleted by a
single account id; they must not be presented as an empty success. The
read and write of the account's own rows are in the existing SQL tables; there
is no archive table or second persistence.

`DELETE /api/v1/account/data` first writes a durable `frozen` row to
`social_account_deletion`, then cancels queued and reserved jobs whose
`subject_type`/`subject_id` envelope names this account. Every non-read API
request from a frozen or erased account is rejected with `403
account_deletion_in_progress` or `410 account_deleted`; the deletion route
itself, the export and the status route remain reachable. The account's rows
are then removed child-first in one database transaction and its blobs are
removed; a missing blob is not an error.

The response reports the lifecycle and the affected count per table:

```json
{
  "state": "erased",
  "requested_at": "2026-11-16T12:00:00Z",
  "completed_at": "2026-11-16T12:00:01Z",
  "deleted": {"social_post": 2, "social_attachment": 1},
  "blobs_deleted": 2,
  "blob_failures": []
}
```

A repeat call returns the stored result byte for byte; if another request is
still erasing, it answers `202` with the current state instead of failing. A
blob backend failure stays visible in `blob_failures` but does not turn a
repeated delete into an error. `GET /api/v1/account/deletion` is the durable
status: `active` before a request, `frozen`/`erasing` while it runs, and
`erased` with the timestamp and report afterwards. The export includes the
same `deletion` object. All three routes require authentication and are
private/no-store. The host account, credentials and session are deliberately
outside this core (ADR 0006); the host must delete its own account record
after the core data is gone. Without the host SQL adapter the routes answer
`503 account_data_unavailable`. See
[ADR 0011](../adr/0011-account-data-export-and-erasure.md).

## Cleanup job (no route)

The retention cleanup from `0.6.0` is a worker job (`cleanup`), not an HTTP
route. It has no path, method, auth rule or rate limit, so it adds neither a
manifest route nor an OpenAPI path. The payload and
report are documented in
[retention cleanup](../guides/retention-cleanup.md); the stable reasons are
listed in the [error code reference](error-codes.md#cleanup-job-reasons). The
service deletes only unreferenced media, read notifications and thread-cache
rows, with the same strict `before` cutoff and deterministic oldest-first
limit on every run. A host schedules it through its existing worker or calls
`CleanupService::run()` directly.

## Transactions and job errors (no route)

Version `0.7.0` adds no HTTP route and no OpenAPI path. Post creation/deletion
is one transaction when the host supplies a `Platform\Db\TransactionRunner`,
and terminal worker errors are dead-lettered immediately. The worker codes
(`invalid_job_type`, `invalid_job_payload`, `unknown_job_type`,
`job_handler_failed`, `job_completion_failed`) are log/operator codes, never
response bodies; see [jobs and delivery](../guides/jobs-and-delivery.md) and
the [error code reference](error-codes.md#worker-and-queue-failure-codes). It
adds no HTTP route and no OpenAPI path either.

## Locked accounts and profile fields

When the host supplies a `LocalActorProfileProvider`, `GET /@{handle}` carries
the display name, summary, avatar (`icon`), header (`image`), up to four
`PropertyValue` fields and `manuallyApprovesFollowers`; `updated` is the
profile's last change while the actor id, key id and inbox URLs stay stable.
Only a field the host marked verified is serialized with `rel: ["me"]`. The
Mastodon account object uses the same profile for `display_name`, `note`,
avatar, header, `locked`, `fields` and `created_at`.

A locked account (`locked`) turns an inbound `Follow` into a pending request:
it is never an edge, receives no content or follow notification, and gets no
`Accept`. `GET /api/v1/follow-requests` lists the caller's pending requests.
`POST /api/v1/follow-requests/{id}/accept` turns one into an accepted edge and
queues the signed `Accept`; `POST /api/v1/follow-requests/{id}/reject` deletes
it and queues a signed `Reject`. Both answer `202` on success (`200` with the
updated request for accept), and a missing or foreign id is `404
follow_request_not_found`. Repeating an already answered request is the same
`404`; an open account continues to accept immediately. A profile change is
published as a signed `Update(Person)` to accepted follower inboxes without
changing the actor or key id.

With `hide_collections`, the root `followers`/`following` collection still
reports `totalItems`, but the member page is empty for anonymous and other
viewers; the owner (the request's `userId`) sees the members. Mastodon's
`/accounts/{id}/followers` and `/following` follow the same rule.

## Route parameters

A parameter matches one path segment (`[^/]+`); a slash in a value must be
percent-encoded. The router decodes parameters after matching, so an encoded
value reaches the handler intact without letting it swallow a second segment.
