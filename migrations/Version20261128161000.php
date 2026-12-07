<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261128161000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return "Retrait des cartes professionnelles : table modele_message_retrait (templates d'e-mails personnalisables) et colonnes de suivi d'envoi/retrait sur membre_professionnel";
    }

    public function up(Schema $schema): void
    {
        if (!$this->tableExists('modele_message_retrait')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE modele_message_retrait (
                    id INT AUTO_INCREMENT NOT NULL,
                    created_by_id INT DEFAULT NULL,
                    updated_by_id INT DEFAULT NULL,
                    titre VARCHAR(150) NOT NULL,
                    type VARCHAR(50) NOT NULL,
                    sujet VARCHAR(255) NOT NULL,
                    badge VARCHAR(100) DEFAULT NULL,
                    contenu LONGTEXT NOT NULL,
                    est_par_defaut TINYINT(1) NOT NULL DEFAULT 0,
                    actif TINYINT(1) NOT NULL DEFAULT 1,
                    created_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
                    updated_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
                    INDEX IDX_MMR_TYPE (type),
                    INDEX IDX_MMR_CREATED_BY (created_by_id),
                    INDEX IDX_MMR_UPDATED_BY (updated_by_id),
                    PRIMARY KEY(id)
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);
            $this->addSql('ALTER TABLE modele_message_retrait ADD CONSTRAINT FK_MMR_CREATED_BY FOREIGN KEY (created_by_id) REFERENCES utilisateur (id) ON DELETE SET NULL');
            $this->addSql('ALTER TABLE modele_message_retrait ADD CONSTRAINT FK_MMR_UPDATED_BY FOREIGN KEY (updated_by_id) REFERENCES utilisateur (id) ON DELETE SET NULL');

            $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
            $this->addSql(
                'INSERT INTO modele_message_retrait (titre, type, sujet, badge, contenu, est_par_defaut, actif, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?), (?, ?, ?, ?, ?, ?, ?, ?, ?), (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    'Carte prête — Convocation standard (Porte 16)',
                    'carte_prete',
                    'Votre carte professionnelle est prête - DEPPS',
                    'Carte professionnelle prête',
                    "À l'issue de la session du comité de recensement, votre demande a obtenu une suite favorable.\n\nÀ cet effet, vous êtes prié(e) de passer à la Direction des Établissements Privés et des Professions Sanitaires (DEPPS), porte 16, muni(e) d'une pièce d'identité, pour retirer votre carte professionnelle ({code}).",
                    1,
                    1,
                    $now,
                    $now,
                    'Relance — Carte professionnelle en attente de retrait',
                    'carte_prete',
                    'Rappel : Retrait de votre carte professionnelle - DEPPS',
                    'Rappel retrait de carte',
                    "Votre carte professionnelle ({profession} — {code}) est disponible et en attente de retrait dans nos locaux.\n\nNous vous invitons à passer la retirer dans les meilleurs délais à la Direction des Établissements Privés et des Professions Sanitaires (DEPPS), porte 16.",
                    0,
                    1,
                    $now,
                    $now,
                    'Dossier incomplet — Demande de régularisation',
                    'dossier_incomplet',
                    'Votre dossier est incomplet - DEPPS',
                    'Dossier incomplet',
                    "Après examen par nos services, votre dossier a été jugé incomplet.\n\n{motif}\n\nNous vous invitons à vous connecter à votre espace E-DEPPS pour compléter votre dossier dans les meilleurs délais.",
                    1,
                    1,
                    $now,
                    $now,
                ]
            );
        }

        $columns = [
            'email_retrait_envoye_at' => 'DATETIME DEFAULT NULL',
            'nb_relances_retrait' => 'INT DEFAULT 0',
            'dernier_modele_retrait' => 'VARCHAR(255) DEFAULT NULL',
            'carte_retiree' => 'TINYINT(1) DEFAULT 0',
            'carte_retiree_at' => 'DATETIME DEFAULT NULL',
            'carte_retiree_par' => 'VARCHAR(255) DEFAULT NULL',
            'retrait_observation' => 'VARCHAR(255) DEFAULT NULL',
        ];

        foreach ($columns as $col => $def) {
            if (!$this->columnExists('membre_professionnel', $col)) {
                $this->addSql("ALTER TABLE membre_professionnel ADD {$col} {$def}");
            }
        }

        if (!$this->indexExists('membre_professionnel', 'IDX_PRO_EMAIL_RETRAIT')) {
            $this->addSql('CREATE INDEX IDX_PRO_EMAIL_RETRAIT ON membre_professionnel (email_retrait_envoye_at, carte_retiree)');
        }
    }

    public function down(Schema $schema): void
    {
        if ($this->indexExists('membre_professionnel', 'IDX_PRO_EMAIL_RETRAIT')) {
            $this->addSql('DROP INDEX IDX_PRO_EMAIL_RETRAIT ON membre_professionnel');
        }

        foreach ([
            'retrait_observation',
            'carte_retiree_par',
            'carte_retiree_at',
            'carte_retiree',
            'dernier_modele_retrait',
            'nb_relances_retrait',
            'email_retrait_envoye_at',
        ] as $col) {
            if ($this->columnExists('membre_professionnel', $col)) {
                $this->addSql("ALTER TABLE membre_professionnel DROP COLUMN {$col}");
            }
        }

        if ($this->tableExists('modele_message_retrait')) {
            $this->addSql('DROP TABLE modele_message_retrait');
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
