<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * R2 research endpoints:
 * - themes.uuid: themes appear in URLs (PATCH /projects/{id}/themes/{themeId}), and URLs only use uuids;
 * - sources.methods_status (ai-service.md §6.1): `failed` means every LLM was down, so only those
 *   sources are sent to compare_methods again;
 * - syntheses.dropped_count: how many unsupported statements were removed ("N statements were removed").
 */
final class Version20261205100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'R2: themes.uuid, sources.methods_status, syntheses.dropped_count';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE themes ADD uuid CHAR(36) NULL AFTER id');
        $this->addSql('UPDATE themes SET uuid = UUID() WHERE uuid IS NULL');
        $this->addSql('ALTER TABLE themes MODIFY uuid CHAR(36) NOT NULL, ADD UNIQUE KEY uniq_themes_uuid (uuid)');
        $this->addSql("ALTER TABLE sources ADD methods_status ENUM('ok', 'not_found', 'failed') NULL AFTER page_count");
        $this->addSql('ALTER TABLE syntheses ADD dropped_count INT UNSIGNED NOT NULL DEFAULT 0 AFTER language');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE syntheses DROP COLUMN dropped_count');
        $this->addSql('ALTER TABLE sources DROP COLUMN methods_status');
        $this->addSql('ALTER TABLE themes DROP INDEX uniq_themes_uuid, DROP COLUMN uuid');
    }
}
