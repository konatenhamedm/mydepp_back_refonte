<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return "Journal des géolocalisations terrain d'établissements existants (agent, GPS, photos)";
    }

    public function up(Schema $schema): void
    {
        if ($this->tableExists('geolocalisation_terrain')) {
            return;
        }

        $this->addSql(<<<'SQL'
            CREATE TABLE geolocalisation_terrain (
                id INT AUTO_INCREMENT NOT NULL,
                etablissement_id INT NOT NULL,
                photo_facade_id INT DEFAULT NULL,
                photo_interieur1_id INT DEFAULT NULL,
                photo_interieur2_id INT DEFAULT NULL,
                agent_nom VARCHAR(150) NOT NULL,
                latitude NUMERIC(10, 7) NOT NULL,
                longitude NUMERIC(10, 7) NOT NULL,
                precision_metres DOUBLE PRECISION DEFAULT NULL,
                created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
                INDEX IDX_GT_ETAB (etablissement_id),
                INDEX IDX_GT_PHOTO_FACADE (photo_facade_id),
                INDEX IDX_GT_PHOTO_INT1 (photo_interieur1_id),
                INDEX IDX_GT_PHOTO_INT2 (photo_interieur2_id),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);
        $this->addSql('ALTER TABLE geolocalisation_terrain ADD CONSTRAINT FK_GT_ETAB FOREIGN KEY (etablissement_id) REFERENCES membre_etablissement (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE geolocalisation_terrain ADD CONSTRAINT FK_GT_PHOTO_FACADE FOREIGN KEY (photo_facade_id) REFERENCES param_fichier (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE geolocalisation_terrain ADD CONSTRAINT FK_GT_PHOTO_INT1 FOREIGN KEY (photo_interieur1_id) REFERENCES param_fichier (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE geolocalisation_terrain ADD CONSTRAINT FK_GT_PHOTO_INT2 FOREIGN KEY (photo_interieur2_id) REFERENCES param_fichier (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        if ($this->tableExists('geolocalisation_terrain')) {
            $this->addSql('DROP TABLE geolocalisation_terrain');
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
