<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return "Relevés terrain des agents DEPPS : table etablissement_terrain (établissements absents de la base, avec GPS et photos)";
    }

    public function up(Schema $schema): void
    {
        if ($this->tableExists('etablissement_terrain')) {
            return;
        }

        $this->addSql(<<<'SQL'
            CREATE TABLE etablissement_terrain (
                id INT AUTO_INCREMENT NOT NULL,
                photo_facade_id INT DEFAULT NULL,
                photo_interieur1_id INT DEFAULT NULL,
                photo_interieur2_id INT DEFAULT NULL,
                etablissement_integre_id INT DEFAULT NULL,
                created_by_id INT DEFAULT NULL,
                updated_by_id INT DEFAULT NULL,
                nom VARCHAR(255) NOT NULL,
                adresse VARCHAR(500) NOT NULL,
                commune VARCHAR(100) DEFAULT NULL,
                quartier VARCHAR(100) DEFAULT NULL,
                whatsapp VARCHAR(50) DEFAULT NULL,
                latitude NUMERIC(10, 7) DEFAULT NULL,
                longitude NUMERIC(10, 7) DEFAULT NULL,
                precision_metres DOUBLE PRECISION DEFAULT NULL,
                statut VARCHAR(30) NOT NULL DEFAULT 'en_attente',
                agent_nom VARCHAR(150) DEFAULT NULL,
                commentaire LONGTEXT DEFAULT NULL,
                created_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
                updated_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
                INDEX IDX_ET_STATUT (statut),
                INDEX IDX_ET_PHOTO_FACADE (photo_facade_id),
                INDEX IDX_ET_PHOTO_INT1 (photo_interieur1_id),
                INDEX IDX_ET_PHOTO_INT2 (photo_interieur2_id),
                INDEX IDX_ET_ETAB (etablissement_integre_id),
                INDEX IDX_ET_CREATED_BY (created_by_id),
                INDEX IDX_ET_UPDATED_BY (updated_by_id),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);
        $this->addSql('ALTER TABLE etablissement_terrain ADD CONSTRAINT FK_ET_PHOTO_FACADE FOREIGN KEY (photo_facade_id) REFERENCES param_fichier (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE etablissement_terrain ADD CONSTRAINT FK_ET_PHOTO_INT1 FOREIGN KEY (photo_interieur1_id) REFERENCES param_fichier (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE etablissement_terrain ADD CONSTRAINT FK_ET_PHOTO_INT2 FOREIGN KEY (photo_interieur2_id) REFERENCES param_fichier (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE etablissement_terrain ADD CONSTRAINT FK_ET_ETAB FOREIGN KEY (etablissement_integre_id) REFERENCES membre_etablissement (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE etablissement_terrain ADD CONSTRAINT FK_ET_CREATED_BY FOREIGN KEY (created_by_id) REFERENCES utilisateur (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE etablissement_terrain ADD CONSTRAINT FK_ET_UPDATED_BY FOREIGN KEY (updated_by_id) REFERENCES utilisateur (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        if ($this->tableExists('etablissement_terrain')) {
            $this->addSql('DROP TABLE etablissement_terrain');
        }
    }

    private function tableExists(string $table): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            [$table]
        );
    }
}
