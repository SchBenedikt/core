<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Api;

use AlohaSocial\Core\Application;
use AlohaSocial\Core\Domain\Federation\InMemoryActorDirectory;
use AlohaSocial\Core\Http\Request;
use AlohaSocial\Core\Http\Response;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Support\Time;
use PHPUnit\Framework\TestCase;

/**
 * The neutral poll vote route shares the Mastodon endpoint's service:
 * identical retries return the stored vote, a second different vote
 * is refused, and ended/invalid votes are field errors.
 */
final class PostPollVoteTest extends TestCase
{
	private Application $app;

	private FrozenClock $clock;

	protected function setUp(): void
	{
		$this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
		$this->app = Application::inMemory(
			clock: $this->clock,
			config: new ArrayConfig([
				InstanceInfo::CONFIG_APP => [
					'instance.url' => 'https://social.example',
					'mastodon.api' => 'true',
				],
			]),
			localActors: new InMemoryActorDirectory(['alice', 'bob']),
		);
	}

	public function testAVoteLandsAndShowsTheVotersChoices(): void
	{
		$id = $this->pollPost();

		$response = $this->vote($id, [1]);

		self::assertSame(200, $response->status, (string) json_encode($response->decodedBody()));
		$poll = $response->decodedBody()['poll'];
		self::assertTrue($poll['voted']);
		self::assertSame([1], $poll['own_votes']);
		self::assertSame(1, $poll['votes_count']);
		self::assertSame(1, $poll['voters_count']);
		self::assertSame([0, 1], array_column($poll['options'], 'votes_count'));
	}

	public function testAnIdenticalRetryReturnsTheStoredVoteOnce(): void
	{
		$id = $this->pollPost();
		$this->vote($id, [0]);

		$retry = $this->vote($id, [0]);

		self::assertSame(200, $retry->status);
		self::assertSame(1, $retry->decodedBody()['poll']['votes_count']);
	}

	public function testASecondDifferentVoteIsRefused(): void
	{
		$id = $this->pollPost();
		$this->vote($id, [0]);

		$response = $this->vote($id, [1]);

		self::assertSame(422, $response->status);
		$fields = $response->decodedBody()['error']['fields'] ?? [];
		self::assertArrayHasKey('choices', $fields);
	}

	public function testAMultiplePollAcceptsSeveralChoicesButASinglePollDoesNot(): void
	{
		$multipleId = $this->pollPost(multiple: true);
		$response = $this->vote($multipleId, [0, 1]);
		self::assertSame(200, $response->status, (string) json_encode($response->decodedBody()));
		self::assertSame([0, 1], $response->decodedBody()['poll']['own_votes']);

		$singleId = $this->pollPost();
		$response = $this->vote($singleId, [0, 1]);
		self::assertSame(422, $response->status);
	}

	public function testInvalidChoicesAreFieldErrors(): void
	{
		$id = $this->pollPost();

		self::assertSame(422, $this->vote($id, [9])->status);
		self::assertSame(422, $this->vote($id, [0, 0])->status);
		self::assertSame(422, $this->vote($id, [])->status);
	}

	public function testAnEndedPollRefusesVotes(): void
	{
		$id = $this->pollPost(expiresIn: 300);
		$this->clock->set(Time::parse('2026-11-11T10:06:00Z'));

		$response = $this->vote($id, [0]);

		self::assertSame(422, $response->status);
		$fields = $response->decodedBody()['error']['fields'] ?? [];
		self::assertArrayHasKey('choices', $fields);
	}

	public function testTheHomeTimelineCarriesThePoll(): void
	{
		$id = $this->pollPost(multiple: true);

		$response = $this->app->handle(new Request('GET', '/api/v1/timelines/home?limit=5', [], userId: 'alice'));

		self::assertSame(200, $response->status);
		$items = $response->decodedBody()['posts'];
		$item = array_values(array_filter($items, static fn (array $row): bool => $row['id'] === $id))[0] ?? null;
		self::assertNotNull($item);
		self::assertSame(['Yes', 'No'], array_column($item['poll']['options'], 'title'));
		self::assertTrue($item['poll']['multiple']);
		self::assertSame('2026-11-11T11:00:00Z', $item['poll']['expires_at']);
	}

	public function testUnknownAndPollLessPostsAnswerNotFound(): void
	{
		self::assertSame(404, $this->vote('does-not-exist', [0])->status);

		$plain = $this->app->handle(new Request(
			method: 'POST',
			path: '/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['content' => 'no poll here'], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));
		$id = $plain->decodedBody()['post']['id'];
		self::assertSame(404, $this->vote($id, [0])->status);
	}

	private function pollPost(bool $multiple = false, int $expiresIn = 3600): string
	{
		$response = $this->app->handle(new Request(
			method: 'POST',
			path: '/api/v1/posts',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode([
				'content' => 'Pick one',
				'poll' => [
					'options' => ['Yes', 'No'],
					'multiple' => $multiple,
					'expires_in' => $expiresIn,
				],
			], JSON_THROW_ON_ERROR),
			userId: 'alice',
		));

		self::assertSame(201, $response->status, (string) json_encode($response->decodedBody()));

		return $response->decodedBody()['post']['id'];
	}

	/**
	 * @param list<int> $choices
	 */
	private function vote(string $postId, array $choices, string $userId = 'bob'): Response
	{
		return $this->app->handle(new Request(
			method: 'POST',
			path: '/api/v1/posts/' . $postId . '/poll/votes',
			headers: ['Content-Type' => 'application/json'],
			body: json_encode(['choices' => $choices], JSON_THROW_ON_ERROR),
			userId: $userId,
		));
	}
}
