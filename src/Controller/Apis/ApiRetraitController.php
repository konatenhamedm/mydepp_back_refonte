<?php

namespace App\Controller\Apis;

use App\Controller\Apis\Config\ApiInterface;
use App\Entity\PieceFinanciere;
use App\Entity\Retrait;
use App\Repository\RetraitRepository;
use App\Service\AuditFinancierService;
use App\Service\PieceFinanciereService;
use App\Service\RegistreFinancier;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Reversements vers la DEPPS (anciennement « demandes de retrait »).
 *
 * Cycle : 1. demandé (administrateur) → 2. validé (super administrateur, montant ≤ solde
 * disponible) → 3. exécuté (administrateur : date, référence, preuve ; le solde baisse) →
 * 4. reçu en banque (DAF : date de crédit, avis de crédit) → 5. rapproché (relevé importé).
 * Un reversement ne se supprime jamais : après exécution, l'annulation écrit une
 * contre-passation dans le registre.
 */
#[Route('/api/retrait')]
class ApiRetraitController extends ApiInterface
{
    private function estAdministrateur(): bool
    {
        $user = $this->getUser();
        return $user && ($user->getTypeUser() === 'ADMINISTRATEUR' || \in_array('ROLE_SUPER_ADMIN', $user->getRoles(), true));
    }

    private function estValidateur(): bool
    {
        $user = $this->getUser();
        return $user && \in_array('ROLE_SUPER_ADMIN', $user->getRoles(), true);
    }

    private function estDaf(): bool
    {
        $user = $this->getUser();
        return $user && $user->getTypeUser() === 'COMPTABLE';
    }

    private function refus(string $message, int $code = 403): Response
    {
        $this->setMessage($message);
        $this->setStatusCode($code);
        return $this->response('[]');
    }

    private function donnees(Request $request): array
    {
        $donnees = $request->request->all();
        if ($request->getContent() && str_contains((string) $request->headers->get('Content-Type'), 'json')) {
            $json = json_decode($request->getContent(), true);
            if (is_array($json)) {
                $donnees = $json + $donnees;
            }
        }
        return $donnees;
    }

    private static function lireDate(?string $valeur): ?\DateTimeImmutable
    {
        if (!$valeur) {
            return null;
        }
        try {
            $date = new \DateTimeImmutable($valeur);
        } catch (\Exception) {
            return null;
        }
        // Date seule : on garde l'heure courante si c'est aujourd'hui, midi sinon.
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $valeur)) {
            $date = $valeur === date('Y-m-d') ? new \DateTimeImmutable() : $date->setTime(12, 0);
        }
        return $date;
    }

    #[Route('/', methods: ['GET'])]
    /**
     * Historique paginé des reversements (le plus récent en premier).
     * Paramètres : ?with_pagination=true&page=1&limit=10&statut=en_attente
     */
    #[OA\Tag(name: 'retrait')]
    public function index(Request $request, RetraitRepository $retraitRepository): Response
    {
        try {
            if (!$this->estAdministrateur() && !$this->estDaf()) {
                return $this->refus('Action non autorisée.');
            }

            $statut = $request->query->get('statut');
            $qb = $retraitRepository->findAllOrderedQueryBuilder($statut ?: null);

            return $this->responseData($qb, 'group1', ['Content-Type' => 'application/json']);
        } catch (\Exception $exception) {
            return $this->refus($exception->getMessage(), 500);
        }
    }

    #[Route('/create', methods: ['POST'])]
    /**
     * Demande de reversement (administrateur) : montant, mode (VIREMENT | MOBILE_MONEY),
     * canal (MTN_MOMO | MOOV_MONEY), bénéficiaire (RIB ou numéro marchand), motif.
     * Compatibilité : « telephone » seul = mobile money MTN vers ce numéro.
     */
    #[OA\Tag(name: 'retrait')]
    public function create(Request $request, RetraitRepository $retraitRepository, AuditFinancierService $audit): Response
    {
        try {
            if (!$this->estAdministrateur()) {
                return $this->refus('Seul un administrateur peut demander un reversement.');
            }

            $d = $this->donnees($request);
            $montant = RegistreFinancier::entier($d['montant'] ?? null);
            $mode = ($d['mode'] ?? '') === Retrait::MODE_VIREMENT ? Retrait::MODE_VIREMENT : Retrait::MODE_MOBILE_MONEY;
            $telephone = trim((string) ($d['telephone'] ?? ''));
            $beneficiaire = trim((string) ($d['beneficiaire'] ?? '')) ?: $telephone;
            $canal = $mode === Retrait::MODE_VIREMENT
                ? 'VIREMENT'
                : (\in_array($d['canal'] ?? null, ['MTN_MOMO', 'MOOV_MONEY'], true) ? $d['canal'] : 'MTN_MOMO');

            if ($montant <= 0) {
                return $this->refus('Le montant est obligatoire et doit être positif.', 400);
            }
            if ($beneficiaire === '') {
                return $this->refus($mode === Retrait::MODE_VIREMENT
                    ? 'Le RIB du compte bancaire DEPPS est obligatoire.'
                    : 'Le numéro marchand est obligatoire.', 400);
            }

            $user = $this->getUser();
            $retrait = new Retrait();
            $retrait->setUser($user);
            $retrait->setMontant((string) $montant);
            $retrait->setTelephone($mode === Retrait::MODE_MOBILE_MONEY ? mb_substr($beneficiaire, 0, 50) : '');
            $retrait->setMode($mode);
            $retrait->setCanal($canal);
            $retrait->setBeneficiaire(mb_substr($beneficiaire, 0, 255));
            $retrait->setMotif(trim((string) ($d['motif'] ?? '')) ?: null);
            $retrait->setDemandePar(AuditFinancierService::nomUtilisateur($user));
            $retrait->setCreatedBy($user);
            $retrait->setUpdatedBy($user);
            $retrait->setCreatedAtValue();
            $retrait->setUpdatedAt();
            $retraitRepository->add($retrait, true);

            $audit->journaliser($user, 'CREATION', $retrait->numero(), null, sprintf('Demandé — %s', number_format($montant, 0, ',', ' ')));

            // L'e-mail est secondaire : la demande est déjà enregistrée.
            try {
                $this->sendMailService->send(
                    'depps@leadagro.net',
                    'dg@mcm-ci.com',
                    'Nouvelle demande de retrait',
                    'retrait_demande',
                    [
                        'retrait' => [
                            'reference' => $retrait->numero(),
                            'montant' => $retrait->getMontant(),
                            'telephone' => $retrait->getBeneficiaire(),
                            'demandePar' => $retrait->getDemandePar(),
                            'date' => (new \DateTime())->format('d/m/Y à H:i'),
                        ],
                    ]
                );
            } catch (\Exception) {
            }

            return $this->responseData($retrait, 'group1', ['Content-Type' => 'application/json']);
        } catch (\Exception $exception) {
            return $this->refus($exception->getMessage(), 500);
        }
    }

    #[Route('/valider/{id}', methods: ['POST'])]
    /**
     * Étape 2 — validation par un super administrateur. Le montant ne peut dépasser le
     * solde disponible moins les autres reversements en cours.
     */
    #[OA\Tag(name: 'retrait')]
    public function valider(?Retrait $retrait, RetraitRepository $retraitRepository, RegistreFinancier $registre, AuditFinancierService $audit): Response
    {
        try {
            if (!$this->estValidateur()) {
                return $this->refus('Action réservée aux super administrateurs.');
            }
            if (!$retrait) {
                return $this->refus('Ce reversement est introuvable.', 404);
            }
            if ($retrait->getStatut() !== Retrait::STATUT_DEMANDE) {
                return $this->refus('Seul un reversement au statut « Demandé » peut être validé.', 400);
            }

            $registre->synchroniser();
            $enCours = $registre->reversementsEnCours();
            $montant = RegistreFinancier::entier($retrait->getMontant());
            $disponible = $registre->soldeActuel() - ($enCours['montant'] - $montant);
            if ($montant > $disponible) {
                return $this->refus(sprintf(
                    'Montant supérieur au solde disponible (%s FCFA, reversements en cours déduits).',
                    number_format(max(0, $disponible), 0, ',', ' ')
                ), 400);
            }

            $user = $this->getUser();
            $nom = AuditFinancierService::nomUtilisateur($user);
            $retrait->setStatut(Retrait::STATUT_VALIDE);
            $retrait->setValideParNom($nom);
            $retrait->setValideAt(new \DateTimeImmutable());
            $retrait->setTraiteParNom($nom);
            $retrait->setTraiteAt(new \DateTimeImmutable());
            $retrait->setUpdatedBy($user);
            $retrait->setUpdatedAt();
            $retraitRepository->add($retrait, true);

            $audit->journaliser($user, 'VALIDATION', $retrait->numero(), 'Demandé', 'Validé');

            $this->setMessage('Reversement validé. Il peut maintenant être exécuté.');
            return $this->responseData($retrait, 'group1', ['Content-Type' => 'application/json']);
        } catch (\Exception $exception) {
            return $this->refus($exception->getMessage(), 500);
        }
    }

    #[Route('/executer/{id}', methods: ['POST'])]
    /**
     * Étape 3 — exécution (administrateur) : dateExecution, reference (du virement ou du
     * transfert) et piece (ordre de virement / preuve de transfert, multipart). Le solde
     * baisse à cette étape.
     */
    #[OA\Tag(name: 'retrait')]
    public function executer(
        Request $request,
        ?Retrait $retrait,
        RetraitRepository $retraitRepository,
        RegistreFinancier $registre,
        PieceFinanciereService $pieces,
        AuditFinancierService $audit
    ): Response {
        try {
            if (!$this->estAdministrateur()) {
                return $this->refus('Seul un administrateur peut exécuter un reversement.');
            }
            if (!$retrait) {
                return $this->refus('Ce reversement est introuvable.', 404);
            }
            if ($retrait->getStatut() !== Retrait::STATUT_VALIDE) {
                return $this->refus('Seul un reversement validé peut être exécuté.', 400);
            }

            $d = $this->donnees($request);
            $reference = trim((string) ($d['reference'] ?? ''));
            if ($reference === '') {
                return $this->refus('La référence du virement ou du transfert est obligatoire.', 400);
            }
            $date = self::lireDate($d['dateExecution'] ?? null) ?? new \DateTimeImmutable();
            if ($date > new \DateTimeImmutable('+5 minutes')) {
                return $this->refus('La date d’exécution ne peut pas être dans le futur.', 400);
            }

            $user = $this->getUser();
            $nom = AuditFinancierService::nomUtilisateur($user);
            $piece = $pieces->creer($request->files->get('piece'), $nom, 'L’ordre de virement ou la preuve de transfert');
            if (\is_string($piece)) {
                return $this->refus($piece, 400);
            }

            $retrait->setStatut(Retrait::STATUT_EXECUTE);
            $retrait->setExecuteParNom($nom);
            $retrait->setExecuteAt($date);
            $retrait->setReferenceExecution(mb_substr($reference, 0, 120));
            $retrait->setPieceExecution($piece);
            $retrait->setUpdatedBy($user);
            $retrait->setUpdatedAt();
            $retraitRepository->add($retrait, true);
            $registre->synchroniser();

            $audit->journaliser($user, 'EXECUTION', $retrait->numero(), 'Validé', sprintf('Exécuté — réf. %s', $reference));

            $this->setMessage('Reversement exécuté : il est déduit du solde.');
            return $this->responseData($retrait, 'group1', ['Content-Type' => 'application/json']);
        } catch (\Exception $exception) {
            return $this->refus($exception->getMessage(), 500);
        }
    }

    #[Route('/reception/{id}', methods: ['POST'])]
    /**
     * Étape 4 — confirmation de réception en banque par le DAF : dateCredit et piece (avis de
     * crédit ou relevé marchand, multipart). Celui qui fait sortir l'argent n'est pas celui
     * qui confirme qu'il est arrivé.
     */
    #[OA\Tag(name: 'retrait')]
    public function reception(
        Request $request,
        ?Retrait $retrait,
        RetraitRepository $retraitRepository,
        PieceFinanciereService $pieces,
        AuditFinancierService $audit
    ): Response {
        try {
            if (!$this->estDaf()) {
                return $this->refus('La réception est confirmée par le DAF.');
            }
            if (!$retrait) {
                return $this->refus('Ce reversement est introuvable.', 404);
            }
            if ($retrait->getStatut() !== Retrait::STATUT_EXECUTE) {
                return $this->refus('Seul un reversement exécuté peut être confirmé.', 400);
            }

            $d = $this->donnees($request);
            $date = self::lireDate($d['dateCredit'] ?? null);
            if (!$date) {
                return $this->refus('La date de crédit sur le compte DEPPS est obligatoire.', 400);
            }
            if ($date > new \DateTimeImmutable('+5 minutes')) {
                return $this->refus('La date de crédit ne peut pas être dans le futur.', 400);
            }
            if ($retrait->getExecuteAt() && $date->format('Y-m-d') < $retrait->getExecuteAt()->format('Y-m-d')) {
                return $this->refus('La date de crédit ne peut pas précéder la date d’exécution.', 400);
            }

            $user = $this->getUser();
            $nom = AuditFinancierService::nomUtilisateur($user);
            $piece = $pieces->creer($request->files->get('piece'), $nom, 'L’avis de crédit ou le relevé marchand');
            if (\is_string($piece)) {
                return $this->refus($piece, 400);
            }

            $retrait->setStatut(Retrait::STATUT_RECU);
            $retrait->setRecuParNom($nom);
            $retrait->setRecuAt($date);
            $retrait->setPieceReception($piece);
            $retrait->setUpdatedBy($user);
            $retrait->setUpdatedAt();
            $retraitRepository->add($retrait, true);

            $audit->journaliser($user, 'CONFIRMATION', $retrait->numero(), 'Exécuté', 'Reçu');

            $this->setMessage('Réception confirmée.');
            return $this->responseData($retrait, 'group1', ['Content-Type' => 'application/json']);
        } catch (\Exception $exception) {
            return $this->refus($exception->getMessage(), 500);
        }
    }

    #[Route('/annuler/{id}', methods: ['POST'])]
    /**
     * Annulation par un super administrateur, avec motif. Avant exécution : simple
     * annulation. Après exécution : le motif est obligatoire et une contre-passation est
     * écrite dans le registre (le reversement n'est jamais supprimé).
     */
    #[OA\Tag(name: 'retrait')]
    public function annuler(Request $request, ?Retrait $retrait, RetraitRepository $retraitRepository, RegistreFinancier $registre, AuditFinancierService $audit): Response
    {
        try {
            if (!$this->estValidateur()) {
                return $this->refus('Action réservée aux super administrateurs.');
            }
            if (!$retrait) {
                return $this->refus('Ce reversement est introuvable.', 404);
            }
            if ($retrait->getStatut() === Retrait::STATUT_ANNULE) {
                $this->setMessage('Ce reversement est déjà annulé.');
                return $this->responseData($retrait, 'group1', ['Content-Type' => 'application/json']);
            }

            $d = $this->donnees($request);
            $motif = trim((string) ($d['motif'] ?? '')) ?: null;
            $dejaExecute = $retrait->getExecuteAt() !== null;
            if ($dejaExecute && !$motif) {
                return $this->refus('Le motif est obligatoire pour annuler un reversement déjà exécuté.', 400);
            }

            $user = $this->getUser();
            $nom = AuditFinancierService::nomUtilisateur($user);
            $avant = $retrait->getStatut();
            $retrait->setStatut(Retrait::STATUT_ANNULE);
            $retrait->setMotifAnnulation($motif);
            $retrait->setTraiteParNom($nom);
            $retrait->setTraiteAt(new \DateTimeImmutable());
            $retrait->setAnnuleAt(new \DateTimeImmutable());
            $retrait->setUpdatedBy($user);
            $retrait->setUpdatedAt();
            $retraitRepository->add($retrait, true);
            if ($dejaExecute) {
                $registre->synchroniser();
            }

            $audit->journaliser($user, 'ANNULATION', $retrait->numero(), $avant, $dejaExecute ? 'Annulé — contre-passation' : 'Annulé');

            $this->setMessage($dejaExecute ? 'Reversement annulé : une contre-passation a été écrite.' : 'Reversement annulé.');
            return $this->responseData($retrait, 'group1', ['Content-Type' => 'application/json']);
        } catch (\Exception $exception) {
            return $this->refus($exception->getMessage(), 500);
        }
    }

    #[Route('/piece/{id}/{type}', methods: ['GET'], requirements: ['type' => 'execution|reception'])]
    /**
     * Pièce justificative d'un reversement (administrateurs et DAF uniquement).
     */
    #[OA\Tag(name: 'retrait')]
    public function piece(?Retrait $retrait, string $type, PieceFinanciereService $pieces): Response
    {
        if (!$this->estAdministrateur() && !$this->estDaf()) {
            return $this->refus('Action non autorisée.');
        }
        $piece = $retrait ? ($type === 'execution' ? $retrait->getPieceExecution() : $retrait->getPieceReception()) : null;
        if (!$piece instanceof PieceFinanciere) {
            return $this->refus('Pièce introuvable.', 404);
        }
        return $pieces->reponse($piece);
    }
}
