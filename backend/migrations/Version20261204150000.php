<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'P2: persist AI job payloads and polling timestamps';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE ai_jobs
                ADD payload JSON NULL,
                ADD last_polled_at DATETIME(3) NULL,
                ADD updated_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)
                    ON UPDATE CURRENT_TIMESTAMP(3)
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE ai_jobs
                DROP COLUMN updated_at,
                DROP COLUMN last_polled_at,
                DROP COLUMN payload
            SQL);
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
