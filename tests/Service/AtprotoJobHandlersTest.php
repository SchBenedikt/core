<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace AlohaSocial\Core\Tests\Service;

use AlohaSocial\Core\Domain\Atproto\AtprotoAccount;
use AlohaSocial\Core\Domain\Atproto\AtprotoPublication;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoAccountResolver;
use AlohaSocial\Core\Domain\Atproto\InMemoryAtprotoPublicationRepository;
use AlohaSocial\Core\Domain\Post\InMemoryPostRepository;
use AlohaSocial\Core\Domain\Post\Post;
use AlohaSocial\Core\Domain\Post\Visibility;
use AlohaSocial\Core\Jobs\InMemoryJobQueue;
use AlohaSocial\Core\Jobs\Job;
use AlohaSocial\Core\Jobs\JobHandlerRegistry;
use AlohaSocial\Core\Jobs\JobType;
use AlohaSocial\Core\Jobs\JobWorker;
use AlohaSocial\Core\Platform\Clock\FrozenClock;
use AlohaSocial\Core\Platform\Config\ArrayConfig;
use AlohaSocial\Core\Platform\Http\HttpResponse;
use AlohaSocial\Core\Protocol\Atproto\XrpcAtprotoPublisher;
use AlohaSocial\Core\Service\Atproto\AtprotoAccountNotConnectedException;
use AlohaSocial\Core\Service\Atproto\AtprotoDeleteHandler;
use AlohaSocial\Core\Service\Atproto\AtprotoPublishHandler;
use AlohaSocial\Core\Service\Atproto\AtprotoPublishService;
use AlohaSocial\Core\Service\Federation\FederationTargetGuard;
use AlohaSocial\Core\Service\InstanceInfo;
use AlohaSocial\Core\Support\RandomIdGenerator;
use AlohaSocial\Core\Support\Time;
use AlohaSocial\Core\Tests\Support\ArrayPsrLogger;
use AlohaSocial\Core\Tests\Support\FakeHttpClient;
use AlohaSocial\Core\Tests\Support\SequenceIdGenerator;
use PHPUnit\Framework\TestCase;

/**
 * A publish/delete job whose account is not connected must fail retryably,
 * not be swallowed as a successful skip: the queue backs off, eventually
 * dead-letters, and an operator retry after reconnect completes the work.
 */
final class AtprotoJobHandlersTest extends TestCase
{
    private FrozenClock $clock;

    private InMemoryPostRepository $posts;

    private InMemoryJobQueue $queue;

    private InMemoryAtprotoPublicationRepository $publications;

    private FakeHttpClient $http;

    /** @var array<string, AtprotoAccount> */
    private array $accounts = [];

    private AtprotoPublishService $disconnected;

    private AtprotoPublishService $connected;

    protected function setUp(): void
    {
        $this->clock = new FrozenClock(Time::parse('2026-11-11T10:00:00Z'));
        $this->posts = new InMemoryPostRepository();
        $this->http = new FakeHttpClient();
        $this->queue = new InMemoryJobQueue($this->clock, new SequenceIdGenerator('job-'));
        $this->publications = new InMemoryAtprotoPublicationRepository();
        $account = new AtprotoAccount('did:plc:alice', 'alice.test', 'https://pds.example', 'token');
        $this->accounts = ['alice' => $account];

        $this->disconnected = $this->service(new InMemoryAtprotoAccountResolver([]));
        $this->connected = $this->service(new InMemoryAtprotoAccountResolver($this->accounts));
    }

    public function testPublishJobRetriesWhileDisconnectedAndPublishesAfterReconnect(): void
    {
        $post = $this->post();
        $this->posts->insert($post);
        $job = $this->queue->push(JobType::ATPROTO_PUBLISH, [
            'user_id' => 'alice',
            'post_id' => $post->id,
            'account_did' => 'did:plc:alice',
            'update' => false,
        ]);

        $worker = $this->worker($this->disconnected);
        $job = $this->queue->pending()[0];
        $worker->runOnce();

        self::assertSame(1, $this->queue->pendingCount(), 'A disconnected publish must stay queued for retry.');
        self::assertSame(0, $this->queue->deadLetterCount());
        self::assertNull($this->publications->findForPost('alice', $post->id));

        $this->clock->advance(3600);
        $this->http->queueResponseFactory($this->published());
        $this->worker($this->connected)->runOnce();

        self::assertSame(0, $this->queue->pendingCount());
        self::assertNotNull($this->publications->findForPost('alice', $post->id, 'did:plc:alice'));
        self::assertTrue($this->http->requests !== []);
    }

    public function testDeleteJobRetriesWhileDisconnectedAndDeletesAfterReconnect(): void
    {
        $post = $this->post();
        $this->posts->insert($post);
        $this->publications->insert(new AtprotoPublication(
            'alice',
            $post->id,
            'post1',
            'at://did:plc:alice/app.bsky.feed.post/post1',
            Time::parse('2026-11-11T09:00:00Z'),
        ));
        $this->queue->push(JobType::ATPROTO_DELETE, [
            'user_id' => 'alice',
            'post_id' => $post->id,
            'account_did' => 'did:plc:alice',
        ]);

        $this->worker($this->disconnected)->runOnce();

        self::assertSame(1, $this->queue->pendingCount(), 'A disconnected delete must stay queued for retry.');
        self::assertNotNull($this->publications->findForPost('alice', $post->id));

        $this->clock->advance(3600);
        $this->http->queueResponse(new HttpResponse(200, [], '{}'));
        $this->http->queueResponse(new HttpResponse(200, [], '{}'));
        $this->worker($this->connected)->runOnce();

        self::assertSame(0, $this->queue->pendingCount());
        self::assertNull($this->publications->findForPost('alice', $post->id));
    }

    public function testDisconnectedPublishDeadLettersAfterBackoffAndCanBeRetriedManually(): void
    {
        $post = $this->post();
        $this->posts->insert($post);
        $job = $this->queue->push(JobType::ATPROTO_PUBLISH, [
            'user_id' => 'alice',
            'post_id' => $post->id,
            'update' => false,
        ]);

        $worker = $this->worker($this->disconnected);
        for ($attempt = 0; $attempt < InMemoryJobQueue::MAX_ATTEMPTS; $attempt++) {
            $worker->runOnce();
            $this->clock->advance(3600 * 48);
        }

        self::assertSame(0, $this->queue->pendingCount());
        self::assertSame(1, $this->queue->deadLetterCount());
        self::assertNotNull($this->queue->findDeadLettered($job->id));
        self::assertNull($this->publications->findForPost('alice', $post->id));

        $this->queue->retryDeadLetter($job->id, 'operator', $this->clock->now());
        $this->http->queueResponseFactory($this->published());
        $this->worker($this->connected)->runOnce();

        self::assertSame(0, $this->queue->pendingCount());
        self::assertSame(0, $this->queue->deadLetterCount());
        self::assertNotNull($this->publications->findForPost('alice', $post->id, 'did:plc:alice'));
    }

    public function testPublishHandlerThrowsNotConnectedInsteadOfSwallowingIt(): void
    {
        $post = $this->post();
        $this->posts->insert($post);
        $handler = new AtprotoPublishHandler($this->disconnected, new ArrayPsrLogger());

        $this->expectException(AtprotoAccountNotConnectedException::class);
        $handler->handle(new Job('job-1', JobType::ATPROTO_PUBLISH, [
            'user_id' => 'alice',
            'post_id' => $post->id,
            'update' => false,
        ], $this->clock->now()));
    }

    public function testDeleteHandlerThrowsNotConnectedInsteadOfSwallowingIt(): void
    {
        $post = $this->post();
        $this->posts->insert($post);
        $this->publications->insert(new AtprotoPublication(
            'alice',
            $post->id,
            'post1',
            'at://did:plc:alice/app.bsky.feed.post/post1',
            Time::parse('2026-11-11T09:00:00Z'),
        ));
        $handler = new AtprotoDeleteHandler($this->disconnected, new ArrayPsrLogger());

        $this->expectException(AtprotoAccountNotConnectedException::class);
        $handler->handle(new Job('job-1', JobType::ATPROTO_DELETE, [
            'user_id' => 'alice',
            'post_id' => $post->id,
        ], $this->clock->now()));
    }

    private function service(InMemoryAtprotoAccountResolver $accounts): AtprotoPublishService
    {
        $publisher = new XrpcAtprotoPublisher($this->http, null, new FederationTargetGuard());

        return new AtprotoPublishService(
            new ArrayConfig([InstanceInfo::CONFIG_APP => [
                'atproto.publish' => 'true',
                'instance.url' => 'https://social.example',
            ]]),
            $this->posts,
            $this->publications,
            $accounts,
            $publisher,
            $this->queue,
            $this->clock,
            $publisher,
        );
    }

    private function worker(AtprotoPublishService $service): JobWorker
    {
        $logger = new ArrayPsrLogger();

        return new JobWorker(
            $this->queue,
            (new JobHandlerRegistry())
                ->with(JobType::ATPROTO_PUBLISH, new AtprotoPublishHandler($service, $logger))
                ->with(JobType::ATPROTO_DELETE, new AtprotoDeleteHandler($service, $logger)),
            $this->clock,
            $logger,
        );
    }

    private function post(): Post
    {
        return new Post(
            'post-1',
            'alice',
            'hello',
            Visibility::Public,
            Time::parse('2026-11-11T10:00:00Z'),
        );
    }

    private function published(): \Closure
    {
        return static function (string $method, string $url, array $headers, string $body): HttpResponse {
            $request = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
            $uri = 'at://' . $request['repo'] . '/' . $request['collection'] . '/' . $request['rkey'];

            return new HttpResponse(200, [], json_encode(['uri' => $uri, 'cid' => 'bafy-record'], JSON_THROW_ON_ERROR));
        };
    }
}
