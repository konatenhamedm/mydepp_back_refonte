<?php


namespace App\Service;

use App\Controller\FileTrait;
use App\Entity\TempProfessionnel;
use App\Entity\Transaction;
use App\Entity\User;
use App\Repository\ProfessionnelRepository;
use App\Repository\TempEtablissementRepository;
use App\Repository\TempProfessionnelRepository;
use App\Repository\TransactionRepository;
use App\Repository\UserRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class PaiementProService
{

    use FileTrait;
    public function __construct(
        private \App\Service\TarifEtablissementService $tarifService,
        private TransactionRepository $transactionRepository,
        private UserRepository $userRepository,
        private HttpClientInterface $httpClient,
        private Utils $utils,
        private ProfessionnelRepository $professionnelRepository,
        private EntityManagerInterface $em,
        private TempProfessionnelRepository $tempProfessionnelRepository,
        private TempEtablissementRepository $tempEtablissementRepository,
        private PaiementService $paiementService,
        private LoggerInterface $logger
    ) {}

    /**
     * Surcharge locale pour éviter l'appel à getParameter() (disponible uniquement en Controller).
     */
    public function getUploadDir($path, $create = false)
    {
        $uploadBaseDir = dirname(__DIR__, 2) . '/public/uploads';
        $path = $uploadBaseDir . '/' . $path;

        if ($create && !is_dir($path)) {
            mkdir($path, 0777, true);
        }

        return $path;
    }

    /**
     * Initie un paiement professionnel via Momo en mimiquant PaiementService
     */
    public function traiterPaiement(Request $request): array
    {
        $data = $request->request->all(); // FormData text fields
        if (empty($data)) {
            $data = json_decode($request->getContent(), true) ?? [];
        }

        $type = $data['type'] ?? $request->get('type');
        $professionInfo = $data['profession'] ?? $request->get('profession');
        $niveauInterventionInfo = $data['niveauIntervention'] ?? $request->get('niveauIntervention');

        $email = $data['email'] ?? $request->get('email');
        if ($email && $this->userRepository->findOneBy(['email' => $email])) {
            return ['code' => 409, 'error' => 'Cet email est déjà utilisé par un autre compte.'];
        }

        $montant = $type == "professionnel"
            ? $this->em->getRepository(\App\Entity\Profession::class)->find($professionInfo)->getMontantNouvelleDemande()
            : $this->tarifService->montantInscription($niveauInterventionInfo, $request->get('natureEtablissement') ?? ($data['natureEtablissement'] ?? null));

        $phoneNumber = $data['phoneNumber'] ?? $data['numero']  ?? $request->get('phoneNumber') ?? $request->get('numero');

        $username = $_ENV['MOMO_USERNAME'];
        $password = $_ENV['MOMO_PASSWORD'];
        $basicToken = base64_encode("$username:$password");
        $momoPrimaryKey = $_ENV['MOMO_PRIMARY_KEY'];
        $momoSubscriptionKey = $_ENV['MOMO_SUBSCRIPTION_KEY'];

        $tokenResponse = $this->httpClient->request('POST', 'https://proxy.momoapi.mtn.com/collection/token/', [
            'headers' => [
                'Authorization' => "Basic $basicToken",
                'Cache-Control' => 'no-cache',
                'Ocp-Apim-Subscription-Key' => $momoPrimaryKey,
            ],
        ]);

        if ($tokenResponse->getStatusCode() !== 200) {
            return ['code' => 500, 'error' => 'Erreur lors de la récupération du token'];
        }

        $token = $tokenResponse->toArray()['access_token'];
        $myUuid = Uuid::uuid4()->toString();

        if (!$phoneNumber) {
            return ['code' => 500, 'error' => 'Numéro manquant'];
        }

        $paymentBody = [
            'amount' => (string) $montant,
            'currency' => 'XOF',
            'externalId' => $myUuid,
            'payer' => [
                'partyIdType' => 'MSISDN',
                'partyId' => "225$phoneNumber",
            ],
            'payerMessage' => 'Paiement adhesion',
            'payeeNote' => 'Paiement',
        ];

        $paymentResponse = $this->httpClient->request(
            'POST',
            'https://proxy.momoapi.mtn.com/collection/v1_0/requesttopay',
            [
                'headers' => [
                    'Authorization' => "Bearer $token",
                    'X-Callback-Url' => 'https://webhook.site/9fb6dc51-7956-4d1d-9628-6b2b0fcf2fba',
                    'X-Reference-Id' => $myUuid,
                    'X-Target-Environment' => 'mtnivorycoast',
                    'Content-Type' => 'application/json',
                    'Cache-Control' => 'no-cache',
                    'Ocp-Apim-Subscription-Key' => $momoSubscriptionKey,
                ],
                'json' => $paymentBody,
            ]
        );

        if (!in_array($paymentResponse->getStatusCode(), [200, 202])) {
            $errorContent = $paymentResponse->getContent(false);
            return [
                'code' => 500,
                'error' => 'Erreur API MTN Momo : ' . $paymentResponse->getStatusCode() . ' - ' . $errorContent
            ];
        }

        $transaction = new Transaction();
        $transaction->setChannel('momo');
        $transaction->setReference($myUuid);
        $transaction->setMontant($montant);
        $transaction->setNumero($phoneNumber);
        $transaction->setReferenceChannel($myUuid);
        $transaction->setType('NOUVELLE DEMANDE');
        $transaction->setTypeUser($type);
        $transaction->setState(0);
        $transaction->setCreatedAtValue();
        $transaction->setUpdatedAt();
        $this->transactionRepository->add($transaction, true);

        return [
            'code' => 200,
            'url' => null,
            'reference' => $myUuid,
            'type' => $type
        ];
    }

    /**
     * Vérifie le statut d'un paiement professionnel et met à jour la transaction
     */
    public function verifierStatutPaiementPro(string $referenceId): array
    {
        $username = $_ENV['MOMO_USERNAME'];
        $password = $_ENV['MOMO_PASSWORD'];
        $response = null;
        $basicToken = base64_encode("$username:$password");
        $momoPrimaryKey = $_ENV['MOMO_PRIMARY_KEY'] ?? '';

        $this->logger->info('[MOMO][CHECK] Début vérification statut', [
            'referenceId'      => $referenceId,
            'momo_username'    => $username,
            'primary_key_set'  => $momoPrimaryKey !== '',
        ]);

        // Obtenir le token
        $tokenResponse = $this->httpClient->request('POST', 'https://proxy.momoapi.mtn.com/collection/token/', [
            'headers' => [
                'Authorization' => "Basic $basicToken",
                'Cache-Control' => 'no-cache',
                'Ocp-Apim-Subscription-Key' => $momoPrimaryKey,
            ],
        ]);
        // getContent(false) => ne lève PAS d'exception sur 4xx/5xx, on récupère le corps brut
        $tokenStatusCode = $tokenResponse->getStatusCode();
        $tokenRawBody    = $tokenResponse->getContent(false);
        $this->logger->info('[MOMO][CHECK] Réponse token', [
            'http_code' => $tokenStatusCode,
            'body'      => $tokenRawBody,
        ]);
        if ($tokenStatusCode !== 200) {
            return [
                'error'       => 'Erreur lors de la récupération du token',
                'debug_token' => ['http_code' => $tokenStatusCode, 'body' => $tokenRawBody],
            ];
        }
        $token = json_decode($tokenRawBody, true)['access_token'] ?? null;

        // Vérifier le statut
        $statusResponse = $this->httpClient->request(
            'GET',
            "https://proxy.momoapi.mtn.com/collection/v1_0/requesttopay/$referenceId",
            [
                'headers' => [
                    'Authorization' => "Bearer $token",
                    'X-Target-Environment' => 'mtnivorycoast',
                    'Cache-Control' => 'no-cache',
                    'Ocp-Apim-Subscription-Key' => $momoPrimaryKey,
                ],
            ]
        );
        // On lit le corps brut AVANT de tester le code => visible même sur 4xx/5xx
        $statusCode = $statusResponse->getStatusCode();
        $rawBody    = $statusResponse->getContent(false);
        $this->logger->info('[MOMO][CHECK] Réponse statut requesttopay', [
            'referenceId' => $referenceId,
            'http_code'   => $statusCode,
            'raw_body'    => $rawBody,
        ]);

        if ($statusCode !== 200) {
            return [
                'error'        => 'Erreur lors de la vérification du statut',
                'debug_status' => ['http_code' => $statusCode, 'body' => $rawBody],
            ];
        }
        $statusData = json_decode($rawBody, true) ?? [];
        $this->logger->info('[MOMO][CHECK] Statut MTN décodé', [
            'referenceId' => $referenceId,
            'status'      => $statusData['status'] ?? null,
            'reason'      => $statusData['reason'] ?? null,
            'full'        => $statusData,
        ]);
        $transaction = $this->transactionRepository->findOneBy(['reference' => $referenceId]);
        // dd($transaction->getTypeUser());
        if ($transaction) {
            $momoStatus = $statusData['status'] ?? null;

            if (in_array($momoStatus, ['SUCCESSFUL', 'COMPLETED'])) {
                if ($transaction->getType() === 'NOUVELLE DEMANDE') {
                    $response = (in_array($transaction->getTypeUser(), ["professionnel", "PROFESSIONNEL"]))
                        ? $this->paiementService->updateProfessionnel($referenceId)
                        : $this->paiementService->updateEtablissement($referenceId);
                } elseif ($transaction->getType() === 'RENOUVELLEMENT') {
                    $response = $this->finaliserRenouvellement($transaction);
                }
            } elseif (in_array($momoStatus, ['FAILED', 'REJECTED', 'TIMEOUT', 'CANCELLED'])) {
                $transaction->setState(-1);
                $existingData = json_decode($transaction->getData() ?? '{}', true) ?? [];
                $existingData['reason'] = $statusData['reason'] ?? $momoStatus;
                $transaction->setData(json_encode($existingData, JSON_UNESCAPED_UNICODE));
                $this->em->persist($transaction);
                $this->em->flush();
            }

            if (isset($response['code']) && $response['code'] === 200) {
                if (in_array($transaction->getTypeUser(), ["professionnel", "PROFESSIONNEL"])) {
                    $temp = $this->tempProfessionnelRepository->findOneBy(['reference' => $referenceId]);
                    if ($temp) $this->tempProfessionnelRepository->remove($temp, true);
                } else {
                    $temp = $this->tempEtablissementRepository->findOneBy(['reference' => $referenceId]);
                    if ($temp) $this->tempEtablissementRepository->remove($temp, true);
                }
            }
        }



        return [
            'success' => true,
            'message' => 'Statut vérifié',
            'status' => $statusData['status'] ?? null,
            'reason' => $statusData['reason'] ?? null,
            'data' => $statusData,
        ];
    }

    public function getMomoToken(): ?string
    {
        $username = $_ENV['MOMO_USERNAME'];
        $password = $_ENV['MOMO_PASSWORD'];
        $basicToken = base64_encode("$username:$password");
        $momoPrimaryKey = $_ENV['MOMO_PRIMARY_KEY'] ?? '';

        try {
            $tokenResponse = $this->httpClient->request('POST', 'https://proxy.momoapi.mtn.com/collection/token/', [
                'headers' => [
                    'Authorization' => "Basic $basicToken",
                    'Cache-Control' => 'no-cache',
                    'Ocp-Apim-Subscription-Key' => $momoPrimaryKey,
                ],
            ]);

            if ($tokenResponse->getStatusCode() !== 200) {
                return null;
            }

            $data = $tokenResponse->toArray();
            return $data['access_token'] ?? null;
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Génère un identifiant de référence unique
     */
    public function generateReferenceId(): string
    {
        return Uuid::uuid4()->toString();
    }

    /**
     * Initie un paiement Momo
     */
    public function initiateMomoPayment(string $token, array $body, string $referenceId): array
    {
        $momoSubscriptionKey = $_ENV['MOMO_SUBSCRIPTION_KEY'] ?? 'f42e9a3ae31842fba6e8c2fea23fa0d7';
        try {
            $paymentResponse = $this->httpClient->request(
                'POST',
                'https://proxy.momoapi.mtn.com/collection/v1_0/requesttopay',
                [
                    'headers' => [
                        'Authorization' => "Bearer $token",
                        'X-Callback-Url' => 'https://webhook.site/9fb6dc51-7956-4d1d-9628-6b2b0fcf2fba',
                        'X-Reference-Id' => $referenceId,
                        'X-Target-Environment' => 'mtnivorycoast',
                        'Content-Type' => 'application/json',
                        'Cache-Control' => 'no-cache',
                        'Ocp-Apim-Subscription-Key' => $momoSubscriptionKey,
                        ],
                        'json' => $body,
                        ]
                        );
                        
                        // dd($paymentResponse->getStatusCode());
            if (in_array($paymentResponse->getStatusCode(), [200, 202])) {
                return ['success' => true];
            }

            return ['success' => false, 'error' => 'Erreur lors de l\'initiation du paiement'];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Crée une transaction temporaire pour un professionnel
     */
    public function initTransactionTemp(Request $request, $montant, string $referenceId): void
    {
        $transaction = new Transaction();
        // $transaction->setUser($this->userRepository->find($request->get('user')));
        $transaction->setChannel('momo');
        $transaction->setReference($referenceId);
        $transaction->setMontant($montant);
        $transaction->setNumero($request->get('numero') ?? $request->get('phoneNumber'));
        $transaction->setReferenceChannel($referenceId);
        $transaction->setType('PAIEMENT MOMO PRO');
        $transaction->setTypeUser($request->get('type'));
        $transaction->setState(0);
        $transaction->setCreatedAtValue();
        $transaction->setUpdatedAt();
        $this->transactionRepository->add($transaction, true);

        $request->get('type')   == 'professionnel' ? $this->createProfessionnelTemp($request, $referenceId) : null;

        /* return  [
            'message' => 'Professionnel bien enregistré',
           /*  'data' => $data */
        /* ]; */
    }




    public function createProfessionnelTemp(Request $request, $referenceId)
    {

        $names = 'document_' . '01';
        $filePrefix  = str_slug($names);
        $filePath = $this->getUploadDir('media_deeps', true);
        $professionnel = new TempProfessionnel();

        //etape 1

        $professionnel->setPassword($request->get('password'));
        $professionnel->setCode($request->get('code'));
        $professionnel->setEmail($request->get('email'));
        $professionnel->setUsername($request->get('nom') . " " . $request->get('prenoms'));

        // etatpe 2

        $professionnel->setPoleSanitaire($request->get('poleSanitaire'));
        $professionnel->setRegion($request->get('region'));
        $professionnel->setDistrict($request->get('district'));
        $professionnel->setVille($request->get('ville'));
        $professionnel->setCommune($request->get('commune'));
        $professionnel->setQuartier($request->get('quartier'));

        $professionnel->setNom($request->get('nom'));
        $professionnel->setProfessionnel($request->get('professionnel'));
        $professionnel->setPrenoms($request->get('prenoms'));
        $professionnel->setLieuExercicePro($request->get('lieuExercicePro'));
        $professionnel->setSpecialiteAutre($request->get('specialiteAutre'));

        // etatpe 3
        $professionnel->setStatusPro($request->get('statusPro'));
        $professionnel->setTypeDiplome($request->get('typeDiplome'));

        $professionnel->setProfession($request->get('profession'));
        $professionnel->setEmailAutre($request->get('emailAutre'));
        $professionnel->setCivilite($request->get('civilite'));
        $professionnel->setEmailPro($request->get('emailPro'));
        $professionnel->setDateDiplome($request->get('dateDiplome'));
        $professionnel->setDateNaissance($request->get('dateNaissance'));
        $professionnel->setNumber($request->get('numero'));
        $professionnel->setLieuDiplome($request->get('lieuDiplome'));
        $professionnel->setOrigineDiplome($request->get('origineDiplome'));
        $professionnel->setLieuObtentionDiplome($request->get('lieuObtentionDiplome'));
        $professionnel->setNationate($request->get('nationalite'));
        $professionnel->setSituation($request->get('situation'));
        $professionnel->setDatePremierDiplome(new DateTimeImmutable($request->get('datePremierDiplome')));
        $professionnel->setPoleSanitairePro($request->get('poleSanitairePro'));
        $professionnel->setDiplome($request->get('diplome'));
        $professionnel->setSituationPro($request->get('situationPro'));
        $professionnel->setAppartenirOrganisation($request->get('appartenirOrganisation'));
        $professionnel->setAppartenirOrdre($request->get('appartenirOrdre'));

        if ($request->get('appartenirOrganisation') == "oui") {
            $professionnel->setOrganisationNom($request->get('organisationNom'));
        }

        if ($request->get('appartenirOrdre') == "oui") {
            $professionnel->setNumeroInscription($request->get('numeroInscription'));
            $professionnel->setOrdre($request->get('ordre'));
        }


        $professionnel->setReference($referenceId);
        $professionnel->setTypeUser(User::TYPE['PROFESSIONNEL']);

        // etatpe 4

        $uploadedPhoto = $request->files->get('photo');
        $uploadedCasier = $request->files->get('casier');
        $uploadedCni = $request->files->get('cni');
        $uploadedDiplome = $request->files->get('diplomeFile');
        $uploadedCertificat = $request->files->get('certificat');
        $uploadedCv = $request->files->get('cv');


        if ($uploadedPhoto) {
            $fichier = $this->utils->sauvegardeFichier($filePath, $filePrefix, $uploadedPhoto, 'media_deeps');
            if ($fichier) {
                $professionnel->setPhoto($fichier);
            }
        }
        if ($uploadedCasier) {
            $fichier = $this->utils->sauvegardeFichier($filePath, $filePrefix, $uploadedCasier, 'media_deeps');
            if ($fichier) {
                $professionnel->setCasier($fichier);
            }
        }
        if ($uploadedCni) {
            $fichier = $this->utils->sauvegardeFichier($filePath, $filePrefix, $uploadedCni, 'media_deeps');
            if ($fichier) {
                $professionnel->setCni($fichier);
            }
        }
        if ($uploadedDiplome) {
            $fichier = $this->utils->sauvegardeFichier($filePath, $filePrefix, $uploadedDiplome, 'media_deeps');
            if ($fichier) {
                $professionnel->setDiplomeFile($fichier);
            }
        }
        if ($uploadedCertificat) {
            $fichier = $this->utils->sauvegardeFichier($filePath, $filePrefix, $uploadedCertificat, 'media_deeps');
            if ($fichier) {
                $professionnel->setCertificat($fichier);
            }
        }
        if ($uploadedCv) {
            $fichier = $this->utils->sauvegardeFichier($filePath, $filePrefix, $uploadedCv, 'media_deeps');
            if ($fichier) {
                $professionnel->setCv($fichier);
            }
        }

        // etatpe 5




        /*   $errorResponse = $this->errorResponse($professionnel);
        if ($errorResponse !== null) {
            return $errorResponse; // Retourne la réponse d'erreur si des erreurs sont présentes
        } else {

            $this->em->persist($professionnel);
            $this->em->flush();
        }
 */

        /* 
            $this->em->persist($professionnel);
            $this->em->flush(); */

        $this->tempProfessionnelRepository->add($professionnel, true);
    }




    /**
     * Traite le webhook de notification de paiement Momo
     */
    public function traiterWebhookMomo(array $webhookData): array
    {
        try {
            $referenceId = $webhookData['referenceId'] ?? null;

            if (!$referenceId) {
                return ['success' => false, 'error' => 'Reference ID manquant'];
            }

            // Récupérer la transaction
            $transaction = $this->transactionRepository->findOneBy(['reference' => $referenceId]);

            if (!$transaction) {
                return ['success' => false, 'error' => 'Transaction non trouvée'];
            }

            // Vérifier le statut auprès de l'API Momo
            $statusResult = $this->verifierStatutPaiementPro($referenceId);

            if (!$statusResult['success']) {
                return $statusResult;
            }

            return [
                'success' => true,
                'message' => 'Webhook traité avec succès',
                'status' => $statusResult['status'],
            ];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Vérifie et met à jour le statut d'une transaction via webhook
     */
    public function verifierEtMettreAJourStatut(string $referenceId): array
    {
        $username = $_ENV['MOMO_USERNAME'];
        $password = $_ENV['MOMO_PASSWORD'];
        $basicToken = base64_encode("$username:$password");
        $momoPrimaryKey = $_ENV['MOMO_PRIMARY_KEY'] ?? '';

        try {
            // Obtenir le token
            $tokenResponse = $this->httpClient->request('POST', 'https://proxy.momoapi.mtn.com/collection/token/', [
                'headers' => [
                    'Authorization' => "Basic $basicToken",
                    'Cache-Control' => 'no-cache',
                    'Ocp-Apim-Subscription-Key' => $momoPrimaryKey,
                ],
            ]);

            if ($tokenResponse->getStatusCode() !== 200) {
                return ['success' => false, 'error' => 'Erreur lors de la récupération du token'];
            }

            $token = $tokenResponse->toArray()['access_token'];

            // Vérifier le statut du paiement
            $statusResponse = $this->httpClient->request(
                'GET',
                "https://proxy.momoapi.mtn.com/collection/v1_0/requesttopay/$referenceId",
                [
                    'headers' => [
                        'Authorization' => "Bearer $token",
                        'X-Target-Environment' => 'mtnivorycoast',
                        'Cache-Control' => 'no-cache',
                        'Ocp-Apim-Subscription-Key' => $momoPrimaryKey,
                    ],
                ]
            );

            if ($statusResponse->getStatusCode() !== 200) {
                return ['success' => false, 'error' => 'Erreur lors de la vérification du statut'];
            }

            $statusData = $statusResponse->toArray();
            $status = $statusData['status'] ?? null;

            // Mettre à jour la transaction
            $transaction = $this->transactionRepository->findOneBy(['reference' => $referenceId]);

            if ($transaction) {
                if ($status === 'SUCCESSFUL') {
                    $transaction->setState(1);
                } elseif ($status === 'FAILED') {
                    $transaction->setState(-1);
                } else {
                    $transaction->setState(0); // PENDING
                }

                $transaction->setUpdatedAt(new \DateTimeImmutable());
                $this->transactionRepository->add($transaction, true);
            }

            return [
                'success' => true,
                'status' => $status,
                'data' => $statusData,
            ];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Récupère une transaction par sa référence
     */
    public function getTransactionByReference(string $referenceId): ?Transaction
    {
        return $this->transactionRepository->findOneBy(['reference' => $referenceId]);
    }

    public function traiterPaiementRenouvellement(Request $request): array
    {
        $data = json_decode($request->getContent(), true);

        $user = $this->em->getRepository(User::class)->find($data['user']);
        $personne = $user->getPersonne();
        $montant = 0;
        if (method_exists($personne, 'getProfession')) {
            $montant = $personne->getProfession()->getMontantRenouvellement();
        }
        $expiration = method_exists($personne, 'getDateValidation') ? $personne->getDateValidation() : null;
        $today = new \DateTime();

        // Capturés ICI, à l'initiation du paiement, pour que finaliserRenouvellement()
        // puisse calculer une valeur cible ABSOLUE (annéeInitiale + yearsPaid) plutôt que
        // relative à l'état courant de la personne. Sans ça, si la finalisation s'exécute
        // deux fois pour la même transaction (webhook + polling, retry webhook...), le
        // deuxième passage repartirait de la valeur déjà mise à jour par le premier et
        // ferait avancer le code/l'expiration une deuxième fois (ex: 2024→2026→2028).
        $yearInCodeAtInit = null;
        $code = method_exists($personne, 'getCode') ? ($personne->getCode() ?? '') : '';
        if ($code && preg_match('/(?<!\d)((?:19|20)\d{2})(?!\d)/', $code, $matches)) {
            $yearInCodeAtInit = (int) $matches[1];
        }

        if ($expiration) {
            if ($yearInCodeAtInit !== null) {
                // Utilise l'année inscrite dans le code (MS2024..., MSNI2024..., etc.)
                $yearDue = (int)$today->format('Y') - $yearInCodeAtInit;
            } else {
                $yearDue = (int)$today->format('Y') - (int)$expiration->format('Y');
            }
        } else {
            $yearDue = 1;
        }

        if ($yearDue < 1) $yearDue = 1;

        $currentYear  = (int) $today->format('Y');
        $anticipe     = !empty($data['anticipe']);
        $typeUser     = $user->getTypeUser();

        // Garde-fous sur l'année du code (professionnels uniquement) :
        //  - paiement anticipé : uniquement pour l'année suivante, et seulement si
        //    l'année en cours est déjà réglée (code = année en cours) ;
        //  - paiement normal  : uniquement s'il reste des arriérés (code < année en cours).
        if ($typeUser === 'PROFESSIONNEL' && $yearInCodeAtInit !== null) {
            if ($anticipe) {
                if ($yearInCodeAtInit > $currentYear) {
                    return ['code' => 400, 'message' => "Vous avez déjà réglé l'année " . $yearInCodeAtInit . '.', 'type' => $data['type'] ?? 'professionnel'];
                }
                if ($yearInCodeAtInit < $currentYear) {
                    return ['code' => 400, 'message' => "Vous devez d'abord régulariser l'année " . $currentYear . ' avant de payer par anticipation.', 'type' => $data['type'] ?? 'professionnel'];
                }
                $yearDue = 1;
                $data['yearsToPay'] = 1;
            } else {
                if ($yearInCodeAtInit >= $currentYear) {
                    return ['code' => 400, 'message' => 'Aucun arriéré à régler : abonnement déjà à jour.', 'type' => $data['type'] ?? 'professionnel'];
                }
                // On ne peut pas dépasser l'année en cours hors paiement anticipé
                $yearDue = $currentYear - $yearInCodeAtInit;
            }
        }

        $yearsToPay = $data['yearsToPay'] ?? $yearDue;
        if ($yearsToPay < 1) $yearsToPay = 1;
        if ($typeUser === 'PROFESSIONNEL' && $yearInCodeAtInit !== null && !$anticipe && $yearsToPay > $yearDue) {
            $yearsToPay = $yearDue;
        }

        $montantTotal = $montant * $yearsToPay;
        $phoneNumber = $data['numero'] ?? null;

        $token = $this->getMomoToken();
        $myUuid = Uuid::uuid4()->toString();

        $paymentBody = [
            'amount' => (string) $montantTotal,
            'currency' => 'XOF',
            'externalId' => $myUuid,
            'payer' => [
                'partyIdType' => 'MSISDN',
                'partyId' => "225$phoneNumber",
            ],
            'payerMessage' => 'Renouvellement',
            'payeeNote' => 'Renouvellement abonnement',
        ];

        $paymentResult = $this->initiateMomoPayment($token, $paymentBody, $myUuid);

        if (!$paymentResult['success']) {
            return ['code' => 500, 'error' => 'Erreur d\'initiation', 'type' => $data['type'] ?? 'professionnel'];
        }

        $transaction = new Transaction();
        $transaction->setUser($user);
        $transaction->setChannel('momo');
        $transaction->setReference($myUuid);
        $transaction->setMontant($montantTotal);
        $transaction->setNumero($phoneNumber);
        $transaction->setReferenceChannel($myUuid);
        $transaction->setType('RENOUVELLEMENT');
        $transaction->setTypeUser($data['type'] ?? 'professionnel');
        $transaction->setNbreAnnee($yearsToPay);  // ← champ dédié, plus lisible que getData()
        $transaction->setState(0);
        $transaction->setData(json_encode([
            'yearsToPay' => $yearsToPay,
            'yearDue' => $yearDue,
            'anticipe' => $anticipe,
            // Cliché de l'état AVANT paiement, pour un calcul cible absolu et idempotent
            // dans finaliserRenouvellement() (cf. commentaire plus haut).
            'yearInCodeAtInit' => $yearInCodeAtInit,
            'expirationAtInit' => $expiration ? $expiration->format('Y-m-d') : null,
        ]));
        $transaction->setCreatedAtValue();
        $transaction->setUpdatedAt();
        $this->transactionRepository->add($transaction, true);

        return [
            'code' => 200,
            'url' => null,
            'reference' => $myUuid,
            'type' => $data['type'] ?? 'professionnel'
        ];
    }

    public function traiterPaiementOpe(Request $request): array
    {
        $montant = $this->tarifService->montantRenouvellement($request->get('niveauIntervention'), $request->get('natureEtablissement'));

        $phoneNumber = $request->get('telephone') ?? $request->get('numero');
        
        if (!$phoneNumber) {
            return ['code' => 500, 'error' => 'Numéro manquant'];
        }

        $token = $this->getMomoToken();

        if (!$token) {
            return ['code' => 500, 'error' => 'Impossible de récupérer le token MOMO'];
        }

        $myUuid = Uuid::uuid4()->toString();

        $paymentBody = [
            'amount' => (string) $montant,
            'currency' => 'XOF',
            'externalId' => $myUuid,
            'payer' => [
                'partyIdType' => 'MSISDN',
                'partyId' => "225$phoneNumber",
            ],
            'payerMessage' => "Ouverture d'exploitation",
            'payeeNote' => 'OEP',
        ];

        $paymentResult = $this->initiateMomoPayment($token, $paymentBody, $myUuid);

        if (!$paymentResult['success']) {
            return ['code' => 500, 'error' => $paymentResult['error'] ?? 'Erreur lors de l\'initiation du paiement MOMO'];
        }

        $transaction = new Transaction();
        $transaction->setChannel("momo");
        $transaction->setNumero($phoneNumber);

        if ($request->get('user')) {
            $transaction->setUser($this->userRepository->find($request->get('user')));
        }
        $transaction->setReference($myUuid);
        $transaction->setMontant($montant);
        $transaction->setReferenceChannel($myUuid);
        $transaction->setType("OUVERTURE D'EXPLOITATION");
        $transaction->setTypeUser('etablissement');
        $transaction->setState(0);
        $transaction->setCreatedAtValue();
        $transaction->setUpdatedAt();

        $this->transactionRepository->add($transaction, true);

        return [
            'code' => 200,
            'url' => null,
            'reference' => $myUuid,
            'type' => 'etablissement'
        ];
    }

    // Webhook Handlers
    public function methodeWebHook(Request $request): array
    {
        $data = json_decode($request->getContent(), true) ?? [];
        $reference = $request->headers->get('X-Reference-Id') ?? ($data['referenceId'] ?? $data['externalId'] ?? null);

        if (!$reference) return ['message' => 'Reference missing', 'code' => 400];

        $statusResult = $this->verifierStatutPaiementPro($reference);
        if (isset($statusResult['status']) && $statusResult['status'] === 'SUCCESSFUL') {
            return ['code' => 200, 'message' => 'Success']; // verifierStatutPaiementPro triggers updateProfessionnel
        }
        return ['code' => 400, 'message' => 'Failure'];
    }

    public function methodeWebHookOep(Request $request): array
    {
        $data = json_decode($request->getContent(), true) ?? [];
        $reference = $request->headers->get('X-Reference-Id') ?? ($data['referenceId'] ?? $data['externalId'] ?? null);

        if (!$reference) return ['message' => 'Reference missing', 'code' => 400];

        $statusResult = $this->verifierStatutPaiementPro($reference); // same verifier
        if (isset($statusResult['status']) && $statusResult['status'] === 'SUCCESSFUL') {
            $this->paiementService->updateDocumentOep($reference); // Execute specific OEP action

            $transaction = $this->transactionRepository->findOneBy(['reference' => $reference]);
            $etablissement = $this->em->getRepository(\App\Entity\Etablissement::class)->findOneBy(['id' => $transaction->getUser()->getPersonne()]);
            if ($etablissement) {
                $etablissement->setStatus('oep_demande_initie');
                $this->em->persist($etablissement);
                $this->em->flush();
            }

            return ['code' => 200, 'message' => 'Success'];
        }
        return ['code' => 400, 'message' => 'Failure'];
    }

    public function methodeWebHookRenouvellement(Request $request): array
    {
        $data = json_decode($request->getContent(), true) ?? [];
        $reference = $request->headers->get('X-Reference-Id') ?? ($data['referenceId'] ?? $data['externalId'] ?? null);

        if (!$reference) return ['message' => 'Reference missing', 'code' => 400];

        $statusResult = $this->verifierStatutPaiementPro($reference);
        if (isset($statusResult['status']) && $statusResult['status'] === 'SUCCESSFUL') {
            $transaction = $this->transactionRepository->findOneBy(['reference' => $reference]);
            if ($transaction) {
                $this->finaliserRenouvellement($transaction);
            }
            return ['code' => 200, 'message' => 'Success'];
        }
        return ['code' => 400, 'message' => 'Failure'];
    }

    /**
     * Remplace, dans un code professionnel (ex: MS2024MKINE2998.0094), la première
     * séquence à 4 chiffres ressemblant à une année (19xx/20xx) par $newYear, en
     * conservant tout le reste du code (préfixe, code profession, chrono) à l'identique.
     * Retourne le code inchangé si aucune année n'y est trouvée.
     */
    private function updateCodeYear(?string $code, int $newYear): ?string
    {
        if ($code === null) {
            return $code;
        }

        if (preg_match('/(?<!\d)((?:19|20)\d{2})(?!\d)/', $code, $matches, PREG_OFFSET_CAPTURE)) {
            $offset = $matches[1][1];
            return substr_replace($code, (string) $newYear, $offset, 4);
        }

        return $code;
    }

    public function finaliserRenouvellement(Transaction $transaction): array
    {
        // Idempotence : si cette transaction a déjà été finalisée (webhook rejoué,
        // double appel webhook + polling, retry MTN...), on ne rejoue pas la mise à
        // jour du code/de l'expiration. Sans ce garde-fou, un second passage ferait
        // avancer l'année une deuxième fois (ex: 2024→2026 puis 2026→2028).
        if ($transaction->getState() === 1) {
            return ['code' => 200, 'message' => 'Renouvellement déjà finalisé'];
        }

        $user = $transaction->getUser();
        if (!$user) return ['code' => 400, 'message' => 'User not found'];

        $personne = $user->getPersonne();
        if (!$personne) return ['code' => 400, 'message' => 'Personne not found'];

        // Nombre d'années payées : lire depuis le champ dédié en priorité, fallback sur data JSON
        $yearsPaid = $transaction->getNbreAnnee() ?? (json_decode($transaction->getData() ?? '{}', true)['yearsToPay'] ?? 1);
        $transactionData = json_decode($transaction->getData() ?? '{}', true);
        $yearsDue = $transactionData['yearDue'] ?? 1;

        $now = new \DateTime();
        $profession = method_exists($personne, 'getProfession') ? $personne->getProfession() : null;
        $currentExpiration = method_exists($personne, 'getDateValidation') ? $personne->getDateValidation() : null;

        // L'année de référence pour le calcul de la dette (status()) vient du `code`,
        // donc on la fait avancer du nombre d'années effectivement payées, quel que
        // soit le cas (régularisation complète ou partielle).
        //
        // IMPORTANT : on part de l'année capturée à L'INITIATION du paiement
        // (transactionData['yearInCodeAtInit']), pas de l'année actuelle du code.
        // Ça rend le résultat ABSOLU (annéeInitiale + yearsPaid) et donc idempotent :
        // si cette méthode s'exécutait quand même deux fois pour la même transaction,
        // les deux exécutions calculeraient la même valeur cible, au lieu de composer
        // (fallback sur l'année courante du code pour les anciennes transactions créées
        // avant ce correctif, qui n'ont pas ce champ).
        $currentCode = method_exists($personne, 'getCode') ? $personne->getCode() : null;
        $yearInCodeAtInit = $transactionData['yearInCodeAtInit'] ?? null;
        if ($yearInCodeAtInit === null && $currentCode
            && preg_match('/(?<!\d)((?:19|20)\d{2})(?!\d)/', $currentCode, $codeMatches)
        ) {
            $yearInCodeAtInit = (int) $codeMatches[1];
        }
        if ($currentCode && $yearInCodeAtInit !== null && method_exists($personne, 'setCode')) {
            $personne->setCode($this->updateCodeYear($currentCode, $yearInCodeAtInit + $yearsPaid));
        }

        if ($yearsPaid >= $yearsDue) {
            // Entièrement régularisé : passage à "a_jour" et +1 an à partir d'aujourd'hui
            $personne->setStatus("a_jour");
            $newExpiration = (clone $now)->modify('+1 year');
            if (method_exists($personne, 'setDateValidation')) {
                $personne->setDateValidation($newExpiration);
            }
        } else {
            // Paiement partiel : on ajoute les années payées à l'expiration D'ORIGINE
            // (celle capturée à l'initiation, cf. commentaire ci-dessus sur le code),
            // pas à l'expiration courante — même raison d'idempotence.
            $expirationAtInitStr = $transactionData['expirationAtInit'] ?? null;
            $baseExpiration = $expirationAtInitStr ? new \DateTime($expirationAtInitStr) : $currentExpiration;

            if ($baseExpiration) {
                $newExpiration = (clone $baseExpiration)->modify("+$yearsPaid years");
                if (method_exists($personne, 'setDateValidation')) {
                    $personne->setDateValidation($newExpiration);
                }
            } else {
                // Cas de secours si pas d'expiration en base
                $newExpiration = (clone $now)->modify("+$yearsPaid years");
                if (method_exists($personne, 'setDateValidation')) {
                    $personne->setDateValidation($newExpiration);
                }
            }
        }

        $transaction->setState(1);
        $transaction->setUpdatedAt();
        $this->transactionRepository->add($transaction, true);
        $this->em->flush();

        return ['code' => 200, 'message' => 'Success'];
    }
}
