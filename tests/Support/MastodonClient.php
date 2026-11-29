<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Support;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Service\Mastodon\MastodonApiConfig;

use function array_values;
use function http_build_query;
use function is_array;
use function rawurlencode;

/**
 * A deterministic stand-in for a Mastodon REST client session.
 *
 * The official Mastodon web app and mobile clients talk to the compatibility
 * API over plain REST: writes go out as `application/x-www-form-urlencoded`,
 * reads as GET with query parameters, and every call carries the bearer
 * token's resolved user and scopes. This harness replays exactly those
 * documented call patterns — bootstrap, compose, timelines, status actions,
 * the social graph, polls, lists and notification polling — against the
 * in-process kernel.
 *
 * It is not a real Mastodon client binary and makes no network calls; it
 * exists so tests can assert the wire-level contract a client depends on.
 * OAuth token issuance stays host-owned, so the constructor takes the
 * already-resolved `userId` and `scopes` a host auth adapter would provide.
 */
final class MastodonClient
{
	private const FORM = ['Content-Type' => 'application/x-www-form-urlencoded'];

	/**
	 * @param list<string> $scopes
	 */
	public function __construct(
		private readonly Application $app,
		private readonly ?string $userId = null,
		private readonly array $scopes = [],
	) {
	}

	/**
	 * The same session acting as another account, the way a client switches
	 * between stored accounts.
	 *
	 * @param list<string> $scopes
	 */
	public function as(string $userId, array $scopes): self
	{
		return new self($this->app, $userId, $scopes);
	}

	/**
	 * An unauthenticated client, for the public surface.
	 */
	public function anonymous(): self
	{
		return new self($this->app);
	}

	// Bootstrap.

	public function instance(): Response
	{
		return $this->get('instance');
	}

	public function customEmojis(): Response
	{
		return $this->get('custom_emojis');
	}

	public function verifyCredentials(): Response
	{
		return $this->get('accounts/verify_credentials');
	}

	// Timelines and statuses.

	public function homeTimeline(array $query = []): Response
	{
		return $this->get('timelines/home', $query);
	}

	public function publicTimeline(array $query = []): Response
	{
		return $this->get('timelines/public', $query);
	}

	public function hashtagTimeline(string $tag, array $query = []): Response
	{
		return $this->get('timelines/tag/' . rawurlencode($tag), $query);
	}

	/**
	 * @param array<string, mixed> $fields form fields (`status`, `visibility`,
	 *        `in_reply_to_id`, `media_ids[]`, `poll[...]`, ...)
	 */
	public function createStatus(array $fields, ?string $idempotencyKey = null): Response
	{
		$headers = self::FORM;
		if ($idempotencyKey !== null) {
			$headers['Idempotency-Key'] = $idempotencyKey;
		}

		return $this->send('POST', 'statuses', fields: $fields, headers: $headers);
	}

	public function status(string $id): Response
	{
		return $this->get('statuses/' . rawurlencode($id));
	}

	public function statusContext(string $id): Response
	{
		return $this->get('statuses/' . rawurlencode($id) . '/context');
	}

	public function statusSource(string $id): Response
	{
		return $this->get('statuses/' . rawurlencode($id) . '/source');
	}

	public function updateStatus(string $id, array $fields): Response
	{
		return $this->send('PUT', 'statuses/' . rawurlencode($id), fields: $fields, headers: self::FORM);
	}

	public function deleteStatus(string $id): Response
	{
		return $this->delete('statuses/' . rawurlencode($id));
	}

	public function scheduledStatuses(): Response
	{
		return $this->get('scheduled_statuses');
	}

	// Status actions.

	public function favourite(string $id): Response
	{
		return $this->postAction('statuses/' . rawurlencode($id) . '/favourite');
	}

	public function unfavourite(string $id): Response
	{
		return $this->postAction('statuses/' . rawurlencode($id) . '/unfavourite');
	}

	public function reblog(string $id): Response
	{
		return $this->postAction('statuses/' . rawurlencode($id) . '/reblog');
	}

	public function unreblog(string $id): Response
	{
		return $this->postAction('statuses/' . rawurlencode($id) . '/unreblog');
	}

	public function bookmark(string $id): Response
	{
		return $this->postAction('statuses/' . rawurlencode($id) . '/bookmark');
	}

	public function unbookmark(string $id): Response
	{
		return $this->postAction('statuses/' . rawurlencode($id) . '/unbookmark');
	}

	public function bookmarks(array $query = []): Response
	{
		return $this->get('bookmarks', $query);
	}

	// Polls.

	public function poll(string $id): Response
	{
		return $this->get('polls/' . rawurlencode($id));
	}

	/**
	 * @param list<int|string> $choices
	 */
	public function votePoll(string $id, array $choices): Response
	{
		return $this->send('POST', 'polls/' . rawurlencode($id) . '/votes', fields: ['choices' => $choices], headers: self::FORM);
	}

	// Notifications.

	/**
	 * @param array<string, mixed> $query e.g. `types[]`, `account_id`, `max_id`
	 */
	public function notifications(array $query = []): Response
	{
		return $this->get('notifications', $query);
	}

	public function unreadNotificationCount(): Response
	{
		return $this->get('notifications/unread_count');
	}

	public function dismissNotification(string $id): Response
	{
		return $this->post('notifications/' . rawurlencode($id) . '/dismiss');
	}

	public function clearNotifications(): Response
	{
		return $this->post('notifications/clear');
	}

	// Accounts and the social graph.

	/**
	 * @param list<string> $ids
	 */
	public function relationships(array $ids): Response
	{
		return $this->get('accounts/relationships', ['id' => $ids]);
	}

	public function lookup(string $acct): Response
	{
		return $this->get('accounts/lookup', ['acct' => $acct]);
	}

	public function account(string $id): Response
	{
		return $this->get('accounts/' . rawurlencode($id));
	}

	public function accountStatuses(string $id, array $query = []): Response
	{
		return $this->get('accounts/' . rawurlencode($id) . '/statuses', $query);
	}

	public function accountFollowers(string $id, array $query = []): Response
	{
		return $this->get('accounts/' . rawurlencode($id) . '/followers', $query);
	}

	public function accountFollowing(string $id, array $query = []): Response
	{
		return $this->get('accounts/' . rawurlencode($id) . '/following', $query);
	}

	public function follow(string $id): Response
	{
		return $this->postAction('accounts/' . rawurlencode($id) . '/follow');
	}

	public function unfollow(string $id): Response
	{
		return $this->postAction('accounts/' . rawurlencode($id) . '/unfollow');
	}

	public function mute(string $id, array $fields = []): Response
	{
		return $this->send('POST', 'accounts/' . rawurlencode($id) . '/mute', fields: $fields, headers: self::FORM);
	}

	public function unmute(string $id): Response
	{
		return $this->postAction('accounts/' . rawurlencode($id) . '/unmute');
	}

	public function mutes(array $query = []): Response
	{
		return $this->get('mutes', $query);
	}

	public function block(string $id): Response
	{
		return $this->postAction('accounts/' . rawurlencode($id) . '/block');
	}

	public function unblock(string $id): Response
	{
		return $this->postAction('accounts/' . rawurlencode($id) . '/unblock');
	}

	public function blocks(array $query = []): Response
	{
		return $this->get('blocks', $query);
	}

	/**
	 * @param array<string, mixed> $fields `display_name`, `note`, `avatar`, `header`
	 */
	public function updateCredentials(array $fields): Response
	{
		return $this->send('PUT', 'accounts/update_credentials', fields: $fields, headers: self::FORM);
	}

	// Follow requests.

	public function followRequests(): Response
	{
		return $this->get('follow_requests');
	}

	public function authorizeFollowRequest(string $id): Response
	{
		return $this->post('follow_requests/' . rawurlencode($id) . '/authorize');
	}

	public function rejectFollowRequest(string $id): Response
	{
		return $this->post('follow_requests/' . rawurlencode($id) . '/reject');
	}

	// Lists.

	public function lists(): Response
	{
		return $this->get('lists');
	}

	public function createList(array $fields): Response
	{
		return $this->send('POST', 'lists', fields: $fields, headers: self::FORM);
	}

	public function list(string $id): Response
	{
		return $this->get('lists/' . rawurlencode($id));
	}

	public function updateList(string $id, array $fields): Response
	{
		return $this->send('PUT', 'lists/' . rawurlencode($id), fields: $fields, headers: self::FORM);
	}

	public function deleteList(string $id): Response
	{
		return $this->delete('lists/' . rawurlencode($id));
	}

	/**
	 * @param list<string> $accountIds
	 */
	public function addListAccounts(string $id, array $accountIds): Response
	{
		return $this->send('POST', 'lists/' . rawurlencode($id) . '/accounts', fields: ['account_ids' => $accountIds], headers: self::FORM);
	}

	/**
	 * @param list<string> $accountIds
	 */
	public function removeListAccounts(string $id, array $accountIds): Response
	{
		return $this->send('DELETE', 'lists/' . rawurlencode($id) . '/accounts', fields: ['account_ids' => $accountIds], headers: self::FORM);
	}

	public function listAccounts(string $id): Response
	{
		return $this->get('lists/' . rawurlencode($id) . '/accounts');
	}

	public function listTimeline(string $id, array $query = []): Response
	{
		return $this->get('timelines/list/' . rawurlencode($id), $query);
	}

	// Filters.

	public function filters(): Response
	{
		return $this->get('filters');
	}

	/**
	 * @param array<string, mixed> $fields Mastodon v2 filter shape
	 */
	public function createFilter(array $fields): Response
	{
		return $this->send('POST', 'filters', fields: $fields, headers: self::FORM);
	}

	public function updateFilter(string $id, array $fields): Response
	{
		return $this->send('PUT', 'filters/' . rawurlencode($id), fields: $fields, headers: self::FORM);
	}

	public function deleteFilter(string $id): Response
	{
		return $this->delete('filters/' . rawurlencode($id));
	}

	// Discovery.

	/**
	 * @param array<string, mixed> $query `q`, `type`, `resolve`, `limit`, `offset`, ...
	 */
	public function search(array $query): Response
	{
		return $this->get('search', $query);
	}

	public function trendsTags(): Response
	{
		return $this->get('trends/tags');
	}

	// Conversations and markers.

	public function conversations(array $query = []): Response
	{
		return $this->get('conversations', $query);
	}

	public function markers(): Response
	{
		return $this->get('markers');
	}

	/**
	 * @param array<string, mixed> $fields
	 */
	public function updateMarkers(array $fields): Response
	{
		return $this->send('PUT', 'markers', fields: $fields, headers: self::FORM);
	}

	// Plumbing.

	private function get(string $path, array $query = []): Response
	{
		return $this->send('GET', $path, query: $query);
	}

	private function post(string $path): Response
	{
		return $this->send('POST', $path);
	}

	private function postAction(string $path): Response
	{
		return $this->send('POST', $path);
	}

	private function delete(string $path): Response
	{
		return $this->send('DELETE', $path);
	}

	/**
	 * Dispatch one call the way a Mastodon client does: the bearer token is
	 * already resolved to userId/scopes by the host, writes carry a form
	 * body, and the path is relative to the configured compatibility prefix.
	 *
	 * @param array<string, mixed> $query
	 * @param array<string, mixed> $fields
	 * @param array<string, string> $headers
	 */
	private function send(
		string $method,
		string $path,
		array $query = [],
		array $fields = [],
		array $headers = [],
	): Response {
		$body = '';
		if ($fields !== []) {
			$body = http_build_query($this->formFields($fields));
		}

		return $this->app->handle(new Request(
			method: $method,
			path: MastodonApiConfig::DEFAULT_PREFIX . '/' . $path,
			query: $this->formQuery($query),
			headers: $headers,
			body: $body,
			userId: $this->userId,
			scopes: $this->scopes,
		));
	}

	/**
	 * Nested field arrays become bracketed form keys (`choices[]=0`,
	 * `poll[options][]=Yes`) the way a browser form or the official client
	 * encodes them.
	 *
	 * @param array<string, mixed> $fields
	 * @return array<string, mixed>
	 */
	private function formFields(array $fields): array
	{
		$flat = [];
		foreach ($fields as $key => $value) {
			$this->flatten($key, $value, $flat);
		}

		return $flat;
	}

	/**
	 * @param array<string, mixed> $out
	 */
	private function flatten(string $key, mixed $value, array &$out): void
	{
		if (is_array($value)) {
			// Numeric indices keep the fields of one list item together
			// (`choices[0]`, `keywords_attributes[0][keyword]`) instead of
			// collapsing every `[]` occurrence into a new list element.
			foreach ($value as $index => $item) {
				$this->flatten($key . '[' . $index . ']', $item, $out);
			}

			return;
		}

		$out[$key] = $value;
	}

	/**
	 * List query values keep their array shape so `id[]=`-style parameters
	 * reach the handler as lists.
	 *
	 * @param array<string, mixed> $query
	 * @return array<string, mixed>
	 */
	private function formQuery(array $query): array
	{
		$result = [];
		foreach ($query as $key => $value) {
			$result[$key] = is_array($value) ? array_values($value) : $value;
		}

		return $result;
	}
}
