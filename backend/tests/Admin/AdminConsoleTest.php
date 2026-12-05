<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Security\Audit\AuditEvent;
use App\Shared\Mail\Mailer;
use App\Tests\P2DatabaseTestCase;
use App\Tests\Support\SpyMailer;
use App\Users\User;

/** Admin console (F12): users, actions, stats and the audit log. */
final class AdminConsoleTest extends P2DatabaseTestCase
{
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

    public function testOrdinaryUsersCannotReachTheConsole(): void
    {
        $user = $this->createUser();

        self::assertSame(403, $this->callAs($user, 'GET', '/api/v1/admin/users')->getStatusCode());
        self::assertSame(401, $this->request('GET', '/api/v1/admin/stats')->getStatusCode());
    }

    public function testAnAdminListsOnlyUserAccountsAndCanFilter(): void
    {
        $admin = $this->createUser(['role' => User::ROLE_ADMIN, 'first_name' => 'Abena']);
        $super = $this->createUser(['role' => User::ROLE_SUPER_ADMIN]);
        $kofi = $this->createUser(['first_name' => 'Kofi', 'last_name' => 'Boateng', 'created_at' => '2026-11-01 10:00:00']);
        $this->createUser(['first_name' => 'Efua', 'status' => User::STATUS_SUSPENDED, 'created_at' => '2026-11-02 10:00:00']);

        $list = self::json($this->callAs($admin, 'GET', '/api/v1/admin/users'));
        self::assertSame(2, $list['meta']['total']);
        self::assertSame(['user'], array_values(array_unique(array_column($list['data'], 'role'))));

        $all = self::json($this->callAs($super, 'GET', '/api/v1/admin/users?per_page=10'));
        self::assertSame(4, $all['meta']['total']);

        $found = self::json($this->callAs($admin, 'GET', '/api/v1/admin/users?q=kofi%20boat'))['data'];
        self::assertSame([$kofi->uuid], array_column($found, 'id'));
        self::assertTrue($found[0]['email_verified']);

        $suspended = self::json($this->callAs($admin, 'GET', '/api/v1/admin/users?status=suspended'))['data'];
        self::assertSame(['Efua'], array_column($suspended, 'first_name'));

        $oldest = self::json($this->callAs($admin, 'GET', '/api/v1/admin/users?sort=oldest'))['data'];
        self::assertSame('Kofi', $oldest[0]['first_name']);

        self::assertSame(422, $this->callAs($admin, 'GET', '/api/v1/admin/users?status=banned')->getStatusCode());
    }

    public function testSuspendingNeedsAReasonSignsOutAuditsAndEmails(): void
    {
        $admin = $this->createUser(['role' => User::ROLE_ADMIN]);
        $user = $this->createUser(['locale' => 'fr', 'created_at' => '2026-11-20 08:00:00']);
        $path = '/api/v1/admin/users/' . $user->uuid . '/suspend';

        $missing = $this->callAs($admin, 'POST', $path, []);
        self::assertSame(422, $missing->getStatusCode());
        self::assertSame(422, $this->callAs($admin, 'POST', $path, ['reason' => 'x'])->getStatusCode());

        $done = $this->callAs($admin, 'POST', $path, ['reason' => 'Spam uploads']);
        self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());
        $data = self::json($done)['data'];
        self::assertSame('suspended', $data['status']);
        self::assertSame('suspended', $data['activity'][0]['type']);
        self::assertSame('Spam uploads', $data['activity'][0]['reason']);
        self::assertSame('admin', $data['activity'][0]['actor_role']);
        self::assertSame(['ai_calls_today' => 0, 'ai_calls_limit' => 40, 'ai_calls_this_month' => 0, 'storage_bytes' => 0, 'storage_limit_bytes' => 209715200], $data['usage']);

        $audit = $this->auditRows(AuditEvent::ADMIN_USER_SUSPENDED);
        self::assertCount(1, $audit);
        self::assertSame('Spam uploads', $audit[0]['reason']);
        self::assertSame($user->uuid, $audit[0]['target_id']);

        $mails = $this->mail->ofTemplate('account_suspended');
        self::assertCount(1, $mails);
        self::assertSame('fr', $mails[0]['locale']);
        self::assertSame('Spam uploads', $mails[0]['vars']['reason']);

        // The old token is revoked; the user is signed out.
        self::assertSame(401, $this->callAs($user, 'GET', '/api/v1/me')->getStatusCode());

        $again = $this->callAs($admin, 'POST', $path, ['reason' => 'Spam uploads']);
        self::assertSame(409, $again->getStatusCode());
        self::assertSame('INVALID_STATE', self::json($again)['error']['code']);

        $back = $this->callAs($admin, 'POST', '/api/v1/admin/users/' . $user->uuid . '/reactivate', ['reason' => 'Appeal accepted']);
        self::assertSame(200, $back->getStatusCode());
        self::assertSame('active', self::json($back)['data']['status']);
        self::assertCount(1, $this->mail->ofTemplate('account_reactivated'));
    }

    public function testAnAdminCannotActOnAnotherAdminOrThemselves(): void
    {
        $admin = $this->createUser(['role' => User::ROLE_ADMIN]);
        $other = $this->createUser(['role' => User::ROLE_ADMIN]);

        self::assertSame(403, $this->callAs($admin, 'GET', '/api/v1/admin/users/' . $other->uuid)->getStatusCode());
        self::assertSame(403, $this->callAs($admin, 'POST', '/api/v1/admin/users/' . $other->uuid . '/suspend', ['reason' => 'No reason'])->getStatusCode());
        self::assertSame(403, $this->callAs($admin, 'POST', '/api/v1/admin/users/' . $admin->uuid . '/delete', ['reason' => 'Leaving'])->getStatusCode());
        self::assertSame('active', $this->db()->fetchOne('SELECT status FROM users WHERE id = ?', [$other->id]));
        self::assertNotEmpty($this->auditRows(AuditEvent::SECURITY_FORBIDDEN));

        self::assertSame(404, $this->callAs($admin, 'POST', '/api/v1/admin/users/' . $other->uuid . '/promote', ['reason' => 'Because'])->getStatusCode());
    }

    public function testDeleteResetQuotaAndResendVerification(): void
    {
        $super = $this->createUser(['role' => User::ROLE_SUPER_ADMIN]);
        $user = $this->createUser();
        $pending = $this->createUser(['status' => User::STATUS_PENDING_VERIFICATION, 'email_verified_at' => null]);
        $this->db()->insert('usage_counters', ['user_id' => $user->id, 'day' => '2026-12-04', 'ai_requests' => 40, 'links_added' => 30]);
        $this->db()->insert('usage_counters', ['user_id' => $user->id, 'day' => '2026-12-01', 'ai_requests' => 5]);

        $detail = self::json($this->callAs($super, 'GET', '/api/v1/admin/users/' . $user->uuid))['data'];
        self::assertSame(40, $detail['usage']['ai_calls_today']);
        self::assertSame(45, $detail['usage']['ai_calls_this_month']);

        $reset = $this->callAs($super, 'POST', '/api/v1/admin/users/' . $user->uuid . '/reset-quota', ['reason' => 'Exam week']);
        self::assertSame(200, $reset->getStatusCode(), (string) $reset->getBody());
        self::assertSame(0, self::json($reset)['data']['usage']['ai_calls_today']);
        self::assertSame(5, self::json($reset)['data']['usage']['ai_calls_this_month']);
        self::assertCount(1, $this->auditRows(AuditEvent::ADMIN_USER_QUOTA_RESET));

        self::assertSame(409, $this->callAs($super, 'POST', '/api/v1/admin/users/' . $user->uuid . '/resend-verification', ['reason' => 'Lost mail'])->getStatusCode());
        $resent = $this->callAs($super, 'POST', '/api/v1/admin/users/' . $pending->uuid . '/resend-verification', ['reason' => 'Lost mail']);
        self::assertSame(200, $resent->getStatusCode(), (string) $resent->getBody());
        self::assertCount(1, $this->mail->ofTemplate('verify_email'));

        $deleted = $this->callAs($super, 'POST', '/api/v1/admin/users/' . $user->uuid . '/delete', ['reason' => 'GDPR request']);
        self::assertSame(200, $deleted->getStatusCode());
        self::assertSame('deleted', self::json($deleted)['data']['status']);
        // Still visible to the console, gone from sign-in.
        self::assertSame(200, $this->callAs($super, 'GET', '/api/v1/admin/users/' . $user->uuid)->getStatusCode());
        self::assertSame(401, $this->callAs($user, 'GET', '/api/v1/me')->getStatusCode());
    }

    public function testStatsHaveOneSignupBucketPerDay(): void
    {
        $admin = $this->createUser(['role' => User::ROLE_ADMIN, 'created_at' => '2026-12-03 09:00:00']);
        $this->createUser(['created_at' => '2026-12-04 00:30:00']);

        $stats = self::json($this->callAs($admin, 'GET', '/api/v1/admin/stats?days=7'))['data'];
        self::assertSame(7, $stats['days']);
        self::assertCount(7, $stats['signups_per_day']);
        self::assertSame(['day' => '2026-12-04', 'count' => 1], $stats['signups_per_day'][6]);
        self::assertSame(['day' => '2026-12-03', 'count' => 1], $stats['signups_per_day'][5]);
        self::assertSame(2, $stats['totals']['new_users']);
        self::assertSame(['total' => 0, 'failed' => 0, 'failure_rate' => 0], $stats['jobs']);

        self::assertSame(422, $this->callAs($admin, 'GET', '/api/v1/admin/stats?days=12')->getStatusCode());
    }

    public function testAdminsSeeTheirOwnAuditEntriesAndTheCsvIsSafe(): void
    {
        $admin = $this->createUser(['role' => User::ROLE_ADMIN]);
        $super = $this->createUser(['role' => User::ROLE_SUPER_ADMIN]);
        $user = $this->createUser();
        $other = $this->createUser();

        $this->callAs($admin, 'POST', '/api/v1/admin/users/' . $user->uuid . '/suspend', ['reason' => '=HYPERLINK("http://evil")']);
        $this->callAs($super, 'POST', '/api/v1/admin/users/' . $other->uuid . '/suspend', ['reason' => 'Abuse']);

        $mine = self::json($this->callAs($admin, 'GET', '/api/v1/admin/audit-logs'));
        self::assertSame(1, $mine['meta']['total']);
        self::assertSame($admin->uuid, $mine['data'][0]['actor']['id']);
        self::assertSame('203.0.113.10', $mine['data'][0]['ip']);

        $every = self::json($this->callAs($super, 'GET', '/api/v1/admin/audit-logs?action=admin.user'))['data'];
        self::assertCount(2, $every);
        $filtered = self::json($this->callAs($super, 'GET', '/api/v1/admin/audit-logs?target=' . $other->uuid))['data'];
        self::assertSame(['Abuse'], array_column($filtered, 'reason'));
        self::assertSame(0, self::json($this->callAs($super, 'GET', '/api/v1/admin/audit-logs?from=2026-12-05'))['meta']['total']);
        self::assertSame(422, $this->callAs($super, 'GET', '/api/v1/admin/audit-logs?from=2026-13-01')->getStatusCode());

        $csv = $this->callAs($admin, 'GET', '/api/v1/admin/audit-logs/export');
        self::assertSame(200, $csv->getStatusCode());
        self::assertStringStartsWith('text/csv', $csv->getHeaderLine('Content-Type'));
        $lines = array_values(array_filter(explode("\n", (string) $csv->getBody())));
        self::assertCount(2, $lines);
        self::assertStringStartsWith('created_at,action,actor_email', $lines[0]);
        self::assertStringContainsString("'=HYPERLINK", $lines[1]);
    }
}
