<?php

declare(strict_types=1);

namespace App\Tests\Projects;

use App\Shared\Mail\Mailer;
use App\Tests\P2DatabaseTestCase;
use App\Tests\Support\SpyMailer;
use App\Users\User;

/** Sharing (F18): members, invitations and accepting them. */
final class SharingTest extends P2DatabaseTestCase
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

    public function testTheOwnerInvitesAnEditorWhoAcceptsAndCanEdit(): void
    {
        $owner = $this->createUser(['first_name' => 'Kofi', 'last_name' => 'Boateng']);
        $editor = $this->createUser(['first_name' => 'Efua', 'last_name' => 'Asante', 'locale' => 'fr']);
        $project = $this->createProject($owner, 'Mobile money');

        $invited = $this->invite($owner, $project['id'], strtoupper($editor->email), 'editor');
        self::assertSame(201, $invited->getStatusCode(), (string) $invited->getBody());
        $data = self::json($invited)['data'];
        self::assertSame('invited', $data['member']['status']);
        self::assertSame(mb_strtolower($editor->email), $data['member']['email']);
        self::assertNull($data['member']['name']);
        self::assertSame('2026-12-11T01:00:00+00:00', $data['member']['expires_at']);
        self::assertStringContainsString('/app/invitations/accept?token=', $data['invite_link']);

        $mails = $this->mail->ofTemplate('project_invite');
        self::assertCount(1, $mails);
        self::assertSame('fr', $mails[0]['locale']);
        self::assertSame('Kofi Boateng', $mails[0]['vars']['inviter_name']);
        self::assertSame('Mobile money', $mails[0]['vars']['project_title']);
        self::assertSame($data['invite_link'], $mails[0]['vars']['link']);

        $accepted = $this->accept($editor, $this->mail->lastToken('project_invite'));
        self::assertSame(200, $accepted->getStatusCode(), (string) $accepted->getBody());
        self::assertSame('editor', self::json($accepted)['data']['role']);

        $shared = self::json($this->callAs($editor, 'GET', '/api/v1/projects?scope=shared'))['data'];
        self::assertSame([$project['id']], array_column($shared, 'id'));
        $edit = $this->callAs($editor, 'PATCH', '/api/v1/projects/' . $project['id'], ['title' => 'Mobile money in Ghana']);
        self::assertSame(200, $edit->getStatusCode());

        $members = self::json($this->callAs($owner, 'GET', '/api/v1/projects/' . $project['id'] . '/members'))['data'];
        self::assertSame(['name' => 'Kofi Boateng', 'email' => $owner->email], $members['owner']);
        self::assertSame('accepted', $members['members'][0]['status']);
        self::assertSame('Efua Asante', $members['members'][0]['name']);
        self::assertNull($members['members'][0]['expires_at']);
    }

    public function testAViewerReadsButCannotEdit(): void
    {
        $owner = $this->createUser();
        $viewer = $this->createUser();
        $project = $this->createProject($owner);
        $this->invite($owner, $project['id'], $viewer->email, 'viewer');
        $this->accept($viewer, $this->mail->lastToken('project_invite'));

        $show = $this->callAs($viewer, 'GET', '/api/v1/projects/' . $project['id']);
        self::assertSame('viewer', self::json($show)['data']['role']);
        self::assertSame(404, $this->callAs($viewer, 'PATCH', '/api/v1/projects/' . $project['id'], ['title' => 'Mine now'])->getStatusCode());
    }

    public function testSomeoneWithoutAnAccountIsInvitedAndAcceptsAfterSigningUp(): void
    {
        $owner = $this->createUser();
        $project = $this->createProject($owner);
        $this->invite($owner, $project['id'], 'new.colleague@example.com', 'viewer');
        $mail = $this->mail->ofTemplate('project_invite')[0];
        self::assertNull($mail['vars']['first_name']);
        self::assertSame('en', $mail['locale'], 'the project language');

        $colleague = $this->createUser(['email' => 'new.colleague@example.com']);
        self::assertSame(200, $this->accept($colleague, $this->mail->lastToken('project_invite'))->getStatusCode());
    }

    public function testOnlyTheInvitedAccountCanAcceptAndOnlyOnce(): void
    {
        $owner = $this->createUser();
        $invitee = $this->createUser();
        $other = $this->createUser();
        $project = $this->createProject($owner);
        $this->invite($owner, $project['id'], $invitee->email, 'editor');
        $token = $this->mail->lastToken('project_invite');

        $wrong = $this->accept($other, $token);
        self::assertSame(403, $wrong->getStatusCode());
        self::assertSame('FORBIDDEN', self::json($wrong)['error']['code']);
        self::assertStringContainsString(mb_strtolower($invitee->email), self::json($wrong)['error']['message']);
        self::assertSame(404, $this->callAs($other, 'GET', '/api/v1/projects/' . $project['id'])->getStatusCode());

        self::assertSame(200, $this->accept($invitee, $token)->getStatusCode());
        self::assertSame(400, $this->accept($invitee, $token)->getStatusCode(), 'a used link');
        self::assertSame(400, $this->accept($invitee, 'not-a-real-token')->getStatusCode());
        self::assertSame(400, $this->accept($owner, $token)->getStatusCode());
    }

    public function testAnExpiredInvitationIsShownAsExpiredAndCanBeSentAgain(): void
    {
        $owner = $this->createUser();
        $invitee = $this->createUser();
        $project = $this->createProject($owner);
        $this->invite($owner, $project['id'], $invitee->email, 'viewer');
        $old = $this->mail->lastToken('project_invite');
        $this->db()->executeStatement("UPDATE project_members SET invite_expires_at = '2026-12-04 00:59:59.000'");

        self::assertSame(400, $this->accept($invitee, $old)->getStatusCode());
        $members = self::json($this->callAs($owner, 'GET', '/api/v1/projects/' . $project['id'] . '/members'))['data']['members'];
        self::assertSame('expired', $members[0]['status']);

        $again = $this->invite($owner, $project['id'], $invitee->email, 'editor');
        self::assertSame(201, $again->getStatusCode());
        self::assertSame($members[0]['id'], self::json($again)['data']['member']['id'], 'the same row, sent again');
        self::assertSame('editor', self::json($again)['data']['member']['role']);
        self::assertSame(400, $this->accept($invitee, $old)->getStatusCode(), 'the old link stops working');
        self::assertSame('editor', self::json($this->accept($invitee, $this->mail->lastToken('project_invite')))['data']['role']);
    }

    public function testInvitingYourselfOrAnExistingMemberIsRefused(): void
    {
        $owner = $this->createUser();
        $member = $this->createUser();
        $project = $this->createProject($owner);

        $self = $this->invite($owner, $project['id'], $owner->email, 'editor');
        self::assertSame(422, $self->getStatusCode());
        self::assertArrayHasKey('email', self::json($self)['error']['fields']);

        $this->invite($owner, $project['id'], $member->email, 'viewer');
        $this->accept($member, $this->mail->lastToken('project_invite'));
        self::assertSame(409, $this->invite($owner, $project['id'], $member->email, 'editor')->getStatusCode());

        foreach ([['email' => 'not-an-email', 'role' => 'editor'], ['email' => 'a@example.com', 'role' => 'owner'], ['role' => 'viewer']] as $body) {
            $bad = $this->callAs($owner, 'POST', '/api/v1/projects/' . $project['id'] . '/members', $body);
            self::assertSame(422, $bad->getStatusCode(), json_encode($body, JSON_THROW_ON_ERROR));
        }
    }

    public function testRemovingAMemberEndsTheirAccessAndTheyCanBeInvitedAgain(): void
    {
        $owner = $this->createUser();
        $member = $this->createUser();
        $project = $this->createProject($owner);
        $this->invite($owner, $project['id'], $member->email, 'editor');
        $this->accept($member, $this->mail->lastToken('project_invite'));
        $memberId = self::json($this->callAs($owner, 'GET', '/api/v1/projects/' . $project['id'] . '/members'))['data']['members'][0]['id'];

        $removed = $this->callAs($owner, 'DELETE', '/api/v1/projects/' . $project['id'] . '/members/' . $memberId);
        self::assertSame(204, $removed->getStatusCode());
        self::assertSame(404, $this->callAs($member, 'GET', '/api/v1/projects/' . $project['id'])->getStatusCode());
        self::assertSame([], self::json($this->callAs($owner, 'GET', '/api/v1/projects/' . $project['id'] . '/members'))['data']['members']);
        self::assertSame(404, $this->callAs($owner, 'DELETE', '/api/v1/projects/' . $project['id'] . '/members/' . $memberId)->getStatusCode());

        self::assertSame(201, $this->invite($owner, $project['id'], $member->email, 'viewer')->getStatusCode());
        self::assertSame('viewer', self::json($this->accept($member, $this->mail->lastToken('project_invite')))['data']['role']);
    }

    public function testCancellingAnInvitationMakesItsLinkUseless(): void
    {
        $owner = $this->createUser();
        $invitee = $this->createUser();
        $project = $this->createProject($owner);
        $memberId = self::json($this->invite($owner, $project['id'], $invitee->email, 'viewer'))['data']['member']['id'];

        $this->callAs($owner, 'DELETE', '/api/v1/projects/' . $project['id'] . '/members/' . $memberId);
        self::assertSame(400, $this->accept($invitee, $this->mail->lastToken('project_invite'))->getStatusCode());
    }

    public function testOnlyTheOwnerManagesSharing(): void
    {
        $owner = $this->createUser();
        $editor = $this->createUser();
        $stranger = $this->createUser();
        $project = $this->createProject($owner);
        $this->invite($owner, $project['id'], $editor->email, 'editor');
        $this->accept($editor, $this->mail->lastToken('project_invite'));
        $memberId = self::json($this->callAs($owner, 'GET', '/api/v1/projects/' . $project['id'] . '/members'))['data']['members'][0]['id'];

        foreach ([$editor, $stranger] as $user) {
            self::assertSame(404, $this->callAs($user, 'GET', '/api/v1/projects/' . $project['id'] . '/members')->getStatusCode());
            self::assertSame(404, $this->invite($user, $project['id'], 'someone@example.com', 'viewer')->getStatusCode());
            self::assertSame(404, $this->callAs($user, 'DELETE', '/api/v1/projects/' . $project['id'] . '/members/' . $memberId)->getStatusCode());
        }
        self::assertSame(401, $this->request('GET', '/api/v1/projects/' . $project['id'] . '/members')->getStatusCode());
    }

    public function testNoEmailWhenTheInviteeTurnedInvitationEmailsOff(): void
    {
        $owner = $this->createUser();
        $quiet = $this->createUser(['notification_prefs' => json_encode(['project_invite' => false], JSON_THROW_ON_ERROR)]);
        $project = $this->createProject($owner);

        $invited = $this->invite($owner, $project['id'], $quiet->email, 'viewer');
        self::assertSame(201, $invited->getStatusCode());
        self::assertSame([], $this->mail->ofTemplate('project_invite'));
        $link = self::json($invited)['data']['invite_link'];
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
        self::assertSame(200, $this->accept($quiet, (string) $query['token'])->getStatusCode(), 'the owner can pass the link on');
    }

    public function testAProjectHasAtMostTwentyMembersAndInvitations(): void
    {
        $owner = $this->createUser();
        $project = $this->createProject($owner);
        for ($i = 1; $i <= 20; ++$i) {
            self::assertSame(201, $this->invite($owner, $project['id'], "person{$i}@example.com", 'viewer')->getStatusCode());
        }

        $full = $this->invite($owner, $project['id'], 'one.more@example.com', 'viewer');
        self::assertSame(409, $full->getStatusCode());
        self::assertStringContainsString('20', self::json($full)['error']['message']);
        self::assertSame(201, $this->invite($owner, $project['id'], 'person1@example.com', 'editor')->getStatusCode(), 'sending one again is fine');
    }

    private function invite(User $owner, string $projectId, string $email, string $role): \Psr\Http\Message\ResponseInterface
    {
        return $this->callAs($owner, 'POST', '/api/v1/projects/' . $projectId . '/members', ['email' => $email, 'role' => $role]);
    }

    private function accept(User $user, string $token): \Psr\Http\Message\ResponseInterface
    {
        return $this->callAs($user, 'POST', '/api/v1/invites/accept', ['token' => $token]);
    }
}
