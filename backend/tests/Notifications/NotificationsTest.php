<?php

declare(strict_types=1);

namespace App\Tests\Notifications;

use App\Ai\AiJobRepository;
use App\Ai\AiServiceClient;
use App\Notifications\Notifier;
use App\Shared\Clock\Clock;
use App\Shared\Clock\FrozenClock;
use App\Shared\Mail\Mailer;
use App\Tests\P2DatabaseTestCase;
use App\Tests\Support\SpyMailer;
use App\Users\User;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Ramsey\Uuid\Uuid;

/** In-app notifications, the bell's unread count, and the batched emails (R5, spec 15.2). */
final class NotificationsTest extends P2DatabaseTestCase
{
    private SpyMailer $mail;
    private MockHandler $ai;

    protected function setUp(): void
    {
        $this->mail = new SpyMailer();
        $this->ai = new MockHandler();
        parent::setUp();
        $this->db()->executeStatement('DELETE FROM syntheses');
    }

    protected function p2Overrides(): array
    {
        $clock = new FrozenClock(self::NOW);

        return [
            Clock::class => $clock,
            Mailer::class => $this->mail,
            AiServiceClient::class => new AiServiceClient(
                new Client(['base_uri' => 'https://ai.test/', 'handler' => HandlerStack::create($this->ai), 'timeout' => 20]),
                $clock,
                'local-test-secret',
            ),
        ];
    }

    public function testSourcesAddedTogetherAreReportedOnceWhenTheLastOneFinishes(): void
    {
        $user = $this->createUser(['first_name' => 'Ama']);
        $project = $this->createProject($user, 'AI adoption in Ghanaian SMEs');
        $first = $this->processingSource($user, $project['id'], 'Mobile money and SMEs');
        $second = $this->processingSource($user, $project['id'], 'Scanned survey');

        $this->ai->append(self::json200(['status' => 'succeeded', 'progress' => 100, 'result' => self::extraction(), 'usage' => []]));
        self::assertSame('succeeded', $this->poll($user, $first));
        self::assertSame([], $this->notifications($user)['data'], 'nothing until the whole batch is done');
        self::assertSame([], $this->mail->ofTemplate('sources_ready'));

        $this->ai->append(self::json200(['status' => 'failed', 'progress' => 100, 'error' => ['code' => 'unreadable', 'message' => 'No text layer.'], 'usage' => []]));
        self::assertSame('failed', $this->poll($user, $second));

        $list = $this->notifications($user);
        self::assertCount(1, $list['data']);
        self::assertSame(1, $list['meta']['unread']);
        $notification = $list['data'][0];
        self::assertSame('sources_ready', $notification['type']);
        self::assertFalse($notification['read']);
        self::assertSame($project['id'], $notification['data']['project_id']);
        self::assertSame('AI adoption in Ghanaian SMEs', $notification['data']['project_title']);
        self::assertSame(1, $notification['data']['ready']);
        self::assertSame(1, $notification['data']['failed']);
        self::assertSame(['ready', 'failed'], array_column($notification['data']['sources'], 'status'));

        $mails = $this->mail->ofTemplate('sources_ready');
        self::assertCount(1, $mails, 'one email for the batch, never one per source');
        self::assertTrue($mails[0]['optional']);
        self::assertSame(1, $mails[0]['vars']['failed']);
        self::assertSame('http://localhost/app/projects/' . $project['id'] . '/sources', $mails[0]['vars']['link']);

        // Polling a finished job again reports nothing new.
        self::assertSame('failed', $this->poll($user, $second));
        self::assertCount(1, $this->notifications($user)['data']);
        self::assertCount(1, $this->mail->ofTemplate('sources_ready'));
    }

    public function testTheEmailFollowsThePreferenceButTheInAppNotificationDoesNot(): void
    {
        $user = $this->createUser(['notification_prefs' => '{"processing_done":false}']);
        $project = $this->createProject($user);
        $job = $this->processingSource($user, $project['id'], 'Only source');

        $this->ai->append(self::json200(['status' => 'failed', 'progress' => 100, 'error' => ['code' => 'unreadable', 'message' => 'No text layer.'], 'usage' => []]));
        $this->poll($user, $job);

        self::assertCount(1, $this->notifications($user)['data']);
        self::assertSame([], $this->mail->ofTemplate('sources_ready'));
    }

    public function testAFinishedSynthesisIsAnnounced(): void
    {
        $user = $this->createUser();
        $project = $this->createProject($user, 'Water policy');
        $projectId = (int) $this->db()->fetchOne('SELECT id FROM projects WHERE uuid = ?', [$project['id']]);
        $synthesis = Uuid::uuid4()->toString();
        $this->db()->insert('syntheses', ['uuid' => $synthesis, 'project_id' => $projectId, 'version' => 3, 'language' => 'en', 'created_at' => '2026-12-04 00:59:00.000']);
        $this->db()->insert('ai_jobs', [
            'uuid' => Uuid::uuid4()->toString(), 'user_id' => $user->id, 'project_id' => $projectId, 'type' => 'synthesize',
            'status' => 'succeeded', 'created_at' => '2026-12-04 00:58:00.000', 'finished_at' => '2026-12-04 00:59:00.000',
        ]);
        $job = $this->service(AiJobRepository::class)->findById((int) $this->db()->lastInsertId());
        self::assertNotNull($job);

        $this->service(Notifier::class)->jobFinished($job);

        $notification = $this->notifications($user)['data'][0];
        self::assertSame('synthesis_ready', $notification['type']);
        self::assertSame($synthesis, $notification['data']['synthesis_id']);
        self::assertSame(3, $notification['data']['version']);
        $mail = $this->mail->ofTemplate('synthesis_ready');
        self::assertCount(1, $mail);
        self::assertSame('http://localhost/app/projects/' . $project['id'] . '/synthesis', $mail[0]['vars']['link']);
    }

    public function testInvitationsNotifyTheInviteeAndTheOwner(): void
    {
        $owner = $this->createUser(['first_name' => 'Kofi', 'last_name' => 'Boateng']);
        $invitee = $this->createUser(['email' => 'efua@example.com', 'first_name' => 'Efua', 'last_name' => 'Asante']);
        $project = $this->createProject($owner, 'Shared study');

        $invited = $this->callAs($owner, 'POST', '/api/v1/projects/' . $project['id'] . '/members', ['email' => 'efua@example.com', 'role' => 'viewer']);
        self::assertSame(201, $invited->getStatusCode(), (string) $invited->getBody());
        self::assertTrue($this->mail->ofTemplate('project_invite')[0]['optional']);
        $invite = $this->notifications($invitee)['data'][0];
        self::assertSame('project_invite', $invite['type']);
        self::assertSame('Kofi Boateng', $invite['data']['inviter_name']);
        self::assertSame('viewer', $invite['data']['role']);
        self::assertNull($invite['data']['project_id']);
        self::assertSame(self::json($invited)['data']['invite_link'], $invite['data']['link']);

        $this->callAs($invitee, 'POST', '/api/v1/invites/accept', ['token' => $this->mail->lastToken('project_invite')]);
        $joined = $this->notifications($owner)['data'][0];
        self::assertSame('member_joined', $joined['type']);
        self::assertSame('Efua Asante', $joined['data']['member_name']);
        self::assertSame($project['id'], $joined['data']['project_id']);
    }

    public function testListingPagesFiltersAndMarksReadOnlyMyOwn(): void
    {
        $me = $this->createUser();
        $other = $this->createUser();
        $notifier = $this->service(Notifier::class);
        foreach (['One', 'Two', 'Three'] as $title) {
            $notifier->memberJoined($me->id, Uuid::uuid4()->toString(), $title, 'Someone', 'editor');
        }
        $notifier->memberJoined($other->id, Uuid::uuid4()->toString(), 'Theirs', 'Someone', 'editor');

        $page = $this->notifications($me, '?per_page=2');
        self::assertCount(2, $page['data']);
        self::assertSame(['page' => 1, 'per_page' => 2, 'total' => 3, 'unread' => 3], $page['meta']);

        $theirs = $this->notifications($other)['data'][0]['id'];
        $mine = $page['data'][0]['id'];
        $marked = $this->callAs($me, 'PATCH', '/api/v1/notifications', ['ids' => [$mine, $theirs]]);
        self::assertSame(200, $marked->getStatusCode(), (string) $marked->getBody());
        self::assertSame(['unread' => 2], self::json($marked)['data']);
        self::assertSame(1, $this->notifications($other)['meta']['unread'], "someone else's id is ignored");

        $unread = $this->notifications($me, '?unread=1');
        self::assertSame(2, $unread['meta']['total']);
        self::assertNotContains($mine, array_column($unread['data'], 'id'));

        self::assertSame(['unread' => 0], self::json($this->callAs($me, 'PATCH', '/api/v1/notifications', []))['data']);
        self::assertSame(0, $this->notifications($me)['meta']['unread']);

        self::assertSame(422, $this->callAs($me, 'PATCH', '/api/v1/notifications', ['ids' => ['not-a-uuid']])->getStatusCode());
        self::assertSame(422, $this->callAs($me, 'PATCH', '/api/v1/notifications', ['ids' => []])->getStatusCode());
        self::assertSame(401, $this->request('GET', '/api/v1/notifications')->getStatusCode());
    }

    /** @return array{data: list<array<string, mixed>>, meta: array<string, int>} */
    private function notifications(User $user, string $query = ''): array
    {
        $response = $this->callAs($user, 'GET', '/api/v1/notifications' . $query);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return self::json($response);
    }

    /** A source whose extraction job is running on the AI service; returns the job's uuid. */
    private function processingSource(User $user, string $projectUuid, string $title): string
    {
        $projectId = (int) $this->db()->fetchOne('SELECT id FROM projects WHERE uuid = ?', [$projectUuid]);
        $this->db()->insert('sources', [
            'uuid' => Uuid::uuid4()->toString(), 'project_id' => $projectId, 'added_by' => $user->id,
            'source_type' => 'text', 'title' => $title, 'status' => 'processing',
            'created_at' => '2026-12-04 00:58:00.000', 'updated_at' => '2026-12-04 00:58:00.000',
        ]);
        $job = Uuid::uuid4()->toString();
        $this->db()->insert('ai_jobs', [
            'uuid' => $job, 'user_id' => $user->id, 'project_id' => $projectId, 'source_id' => (int) $this->db()->lastInsertId(),
            'type' => 'extract_source', 'status' => 'running', 'remote_job_id' => 'remote-' . $job,
            'started_at' => '2026-12-04 00:58:00.000', 'created_at' => '2026-12-04 00:58:00.000',
        ]);

        return $job;
    }

    private function poll(User $user, string $job): string
    {
        $response = $this->callAs($user, 'GET', '/api/v1/jobs/' . $job);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return self::json($response)['data']['status'];
    }

    /** @param array<string, mixed> $body */
    private static function json200(array $body): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> a minimal successful extraction (docs/api/ai-service.md) */
    private static function extraction(): array
    {
        return [
            'status' => 'ready',
            'error_code' => null,
            'metadata' => ['title' => 'Mobile money and SMEs', 'authors' => [], 'year' => 2024, 'work_type' => 'journal_article', 'language' => 'en', 'page_count' => 1],
            'ocr' => ['used' => false, 'mean_confidence' => null, 'pages' => []],
            'sections' => [['kind' => 'abstract', 'heading' => 'Abstract', 'page_start' => 1, 'page_end' => 1, 'ordinal' => 0]],
            'chunks' => [['ordinal' => 0, 'section_kind' => 'abstract', 'page' => 1, 'text' => 'Cost was the main barrier.', 'embedding' => array_fill(0, 384, 0.01)]],
            'references' => [],
            'methods' => null,
            'findings' => [],
            'dropped_count' => 0,
        ];
    }
}
