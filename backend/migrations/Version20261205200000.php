<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Sharing (F18): a member row gets a public `uuid` (API paths never expose
 * numeric ids) and `invite_expires_at` (invitations last 7 days, spec 15.2).
 * The token hash becomes unique so accepting can look it up directly.
 */
final class Version20261205200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'project_members: uuid, invite_expires_at, unique invite_token_hash';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE project_members ADD uuid CHAR(36) NULL AFTER id, ADD invite_expires_at DATETIME(3) NULL AFTER invite_token_hash');
        $this->addSql('UPDATE project_members SET uuid = UUID() WHERE uuid IS NULL');
        $this->addSql('ALTER TABLE project_members MODIFY uuid CHAR(36) NOT NULL, ADD UNIQUE KEY uniq_project_members_uuid (uuid), ADD UNIQUE KEY uniq_project_members_token (invite_token_hash)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE project_members DROP INDEX uniq_project_members_token, DROP INDEX uniq_project_members_uuid, DROP COLUMN invite_expires_at, DROP COLUMN uuid');
    }
}
