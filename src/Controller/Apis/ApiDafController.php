<?php

namespace App\Controller\Apis;

use App\Entity\AuditFinancier;
use App\Entity\ClotureRapprochement;
use App\Entity\MouvementFinancier;
use App\Entity\ReleveImport;
use App\Entity\ReleveLigne;
use App\Entity\Retrait;
use App\Entity\Transaction;
use App\Entity\User;
use App\Service\AuditFinancierService;
use App\Service\PaiementProService;
use App\Service\RegistreFinancier;
use Doctrine\ORM\EntityManagerInterface;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Espace DAF / Comptabilité : lecture du registre des mouvements, encaissements,
 * reversements, rapprochement bancaire, paiements non aboutis, états et piste d'audit.
 *
 * Accès : DAF (COMPTABLE), administrateur, super administrateur. Le DAF consulte et
 * exporte ; il ne modifie aucune transaction. Il confirme la réception des reversements
 * (ApiRetraitController), importe les relevés et clôture les rapprochements (ici).
 */
#[Route('/api/daf')]
#[OA\Tag(name: 'daf')]
class ApiDafController extends AbstractController
{
    public function __construct(
        private readonly RegistreFinancier $registre,
        private readonly AuditFinancierService $audit,
        private readonly EntityManagerInterface $em,
    ) {
    }

    // ── Accès ───────────────────────────────────────────────────────────────

    private function utilisateur(): ?User
    {
        $u = $this->getUser();
        return $u instanceof User ? $u : null;
    }

    private function estDaf(): bool
    {
        return $this->utilisateur()?->getTypeUser() === 'COMPTABLE';
    }

    private function estAdministrateur(): bool
    {
        $u = $this->utilisateur();
        return $u && ($u->getTypeUser() === 'ADMINISTRATEUR' || \in_array('ROLE_SUPER_ADMIN', $u->getRoles(), true));
    }

    private function refusLecture(): ?JsonResponse
    {
        if (!$this->estDaf() && !$this->estAdministrateur()) {
            return $this->erreur('Espace réservé au DAF / Comptabilité et à l’administration.', 403);
        }
        return null;
    }

    private function refusDaf(): ?JsonResponse
    {
        if (!$this->estDaf()) {
            return $this->erreur('Action réservée au DAF / Comptabilité.', 403);
        }
        return null;
    }

    private function ok(array $data): JsonResponse
    {
        return $this->json(['code' => 200, 'data' => $data]);
    }

    private function erreur(string $message, int $code = 400): JsonResponse
    {
        return $this->json(['code' => $code, 'message' => $message], $code);
    }

    // ── Paramètres communs ──────────────────────────────────────────────────

    /** @return array{0: string, 1: string} période [debut, fin] au format AAAA-MM-JJ */
    private function periode(Request $request): array
    {
        $debut = (string) $request->query->get('debut', '');
        $fin = (string) $request->query->get('fin', '');
        $estDate = fn (string $d) => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
        $debut = $estDate($debut) ? $debut : date('Y') . '-01-01';
        $fin = $estDate($fin) ? $fin : date('Y-m-d');
        if ($fin < $debut) {
            [$debut, $fin] = [$fin, $debut];
        }
        return [$debut, $fin];
    }

    private function filtres(Request $request, array $cles): array
    {
        $f = [];
        foreach ($cles as $cle) {
            $v = trim((string) $request->query->get($cle, ''));
            if ($v !== '' && $v !== 'TOUS' && $v !== 'null') {
                $f[$cle] = $v;
            }
        }
        return $f;
    }

    private static function lendemain(string $jour): string
    {
        return (new \DateTimeImmutable($jour))->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
    }

    private static function paginer(array $lignes, Request $request, int $parDefaut = 50): array
    {
        $limite = (int) $request->query->get('limit', $parDefaut);
        $page = max(1, (int) $request->query->get('page', 1));
        $total = count($lignes);
        if ($limite <= 0) {
            return ['lignes' => $lignes, 'pagination' => ['page' => 1, 'limite' => $total, 'total' => $total, 'pages' => 1]];
        }
        $limite = min($limite, 500);
        return [
            'lignes' => array_slice($lignes, ($page - 1) * $limite, $limite),
            'pagination' => ['page' => $page, 'limite' => $limite, 'total' => $total, 'pages' => max(1, (int) ceil($total / $limite))],
        ];
    }

    private static function moisLibelle(string $mois): string
    {
        static $noms = [1 => 'Janv.', 'Févr.', 'Mars', 'Avr.', 'Mai', 'Juin', 'Juil.', 'Août', 'Sept.', 'Oct.', 'Nov.', 'Déc.'];
        [$a, $m] = explode('-', $mois);
        return $noms[(int) $m] . ' ' . $a;
    }

    /** Ligne publique du registre (téléphone masqué). */
    private static function exposer(array $l): array
    {
        $l['telephone'] = RegistreFinancier::masquerTelephone($l['telephone'] ?? null);
        $l['canalLibelle'] = RegistreFinancier::libelleCanal($l['canal']);
        $l['acteLibelle'] = $l['acte'] ? (RegistreFinancier::ACTES[$l['acte']] ?? $l['acte']) : null;
        return $l;
    }

    // ── Référentiels ────────────────────────────────────────────────────────

    #[Route('/referentiels', methods: ['GET'])]
    public function referentiels(): JsonResponse
    {
        if ($r = $this->refusLecture()) return $r;
        $this->registre->synchroniser();

        $canaux = [];
        foreach (RegistreFinancier::CANAUX as $code => $c) {
            $canaux[$code] = ['code' => $code] + $c;
        }
        foreach ($this->registre->lignes() as $l) {
            if (!isset($canaux[$l['canal']])) {
                $canaux[$l['canal']] = ['code' => $l['canal'], 'libelle' => RegistreFinancier::libelleCanal($l['canal']), 'statut' => 'Intégré', 'encaissement' => true];
            }
        }
        $regions = array_values(array_unique(array_filter(array_map(fn ($l) => $l['region'], $this->registre->lignes()))));
        sort($regions);

        $u = $this->utilisateur();
        return $this->ok([
            'canaux' => array_values($canaux),
            'comptes' => array_map(fn ($code, $lib) => ['code' => $code, 'libelle' => $lib], array_keys(RegistreFinancier::COMPTES), RegistreFinancier::COMPTES),
            'actes' => array_map(fn ($code, $lib) => ['code' => $code, 'libelle' => $lib], array_keys(RegistreFinancier::ACTES), RegistreFinancier::ACTES),
            'types' => array_map(fn ($code, $t) => ['code' => $code, 'libelle' => $t['libelle'], 'prefixe' => $t['prefixe']], array_keys(MouvementFinancier::TYPES), MouvementFinancier::TYPES),
            'actionsAudit' => array_map(fn ($code, $lib) => ['code' => $code, 'libelle' => $lib], array_keys(AuditFinancier::ACTIONS), AuditFinancier::ACTIONS),
            'regions' => $regions,
            'regleFrais' => RegistreFinancier::REGLE_FRAIS,
            'tauxFrais' => Transaction::TAUX_FEE,
            'utilisateur' => [
                'nom' => AuditFinancierService::nomUtilisateur($u),
                'role' => AuditFinancierService::libelleRole($u),
                'estDaf' => $this->estDaf(),
                'estAdministrateur' => $this->estAdministrateur(),
                'estValidateur' => $u && \in_array('ROLE_SUPER_ADMIN', $u->getRoles(), true),
            ],
        ]);
    }

    // ── 1. Tableau de bord financier ────────────────────────────────────────

    #[Route('/tableau-de-bord', methods: ['GET'])]
    public function tableauDeBord(Request $request): JsonResponse
    {
        if ($r = $this->refusLecture()) return $r;
        $this->registre->synchroniser();
        [$debut, $fin] = $this->periode($request);
        $filtres = $this->filtres($request, ['type', 'canal', 'acte']);
        $lignes = $this->registre->lignesPeriode($debut, $fin, $filtres);

        $t = $this->totaux($lignes);
        $ouverture = $this->registre->soldeAvant($debut . ' 00:00:00');
        $solde = $this->registre->soldeAvant(self::lendemain($fin));
        $enCours = $this->registre->reversementsEnCours();
        $attente = $this->registre->paiementsNonAboutis($debut, $fin, [0]);

        $parMois = [];
        foreach ($lignes as $l) {
            $m = substr($l['date'], 0, 7);
            $parMois[$m] ??= ['mois' => $m, 'libelle' => self::moisLibelle($m), 'encaissementsNets' => 0, 'reversements' => 0];
            if ($l['type'] === MouvementFinancier::TYPE_ENCAISSEMENT) $parMois[$m]['encaissementsNets'] += $l['montant'];
            if ($l['type'] === MouvementFinancier::TYPE_FRAIS) $parMois[$m]['encaissementsNets'] -= $l['montant'];
            if ($l['type'] === MouvementFinancier::TYPE_REVERSEMENT && $l['statut'] !== 'ANNULE') $parMois[$m]['reversements'] += $l['montant'];
        }
        ksort($parMois);

        $derniers = array_map([self::class, 'exposer'], array_slice(array_reverse($lignes), 0, 10));

        return $this->ok([
            'periode' => ['debut' => $debut, 'fin' => $fin],
            'totalEncaisse' => $t['encaisse'],
            'nombrePaiements' => $t['nombrePaiements'],
            'frais' => $t['frais'],
            'totalReverse' => $t['reverse'],
            'nombreReversements' => $t['nombreReversements'],
            'soldeOuverture' => $ouverture,
            'soldeRestant' => $solde,
            'ajustements' => $filtres ? null : $solde - ($ouverture + $t['encaisse'] - $t['frais'] - $t['reverse']),
            'reversementsEnCours' => $enCours,
            'paiementsEnAttente' => ['nombre' => count($attente), 'montant' => array_sum(array_column($attente, 'montant'))],
            'ecartARapprocher' => $this->dernierEcart(),
            'parMois' => array_values($parMois),
            'derniersMouvements' => $derniers,
            'regleFrais' => RegistreFinancier::REGLE_FRAIS,
            'majA' => (new \DateTimeImmutable())->format(\DATE_ATOM),
        ]);
    }

    private function totaux(array $lignes): array
    {
        $t = ['encaisse' => 0, 'nombrePaiements' => 0, 'frais' => 0, 'reverse' => 0, 'nombreReversements' => 0, 'entrees' => 0, 'sorties' => 0];
        foreach ($lignes as $l) {
            $t['entrees'] += $l['entree'] ?? 0;
            $t['sorties'] += $l['sortie'] ?? 0;
            switch ($l['type']) {
                case MouvementFinancier::TYPE_ENCAISSEMENT:
                    $t['encaisse'] += $l['montant'];
                    $t['nombrePaiements']++;
                    break;
                case MouvementFinancier::TYPE_FRAIS:
                    $t['frais'] += $l['montant'];
                    break;
                case MouvementFinancier::TYPE_REVERSEMENT:
                    if ($l['statut'] !== 'ANNULE') {
                        $t['reverse'] += $l['montant'];
                        $t['nombreReversements']++;
                    }
                    break;
            }
        }
        return $t;
    }

    /** Écart entre le solde plateforme et le dernier relevé importé du compte de collecte. */
    private function dernierEcart(): ?array
    {
        $import = $this->em->getRepository(ReleveImport::class)->findOneBy(['compte' => 'MTN_MOMO'], ['mois' => 'DESC']);
        if (!$import || $import->getSoldeReleve() === null) {
            return null;
        }
        $plateforme = $this->soldePlateforme('MTN_MOMO', $import->getMois());
        return [
            'compte' => 'MTN_MOMO',
            'mois' => $import->getMois(),
            'moisLibelle' => self::moisLibelle($import->getMois()),
            'soldePlateforme' => $plateforme,
            'soldeReleve' => $import->getSoldeReleve(),
            'ecart' => $plateforme - $import->getSoldeReleve(),
        ];
    }

    // ── 2. Journal des mouvements ───────────────────────────────────────────

    #[Route('/journal', methods: ['GET'])]
    public function journal(Request $request): JsonResponse
    {
        if ($r = $this->refusLecture()) return $r;
        $this->registre->synchroniser();
        [$debut, $fin] = $this->periode($request);
        $filtres = $this->filtres($request, ['type', 'canal', 'acte', 'statut', 'q']);

        $lignes = array_map([self::class, 'exposer'], $this->registre->lignesPeriode($debut, $fin, $filtres));
        $t = $this->totaux($lignes);

        // Paiements en attente / en échec : visibles, hors solde.
        $avecNonAboutis = (empty($filtres['type']) || $filtres['type'] === MouvementFinancier::TYPE_ENCAISSEMENT)
            && (empty($filtres['statut']) || \in_array($filtres['statut'], ['EN_ATTENTE', 'ECHEC'], true))
            && $request->query->get('nonAboutis', '1') !== '0';
        if ($avecNonAboutis) {
            foreach ($this->registre->paiementsNonAboutis($debut, $fin) as $p) {
                $ligne = [
                    'id' => null,
                    'reference' => $p['reference'],
                    'type' => MouvementFinancier::TYPE_ENCAISSEMENT,
                    'sens' => 1,
                    'montant' => $p['montant'],
                    'entree' => null,
                    'sortie' => null,
                    'soldeApres' => null,
                    'date' => $p['date'],
                    'compte' => $p['canal'],
                    'canal' => $p['canal'],
                    'referenceOperateur' => $p['referenceOperateur'],
                    'acte' => $p['acte'],
                    'libelle' => $p['acteLibelle'] . ($p['payeur'] ? ' — ' . $p['payeur'] : ''),
                    'payeur' => $p['payeur'],
                    'telephone' => $p['telephone'],
                    'transactionId' => $p['transactionId'],
                    'retraitId' => null,
                    'statut' => $p['statut'],
                    'motif' => $p['motif'],
                    'rapproche' => null,
                    'dansSolde' => false,
                ];
                if (RegistreFinancier::correspond($ligne, $filtres)) {
                    $lignes[] = self::exposer($ligne);
                }
            }
        }

        usort($lignes, fn ($a, $b) => [$b['date'], $b['id'] ?? 0] <=> [$a['date'], $a['id'] ?? 0]);
        $page = self::paginer($lignes, $request);

        return $this->ok($page + [
            'periode' => ['debut' => $debut, 'fin' => $fin],
            'totaux' => [
                'entrees' => $t['entrees'],
                'sorties' => $t['sorties'],
                'soldeOuverture' => $this->registre->soldeAvant($debut . ' 00:00:00'),
                'soldeFin' => $this->registre->soldeAvant(self::lendemain($fin)),
            ],
            'majA' => (new \DateTimeImmutable())->format(\DATE_ATOM),
        ]);
    }

    /** Fiche détaillée d'une ligne : payeur, dossier, réponse brute de l'opérateur, reversement. */
    #[Route('/journal/detail', methods: ['GET'])]
    public function detail(Request $request): JsonResponse
    {
        if ($r = $this->refusLecture()) return $r;
        $this->registre->synchroniser();
        $reference = (string) $request->query->get('reference', '');
        $transactionId = (int) $request->query->get('transaction', 0);

        $ligne = null;
        foreach ($this->registre->lignes() as $l) {
            if ($reference !== '' && $l['reference'] === $reference) {
                $ligne = self::exposer($l);
                $transactionId = $l['transactionId'] ?? 0;
                break;
            }
        }

        $transaction = null;
        if ($transactionId > 0) {
            $t = $this->em->getRepository(Transaction::class)->find($transactionId);
            if ($t) {
                $data = json_decode((string) $t->getData(), true);
                $user = $t->getUser();
                $transaction = [
                    'id' => $t->getId(),
                    'type' => $t->getType(),
                    'typePayeur' => $t->getTypeUser(),
                    'montant' => RegistreFinancier::entier($t->getMontant()),
                    'frais' => $t->getFee() !== null && $t->getFee() !== '' ? RegistreFinancier::entier($t->getFee()) : null,
                    'reference' => $t->getReference(),
                    'referenceOperateur' => $t->getReferenceChannel(),
                    'canal' => RegistreFinancier::libelleCanal(RegistreFinancier::normaliserCanal($t->getChannel())),
                    'telephone' => RegistreFinancier::masquerTelephone($t->getNumero()),
                    'statut' => match ($t->getState()) { 1 => 'REUSSI', 0 => 'EN_ATTENTE', default => 'ECHEC' },
                    'nombreAnnees' => $t->getNbreAnnee(),
                    'creeLe' => $t->getCreatedAt()?->format('Y-m-d H:i:s'),
                    'majLe' => $t->getUpdatedAt()?->format('Y-m-d H:i:s'),
                    'reponseOperateur' => is_array($data) ? $data : ($t->getData() ?: null),
                    'compte' => $user ? ['id' => $user->getId(), 'email' => $user->getEmail(), 'type' => $user->getTypeUser()] : null,
                ];
                $ligne ??= ['reference' => 'ENC-' . RegistreFinancier::numero($t->getId()), 'dansSolde' => false];
            }
        }

        if (!$ligne && !$transaction) {
            return $this->erreur('Mouvement introuvable.', 404);
        }

        $reversement = null;
        if (!empty($ligne['retraitId'])) {
            $retrait = $this->em->getRepository(Retrait::class)->find($ligne['retraitId']);
            $reversement = $retrait ? $this->serialiserReversement($retrait) : null;
        }

        return $this->ok(['mouvement' => $ligne, 'transaction' => $transaction, 'reversement' => $reversement]);
    }

    // ── 3. Encaissements ────────────────────────────────────────────────────

    #[Route('/encaissements', methods: ['GET'])]
    public function encaissements(Request $request): JsonResponse
    {
        if ($r = $this->refusLecture()) return $r;
        $this->registre->synchroniser();
        [$debut, $fin] = $this->periode($request);
        $filtres = $this->filtres($request, ['canal', 'acte', 'region', 'q']);

        $tout = $this->registre->lignesPeriode($debut, $fin, array_diff_key($filtres, ['q' => 1]) + ['type' => MouvementFinancier::TYPE_ENCAISSEMENT]);
        $fraisParTransaction = [];
        foreach ($this->registre->lignes() as $l) {
            if ($l['type'] === MouvementFinancier::TYPE_FRAIS && $l['transactionId']) {
                $fraisParTransaction[$l['transactionId']] = $l['montant'];
            }
        }

        $brut = 0; $frais = 0;
        $parActe = []; $parCanal = []; $parMois = []; $parRegion = [];
        foreach (RegistreFinancier::CANAUX as $code => $c) {
            if ($c['encaissement']) {
                $parCanal[$code] = ['code' => $code, 'libelle' => $c['libelle'], 'statut' => $c['statut'], 'nombre' => 0, 'montant' => 0];
            }
        }
        foreach ($tout as $l) {
            $f = $fraisParTransaction[$l['transactionId']] ?? 0;
            $brut += $l['montant'];
            $frais += $f;
            $acte = $l['acte'] ?: 'AUTRE';
            $parActe[$acte] ??= ['code' => $acte, 'libelle' => RegistreFinancier::ACTES[$acte] ?? $acte, 'nombre' => 0, 'montant' => 0];
            $parActe[$acte]['nombre']++;
            $parActe[$acte]['montant'] += $l['montant'];
            $parCanal[$l['canal']] ??= ['code' => $l['canal'], 'libelle' => RegistreFinancier::libelleCanal($l['canal']), 'statut' => 'Intégré', 'nombre' => 0, 'montant' => 0];
            $parCanal[$l['canal']]['nombre']++;
            $parCanal[$l['canal']]['montant'] += $l['montant'];
            $m = substr($l['date'], 0, 7);
            $parMois[$m] ??= ['mois' => $m, 'libelle' => self::moisLibelle($m), 'nombre' => 0, 'montant' => 0];
            $parMois[$m]['nombre']++;
            $parMois[$m]['montant'] += $l['montant'];
            $reg = $l['region'] ?: 'Non renseignée';
            $parRegion[$reg] ??= ['libelle' => $reg, 'nombre' => 0, 'montant' => 0];
            $parRegion[$reg]['nombre']++;
            $parRegion[$reg]['montant'] += $l['montant'];
        }
        $tri = fn ($a, $b) => $b['montant'] <=> $a['montant'];
        usort($parActe, $tri);
        usort($parRegion, $tri);
        ksort($parMois);
        $nombre = count($tout);

        $liste = empty($filtres['q']) ? $tout : array_values(array_filter($tout, fn ($l) => RegistreFinancier::correspond($l, ['q' => $filtres['q']])));
        $liste = array_map(function ($l) use ($fraisParTransaction) {
            $f = $fraisParTransaction[$l['transactionId']] ?? 0;
            return self::exposer($l) + ['brut' => $l['montant'], 'frais' => $f, 'net' => $l['montant'] - $f];
        }, array_reverse($liste));

        return $this->ok(self::paginer($liste, $request) + [
            'periode' => ['debut' => $debut, 'fin' => $fin],
            'montantBrut' => $brut,
            'frais' => $frais,
            'montantNet' => $brut - $frais,
            'nombre' => $nombre,
            'panierMoyen' => $nombre ? (int) round($brut / $nombre) : 0,
            'parActe' => array_values($parActe),
            'parCanal' => array_values($parCanal),
            'parMois' => array_values($parMois),
            'parRegion' => array_values($parRegion),
            'regleFrais' => RegistreFinancier::REGLE_FRAIS,
        ]);
    }

    // ── 4. Reversements ─────────────────────────────────────────────────────

    #[Route('/reversements', methods: ['GET'])]
    public function reversements(Request $request): JsonResponse
    {
        if ($r = $this->refusLecture()) return $r;
        $this->registre->synchroniser();
        [$debut, $fin] = $this->periode($request);
        $filtres = $this->filtres($request, ['mode', 'statut']);
        [$d, $f] = RegistreFinancier::bornes($debut, $fin);

        $tous = $this->em->getRepository(Retrait::class)->findBy([], ['id' => 'DESC']);
        $lignes = [];
        $total = 0; $nb = 0;
        $parMode = [Retrait::MODE_VIREMENT => ['montant' => 0, 'nombre' => 0], Retrait::MODE_MOBILE_MONEY => ['montant' => 0, 'nombre' => 0]];
        $alertes = [];
        foreach ($tous as $retrait) {
            $row = $this->serialiserReversement($retrait);
            if ($row['alerte']) {
                $alertes[] = $row;
            }
            $date = $row['date'];
            if ($date < $d || $date > $f) continue;
            if (!empty($filtres['mode']) && $row['mode'] !== $filtres['mode']) continue;
            if (!empty($filtres['statut']) && $row['statut'] !== $filtres['statut']) continue;
            $lignes[] = $row;
            if (\in_array($row['statut'], [Retrait::STATUT_EXECUTE, Retrait::STATUT_RECU], true)) {
                $total += $row['montant'];
                $nb++;
                $parMode[$row['mode']]['montant'] += $row['montant'];
                $parMode[$row['mode']]['nombre']++;
            }
        }

        $enCours = $this->registre->reversementsEnCours();
        return $this->ok([
            'periode' => ['debut' => $debut, 'fin' => $fin],
            'totalReverse' => $total,
            'nombre' => $nb,
            'parVirement' => $parMode[Retrait::MODE_VIREMENT],
            'parMobileMoney' => $parMode[Retrait::MODE_MOBILE_MONEY],
            'soldeActuel' => $this->registre->soldeActuel(),
            'reversementsEnCours' => $enCours,
            'soldeDisponible' => $this->registre->soldeActuel() - $enCours['montant'],
            'alertes' => $alertes,
            'lignes' => $lignes,
        ]);
    }

    #[Route('/reversements/{id}', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function reversement(int $id): JsonResponse
    {
        if ($r = $this->refusLecture()) return $r;
        $this->registre->synchroniser();
        $retrait = $this->em->getRepository(Retrait::class)->find($id);
        if (!$retrait) {
            return $this->erreur('Reversement introuvable.', 404);
        }
        return $this->ok($this->serialiserReversement($retrait));
    }

    private function serialiserReversement(Retrait $r): array
    {
        $rapproche = false;
        $mouvement = null;
        foreach ($this->registre->lignes() as $l) {
            if ($l['retraitId'] === $r->getId() && $l['type'] === MouvementFinancier::TYPE_REVERSEMENT) {
                $rapproche = $l['rapproche'];
                $mouvement = $l['reference'];
            }
        }
        $fmt = fn (?\DateTimeImmutable $dt) => $dt?->format('Y-m-d H:i:s');
        $jours = ($r->getStatut() === Retrait::STATUT_EXECUTE && $r->getExecuteAt())
            ? RegistreFinancier::joursOuvresDepuis($r->getExecuteAt()) : null;

        $etapes = [
            ['code' => 'DEMANDE', 'libelle' => 'Demandé', 'fait' => true, 'par' => $r->getDemandePar(), 'le' => $fmt($r->getCreatedAt())],
            ['code' => 'VALIDE', 'libelle' => 'Validé', 'fait' => $r->getValideAt() !== null, 'par' => $r->getValideParNom(), 'le' => $fmt($r->getValideAt())],
            ['code' => 'EXECUTE', 'libelle' => 'Exécuté', 'fait' => $r->getExecuteAt() !== null, 'par' => $r->getExecuteParNom(), 'le' => $fmt($r->getExecuteAt())],
            ['code' => 'RECU', 'libelle' => 'Reçu', 'fait' => $r->getRecuAt() !== null, 'par' => $r->getRecuParNom(), 'le' => $fmt($r->getRecuAt())],
            ['code' => 'RAPPROCHE', 'libelle' => 'Rapproché', 'fait' => $rapproche, 'par' => $rapproche ? 'Automatique' : null, 'le' => null],
        ];

        return [
            'id' => $r->getId(),
            'numero' => $r->numero(),
            'mouvement' => $mouvement,
            'date' => $fmt($r->getExecuteAt() ?? $r->getCreatedAt()),
            'dateDemande' => $fmt($r->getCreatedAt()),
            'montant' => RegistreFinancier::entier($r->getMontant()),
            'mode' => $r->getMode(),
            'canal' => $r->getCanal() ?: ($r->getMode() === Retrait::MODE_VIREMENT ? 'VIREMENT' : 'MTN_MOMO'),
            'canalLibelle' => RegistreFinancier::libelleCanal($r->getCanal() ?: ($r->getMode() === Retrait::MODE_VIREMENT ? 'VIREMENT' : 'MTN_MOMO')),
            'beneficiaire' => $r->getBeneficiaire() ?: $r->getTelephone(),
            'beneficiaireLibelle' => $r->getMode() === Retrait::MODE_VIREMENT ? 'Compte bancaire DEPPS' : 'Compte marchand DEPPS',
            'motif' => $r->getMotif(),
            'reference' => $r->getReferenceExecution(),
            'statut' => $r->getStatut(),
            'rapproche' => $rapproche,
            'pieceExecution' => $r->getPieceExecution() !== null,
            'pieceReception' => $r->getPieceReception() !== null,
            'demandePar' => $r->getDemandePar(),
            'motifAnnulation' => $r->getMotifAnnulation(),
            'annuleAt' => $fmt($r->getAnnuleAt()),
            'annulePar' => $r->getStatut() === Retrait::STATUT_ANNULE ? $r->getTraiteParNom() : null,
            'etapes' => $etapes,
            'joursSansConfirmation' => $jours,
            'alerte' => $jours !== null && $jours > 5,
        ];
    }

    // ── 5. Rapprochement bancaire ───────────────────────────────────────────

    /** Lignes du registre vues depuis un compte, avec leur montant signé côté compte. */
    private function lignesCompte(string $compte, ?string $debut = null, ?string $fin = null): array
    {
        $res = [];
        foreach ($this->registre->lignes() as $l) {
            if ($debut && $l['date'] < $debut) continue;
            if ($fin && $l['date'] > $fin) continue;
            if ($compte === 'BANQUE_DEPPS') {
                // Compte bancaire DEPPS : on y retrouve les reversements par virement (crédits).
                if ($l['type'] !== MouvementFinancier::TYPE_REVERSEMENT || $l['canal'] !== 'VIREMENT') continue;
                $l['montantCompte'] = $l['montant'];
            } else {
                if ($l['compte'] !== $compte) continue;
                $l['montantCompte'] = $l['sens'] * $l['montant'];
            }
            $res[] = $l;
        }
        return $res;
    }

    private static function bornesMois(string $mois): array
    {
        $debut = $mois . '-01 00:00:00';
        $fin = (new \DateTimeImmutable($mois . '-01'))->modify('last day of this month')->format('Y-m-d') . ' 23:59:59';
        return [$debut, $fin];
    }

    private function soldePlateforme(string $compte, string $mois): int
    {
        [$debut, $fin] = self::bornesMois($mois);
        if ($compte === 'BANQUE_DEPPS') {
            return array_sum(array_column($this->lignesCompte($compte, $debut, $fin), 'montantCompte'));
        }
        return array_sum(array_column($this->lignesCompte($compte, null, $fin), 'montantCompte'));
    }

    private function lireCompteMois(Request $request, bool $depuisCorps = false): array|JsonResponse
    {
        $source = $depuisCorps ? (json_decode($request->getContent(), true) ?: []) : $request->query->all();
        $compte = (string) ($source['compte'] ?? 'MTN_MOMO');
        $mois = (string) ($source['mois'] ?? (new \DateTimeImmutable('first day of last month'))->format('Y-m'));
        if (!isset(RegistreFinancier::COMPTES[$compte])) {
            return $this->erreur('Compte inconnu.');
        }
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $mois)) {
            return $this->erreur('Mois invalide (format AAAA-MM).');
        }
        return [$compte, $mois, $source];
    }

    #[Route('/rapprochement', methods: ['GET'])]
    public function rapprochement(Request $request): JsonResponse
    {
        if ($r = $this->refusLecture()) return $r;
        $lu = $this->lireCompteMois($request);
        if ($lu instanceof JsonResponse) return $lu;
        [$compte, $mois] = $lu;
        $this->registre->synchroniser();
        return $this->ok($this->vueRapprochement($compte, $mois));
    }

    private function vueRapprochement(string $compte, string $mois): array
    {
        [$debut, $fin] = self::bornesMois($mois);
        $import = $this->em->getRepository(ReleveImport::class)->findOneBy(['compte' => $compte, 'mois' => $mois]);
        $cloture = $this->em->getRepository(ClotureRapprochement::class)->findOneBy(['compte' => $compte, 'mois' => $mois]);
        $lignesReleve = $import
            ? $this->em->getRepository(ReleveLigne::class)->findBy(['releve' => $import], ['dateOperation' => 'ASC', 'rang' => 'ASC'])
            : [];

        $plateforme = $this->lignesCompte($compte, $debut, $fin);
        $rapprochees = [];
        foreach ($lignesReleve as $lr) {
            if ($lr->getMouvement()) {
                $rapprochees[$lr->getMouvement()->getId()] = true;
            }
        }
        $parReference = [];
        foreach ($plateforme as $l) {
            foreach (array_filter([$l['referenceOperateur'], $l['reference']]) as $ref) {
                $parReference[mb_strtoupper(trim($ref))][] = $l;
            }
        }

        $lignes = [];
        $releveSansPlateforme = [];
        $montantsDifferents = [];
        foreach ($lignesReleve as $lr) {
            $m = $lr->getMouvement();
            $ligne = [
                'id' => $lr->getId(),
                'date' => $lr->getDateOperation()->format('Y-m-d H:i:s'),
                'reference' => $lr->getReference(),
                'libelle' => $lr->getLibelle(),
                'releve' => $lr->getMontant(),
                'solde' => $lr->getSolde(),
                'plateforme' => null,
                'mouvement' => null,
                'resultat' => 'NON_RAPPROCHE',
                'mode' => $lr->getModeRapprochement(),
                'commentaire' => $lr->getCommentaire(),
            ];
            if ($m) {
                foreach ($plateforme as $l) {
                    if ($l['id'] === $m->getId()) {
                        $ligne['plateforme'] = $l['montantCompte'];
                        break;
                    }
                }
                $ligne['plateforme'] ??= ($compte === 'BANQUE_DEPPS' ? 1 : $m->getSens()) * $m->getMontant();
                $ligne['mouvement'] = $m->getReference();
                $ligne['resultat'] = 'RAPPROCHE';
            } else {
                $ref = mb_strtoupper(trim((string) $lr->getReference()));
                $candidat = $ref !== '' ? ($parReference[$ref][0] ?? null) : null;
                // Même référence mais montant différent : écart à justifier. Même montant (ligne
                // dissociée à la main) : simple ligne non rapprochée.
                if ($candidat && !isset($rapprochees[$candidat['id']]) && $candidat['montantCompte'] !== $lr->getMontant()) {
                    $ligne['plateforme'] = $candidat['montantCompte'];
                    $ligne['mouvement'] = $candidat['reference'];
                    $ligne['resultat'] = 'MONTANT_DIFFERENT';
                    $montantsDifferents[] = $ligne;
                } else {
                    $releveSansPlateforme[] = $ligne;
                }
            }
            $lignes[] = $ligne;
        }

        $plateformeSansReleve = [];
        if ($import) {
            $dejaSignale = array_column($montantsDifferents, 'mouvement');
            foreach ($plateforme as $l) {
                if (!isset($rapprochees[$l['id']]) && !\in_array($l['reference'], $dejaSignale, true)) {
                    $plateformeSansReleve[] = self::exposer($l) + ['montantCompte' => $l['montantCompte']];
                }
            }
        }

        $attente = $compte === 'BANQUE_DEPPS' ? [] : array_filter(
            $this->registre->paiementsNonAboutis(substr($debut, 0, 10), substr($fin, 0, 10), [0]),
            fn ($p) => $p['canal'] === $compte
        );

        $soldePlateforme = $this->soldePlateforme($compte, $mois);
        $soldeReleve = $import?->getSoldeReleve();
        if ($import && $soldeReleve === null && $compte === 'BANQUE_DEPPS') {
            $soldeReleve = array_sum(array_filter(array_column($lignes, 'releve'), fn ($v) => $v > 0));
        }

        $historique = array_map(fn (ClotureRapprochement $c) => [
            'id' => $c->getId(),
            'compte' => $c->getCompte(),
            'compteLibelle' => RegistreFinancier::COMPTES[$c->getCompte()] ?? $c->getCompte(),
            'mois' => $c->getMois(),
            'moisLibelle' => self::moisLibelle($c->getMois()),
            'soldePlateforme' => $c->getSoldePlateforme(),
            'soldeReleve' => $c->getSoldeReleve(),
            'ecart' => $c->getEcart(),
            'valideParNom' => $c->getValideParNom(),
            'valideAt' => $c->getValideAt()->format('Y-m-d H:i:s'),
        ], $this->em->getRepository(ClotureRapprochement::class)->findBy([], ['mois' => 'DESC', 'id' => 'DESC'], 24));

        return [
            'compte' => $compte,
            'compteLibelle' => RegistreFinancier::COMPTES[$compte],
            'mois' => $mois,
            'moisLibelle' => self::moisLibelle($mois),
            'finDeMois' => substr($fin, 0, 10),
            'releve' => $import ? [
                'id' => $import->getId(),
                'nomFichier' => $import->getNomFichier(),
                'importeLe' => $import->getImporteAt()->format('Y-m-d H:i:s'),
                'importePar' => $import->getImporteParNom(),
                'nombreLignes' => $import->getNombreLignes(),
            ] : null,
            'soldePlateforme' => $soldePlateforme,
            'soldeReleve' => $soldeReleve,
            'ecart' => $soldeReleve === null ? null : $soldePlateforme - $soldeReleve,
            'typeSolde' => $compte === 'BANQUE_DEPPS' ? 'FLUX' : 'SOLDE',
            'nombreRapprochees' => count(array_filter($lignes, fn ($l) => $l['resultat'] === 'RAPPROCHE')),
            'lignes' => $lignes,
            'suspens' => [
                'plateformeSansReleve' => ['nombre' => count($plateformeSansReleve), 'montant' => array_sum(array_column($plateformeSansReleve, 'montantCompte')), 'lignes' => $plateformeSansReleve],
                'releveSansPlateforme' => ['nombre' => count($releveSansPlateforme), 'montant' => array_sum(array_column($releveSansPlateforme, 'releve')), 'lignes' => $releveSansPlateforme],
                'montantsDifferents' => ['nombre' => count($montantsDifferents), 'montant' => array_sum(array_map(fn ($l) => $l['releve'] - $l['plateforme'], $montantsDifferents)), 'lignes' => $montantsDifferents],
                'paiementsEnAttente' => ['nombre' => count($attente), 'montant' => array_sum(array_column($attente, 'montant'))],
            ],
            'cloture' => $cloture ? [
                'valideParNom' => $cloture->getValideParNom(),
                'valideAt' => $cloture->getValideAt()->format('Y-m-d H:i:s'),
                'ecart' => $cloture->getEcart(),
            ] : null,
            'verrouille' => $cloture !== null,
            'historique' => $historique,
        ];
    }

    /**
     * Import d'un relevé (le fichier Excel / CSV est lu par le navigateur) :
     * { compte, mois, nomFichier, soldeReleve?, lignes: [{date, reference, libelle, montant, solde?}] }.
     * Remplace le relevé précédent du même mois tant qu'il n'est pas clôturé, puis rapproche
     * automatiquement : par référence (et montant), puis par montant à ± 2 jours.
     */
    #[Route('/rapprochement/import', methods: ['POST'])]
    public function importer(Request $request): JsonResponse
    {
        if ($r = $this->refusDaf()) return $r;
        $lu = $this->lireCompteMois($request, true);
        if ($lu instanceof JsonResponse) return $lu;
        [$compte, $mois, $corps] = $lu;

        if ($this->em->getRepository(ClotureRapprochement::class)->findOneBy(['compte' => $compte, 'mois' => $mois])) {
            return $this->erreur('Ce mois est clôturé pour ce compte : il ne peut plus être modifié.', 409);
        }
        $brutes = $corps['lignes'] ?? null;
        if (!is_array($brutes) || !$brutes) {
            return $this->erreur('Le relevé ne contient aucune ligne exploitable.');
        }
        if (count($brutes) > 20000) {
            return $this->erreur('Relevé trop volumineux (20 000 lignes au maximum).');
        }

        $lignes = [];
        foreach ($brutes as $i => $b) {
            $date = null;
            try {
                $date = !empty($b['date']) ? new \DateTimeImmutable((string) $b['date']) : null;
            } catch (\Exception) {
            }
            $montant = RegistreFinancier::entier($b['montant'] ?? null);
            if (!$date || $montant === 0) {
                return $this->erreur(sprintf('Ligne %d du relevé : date ou montant illisible.', $i + 1));
            }
            $lignes[] = [
                'date' => $date,
                'reference' => mb_substr(trim((string) ($b['reference'] ?? '')), 0, 120) ?: null,
                'libelle' => mb_substr(trim((string) ($b['libelle'] ?? '')), 0, 255) ?: null,
                'montant' => $montant,
                'solde' => isset($b['solde']) && $b['solde'] !== '' && $b['solde'] !== null ? RegistreFinancier::entier($b['solde']) : null,
            ];
        }
        usort($lignes, fn ($a, $b) => $a['date'] <=> $b['date']);

        $soldeReleve = isset($corps['soldeReleve']) && $corps['soldeReleve'] !== '' && $corps['soldeReleve'] !== null
            ? RegistreFinancier::entier($corps['soldeReleve'])
            : (end($lignes)['solde'] ?? null);

        $this->registre->synchroniser();
        $user = $this->utilisateur();
        $nom = AuditFinancierService::nomUtilisateur($user);
        $conn = $this->em->getConnection();
        $conn->beginTransaction();
        try {
            $ancien = $this->em->getRepository(ReleveImport::class)->findOneBy(['compte' => $compte, 'mois' => $mois]);
            if ($ancien) {
                $conn->executeStatement('DELETE FROM releve_ligne WHERE releve_id = ?', [$ancien->getId()]);
                $this->em->remove($ancien);
                $this->em->flush();
            }

            $import = new ReleveImport($compte, $mois);
            $import->setNomFichier(mb_substr((string) ($corps['nomFichier'] ?? ''), 0, 255) ?: null);
            $import->setSoldeReleve($soldeReleve);
            $import->setNombreLignes(count($lignes));
            $import->setImporteParNom($nom);
            $this->em->persist($import);

            $entites = [];
            foreach ($lignes as $i => $l) {
                $lr = new ReleveLigne($import, $i + 1, $l['date'], $l['montant']);
                $lr->setReference($l['reference'])->setLibelle($l['libelle'])->setSolde($l['solde']);
                $this->em->persist($lr);
                $entites[] = $lr;
            }
            $this->rapprocherAutomatiquement($compte, $mois, $entites);
            $this->em->flush();
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();
            return $this->erreur('Import impossible : ' . $e->getMessage(), 500);
        }

        $this->audit->journaliser($user, 'IMPORT', sprintf('Relevé %s — %s', RegistreFinancier::libelleCanal($compte === 'BANQUE_DEPPS' ? 'VIREMENT' : $compte), self::moisLibelle($mois)), $ancien ? 'Relevé précédent remplacé' : null, sprintf('%d lignes', count($lignes)));

        $this->registre->synchroniser();
        $this->registre->oublierCache();
        return $this->ok($this->vueRapprochement($compte, $mois));
    }

    /** @param ReleveLigne[] $lignesReleve */
    private function rapprocherAutomatiquement(string $compte, string $mois, array $lignesReleve): void
    {
        [$debut, $fin] = self::bornesMois($mois);
        $debutLarge = (new \DateTimeImmutable($debut))->modify('-2 days')->format('Y-m-d H:i:s');
        $finLarge = (new \DateTimeImmutable($fin))->modify('+2 days')->format('Y-m-d H:i:s');

        // Mouvements déjà rapprochés sur un autre relevé : exclus.
        $pris = array_flip(array_map('intval', $this->em->getConnection()->fetchFirstColumn(
            'SELECT mouvement_id FROM releve_ligne WHERE mouvement_id IS NOT NULL'
        )));
        $candidats = array_values(array_filter($this->lignesCompte($compte, $debutLarge, $finLarge), fn ($l) => !isset($pris[$l['id']])));
        $repo = $this->em->getRepository(MouvementFinancier::class);

        // 1. Référence + montant
        foreach ($lignesReleve as $lr) {
            $ref = mb_strtoupper(trim((string) $lr->getReference()));
            if ($ref === '') continue;
            foreach ($candidats as $k => $c) {
                $refs = array_map(fn ($v) => mb_strtoupper(trim((string) $v)), [$c['referenceOperateur'], $c['reference']]);
                if (\in_array($ref, $refs, true) && $c['montantCompte'] === $lr->getMontant()) {
                    $lr->rapprocher($repo->find($c['id']), ReleveLigne::RAPPROCHEMENT_REFERENCE, null, 'Automatique');
                    unset($candidats[$k]);
                    break;
                }
            }
        }

        // 2. Montant + date à ± 2 jours (le plus proche)
        foreach ($lignesReleve as $lr) {
            if ($lr->getMouvement()) continue;
            $meilleur = null;
            $ecartMin = PHP_INT_MAX;
            foreach ($candidats as $k => $c) {
                if ($c['montantCompte'] !== $lr->getMontant()) continue;
                $ecart = abs((new \DateTimeImmutable($c['date']))->getTimestamp() - $lr->getDateOperation()->getTimestamp());
                if ($ecart <= 2 * 86400 && $ecart < $ecartMin) {
                    $meilleur = $k;
                    $ecartMin = $ecart;
                }
            }
            if ($meilleur !== null) {
                $lr->rapprocher($repo->find($candidats[$meilleur]['id']), ReleveLigne::RAPPROCHEMENT_MONTANT_DATE, null, 'Automatique');
                unset($candidats[$meilleur]);
            }
        }
    }

    /** Rapprochement manuel d'une ligne restante : { ligne, mouvement (référence), commentaire }. */
    #[Route('/rapprochement/manuel', methods: ['POST'])]
    public function rapprocherManuellement(Request $request): JsonResponse
    {
        if ($r = $this->refusDaf()) return $r;
        $corps = json_decode($request->getContent(), true) ?: [];
        $ligne = $this->em->getRepository(ReleveLigne::class)->find((int) ($corps['ligne'] ?? 0));
        if (!$ligne) {
            return $this->erreur('Ligne de relevé introuvable.', 404);
        }
        $releve = $ligne->getReleve();
        if ($this->em->getRepository(ClotureRapprochement::class)->findOneBy(['compte' => $releve->getCompte(), 'mois' => $releve->getMois()])) {
            return $this->erreur('Ce mois est clôturé : il ne peut plus être modifié.', 409);
        }
        $commentaire = trim((string) ($corps['commentaire'] ?? ''));
        if ($commentaire === '') {
            return $this->erreur('Un commentaire est obligatoire pour un rapprochement manuel.');
        }
        $user = $this->utilisateur();
        $nom = AuditFinancierService::nomUtilisateur($user);

        $reference = trim((string) ($corps['mouvement'] ?? ''));
        if ($reference === '') {
            // Dissocier une ligne rapprochée à tort
            $avant = $ligne->getMouvement()?->getReference();
            $ligne->rapprocher(null, null, $commentaire, $nom);
            $this->em->flush();
            $this->audit->journaliser($user, 'RAPPROCHEMENT', sprintf('Ligne %d du relevé %s', $ligne->getRang(), self::moisLibelle($releve->getMois())), $avant, 'Dissociée — ' . $commentaire);
        } else {
            $mouvement = $this->em->getRepository(MouvementFinancier::class)->findOneBy(['reference' => $reference]);
            if (!$mouvement) {
                return $this->erreur('Mouvement introuvable dans le registre.', 404);
            }
            $deja = $this->em->getRepository(ReleveLigne::class)->findOneBy(['mouvement' => $mouvement]);
            if ($deja && $deja->getId() !== $ligne->getId()) {
                return $this->erreur('Ce mouvement est déjà rapproché d’une autre ligne de relevé.', 409);
            }
            $ligne->rapprocher($mouvement, ReleveLigne::RAPPROCHEMENT_MANUEL, $commentaire, $nom);
            $this->em->flush();
            $this->audit->journaliser($user, 'RAPPROCHEMENT', sprintf('Ligne %d du relevé %s', $ligne->getRang(), self::moisLibelle($releve->getMois())), null, sprintf('%s — %s', $reference, $commentaire));
        }

        $this->registre->synchroniser();
        $this->registre->oublierCache();
        return $this->ok($this->vueRapprochement($releve->getCompte(), $releve->getMois()));
    }

    /** Validation et clôture du mois : { compte, mois }. Le mois est ensuite verrouillé. */
    #[Route('/rapprochement/cloturer', methods: ['POST'])]
    public function cloturer(Request $request): JsonResponse
    {
        if ($r = $this->refusDaf()) return $r;
        $lu = $this->lireCompteMois($request, true);
        if ($lu instanceof JsonResponse) return $lu;
        [$compte, $mois] = $lu;

        if ($mois >= date('Y-m')) {
            return $this->erreur('Seul un mois terminé peut être clôturé.');
        }
        if ($this->em->getRepository(ClotureRapprochement::class)->findOneBy(['compte' => $compte, 'mois' => $mois])) {
            return $this->erreur('Ce mois est déjà clôturé pour ce compte.', 409);
        }
        $this->registre->synchroniser();
        $vue = $this->vueRapprochement($compte, $mois);
        if (!$vue['releve']) {
            return $this->erreur('Importez d’abord le relevé du mois.');
        }

        $user = $this->utilisateur();
        $nom = AuditFinancierService::nomUtilisateur($user);
        $cloture = new ClotureRapprochement($compte, $mois, $vue['soldePlateforme'], $vue['soldeReleve'], $nom, [
            'compteLibelle' => $vue['compteLibelle'],
            'moisLibelle' => $vue['moisLibelle'],
            'finDeMois' => $vue['finDeMois'],
            'typeSolde' => $vue['typeSolde'],
            'releve' => $vue['releve'],
            'nombreLignes' => count($vue['lignes']),
            'nombreRapprochees' => $vue['nombreRapprochees'],
            'suspens' => $vue['suspens'],
            'lignes' => $vue['lignes'],
        ]);
        $this->em->persist($cloture);
        $this->em->flush();

        $this->audit->journaliser($user, 'CLOTURE', sprintf('Rapprochement — %s (%s)', self::moisLibelle($mois), RegistreFinancier::COMPTES[$compte]), 'Ouvert', sprintf('Clôturé, écart %s', number_format($cloture->getEcart(), 0, ',', ' ')));

        return $this->ok($this->vueRapprochement($compte, $mois));
    }

    /** Clôture enregistrée (instantané) pour régénérer l'état de rapprochement PDF. */
    #[Route('/rapprochement/clotures/{id}', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function cloture(int $id): JsonResponse
    {
        if ($r = $this->refusLecture()) return $r;
        $c = $this->em->getRepository(ClotureRapprochement::class)->find($id);
        if (!$c) {
            return $this->erreur('Clôture introuvable.', 404);
        }
        return $this->ok([
            'id' => $c->getId(),
            'compte' => $c->getCompte(),
            'mois' => $c->getMois(),
            'soldePlateforme' => $c->getSoldePlateforme(),
            'soldeReleve' => $c->getSoldeReleve(),
            'ecart' => $c->getEcart(),
            'valideParNom' => $c->getValideParNom(),
            'valideAt' => $c->getValideAt()->format('Y-m-d H:i:s'),
            'details' => $c->getDetails(),
        ]);
    }

    // ── 6. Paiements en attente et échecs ───────────────────────────────────

    #[Route('/attente', methods: ['GET'])]
    public function attente(Request $request): JsonResponse
    {
        if ($r = $this->refusLecture()) return $r;
        [$debut, $fin] = $this->periode($request);
        $filtres = $this->filtres($request, ['canal', 'motif']);

        $tous = array_values(array_filter($this->registre->paiementsNonAboutis($debut, $fin), function ($p) use ($filtres) {
            if (!empty($filtres['canal']) && $p['canal'] !== $filtres['canal']) return false;
            if (!empty($filtres['motif']) && $p['statut'] === 'ECHEC' && $p['motif'] !== $filtres['motif']) return false;
            return true;
        }));
        $limite24h = (new \DateTimeImmutable('-24 hours'))->format('Y-m-d H:i:s');
        $exposer = function ($p) {
            $p['telephone'] = RegistreFinancier::masquerTelephone($p['telephone']);
            $p['canalLibelle'] = RegistreFinancier::libelleCanal($p['canal']);
            $p['depuisHeures'] = (int) floor((time() - strtotime($p['date'])) / 3600);
            $p['depuisMinutes'] = (int) floor((time() - strtotime($p['date'])) / 60);
            $p['reverifiable'] = $p['canal'] === 'MTN_MOMO' && !empty($p['referenceOperateur']);
            unset($p['raison']);
            return $p;
        };

        $enAttente = array_values(array_filter($tous, fn ($p) => $p['statut'] === 'EN_ATTENTE'));
        $echecs = array_values(array_filter($tous, fn ($p) => $p['statut'] === 'ECHEC' && !$p['debiteNonConfirme']));
        $debites = array_values(array_filter($tous, fn ($p) => $p['debiteNonConfirme']));
        $motifs = [];
        foreach ($echecs as $p) {
            $motifs[$p['motif']] = ($motifs[$p['motif']] ?? 0) + 1;
        }
        arsort($motifs);

        $onglet = (string) $request->query->get('onglet', 'attente');
        $liste = match ($onglet) {
            'echecs' => $echecs,
            'debites' => $debites,
            default => $enAttente,
        };

        return $this->ok(self::paginer(array_map($exposer, $liste), $request) + [
            'periode' => ['debut' => $debut, 'fin' => $fin],
            'enAttente' => ['nombre' => count($enAttente), 'montant' => array_sum(array_column($enAttente, 'montant'))],
            'echecs' => ['nombre' => count($echecs), 'montant' => array_sum(array_column($echecs, 'montant'))],
            'enAttentePlus24h' => count(array_filter($enAttente, fn ($p) => $p['date'] < $limite24h)),
            'debitesNonConfirmes' => ['nombre' => count($debites), 'montant' => array_sum(array_column($debites, 'montant'))],
            'motifs' => array_map(fn ($m, $n) => ['motif' => $m, 'nombre' => $n], array_keys($motifs), $motifs),
        ]);
    }

    /** Interroge l'API de statut MTN MoMo pour un paiement en attente (ou en échec). */
    #[Route('/attente/{id}/reverifier', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function reverifier(int $id, PaiementProService $paiementProService): JsonResponse
    {
        if ($r = $this->refusLecture()) return $r;
        $transaction = $this->em->getRepository(Transaction::class)->find($id);
        if (!$transaction || $transaction->getState() === 1) {
            return $this->erreur('Paiement introuvable ou déjà réussi.', 404);
        }
        if (RegistreFinancier::normaliserCanal($transaction->getChannel()) !== 'MTN_MOMO' || !$transaction->getReference()) {
            return $this->erreur('La revérification n’est disponible que pour MTN MoMo pour l’instant.', 422);
        }

        $avant = $transaction->getState();
        try {
            $resultat = $paiementProService->verifierStatutPaiementPro($transaction->getReference());
        } catch (\Throwable $e) {
            return $this->erreur('MTN MoMo n’a pas répondu : ' . $e->getMessage(), 502);
        }
        if (empty($resultat['success'])) {
            return $this->erreur('MTN MoMo n’a pas pu confirmer le statut : ' . ($resultat['error'] ?? 'erreur inconnue'), 502);
        }

        $this->em->refresh($transaction);
        $statutOperateur = $resultat['status'] ?? null;
        $donnees = json_decode((string) $transaction->getData(), true);
        $donnees = is_array($donnees) ? $donnees : [];
        $donnees['daf_verifie_le'] = date('Y-m-d H:i:s');
        $donnees['daf_statut_operateur'] = $statutOperateur;
        // Usager débité chez l'opérateur mais paiement non abouti côté plateforme : à régulariser.
        $donnees['daf_debite_non_confirme'] = \in_array($statutOperateur, ['SUCCESSFUL', 'COMPLETED'], true) && $transaction->getState() !== 1;
        $transaction->setData(json_encode($donnees, JSON_UNESCAPED_UNICODE));
        $this->em->flush();
        $this->registre->synchroniser();

        $libelle = fn (?int $s) => match ($s) { 1 => 'Réussi', 0 => 'En attente', default => 'Échec' };
        $this->audit->journaliser($this->utilisateur(), 'REVERIFICATION', 'ENC-' . RegistreFinancier::numero($id), $libelle($avant), sprintf('%s (MTN : %s)', $libelle($transaction->getState()), $statutOperateur ?? 'inconnu'));

        return $this->ok([
            'statutOperateur' => $statutOperateur,
            'statut' => match ($transaction->getState()) { 1 => 'REUSSI', 0 => 'EN_ATTENTE', default => 'ECHEC' },
            'debiteNonConfirme' => $donnees['daf_debite_non_confirme'],
        ]);
    }

    // ── 7. États et exports ─────────────────────────────────────────────────

    /** État de caisse / état mensuel sur une période, avec les lignes si ?lignes=1. */
    #[Route('/etat', methods: ['GET'])]
    public function etat(Request $request): JsonResponse
    {
        if ($r = $this->refusLecture()) return $r;
        $this->registre->synchroniser();
        [$debut, $fin] = $this->periode($request);
        $lignes = $this->registre->lignesPeriode($debut, $fin);
        $t = $this->totaux($lignes);

        $parActe = []; $parCanal = []; $reversements = []; $ajustements = 0;
        foreach ($lignes as $l) {
            if ($l['type'] === MouvementFinancier::TYPE_ENCAISSEMENT) {
                $a = $l['acte'] ?: 'AUTRE';
                $parActe[$a] ??= ['libelle' => RegistreFinancier::ACTES[$a] ?? $a, 'nombre' => 0, 'montant' => 0];
                $parActe[$a]['nombre']++;
                $parActe[$a]['montant'] += $l['montant'];
                $parCanal[$l['canal']] ??= ['libelle' => RegistreFinancier::libelleCanal($l['canal']), 'nombre' => 0, 'montant' => 0];
                $parCanal[$l['canal']]['nombre']++;
                $parCanal[$l['canal']]['montant'] += $l['montant'];
            } elseif ($l['type'] === MouvementFinancier::TYPE_REVERSEMENT) {
                $reversements[] = self::exposer($l);
            } elseif (\in_array($l['type'], [MouvementFinancier::TYPE_AJUSTEMENT, MouvementFinancier::TYPE_REMBOURSEMENT], true)) {
                $ajustements += $l['sens'] * $l['montant'];
            }
        }
        $ouverture = $this->registre->soldeAvant($debut . ' 00:00:00');

        return $this->ok([
            'periode' => ['debut' => $debut, 'fin' => $fin],
            'soldeOuverture' => $ouverture,
            'entrees' => $t['entrees'],
            'sorties' => $t['sorties'],
            'encaisse' => $t['encaisse'],
            'nombrePaiements' => $t['nombrePaiements'],
            'frais' => $t['frais'],
            'reverse' => $t['reverse'],
            'ajustements' => $ajustements,
            'soldeCloture' => $this->registre->soldeAvant(self::lendemain($fin)),
            'parActe' => array_values($parActe),
            'parCanal' => array_values($parCanal),
            'reversements' => $reversements,
            'lignes' => $request->query->get('lignes') ? array_map([self::class, 'exposer'], $lignes) : null,
            'regleFrais' => RegistreFinancier::REGLE_FRAIS,
        ]);
    }

    // ── 8. Piste d'audit ────────────────────────────────────────────────────

    #[Route('/audit', methods: ['GET'])]
    public function pisteAudit(Request $request): JsonResponse
    {
        if ($r = $this->refusLecture()) return $r;
        [$debut, $fin] = $this->periode($request);
        [$d, $f] = RegistreFinancier::bornes($debut, $fin);
        $filtres = $this->filtres($request, ['utilisateur', 'action']);

        $qb = $this->em->getRepository(AuditFinancier::class)->createQueryBuilder('a')
            ->andWhere('a.createdAt BETWEEN :d AND :f')
            ->setParameter('d', new \DateTimeImmutable($d))
            ->setParameter('f', new \DateTimeImmutable($f))
            ->orderBy('a.createdAt', 'DESC')->addOrderBy('a.id', 'DESC');
        if (!empty($filtres['utilisateur'])) {
            $qb->andWhere('a.utilisateur = :u')->setParameter('u', $filtres['utilisateur']);
        }
        if (!empty($filtres['action'])) {
            $qb->andWhere('a.action = :ac')->setParameter('ac', $filtres['action']);
        }
        $lignes = array_map(fn (AuditFinancier $a) => [
            'id' => $a->getId(),
            'date' => $a->getCreatedAt()->format('Y-m-d H:i:s'),
            'utilisateur' => $a->getUtilisateur(),
            'role' => $a->getRole(),
            'action' => $a->getAction(),
            'actionLibelle' => AuditFinancier::ACTIONS[$a->getAction()] ?? $a->getAction(),
            'objet' => $a->getObjet(),
            'avant' => $a->getAvant(),
            'apres' => $a->getApres(),
            'adresseIp' => self::masquerIp($a->getAdresseIp()),
        ], $qb->getQuery()->getResult());

        $utilisateurs = $this->em->getConnection()->fetchFirstColumn('SELECT DISTINCT utilisateur FROM audit_financier ORDER BY utilisateur');

        return $this->ok(self::paginer($lignes, $request) + [
            'periode' => ['debut' => $debut, 'fin' => $fin],
            'utilisateurs' => $utilisateurs,
        ]);
    }

    private static function masquerIp(?string $ip): ?string
    {
        if (!$ip) return null;
        if (str_contains($ip, '.')) {
            $p = explode('.', $ip);
            return $p[0] . '.' . ($p[1] ?? '') . '.•.•';
        }
        return substr($ip, 0, 9) . '…';
    }

    /** Trace un export (appelé par le navigateur après génération du fichier). */
    #[Route('/audit/export', methods: ['POST'])]
    public function tracerExport(Request $request): JsonResponse
    {
        if ($r = $this->refusLecture()) return $r;
        $corps = json_decode($request->getContent(), true) ?: [];
        $document = mb_substr(trim((string) ($corps['document'] ?? '')), 0, 120);
        $format = mb_strtoupper(mb_substr(trim((string) ($corps['format'] ?? '')), 0, 10));
        $periode = mb_substr(trim((string) ($corps['periode'] ?? '')), 0, 60);
        if ($document === '' || !\in_array($format, ['PDF', 'EXCEL', 'CSV'], true)) {
            return $this->erreur('Export invalide.');
        }
        $this->audit->journaliser($this->utilisateur(), 'EXPORT', $document . ($periode ? ' — ' . $periode : ''), null, sprintf('%s généré', $format === 'EXCEL' ? 'Excel' : $format));
        return $this->ok(['trace' => true]);
    }

    /** Derniers exports réalisés (écran États et exports). */
    #[Route('/exports', methods: ['GET'])]
    public function derniersExports(): JsonResponse
    {
        if ($r = $this->refusLecture()) return $r;
        $exports = $this->em->getRepository(AuditFinancier::class)->findBy(['action' => 'EXPORT'], ['createdAt' => 'DESC', 'id' => 'DESC'], 10);
        return $this->ok(array_map(function (AuditFinancier $a) {
            $parties = explode(' — ', $a->getObjet(), 2);
            return [
                'date' => $a->getCreatedAt()->format('Y-m-d H:i:s'),
                'document' => $parties[0],
                'periode' => $parties[1] ?? null,
                'format' => preg_replace('/ généré$/', '', (string) $a->getApres()),
                'par' => $a->getRole() ?: $a->getUtilisateur(),
                'utilisateur' => $a->getUtilisateur(),
            ];
        }, $exports));
    }
}
