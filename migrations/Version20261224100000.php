<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Suppression logique des référentiels : colonne « actif » + libellés des référentiels territoriaux
 * et des natures d'établissement harmonisés en MAJUSCULES.
 */
final class Version20261224100000 extends AbstractMigration
{
    private const TABLES = [
        'admin_document', 'certification_qualite', 'civilite', 'code_generateur', 'commune', 'destinateur',
        'direction', 'district', 'genre', 'libelle_groupe', 'lieu_diplome', 'nature_etablissement',
        'niveau_formation', 'niveau_intervention', 'ordre', 'organisme_enregistrement', 'pays', 'profession',
        'racine_sequence', 'region', 'responsabilite_medicolegale', 'service', 'situation_professionnelle',
        'specialite', 'status_pro', 'statut_juridique', 'type_autre_document', 'type_demande_etablissement',
        'type_diplome', 'type_document', 'type_etablissement', 'type_organisation', 'type_personne',
        'type_profession', 'ville',
    ];

    /** Référentiels dont le libellé est normalisé en majuscules. */
    private const A_MAJUSCULES = [
        'district', 'region', 'ville', 'commune', 'nature_etablissement', 'direction', 'pays',
        'statut_juridique', 'niveau_intervention', 'type_etablissement',
    ];

    public function getDescription(): string
    {
        return 'Colonne actif sur les référentiels (suppression logique) et libellés territoriaux en majuscules';
    }

    public function up(Schema $schema): void
    {
        foreach (self::TABLES as $table) {
            if (!$schema->hasTable($table) || $schema->getTable($table)->hasColumn('actif')) {
                continue;
            }
            $this->addSql(sprintf('ALTER TABLE `%s` ADD actif TINYINT(1) DEFAULT 1 NOT NULL', $table));
        }

        foreach (self::A_MAJUSCULES as $table) {
            if ($schema->hasTable($table) && $schema->getTable($table)->hasColumn('libelle')) {
                $this->addSql(sprintf('UPDATE `%s` SET libelle = UPPER(TRIM(libelle)) WHERE libelle IS NOT NULL', $table));
            }
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::TABLES as $table) {
            if ($schema->hasTable($table) && $schema->getTable($table)->hasColumn('actif')) {
                $this->addSql(sprintf('ALTER TABLE `%s` DROP actif', $table));
            }
        }
    }
}
