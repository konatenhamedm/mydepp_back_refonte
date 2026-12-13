<?php

namespace App\Service;

use App\Entity\MouvementFinancier;
use App\Entity\Retrait;
use App\Entity\Transaction;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ArrayParameterType;

/**
 * Registre unique des mouvements du compte de collecte (espace DAF).
 *
 * - synchroniser() écrit dans le registre, sans jamais rien modifier ni supprimer,
 *   les lignes manquantes : encaissement + frais de chaque paiement réussi,
 *   reversement à l'exécution, contre-passation d'un reversement annulé après exécution.
 *   Elle est idempotente (index uniques + INSERT IGNORE) et appelée avant chaque lecture :
 *   un paiement confirmé par MTN apparaît donc au plus tard à la lecture suivante.
 * - Tous les soldes et totaux de l'espace DAF sont calculés ici, à partir du registre.
 */
class RegistreFinancier
{
    // Canaux de paiement / reversement. Un canal non listé qui apparaît dans les
    // paiements est affiché tel quel, sans développement supplémentaire.
    public const CANAUX = [
        'MTN_MOMO' => ['libelle' => 'MTN MoMo', 'statut' => 'Intégré', 'encaissement' => true],
        'MOOV_MONEY' => ['libelle' => 'Moov Money', 'statut' => 'Intégration en cours', 'encaissement' => true],
        'VIREMENT' => ['libelle' => 'Virement bancaire', 'statut' => null, 'encaissement' => false],
    ];

    public const COMPTES = [
        'MTN_MOMO' => 'Compte marchand MTN MoMo',
        'MOOV_MONEY' => 'Compte marchand Moov Money',
        'BANQUE_DEPPS' => 'Compte bancaire DEPPS',
    ];

    public const ACTES = [
        'INSCRIPTION' => 'Inscription',
        'RENOUVELLEMENT' => 'Renouvellement',
        'OUVERTURE_EXPLOITATION' => "Ouverture d'exploitation",
        'EDITION_CARTE' => 'Édition carte',
        'PLAQUE' => 'Plaque ESPr',
        'ATTESTATION' => 'Attestation',
        'AUTRE' => 'Autre',
    ];

    // Règle des frais : 1 % du montant, arrondi à l'entier le plus proche, par transaction.
    public const REGLE_FRAIS = 'Commission opérateur de 1 % du montant, calculée et arrondie à l’entier le plus proche transaction par transaction.';

    private ?array $cacheLignes = null;

    public function __construct(private readonly Connection $connection)
    {
    }

    // ── Écriture ────────────────────────────────────────────────────────────

    /** @return int nombre de lignes ajoutées au registre */
    public function synchroniser(): int
    {
        $ajoutees = $this->synchroniserPaiements() + $this->synchroniserReversements();
        if ($ajoutees > 0) {
            $this->cacheLignes = null;
        }
        return $ajoutees;
    }

    private function synchroniserPaiements(): int
    {
        $candidats = $this->connection->fetchAllAssociative(
            "SELECT t.id, t.montant, t.fee, t.channel, t.type, t.type_user, t.reference, t.reference_channel,
                    t.numero, t.created_at, t.updated_at,
                    COALESCE(
                        NULLIF(TRIM(CONCAT_WS(' ', mp.nom, mp.prenoms)), ''),
                        NULLIF(TRIM(me.denomination), ''),
                        NULLIF(TRIM(CONCAT_WS(' ', me.nom, me.prenoms)), ''),
                        (SELECT NULLIF(TRIM(CONCAT_WS(' ', tp.nom, tp.prenoms)), '') FROM temp_professionnel tp WHERE tp.reference = t.reference LIMIT 1),
                        u.email
                    ) AS payeur,
                    COALESCE(rp.libelle, re.libelle) AS region
             FROM transaction t
             LEFT JOIN utilisateur u ON u.id = t.user_id
             LEFT JOIN membre_professionnel mp ON mp.id = u.personne_id
             LEFT JOIN membre_etablissement me ON me.id = u.personne_id
             LEFT JOIN region rp ON rp.id = mp.region_id
             LEFT JOIN region re ON re.id = me.region_id
             WHERE t.state = 1
               AND NOT EXISTS (SELECT 1 FROM mouvement_financier m WHERE m.transaction_id = t.id AND m.type = 'ENCAISSEMENT')
             ORDER BY t.id"
        );

        $ajoutees = 0;
        foreach ($candidats as $t) {
            $montant = self::entier($t['montant']);
            if ($montant <= 0) {
                continue;
            }
            $frais = ($t['fee'] !== null && trim((string) $t['fee']) !== '')
                ? self::entier($t['fee'])
                : (int) round($montant * Transaction::TAUX_FEE);
            $canal = self::normaliserCanal($t['channel']);
            $acte = self::acteDepuisType($t['type']);
            $date = $t['updated_at'] ?: $t['created_at'] ?: date('Y-m-d H:i:s');
            $refOperateur = trim((string) ($t['reference_channel'] ?: $t['reference'])) ?: null;
            $payeur = $t['payeur'] ? trim($t['payeur']) : null;
            $typePayeur = $t['type_user'] ? strtoupper($t['type_user']) : null;
            $numero = self::numero((int) $t['id']);
            $libelleActe = self::ACTES[$acte] ?? ($t['type'] ?: 'Paiement');
            if ($acte === 'AUTRE' && $t['type']) {
                $libelleActe = ucfirst(mb_strtolower($t['type']));
            }

            $this->connection->beginTransaction();
            try {
                $ajoutees += $this->inserer([
                    'reference' => 'ENC-' . $numero,
                    'type' => MouvementFinancier::TYPE_ENCAISSEMENT,
                    'sens' => 1,
                    'montant' => $montant,
                    'date_mouvement' => $date,
                    'compte' => $canal,
                    'canal' => $canal,
                    'reference_operateur' => $refOperateur,
                    'acte' => $acte,
                    'libelle' => mb_substr($libelleActe . ($payeur ? ' — ' . $payeur : ''), 0, 255),
                    'payeur' => $payeur ? mb_substr($payeur, 0, 255) : null,
                    'payeur_telephone' => $t['numero'] ? mb_substr(trim($t['numero']), 0, 40) : null,
                    'type_payeur' => $typePayeur,
                    'region' => $t['region'],
                    'transaction_id' => (int) $t['id'],
                ]);
                if ($frais > 0) {
                    $this->inserer([
                        'reference' => 'FRA-' . $numero,
                        'type' => MouvementFinancier::TYPE_FRAIS,
                        'sens' => -1,
                        'montant' => $frais,
                        'date_mouvement' => $date,
                        'compte' => $canal,
                        'canal' => $canal,
                        'reference_operateur' => $refOperateur,
                        'acte' => $acte,
                        'libelle' => 'Commission ' . rtrim(rtrim(number_format(Transaction::TAUX_FEE * 100, 2, ',', ''), '0'), ',') . ' %',
                        'payeur' => $payeur ? mb_substr($payeur, 0, 255) : null,
                        'payeur_telephone' => $t['numero'] ? mb_substr(trim($t['numero']), 0, 40) : null,
                        'type_payeur' => $typePayeur,
                        'region' => $t['region'],
                        'transaction_id' => (int) $t['id'],
                    ]);
                }
                $this->connection->commit();
            } catch (\Throwable $e) {
                $this->connection->rollBack();
                throw $e;
            }
        }

        return $ajoutees;
    }

    private function synchroniserReversements(): int
    {
        $ajoutees = 0;

        $executes = $this->connection->fetchAllAssociative(
            "SELECT r.* FROM retrait r
             WHERE r.execute_at IS NOT NULL AND r.statut IN ('execute', 'recu', 'annule')
               AND NOT EXISTS (SELECT 1 FROM mouvement_financier m WHERE m.retrait_id = r.id AND m.type = 'REVERSEMENT')
             ORDER BY r.id"
        );
        foreach ($executes as $r) {
            $canal = $r['mode'] === Retrait::MODE_VIREMENT ? 'VIREMENT' : ($r['canal'] ?: 'MTN_MOMO');
            $ajoutees += $this->inserer([
                'reference' => sprintf('REV-%03d', $r['id']),
                'type' => MouvementFinancier::TYPE_REVERSEMENT,
                'sens' => -1,
                'montant' => self::entier($r['montant']),
                'date_mouvement' => $r['execute_at'],
                'compte' => $r['compte_source'] ?: 'MTN_MOMO',
                'canal' => $canal,
                'reference_operateur' => $r['reference_execution'],
                'acte' => null,
                'libelle' => sprintf('Reversement n°%d — DEPPS', $r['id']),
                'retrait_id' => (int) $r['id'],
                'motif' => $r['motif'],
                'cree_par_nom' => $r['execute_par_nom'],
            ]);
        }

        $contrePasses = $this->connection->fetchAllAssociative(
            "SELECT r.* FROM retrait r
             WHERE r.execute_at IS NOT NULL AND r.statut = 'annule'
               AND EXISTS (SELECT 1 FROM mouvement_financier m WHERE m.retrait_id = r.id AND m.type = 'REVERSEMENT')
               AND NOT EXISTS (SELECT 1 FROM mouvement_financier m WHERE m.retrait_id = r.id AND m.type = 'AJUSTEMENT')
             ORDER BY r.id"
        );
        foreach ($contrePasses as $r) {
            $canal = $r['mode'] === Retrait::MODE_VIREMENT ? 'VIREMENT' : ($r['canal'] ?: 'MTN_MOMO');
            $ajoutees += $this->inserer([
                'reference' => sprintf('AJU-REV%03d', $r['id']),
                'type' => MouvementFinancier::TYPE_AJUSTEMENT,
                'sens' => 1,
                'montant' => self::entier($r['montant']),
                'date_mouvement' => $r['annule_at'] ?: ($r['traite_at'] ?: date('Y-m-d H:i:s')),
                'compte' => $r['compte_source'] ?: 'MTN_MOMO',
                'canal' => $canal,
                'reference_operateur' => $r['reference_execution'],
                'acte' => null,
                'libelle' => sprintf('Contre-passation du reversement n°%d', $r['id']),
                'retrait_id' => (int) $r['id'],
                'motif' => $r['motif_annulation'],
                'cree_par_nom' => $r['traite_par_nom'],
            ]);
        }

        return $ajoutees;
    }

    private function inserer(array $ligne): int
    {
        $ligne += [
            'reference_operateur' => null, 'acte' => null, 'payeur' => null, 'payeur_telephone' => null,
            'type_payeur' => null, 'region' => null, 'transaction_id' => null, 'retrait_id' => null,
            'motif' => null, 'cree_par_nom' => null,
        ];
        $ligne['created_at'] = date('Y-m-d H:i:s');
        $colonnes = array_keys($ligne);

        return $this->connection->executeStatement(
            sprintf(
                'INSERT IGNORE INTO mouvement_financier (%s) VALUES (%s)',
                implode(', ', $colonnes),
                implode(', ', array_map(fn ($c) => ':' . $c, $colonnes))
            ),
            $ligne
        );
    }

    // ── Lecture ─────────────────────────────────────────────────────────────

    /** À appeler après un rapprochement : l'indicateur « rapproché » est relu. */
    public function oublierCache(): void
    {
        $this->cacheLignes = null;
    }

    /**
     * Toutes les lignes du registre, de la plus ancienne à la plus récente, avec le solde
     * après chaque mouvement et l'indicateur « rapproché ».
     */
    public function lignes(): array
    {
        if ($this->cacheLignes !== null) {
            return $this->cacheLignes;
        }

        $rows = $this->connection->fetchAllAssociative(
            "SELECT m.*, r.statut AS retrait_statut,
                    EXISTS (SELECT 1 FROM releve_ligne rl WHERE rl.mouvement_id = m.id) AS rapproche
             FROM mouvement_financier m
             LEFT JOIN retrait r ON r.id = m.retrait_id
             ORDER BY m.date_mouvement ASC, m.id ASC"
        );

        $solde = 0;
        $lignes = [];
        foreach ($rows as $row) {
            $signe = (int) $row['sens'] * (int) $row['montant'];
            $solde += $signe;
            $lignes[] = [
                'id' => (int) $row['id'],
                'reference' => $row['reference'],
                'type' => $row['type'],
                'sens' => (int) $row['sens'],
                'montant' => (int) $row['montant'],
                'entree' => $signe > 0 ? $signe : null,
                'sortie' => $signe < 0 ? -$signe : null,
                'soldeApres' => $solde,
                'date' => $row['date_mouvement'],
                'compte' => $row['compte'],
                'canal' => $row['canal'],
                'referenceOperateur' => $row['reference_operateur'],
                'acte' => $row['acte'],
                'libelle' => $row['libelle'],
                'payeur' => $row['payeur'],
                'telephone' => $row['payeur_telephone'],
                'typePayeur' => $row['type_payeur'],
                'region' => $row['region'],
                'transactionId' => $row['transaction_id'] !== null ? (int) $row['transaction_id'] : null,
                'retraitId' => $row['retrait_id'] !== null ? (int) $row['retrait_id'] : null,
                'motif' => $row['motif'],
                'statut' => self::statutLigne($row['type'], $row['retrait_statut']),
                'rapproche' => (bool) $row['rapproche'],
                'dansSolde' => true,
            ];
        }

        return $this->cacheLignes = $lignes;
    }

    /** Solde du compte juste avant $date (exclue). */
    public function soldeAvant(string $date): int
    {
        $solde = 0;
        foreach ($this->lignes() as $l) {
            if ($l['date'] >= $date) {
                break;
            }
            $solde = $l['soldeApres'];
        }
        return $solde;
    }

    /** Lignes du registre dont la date est dans [debut 00:00, fin 23:59:59]. */
    public function lignesPeriode(?string $debut, ?string $fin, array $filtres = []): array
    {
        [$d, $f] = self::bornes($debut, $fin);
        return array_values(array_filter($this->lignes(), function ($l) use ($d, $f, $filtres) {
            if ($d && $l['date'] < $d) return false;
            if ($f && $l['date'] > $f) return false;
            return self::correspond($l, $filtres);
        }));
    }

    /**
     * Paiements non aboutis (en attente / échec) : visibles dans le journal et l'écran
     * dédié, jamais dans le solde.
     */
    public function paiementsNonAboutis(?string $debut, ?string $fin, array $etats = [0, -1]): array
    {
        [$d, $f] = self::bornes($debut, $fin);
        $sql = "SELECT t.id, t.montant, t.state, t.channel, t.type, t.type_user, t.reference, t.reference_channel,
                       t.numero, t.data, t.created_at, t.updated_at,
                       COALESCE(
                           NULLIF(TRIM(CONCAT_WS(' ', mp.nom, mp.prenoms)), ''),
                           NULLIF(TRIM(me.denomination), ''),
                           NULLIF(TRIM(CONCAT_WS(' ', me.nom, me.prenoms)), ''),
                           (SELECT NULLIF(TRIM(CONCAT_WS(' ', tp.nom, tp.prenoms)), '') FROM temp_professionnel tp WHERE tp.reference = t.reference LIMIT 1),
                           u.email
                       ) AS payeur
                FROM transaction t
                LEFT JOIN utilisateur u ON u.id = t.user_id
                LEFT JOIN membre_professionnel mp ON mp.id = u.personne_id
                LEFT JOIN membre_etablissement me ON me.id = u.personne_id
                WHERE t.state IN (:etats)";
        $params = ['etats' => $etats];
        if ($d) { $sql .= ' AND t.created_at >= :d'; $params['d'] = $d; }
        if ($f) { $sql .= ' AND t.created_at <= :f'; $params['f'] = $f; }
        $sql .= ' ORDER BY t.created_at DESC, t.id DESC';

        $rows = $this->connection->fetchAllAssociative($sql, $params, ['etats' => ArrayParameterType::INTEGER]);

        return array_map(function ($t) {
            $data = json_decode((string) $t['data'], true);
            $data = is_array($data) ? $data : [];
            $raison = $data['reason'] ?? ($data['status'] ?? null);
            if (is_array($raison)) {
                $raison = $raison['code'] ?? json_encode($raison);
            }
            $acte = self::acteDepuisType($t['type']);
            return [
                'transactionId' => (int) $t['id'],
                'reference' => 'ENC-' . self::numero((int) $t['id']),
                'referenceOperateur' => trim((string) ($t['reference_channel'] ?: $t['reference'])) ?: null,
                'montant' => self::entier($t['montant']),
                'state' => (int) $t['state'],
                'statut' => (int) $t['state'] === 0 ? 'EN_ATTENTE' : 'ECHEC',
                'canal' => self::normaliserCanal($t['channel']),
                'acte' => $acte,
                'acteLibelle' => self::ACTES[$acte] ?? $t['type'],
                'payeur' => $t['payeur'],
                'telephone' => $t['numero'],
                'typePayeur' => $t['type_user'] ? strtoupper($t['type_user']) : null,
                'date' => $t['created_at'],
                'raison' => $raison ? (string) $raison : null,
                'motif' => self::motifEchec($raison ? (string) $raison : null),
                'debiteNonConfirme' => !empty($data['daf_debite_non_confirme']),
                'derniereVerification' => $data['daf_verifie_le'] ?? null,
            ];
        }, $rows);
    }

    /** Montant des reversements demandés ou validés, pas encore exécutés. */
    public function reversementsEnCours(): array
    {
        $row = $this->connection->fetchAssociative(
            "SELECT COUNT(*) AS nombre, COALESCE(SUM(CAST(montant AS SIGNED)), 0) AS montant
             FROM retrait WHERE statut IN ('en_attente', 'valide')"
        );
        return ['nombre' => (int) $row['nombre'], 'montant' => (int) $row['montant']];
    }

    public function soldeActuel(): int
    {
        $lignes = $this->lignes();
        return $lignes ? $lignes[count($lignes) - 1]['soldeApres'] : 0;
    }

    // ── Outils ──────────────────────────────────────────────────────────────

    public static function bornes(?string $debut, ?string $fin): array
    {
        $d = $debut && preg_match('/^\d{4}-\d{2}-\d{2}$/', $debut) ? $debut . ' 00:00:00' : null;
        $f = $fin && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fin) ? $fin . ' 23:59:59' : null;
        return [$d, $f];
    }

    public static function correspond(array $l, array $filtres): bool
    {
        if (!empty($filtres['type']) && $l['type'] !== $filtres['type']) return false;
        if (!empty($filtres['canal']) && $l['canal'] !== $filtres['canal']) return false;
        if (!empty($filtres['acte']) && $l['acte'] !== $filtres['acte']) return false;
        if (!empty($filtres['region']) && ($l['region'] ?? null) !== $filtres['region']) return false;
        if (!empty($filtres['statut']) && $l['statut'] !== $filtres['statut']) return false;
        if (!empty($filtres['q'])) {
            $q = mb_strtolower(trim($filtres['q']));
            $chiffres = preg_replace('/\D/', '', $q);
            $champs = mb_strtolower(implode(' ', array_filter([
                $l['reference'], $l['referenceOperateur'] ?? null, $l['libelle'] ?? null, $l['payeur'] ?? null,
            ])));
            $ok = str_contains($champs, $q);
            if (!$ok && $chiffres !== '' && strlen($chiffres) >= 3) {
                $ok = str_contains(preg_replace('/\D/', '', (string) ($l['telephone'] ?? '')), $chiffres)
                    || (string) ($l['montant'] ?? '') === $chiffres;
            }
            if (!$ok) return false;
        }
        return true;
    }

    public static function statutLigne(string $type, ?string $statutRetrait): string
    {
        return match ($type) {
            MouvementFinancier::TYPE_REVERSEMENT => match ($statutRetrait) {
                Retrait::STATUT_RECU => 'RECU',
                Retrait::STATUT_ANNULE => 'ANNULE',
                default => 'EXECUTE',
            },
            MouvementFinancier::TYPE_REMBOURSEMENT => 'REMBOURSE',
            MouvementFinancier::TYPE_AJUSTEMENT => 'VALIDE',
            default => 'REUSSI',
        };
    }

    public static function numero(int $id): string
    {
        return $id < 100000 ? sprintf('%05d', $id) : (string) $id;
    }

    public static function entier(mixed $valeur): int
    {
        if ($valeur === null) return 0;
        if (is_int($valeur)) return $valeur;
        $s = str_replace([' ', "\u{00A0}", "\u{202F}"], '', (string) $valeur);
        $s = str_replace(',', '.', $s);
        return is_numeric($s) ? (int) round((float) $s) : 0;
    }

    public static function normaliserCanal(?string $channel): string
    {
        $c = mb_strtolower(trim((string) $channel));
        return match (true) {
            str_contains($c, 'moov') => 'MOOV_MONEY',
            str_contains($c, 'orange') => 'ORANGE_MONEY',
            str_contains($c, 'wave') => 'WAVE',
            str_contains($c, 'virement'), str_contains($c, 'banque') => 'VIREMENT',
            default => 'MTN_MOMO', // momo, mtn, vide : seul canal intégré à ce jour
        };
    }

    public static function libelleCanal(string $code): string
    {
        return self::CANAUX[$code]['libelle'] ?? ucwords(mb_strtolower(str_replace('_', ' ', $code)));
    }

    public static function acteDepuisType(?string $type): string
    {
        $t = mb_strtoupper(trim((string) $type));
        return match (true) {
            $t === 'NOUVELLE DEMANDE', $t === 'PAIEMENT MOMO PRO' => 'INSCRIPTION',
            $t === 'RENOUVELLEMENT' => 'RENOUVELLEMENT',
            str_contains($t, 'OUVERTURE') => 'OUVERTURE_EXPLOITATION',
            str_contains($t, 'CARTE') => 'EDITION_CARTE',
            str_contains($t, 'PLAQUE') => 'PLAQUE',
            str_contains($t, 'ATTESTATION') => 'ATTESTATION',
            default => 'AUTRE',
        };
    }

    /** Motif lisible d'un échec, à partir de la raison renvoyée par l'opérateur. */
    public static function motifEchec(?string $raison): string
    {
        $r = mb_strtoupper((string) $raison);
        return match (true) {
            $r === '' => 'Non précisé',
            str_contains($r, 'BALANCE'), str_contains($r, 'FUNDS'), str_contains($r, 'LIMIT') => 'Solde insuffisant',
            str_contains($r, 'EXPIRED'), str_contains($r, 'TIMEOUT') => 'Délai expiré',
            str_contains($r, 'REJECT'), str_contains($r, 'CANCEL'), str_contains($r, 'DECLINED') => 'Annulé par l’usager',
            str_contains($r, 'NOT_FOUND'), str_contains($r, 'INVALID') => 'Numéro invalide',
            str_contains($r, 'ERROR'), str_contains($r, 'UNAVAILABLE'), str_contains($r, 'COULD_NOT') => 'Erreur technique',
            default => 'Autre',
        };
    }

    /** Nombre de jours ouvrés (lundi–vendredi) écoulés depuis $depuis. */
    public static function joursOuvresDepuis(\DateTimeImmutable $depuis, ?\DateTimeImmutable $maintenant = null): int
    {
        $maintenant ??= new \DateTimeImmutable();
        $jours = 0;
        $d = $depuis->setTime(0, 0);
        $fin = $maintenant->setTime(0, 0);
        while ($d < $fin) {
            $d = $d->modify('+1 day');
            if ((int) $d->format('N') <= 5) {
                $jours++;
            }
        }
        return $jours;
    }

    public static function masquerTelephone(?string $tel): ?string
    {
        if (!$tel) return null;
        $chiffres = preg_replace('/\D/', '', $tel);
        if (strlen($chiffres) > 10 && str_starts_with($chiffres, '225')) {
            $chiffres = substr($chiffres, 3);
        }
        if (strlen($chiffres) < 4) return '••';
        return substr($chiffres, 0, 2) . ' •• •• ' . substr($chiffres, -2);
    }
}
