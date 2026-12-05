<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Security\Audit\AuditEvent;
use App\Shared\Mail\Mailer;
use App\Tests\P2DatabaseTestCase;
use App\Tests\Support\SpyMailer;
use App\Users\User;

/** Super admin (F12): admins, settings, maintenance, feature flags and quotas. */
final class SuperAdminTest extends P2DatabaseTestCase
{
    private const PASSWORD = 'river-Lantern-42';

    private SpyMailer $mail;

    protected function setUp(): void
    {
        $this->mail = new SpyMailer();
        parent::setUp();
    }

    protected function p2Overrides(): array
    {
        return [Mailer::class => $this->mail];
    }

    public function testOnlySuperAdminsReachAdminsAndSettings(): void
    {
        $admin = $this->createUser(['role' => User::ROLE_ADMIN]);

        self::assertSame(403, $this->callAs($admin, 'GET', '/api/v1/admin/admins')->getStatusCode());
        self::assertSame(403, $this->callAs($admin, 'PATCH', '/api/v1/admin/settings', ['maintenance' => ['enabled' => true]])->getStatusCode());
        self::assertSame(401, $this->request('GET', '/api/v1/admin/settings')->getStatusCode());
    }

    public function testInviteResendAndAccept(): void
    {
        $super = $this->createUser(['role' => User::ROLE_SUPER_ADMIN, 'locale' => 'fr', 'created_at' => '2026-11-01 08:00:00']);
        $this->createUser(['email' => 'taken@example.com']);

        $taken = $this->callAs($super, 'POST', '/api/v1/admin/admins', ['first_name' => 'Abena', 'last_name' => 'Owusu', 'email' => 'TAKEN@example.com']);
        self::assertSame(409, $taken->getStatusCode());
        self::assertSame(422, $this->callAs($super, 'POST', '/api/v1/admin/admins', ['first_name' => 'Abena', 'email' => 'nope'])->getStatusCode());

        $invited = $this->callAs($super, 'POST', '/api/v1/admin/admins', ['first_name' => 'Abena', 'last_name' => 'Owusu', 'email' => 'Abena@example.com']);
        self::assertSame(201, $invited->getStatusCode(), (string) $invited->getBody());
        $data = self::json($invited)['data'];
        self::assertSame(['admin', 'invited', 'abena@example.com'], [$data['role'], $data['status'], $data['email']]);
        self::assertSame('2026-12-05T01:00:00+00:00', $data['invite_expires_at']);
        $mails = $this->mail->ofTemplate('admin_invite');
        self::assertCount(1, $mails);
        self::assertSame('fr', $mails[0]['locale']);
        self::assertSame(24, $mails[0]['vars']['expires_hours']);
        self::assertStringContainsString('/app/accept-invite', $mails[0]['vars']['link']);
        self::assertCount(1, $this->auditRows(AuditEvent::SUPERADMIN_ADMIN_INVITED));
        $first = $this->mail->lastToken('admin_invite');

        $resent = $this->callAs($super, 'POST', '/api/v1/admin/admins/' . $data['id'] . '/resend', ['reason' => 'Lost the email']);
        self::assertSame(200, $resent->getStatusCode(), (string) $resent->getBody());
        $second = $this->mail->lastToken('admin_invite');
        self::assertNotSame($first, $second);

        self::assertSame(400, $this->accept($first)->getStatusCode());
        $accepted = $this->accept($second);
        self::assertSame(200, $accepted->getStatusCode(), (string) $accepted->getBody());
        self::assertSame('admin', self::json($accepted)['data']['user']['role']);

        $list = self::json($this->callAs($super, 'GET', '/api/v1/admin/admins'))['data'];
        self::assertSame(['abena@example.com', $super->email], array_column($list, 'email'));
        self::assertSame('active', $list[0]['status']);
        self::assertNull($list[0]['invite_expires_at']);

        $again = $this->callAs($super, 'POST', '/api/v1/admin/admins/' . $data['id'] . '/resend', ['reason' => 'Lost the email']);
        self::assertSame(409, $again->getStatusCode());
    }

    public function testSuspendDemoteDeleteAndTheLastSuperAdmin(): void
    {
        $super = $this->createUser(['role' => User::ROLE_SUPER_ADMIN]);
        $admin = $this->createUser(['role' => User::ROLE_ADMIN]);
        $user = $this->createUser();
        $path = fn (User $target, string $action): string => '/api/v1/admin/admins/' . $target->uuid . '/' . $action;

        self::assertSame(404, $this->callAs($super, 'POST', $path($user, 'suspend'), ['reason' => 'Not an admin'])->getStatusCode());
        self::assertSame(404, $this->callAs($super, 'POST', $path($admin, 'promote'), ['reason' => 'Unknown'])->getStatusCode());
        self::assertSame(422, $this->callAs($super, 'POST', $path($admin, 'suspend'), [])->getStatusCode());

        $suspended = $this->callAs($super, 'POST', $path($admin, 'suspend'), ['reason' => 'Under review']);
        self::assertSame('suspended', self::json($suspended)['data']['status']);
        self::assertSame(401, $this->callAs($admin, 'GET', '/api/v1/admin/users')->getStatusCode());
        $back = $this->callAs($super, 'POST', $path($admin, 'reactivate'), ['reason' => 'Review done']);
        self::assertSame('active', self::json($back)['data']['status']);

        $demoted = $this->callAs($super, 'POST', $path($admin, 'demote'), ['reason' => 'Left the team']);
        self::assertSame(200, $demoted->getStatusCode(), (string) $demoted->getBody());
        self::assertSame('user', self::json($demoted)['data']['role']);
        self::assertSame('admin', json_decode((string) $this->auditRows(AuditEvent::SUPERADMIN_ADMIN_DEMOTED)[0]['meta'], true)['from']);

        // Nobody demotes or deletes themselves, and the last super admin stays.
        self::assertSame(403, $this->callAs($super, 'POST', $path($super, 'demote'), ['reason' => 'Stepping down'])->getStatusCode());
        $other = $this->createUser(['role' => User::ROLE_SUPER_ADMIN]);
        self::assertSame(403, $this->callAs($super, 'POST', $path($super, 'delete'), ['reason' => 'Stepping down'])->getStatusCode());
        $deleted = $this->callAs($super, 'POST', $path($other, 'delete'), ['reason' => 'Duplicate account']);
        self::assertSame('deleted', self::json($deleted)['data']['status']);
        self::assertCount(1, $this->auditRows(AuditEvent::SUPERADMIN_ADMIN_DELETED));
    }

    public function testSettingsDefaultsValidationAndAudit(): void
    {
        $super = $this->createUser(['role' => User::ROLE_SUPER_ADMIN]);

        $defaults = self::json($this->callAs($super, 'GET', '/api/v1/admin/settings'))['data'];
        self::assertSame(['enabled' => false, 'message' => null], $defaults['maintenance']);
        self::assertSame(['upload_images' => true, 'add_link' => true, 'paste_text' => true, 'discover' => true, 'chat' => false], $defaults['features']);
        self::assertSame(40, $defaults['quotas']['ai_requests_per_day']);
        self::assertNull($defaults['updated_at']);

        foreach ([
            [],
            ['quotas' => ['ai_requests_per_day' => 0]],
            ['quotas' => ['unknown' => 5]],
            ['features' => ['chat' => 'yes']],
            ['maintenance' => ['message' => str_repeat('x', 301)]],
            ['theme' => 'dark'],
        ] as $body) {
            self::assertSame(422, $this->callAs($super, 'PATCH', '/api/v1/admin/settings', $body)->getStatusCode(), json_encode($body, JSON_THROW_ON_ERROR));
        }

        $saved = $this->callAs($super, 'PATCH', '/api/v1/admin/settings', [
            'features' => ['chat' => true],
            'quotas' => ['ai_requests_per_day' => 60, 'storage_mb' => 200],
            'reason' => 'Exam season',
        ]);
        self::assertSame(200, $saved->getStatusCode(), (string) $saved->getBody());
        $data = self::json($saved)['data'];
        self::assertTrue($data['features']['chat']);
        self::assertTrue($data['features']['add_link']);
        self::assertSame(60, $data['quotas']['ai_requests_per_day']);
        self::assertSame(30, $data['quotas']['links_per_day']);

        $audit = $this->auditRows(AuditEvent::SETTINGS_UPDATED);
        self::assertCount(1, $audit);
        self::assertSame('Exam season', $audit[0]['reason']);
        self::assertSame([
            'features' => ['chat' => ['from' => false, 'to' => true]],
            'quotas' => ['ai_requests_per_day' => ['from' => 40, 'to' => 60]],
        ], json_decode((string) $audit[0]['meta'], true));

        // Nothing changed: no audit row.
        $this->callAs($super, 'PATCH', '/api/v1/admin/settings', ['features' => ['chat' => true]]);
        self::assertCount(1, $this->auditRows(AuditEvent::SETTINGS_UPDATED));
    }

    public function testMaintenanceTurnsUsersAwayButNotAdmins(): void
    {
        $super = $this->createUser(['role' => User::ROLE_SUPER_ADMIN]);
        $user = $this->createUser();

        $this->callAs($super, 'PATCH', '/api/v1/admin/settings', ['maintenance' => ['enabled' => true, 'message' => 'Back by 18:00 UTC.']]);

        $blocked = $this->callAs($user, 'GET', '/api/v1/projects');
        self::assertSame(503, $blocked->getStatusCode());
        self::assertSame('MAINTENANCE', self::json($blocked)['error']['code']);
        self::assertStringContainsString('Back by 18:00 UTC.', self::json($blocked)['error']['message']);

        $me = $this->callAs($user, 'GET', '/api/v1/me');
        self::assertSame(200, $me->getStatusCode());
        self::assertSame(['enabled' => true, 'message' => 'Back by 18:00 UTC.'], self::json($me)['data']['maintenance']);
        self::assertSame(200, $this->callAs($super, 'GET', '/api/v1/projects')->getStatusCode());

        $this->callAs($super, 'PATCH', '/api/v1/admin/settings', ['maintenance' => ['enabled' => false]]);
        self::assertSame(200, $this->callAs($user, 'GET', '/api/v1/projects')->getStatusCode());
        self::assertArrayNotHasKey('maintenance', self::json($this->callAs($user, 'GET', '/api/v1/me'))['data']);
    }

    public function testFeatureFlagsAndQuotasApplyToUsers(): void
    {
        $super = $this->createUser(['role' => User::ROLE_SUPER_ADMIN]);
        $user = $this->createUser();
        $project = $this->createProject($user);

        $this->callAs($super, 'PATCH', '/api/v1/admin/settings', [
            'features' => ['add_link' => false, 'paste_text' => false, 'discover' => false],
            'quotas' => ['ai_requests_per_day' => 5, 'storage_mb' => 50],
        ]);

        $link = $this->callAs($user, 'POST', '/api/v1/projects/' . $project['id'] . '/sources', ['type' => 'url', 'url' => 'https://example.com/paper']);
        self::assertSame(403, $link->getStatusCode());
        self::assertSame('FEATURE_DISABLED', self::json($link)['error']['code']);
        self::assertSame(403, $this->callAs($user, 'POST', '/api/v1/projects/' . $project['id'] . '/sources', ['type' => 'text', 'title' => 'Notes', 'text' => 'Some text'])->getStatusCode());
        self::assertSame(403, $this->callAs($user, 'GET', '/api/v1/discover?q=mobile+money')->getStatusCode());

        $me = self::json($this->callAs($user, 'GET', '/api/v1/me'))['data'];
        self::assertFalse($me['features']['add_link']);
        $usage = self::json($this->callAs($user, 'GET', '/api/v1/me/usage'))['data'];
        self::assertSame(5, $usage['ai_requests']['limit']);
        self::assertSame(50 * 1048576, $usage['storage_bytes']['limit']);

        $this->db()->insert('usage_counters', ['user_id' => $user->id, 'day' => '2026-12-04', 'ai_requests' => 5]);
        $detail = self::json($this->callAs($super, 'GET', '/api/v1/admin/users/' . $user->uuid))['data'];
        self::assertSame(['ai_calls_today' => 5, 'ai_calls_limit' => 5], array_intersect_key($detail['usage'], ['ai_calls_today' => 0, 'ai_calls_limit' => 0]));
    }

    private function accept(string $token): \Psr\Http\Message\ResponseInterface
    {
        return $this->request('POST', '/api/v1/auth/invite/accept', [], [
            'token' => $token,
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ]);
    }
}
