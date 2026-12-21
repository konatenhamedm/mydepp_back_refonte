<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Inscription des établissements : lien Nature d'établissement → Niveau d'intervention.
 *
 * Ajoute la colonne vide : aucun niveau n'est rattaché par la migration, car la correspondance
 * officielle revient à la DEPPS (saisie dans Paramètres → Niveaux d'intervention).
 * Rejouable sans risque : la colonne n'est créée que si elle manque.
 */
final class Version20261221100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return "Rattachement d'un niveau d'intervention à une nature d'établissement";
    }

    public function up(Schema $schema): void
    {
        if ($schema->getTable('niveau_intervention')->hasColumn('nature_etablissement_id')) {
            $this->write('Colonne déjà présente : rien à faire.');

            return;
        }

        $this->addSql('ALTER TABLE niveau_intervention ADD nature_etablissement_id INT DEFAULT NULL');
        $this->addSql('CREATE INDEX IDX_AB97CF31837FB87C ON niveau_intervention (nature_etablissement_id)');
        $this->addSql('ALTER TABLE niveau_intervention ADD CONSTRAINT FK_AB97CF31837FB87C FOREIGN KEY (nature_etablissement_id) REFERENCES nature_etablissement (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE niveau_intervention DROP FOREIGN KEY FK_AB97CF31837FB87C');
        $this->addSql('DROP INDEX IDX_AB97CF31837FB87C ON niveau_intervention');
        $this->addSql('ALTER TABLE niveau_intervention DROP COLUMN nature_etablissement_id');
    }
}
