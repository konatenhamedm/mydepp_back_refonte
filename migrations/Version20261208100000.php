<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Mission terrain « géolocalisation de pose de plaque d'immatriculation » : position GPS relevée
 * par l'agent à l'emplacement de la plaque et téléphone de l'établissement, sur plaque_immatriculation.
 * Rejouable sans risque : chaque colonne n'est ajoutée que si elle manque.
 */
final class Version20261208100000 extends AbstractMigration
{
    private const TABLE = 'plaque_immatriculation';

    private const COLONNES = [
        'pose_latitude' => 'DOUBLE PRECISION DEFAULT NULL',
        'pose_longitude' => 'DOUBLE PRECISION DEFAULT NULL',
        'pose_precision_metres' => 'DOUBLE PRECISION DEFAULT NULL',
        'pose_agent_nom' => 'VARCHAR(150) DEFAULT NULL',
        'pose_date' => "DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)'",
        'telephone_etablissement' => 'VARCHAR(30) DEFAULT NULL',
    ];

    public function getDescription(): string
    {
        return 'Géolocalisation de pose des plaques d’immatriculation (GPS de l’agent, téléphone de l’établissement)';
    }

    public function up(Schema $schema): void
    {
        if (!$this->tableExists(self::TABLE)) {
            return;
        }
        foreach (self::COLONNES as $colonne => $definition) {
            if (!$this->columnExists(self::TABLE, $colonne)) {
                $this->addSql(sprintf('ALTER TABLE %s ADD %s %s', self::TABLE, $colonne, $definition));
            }
        }
    }

    public function down(Schema $schema): void
    {
        foreach (array_keys(self::COLONNES) as $colonne) {
            if ($this->columnExists(self::TABLE, $colonne)) {
                $this->addSql(sprintf('ALTER TABLE %s DROP COLUMN %s', self::TABLE, $colonne));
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
}
