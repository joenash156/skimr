<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Notifications (R5):
 * - notifications.uuid: API ids are never numeric.
 * - ai_jobs.notified_at: set once a finished source job has been reported in a
 *   "Your sources are ready" batch, so each source is reported exactly once (spec 15.2).
 *   Jobs that finished before this migration count as reported.
 */
final class Version20261206090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'notifications.uuid, ai_jobs.notified_at';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE notifications ADD uuid CHAR(36) NULL AFTER id');
        $this->addSql('UPDATE notifications SET uuid = UUID() WHERE uuid IS NULL');
        $this->addSql('ALTER TABLE notifications MODIFY uuid CHAR(36) NOT NULL, ADD UNIQUE KEY uniq_notifications_uuid (uuid)');
        $this->addSql('ALTER TABLE ai_jobs ADD notified_at DATETIME(3) NULL AFTER finished_at');
        $this->addSql("UPDATE ai_jobs SET notified_at = finished_at WHERE status IN ('succeeded', 'failed', 'cancelled')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ai_jobs DROP COLUMN notified_at');
        $this->addSql('ALTER TABLE notifications DROP INDEX uniq_notifications_uuid, DROP COLUMN uuid');
    }
}
