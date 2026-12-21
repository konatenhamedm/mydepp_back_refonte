<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Tarifs des établissements par couple (niveau d'intervention, nature d'établissement).
 * Table vide à la création : tant qu'aucun tarif n'est saisi, le montant du niveau d'intervention s'applique.
 */
final class Version20261222100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return "Table tarif_etablissement (niveau d'intervention x nature d'établissement)";
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('tarif_etablissement')) {
            $this->write('Table déjà présente : rien à faire.');

            return;
        }

        $this->addSql('CREATE TABLE tarif_etablissement (
            id INT AUTO_INCREMENT NOT NULL,
            niveau_intervention_id INT NOT NULL,
            nature_etablissement_id INT NOT NULL,
            created_by_id INT DEFAULT NULL,
            updated_by_id INT DEFAULT NULL,
            montant VARCHAR(255) NOT NULL,
            montant_renouvellement VARCHAR(255) DEFAULT NULL,
            created_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\',
            updated_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\',
            INDEX IDX_TARIF_ETAB_NIVEAU (niveau_intervention_id),
            INDEX IDX_TARIF_ETAB_NATURE (nature_etablissement_id),
            INDEX IDX_TARIF_ETAB_CREATED_BY (created_by_id),
            INDEX IDX_TARIF_ETAB_UPDATED_BY (updated_by_id),
            UNIQUE INDEX uniq_tarif_niveau_nature (niveau_intervention_id, nature_etablissement_id),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE tarif_etablissement ADD CONSTRAINT FK_TARIF_ETAB_NIVEAU FOREIGN KEY (niveau_intervention_id) REFERENCES niveau_intervention (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE tarif_etablissement ADD CONSTRAINT FK_TARIF_ETAB_NATURE FOREIGN KEY (nature_etablissement_id) REFERENCES nature_etablissement (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE tarif_etablissement ADD CONSTRAINT FK_TARIF_ETAB_CREATED_BY FOREIGN KEY (created_by_id) REFERENCES utilisateur (id)');
        $this->addSql('ALTER TABLE tarif_etablissement ADD CONSTRAINT FK_TARIF_ETAB_UPDATED_BY FOREIGN KEY (updated_by_id) REFERENCES utilisateur (id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE tarif_etablissement');
    }
}
