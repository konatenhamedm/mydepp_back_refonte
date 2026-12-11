<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Espace DAF / Comptabilité :
 * - registre unique des mouvements (mouvement_financier), alimenté par l'application ;
 * - cycle complet des reversements sur la table retrait (validé → exécuté → reçu) ;
 * - relevés importés, rapprochements et clôtures mensuelles ;
 * - piste d'audit des données financières.
 *
 * Les retraits déjà « validés » (sens historique : décaissés) passent au statut « execute »,
 * avec leur date de traitement comme date d'exécution : ils restent déduits du solde.
 * Rejouable sans risque : chaque table / colonne n'est créée que si elle manque.
 */
final class Version20261211100000 extends AbstractMigration
{
    private const DT = "DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)'";
    private const DT_NULL = "DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)'";
    private const FIN = 'DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB';

    private const COLONNES_RETRAIT = [
        'mode' => "VARCHAR(20) DEFAULT 'MOBILE_MONEY' NOT NULL",
        'canal' => 'VARCHAR(20) DEFAULT NULL',
        'beneficiaire' => 'VARCHAR(255) DEFAULT NULL',
        'motif' => 'LONGTEXT DEFAULT NULL',
        'compte_source' => "VARCHAR(20) DEFAULT 'MTN_MOMO' NOT NULL",
        'valide_par_nom' => 'VARCHAR(150) DEFAULT NULL',
        'valide_at' => self::DT_NULL,
        'execute_par_nom' => 'VARCHAR(150) DEFAULT NULL',
        'execute_at' => self::DT_NULL,
        'reference_execution' => 'VARCHAR(120) DEFAULT NULL',
        'piece_execution_id' => 'INT DEFAULT NULL',
        'recu_par_nom' => 'VARCHAR(150) DEFAULT NULL',
        'recu_at' => self::DT_NULL,
        'piece_reception_id' => 'INT DEFAULT NULL',
        'annule_at' => self::DT_NULL,
    ];

    public function getDescription(): string
    {
        return 'Espace DAF : registre des mouvements, cycle des reversements, rapprochement bancaire, piste d’audit';
    }

    public function up(Schema $schema): void
    {
        if (!$this->tableExists('piece_financiere')) {
            $this->addSql('CREATE TABLE piece_financiere (
                id INT AUTO_INCREMENT NOT NULL,
                nom_fichier VARCHAR(255) NOT NULL,
                type_mime VARCHAR(100) NOT NULL,
                taille INT NOT NULL,
                empreinte VARCHAR(64) NOT NULL,
                contenu LONGBLOB NOT NULL,
                depose_par_nom VARCHAR(150) DEFAULT NULL,
                created_at ' . self::DT . ',
                PRIMARY KEY(id)
            ) ' . self::FIN);
        }

        $nouveauxChampsRetrait = false;
        if ($this->tableExists('retrait')) {
            foreach (self::COLONNES_RETRAIT as $colonne => $definition) {
                if (!$this->columnExists('retrait', $colonne)) {
                    $this->addSql(sprintf('ALTER TABLE retrait ADD %s %s', $colonne, $definition));
                    $nouveauxChampsRetrait = true;
                }
            }
            if ($nouveauxChampsRetrait) {
                $this->addSql(
                    "UPDATE retrait SET statut = 'execute',
                            valide_par_nom = traite_par_nom, valide_at = traite_at,
                            execute_par_nom = traite_par_nom, execute_at = COALESCE(traite_at, updated_at, created_at),
                            mode = 'MOBILE_MONEY', canal = 'MTN_MOMO', beneficiaire = telephone
                     WHERE statut = 'valide'"
                );
                $this->addSql("UPDATE retrait SET beneficiaire = telephone WHERE beneficiaire IS NULL");
                $this->addSql('CREATE INDEX IDX_D9846A51A63867F6 ON retrait (piece_execution_id)');
                $this->addSql('CREATE INDEX IDX_D9846A518D3EEDE0 ON retrait (piece_reception_id)');
                $this->addSql('ALTER TABLE retrait ADD CONSTRAINT FK_RETRAIT_PIECE_EXECUTION FOREIGN KEY (piece_execution_id) REFERENCES piece_financiere (id) ON DELETE RESTRICT');
                $this->addSql('ALTER TABLE retrait ADD CONSTRAINT FK_RETRAIT_PIECE_RECEPTION FOREIGN KEY (piece_reception_id) REFERENCES piece_financiere (id) ON DELETE RESTRICT');
            }
        }

        if (!$this->tableExists('mouvement_financier')) {
            $this->addSql('CREATE TABLE mouvement_financier (
                id INT AUTO_INCREMENT NOT NULL,
                transaction_id INT DEFAULT NULL,
                retrait_id INT DEFAULT NULL,
                reference VARCHAR(30) NOT NULL,
                type VARCHAR(20) NOT NULL,
                sens SMALLINT NOT NULL,
                montant BIGINT NOT NULL,
                date_mouvement ' . self::DT . ',
                compte VARCHAR(20) NOT NULL,
                canal VARCHAR(20) NOT NULL,
                reference_operateur VARCHAR(120) DEFAULT NULL,
                acte VARCHAR(40) DEFAULT NULL,
                libelle VARCHAR(255) NOT NULL,
                payeur VARCHAR(255) DEFAULT NULL,
                payeur_telephone VARCHAR(40) DEFAULT NULL,
                type_payeur VARCHAR(20) DEFAULT NULL,
                region VARCHAR(120) DEFAULT NULL,
                motif LONGTEXT DEFAULT NULL,
                cree_par_nom VARCHAR(150) DEFAULT NULL,
                created_at ' . self::DT . ',
                UNIQUE INDEX uniq_mouvement_reference (reference),
                UNIQUE INDEX uniq_mouvement_transaction_type (transaction_id, type),
                UNIQUE INDEX uniq_mouvement_retrait_type (retrait_id, type),
                INDEX idx_mouvement_date (date_mouvement),
                INDEX IDX_3D93FC67EF8457A (retrait_id),
                PRIMARY KEY(id)
            ) ' . self::FIN);
            $this->addSql('ALTER TABLE mouvement_financier ADD CONSTRAINT FK_MOUVEMENT_TRANSACTION FOREIGN KEY (transaction_id) REFERENCES transaction (id) ON DELETE RESTRICT');
            $this->addSql('ALTER TABLE mouvement_financier ADD CONSTRAINT FK_MOUVEMENT_RETRAIT FOREIGN KEY (retrait_id) REFERENCES retrait (id) ON DELETE RESTRICT');
        }

        if (!$this->tableExists('releve_import')) {
            $this->addSql('CREATE TABLE releve_import (
                id INT AUTO_INCREMENT NOT NULL,
                compte VARCHAR(20) NOT NULL,
                mois VARCHAR(7) NOT NULL,
                nom_fichier VARCHAR(255) DEFAULT NULL,
                solde_releve BIGINT DEFAULT NULL,
                nombre_lignes INT NOT NULL,
                importe_par_nom VARCHAR(150) DEFAULT NULL,
                importe_at ' . self::DT . ',
                UNIQUE INDEX uniq_releve_compte_mois (compte, mois),
                PRIMARY KEY(id)
            ) ' . self::FIN);
        }

        if (!$this->tableExists('releve_ligne')) {
            $this->addSql('CREATE TABLE releve_ligne (
                id INT AUTO_INCREMENT NOT NULL,
                releve_id INT NOT NULL,
                mouvement_id INT DEFAULT NULL,
                rang INT NOT NULL,
                date_operation ' . self::DT . ',
                reference VARCHAR(120) DEFAULT NULL,
                libelle VARCHAR(255) DEFAULT NULL,
                montant BIGINT NOT NULL,
                solde BIGINT DEFAULT NULL,
                mode_rapprochement VARCHAR(20) DEFAULT NULL,
                commentaire LONGTEXT DEFAULT NULL,
                rapproche_par_nom VARCHAR(150) DEFAULT NULL,
                INDEX IDX_90B3AE825712E726 (releve_id),
                INDEX IDX_90B3AE82ECD1C222 (mouvement_id),
                INDEX idx_releve_ligne_reference (reference),
                PRIMARY KEY(id)
            ) ' . self::FIN);
            $this->addSql('ALTER TABLE releve_ligne ADD CONSTRAINT FK_RELEVE_LIGNE_RELEVE FOREIGN KEY (releve_id) REFERENCES releve_import (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE releve_ligne ADD CONSTRAINT FK_RELEVE_LIGNE_MOUVEMENT FOREIGN KEY (mouvement_id) REFERENCES mouvement_financier (id) ON DELETE RESTRICT');
        }

        if (!$this->tableExists('cloture_rapprochement')) {
            $this->addSql('CREATE TABLE cloture_rapprochement (
                id INT AUTO_INCREMENT NOT NULL,
                compte VARCHAR(20) NOT NULL,
                mois VARCHAR(7) NOT NULL,
                solde_plateforme BIGINT NOT NULL,
                solde_releve BIGINT DEFAULT NULL,
                ecart BIGINT NOT NULL,
                valide_par_nom VARCHAR(150) NOT NULL,
                valide_at ' . self::DT . ',
                details JSON NOT NULL,
                UNIQUE INDEX uniq_cloture_compte_mois (compte, mois),
                PRIMARY KEY(id)
            ) ' . self::FIN);
        }

        if (!$this->tableExists('audit_financier')) {
            $this->addSql('CREATE TABLE audit_financier (
                id INT AUTO_INCREMENT NOT NULL,
                utilisateur VARCHAR(150) NOT NULL,
                role VARCHAR(40) DEFAULT NULL,
                action VARCHAR(30) NOT NULL,
                objet VARCHAR(255) NOT NULL,
                avant LONGTEXT DEFAULT NULL,
                apres LONGTEXT DEFAULT NULL,
                adresse_ip VARCHAR(64) DEFAULT NULL,
                created_at ' . self::DT . ',
                INDEX idx_audit_financier_date (created_at),
                PRIMARY KEY(id)
            ) ' . self::FIN);
        }
    }

    public function down(Schema $schema): void
    {
        // Le registre et la piste d'audit sont des archives comptables : on ne les supprime
        // pas automatiquement. Seules les colonnes ajoutées à retrait sont retirées, après
        // avoir rendu aux reversements exécutés leur statut historique « valide ».
        if ($this->tableExists('retrait') && $this->columnExists('retrait', 'execute_at')) {
            $this->addSql("UPDATE retrait SET statut = 'valide' WHERE statut IN ('execute', 'recu')");
            $this->addSql('ALTER TABLE retrait DROP FOREIGN KEY FK_RETRAIT_PIECE_EXECUTION');
            $this->addSql('ALTER TABLE retrait DROP FOREIGN KEY FK_RETRAIT_PIECE_RECEPTION');
            foreach (array_keys(self::COLONNES_RETRAIT) as $colonne) {
                if ($this->columnExists('retrait', $colonne)) {
                    $this->addSql(sprintf('ALTER TABLE retrait DROP COLUMN %s', $colonne));
                }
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
