<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207100000 extends AbstractMigration
{
    private const TABLES = [
        'geolocalisation_terrain' => 'IDX_GT_TYPE_TERRAIN',
        'etablissement_terrain' => 'IDX_ET_TYPE_TERRAIN',
    ];

    public function getDescription(): string
    {
        return 'Type de mission terrain (IGS, contrôle, conformité) sur les relevés terrain';
    }

    public function up(Schema $schema): void
    {
        foreach (self::TABLES as $table => $index) {
            if (!$this->tableExists($table)) {
                continue;
            }
            if (!$this->columnExists($table, 'type_terrain')) {
                $this->addSql("ALTER TABLE {$table} ADD type_terrain VARCHAR(40) DEFAULT NULL");
            }
            if (!$this->indexExists($table, $index)) {
                $this->addSql("CREATE INDEX {$index} ON {$table} (type_terrain)");
            }
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::TABLES as $table => $index) {
            if ($this->indexExists($table, $index)) {
                $this->addSql("DROP INDEX {$index} ON {$table}");
            }
            if ($this->columnExists($table, 'type_terrain')) {
                $this->addSql("ALTER TABLE {$table} DROP COLUMN type_terrain");
            }
        }
    }

    private function tableExists(string $table): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            [$table]
        );
    }

    private function columnExists(string $table, string $column): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
            [$table, $column]
        );
    }

    private function indexExists(string $table, string $index): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?',
            [$table, $index]
        );
    }
}
