<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Disciplines get their own table (normal form): a project had one free-text
 * `discipline` column holding comma-separated names ("Public health, Social
 * life"). Now each name is stored once in `disciplines` and linked through
 * `project_disciplines` (in the order the user typed them). Existing values
 * are split on commas and moved across; the old column is dropped.
 */
final class Version20261205120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'disciplines + project_disciplines; move projects.discipline across and drop it';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE disciplines (
                id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL,
                name VARCHAR(80) NOT NULL,
                slug VARCHAR(80) NOT NULL,
                created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                PRIMARY KEY (id),
                UNIQUE KEY uniq_disciplines_slug (slug)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE project_disciplines (
                project_id BIGINT UNSIGNED NOT NULL,
                discipline_id BIGINT UNSIGNED NOT NULL,
                ordinal TINYINT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (project_id, discipline_id),
                KEY idx_project_disciplines_discipline (discipline_id),
                CONSTRAINT fk_project_disciplines_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE,
                CONSTRAINT fk_project_disciplines_discipline FOREIGN KEY (discipline_id) REFERENCES disciplines (id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        foreach ($this->connection->fetchAllAssociative("SELECT id, discipline FROM projects WHERE discipline IS NOT NULL AND discipline <> ''") as $row) {
            $ordinal = 0;
            foreach (self::names((string) $row['discipline']) as $name) {
                $slug = self::slug($name);
                $this->addSql('INSERT IGNORE INTO disciplines (name, slug) VALUES (?, ?)', [$name, $slug]);
                $this->addSql(
                    'INSERT IGNORE INTO project_disciplines (project_id, discipline_id, ordinal) SELECT ?, id, ? FROM disciplines WHERE slug = ?',
                    [(int) $row['id'], $ordinal++, $slug],
                );
            }
        }
        $this->addSql('ALTER TABLE projects DROP COLUMN discipline');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE projects ADD discipline VARCHAR(160) NULL AFTER research_question');
        $this->addSql(<<<'SQL'
            UPDATE projects p SET p.discipline = (
                SELECT LEFT(GROUP_CONCAT(d.name ORDER BY pd.ordinal SEPARATOR ', '), 160)
                FROM project_disciplines pd JOIN disciplines d ON d.id = pd.discipline_id
                WHERE pd.project_id = p.id
            )
            SQL);
        $this->addSql('DROP TABLE project_disciplines');
        $this->addSql('DROP TABLE disciplines');
    }

    /** @return list<string> */
    private static function names(string $value): array
    {
        $names = [];
        foreach (explode(',', $value) as $part) {
            $name = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $part)), 0, 80);
            if ($name !== '' && !isset($names[self::slug($name)])) {
                $names[self::slug($name)] = $name;
            }
        }

        return array_slice(array_values($names), 0, 5);
    }

    private static function slug(string $name): string
    {
        return mb_substr(mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name))), 0, 80);
    }
}
