<?php


namespace App\Controller\Apis;

use App\Controller\Apis\Config\ApiInterface;
use App\DTO\ActiveProfessionnelRequest;
use App\DTO\ProfessionnelDTO;
use App\Entity\Civilite;
use App\Entity\Etablissement;
use App\Entity\Organisation;
use App\Entity\Profession;
use Symfony\Component\HttpFoundation\JsonResponse;
use App\Entity\Professionnel;
use App\Entity\SituationProfessionnelle;
use App\Entity\User;
use App\Entity\ValidationWorkflow;
use App\Repository\CiviliteRepository;
use App\Repository\CodeGenerateurRepository;
use App\Repository\CommuneRepository;
use App\Repository\DistrictRepository;
use App\Repository\GenreRepository;
use App\Repository\LieuDiplomeRepository;
use App\Repository\OrdreRepository;
use App\Repository\OrganisationRepository;
use App\Repository\PaysRepository;
use App\Repository\ProfessionnelRepository;
use App\Repository\ProfessionRepository;
use App\Repository\RacineSequenceRepository;
use App\Repository\RegionRepository;
use App\Repository\SituationProfessionnelleRepository;
use App\Repository\SpecialiteRepository;
use App\Repository\StatusProRepository;
use App\Repository\TransactionRepository;
use App\Repository\TypeDiplomeRepository;
use App\Repository\UserRepository;
use App\Repository\VilleRepository;
use App\Service\PaiementService;
use App\Service\SendMailService;
use App\Service\Utils;
use DateTime;
use DateTimeImmutable;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use OpenApi\Attributes as OA;
use Nelmio\ApiDocBundle\Attribute\Model;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Component\Workflow\Registry;
use Symfony\Component\Workflow\WorkflowInterface;

#[Route('/api/professionnel')]
class ApiProfessionnelController extends ApiInterface
{





    #[Route('/check/code/existe/{code}', methods: ['GET'])]
    /**
     * Affiche un(e) specialite en offrant un identifiant.
     */
    #[OA\Response(
        response: 200,
        description: 'Retourne si le code existe les informations du professionnel',
        content: new OA\JsonContent(
            type: 'array',
            items: new OA\Items(ref: new Model(type: User::class, groups: ['full']))
        )
    )]
    #[OA\Parameter(
        name: 'code',
        in: 'query',
        schema: new OA\Schema(type: 'string')
    )]
    // #[OA\Parameter(
    //     name: 'nom',
    //     in: 'query',
    //     schema: new OA\Schema(type: 'string')
    // )]
    // #[OA\Parameter(
    //     name: 'prenoms',
    //     in: 'query',
    //     schema: new OA\Schema(type: 'string')
    // )]
    #[OA\Tag(name: 'specialite')]
    public function codeExistes($code, ProfessionnelRepository $professionnelRepository, ProfessionRepository $professionRepository): Response
    {
        try {
            $pro = $professionnelRepository->findOneBy(['code' => $code]);
            if ($pro != null) {
                
                // $nomMatch = strtolower(trim($pro->getNom())) === strtolower(trim($nom));
                // $prenomsMatch = strtolower(trim($pro->getPrenoms())) === strtolower(trim($prenoms));
                // dd($pro);
                // if ($nomMatch && $prenomsMatch) {
                if (!$pro->getProfession()) {
                    $response = $this->response([
                        'statut' => false,
                        'message' => "Votre dossier ne comporte pas de profession enregistrée. Veuillez vous rapprocher des agents de la DEPPS pour régulariser votre situation.",
                    ]);
                } else {
                    $response = $this->response([
                        'statut' => true,
                        'id' => $pro->getId(),
                        'nom' => $pro->getNom(),
                        'prenoms' => $pro->getPrenoms(),
                        'nationalite' => $pro->getNationate() ? $pro->getNationate()->getId() : null,
                        'profession' => $pro->getProfession()->getId(),
                        'sexe' => $pro->getCivilite() ? $pro->getCivilite()->getId() : null,
                        'DateNaissance' => $pro->getDateNaissance() ? $pro->getDateNaissance()->format('d/m/Y') : null,
                    ]);
                }
                // } else {
                //     $response = $this->response([
                //         'statut' => false,
                //         'id' => null
                //     ]);
                // }
            } else {

                $response = $this->response([
                    'statut' => false,
                    'id' => null
                ]);
            }
        } catch (\Exception $exception) {
            $this->setMessage($exception->getMessage());
            $response = $this->response('[]');
        }


        return $response;
    }


    #[Route('/update/imputation/{id}', methods: ['PUT', 'POST'])]
    #[OA\Post(
        summary: "Creation de pro",
        description: "Permet de créer un pro.",
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: "imputation", type: "string"),


                ],
                type: "object"
            )
        ),
        responses: [
            new OA\Response(response: 401, description: "Invalid credentials")
        ]
    )]
    #[OA\Tag(name: 'professionnel')]
    /*  */
    public function updateImputation(Request $request, Professionnel $professionnel, ProfessionnelRepository $professionnelRepository, UserRepository $userRepository): Response
    {
        try {
            $data = json_decode($request->getContent());
            if ($professionnel != null) {

                $professionnel->setImputation($userRepository->find($data->imputation));

                $professionnel->setUpdatedBy($this->getUser());
                $professionnel->setUpdatedAt();
                $errorResponse = $this->errorResponse($professionnel);

                if ($errorResponse !== null) {
                    return $errorResponse; // Retourne la réponse d'erreur si des erreurs sont présentes
                } else {
                    $professionnelRepository->add($professionnel, true);
                }

                // On retourne la confirmation
                $response = $this->responseData([
                    'error' => $errorResponse,
                    'id' => $professionnel->getId(),
                    'code' => $professionnel->getCode(),
                    'status' => $professionnel->getStatus(),
                    'nom' => $professionnel->getNom(),
                    'prenom' => $professionnel->getPrenoms(),
                    'email' => $professionnel->getEmail(),
                    'professionnel' => $professionnel->getProfessionnel(),

                ], 'group_pro', ['Content-Type' => 'application/json']);
            } else {
                $this->setMessage("Cette ressource est inexsitante");
                $this->setStatusCode(300);
                $response = $this->response('[]');
            }
        } catch (\Exception $exception) {
            $this->setMessage("");
            $response = $this->response('[]');
        }
        return $response;
    }



    #[Route('/existe/code/{code}', methods: ['GET'])]
    /**
     * Affiche un(e) specialite en offrant un identifiant.
     */
    #[OA\Response(
        response: 200,
        description: 'Affiche etat paiement de la specialite',
        content: new OA\JsonContent(
            type: 'array',
            items: new OA\Items(ref: new Model(type: Profession::class, groups: ['full']))
        )
    )]
    #[OA\Parameter(
        name: 'code',
        in: 'query',
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Tag(name: 'professionnel')]
    //
    public function getExisteCode(
        string $code,
        ProfessionnelRepository $professionnelRepository,
        CodeGenerateurRepository $codeGenerateurRepository
    ): Response {
        try {
            // Utilisation de deux appels booléens pour alléger la logique
            $existsInCodeGenerateur = $codeGenerateurRepository->findOneBy(['code' => $code]) !== null;
            $existsInProfessionnel = $professionnelRepository->findOneBy(['code' => $code]) !== null;

            $this->setStatusCode(200);

            return $this->response([
                'verif' => $code != '' ? true : false,
                'exsiteInProfessionnel' => $existsInProfessionnel,
                'exsiteInCodeGenerateur' => $existsInCodeGenerateur,
            ]);
        } catch (\Exception $exception) {
            $this->setMessage($exception->getMessage());
            return $this->response([]);
        }
    }

    /* public function getExisteCode($code, ProfessionnelRepository $professionnelRepository, CodeGenerateurRepository $codeGenerateurRepository): Response
    {
        try {
            $codeGenerateur = $codeGenerateurRepository->findOneBy(['code' => $code]);
            $profession = $professionnelRepository->findOneBy(['code' => $code]);

            if ($codeGenerateur) {
                if ($profession) {
                    $response = $this->response([
                        "exsiteInProfessionnel" => true,
                        "exsiteInCodeGenerateur" => true,
                    ]);
                } else {

                    $this->setStatusCode(200);
                    $response = $this->response([
                        "exsiteInProfessionnel" => false,
                        "exsiteInCodeGenerateur" => true,
                    ]);
                }
            } else {
                if ($profession) {

                    $this->setStatusCode(200);
                    $response = $this->response([
                        "exsiteInProfessionnel" => true,
                        "exsiteInCodeGenerateur" => false,
                    ]);
                } else {

                    $this->setStatusCode(200);
                    $response = $this->response([
                        "exsiteInProfessionnel" => false,
                        "exsiteInCodeGenerateur" => false,
                    ]);
                }
            }
        } catch (\Exception $exception) {
            $this->setMessage($exception->getMessage());
            $response = $this->response('[]');
        }


        return $response;
    } */



    #[Route('/imputation/list/{id}', name: 'app_professionnel_list_by_imputation', methods: ['GET'])]
    /**
     * Retourne la liste des professionnels liés à une imputation.
     */
    #[OA\Response(
        response: 200,
        description: 'Retourne la liste des professionnels',
        content: new OA\JsonContent(
            type: 'array',
            items: new OA\Items(type: 'object') // détailler si nécessaire
        )
    )]
    #[OA\Tag(name: 'professionnel')]
    public function indexByImputation(
        ProfessionnelRepository $professionnelRepository,
        int $id,
        UserRepository $userRepository,
        ProfessionRepository $professionRepository
    ): Response {
        try {
            $professionnels = $userRepository->findActiveProfessionnelsByImputation($id);


            $formattedProfessionnels = array_filter(array_map(function ($professionnel) use ($professionRepository, $id) {
                $personne = $professionnel->getPersonne();
                if (!$personne || !$personne->getImputation()) return null;
                if ($personne->getImputation()->getId() !== $id) return null;

                // $profession = $personne->getProfession() ? $professionRepository->findOneByCode($personne->getProfession()) : null;

                return [
                    'username' => $professionnel->getUsername(),
                    'id' => $professionnel->getId(),
                    'email' => $professionnel->getEmail(),
                    'typeUser' => $professionnel->getTypeUser(),
                    'personne' => [
                        'profession' => $this->formatEntityProfession($personne->getProfession()),
                        'id' => $personne->getId(),
                        'imputation' => $personne->getImputation() ? $personne->getImputation()->getId() : null,
                        'imputationData' => $personne->getImputation() ? [
                            'id' =>  $personne->getImputation()->getId(),
                            'username' =>  $personne->getImputation()->getUsername(),
                            'nom' => $personne->getImputation()->getPersonne()?->getNom(),
                            'prenoms' => $personne->getImputation()->getPersonne()?->getPrenoms(),
                            'email' =>  $personne->getImputation()->getEmail(),
                        ] : null,
                        'appartenirOrdre' => $personne->getAppartenirOrdre() ?? "",
                        'numeroInscription' => $personne->getNumeroInscription() ?? "",
                        'emailPro' => $personne->getEmailPro(),
                        'nom' => $personne->getNom(),
                        'lieuDiplome' => $personne->getLieuDiplome(),
                        'code' => $personne->getCode(),
                        'prenoms' => $personne->getPrenoms(),
                        'number' => $personne->getNumber(),
                        'email' => $personne->getEmail(),
                        'type' => "professionnel",
                        'status' => $personne->getStatus(),
                        'latitude' => $personne->getLatitude(),
                        'longitude' => $personne->getLongitude(),
                        'quartier' => $personne->getQuartier(),
                        'reason' => $personne->getReason() ?? "",
                        'professionnel' => $personne->getProfessionnel() ?? "",
                        'civilite' => $this->formatEntity($personne->getCivilite()),
                        'ordre' => $personne->getOrdre() ? $this->formatEntity($personne->getOrdre()) : null,
                        'region' => $this->formatEntity($personne->getRegion()),
                        'typeDiplome' => $this->formatEntity($personne->getTypeDiplome()) ?? "",
                        'district' => $this->formatEntity($personne->getDistrict()),
                        'commune' => $this->formatEntity($personne->getCommune()),
                        'ville' => $this->formatEntity($personne->getVille()),
                        'nationate' => $this->formatEntity($personne->getNationate()),
                        'situationPro' => $this->formatEntity($personne->getSituationPro()),
                        'dateNaissance' => $this->formatDate($personne->getDateNaissance()),
                        'dateDiplome' => $this->formatDate($personne->getDateDiplome()),
                        'diplome' => $personne->getDiplome() ?? "",
                        'poleSanitaire' => $personne->getPoleSanitaire() ?? "",
                        'organisationNom' => $personne->getOrganisationNom() ?? "",
                        'poleSanitairePro' => $personne->getPoleSanitairePro() ?? "",
                        'lieuExercicePro' => $personne->getLieuExercicePro() ?? "",
                        'datePremierDiplome' => $this->formatDate($personne->getDatePremierDiplome()),
                        'situation' => $personne->getSituation() ?? "",
                        'appartenirOrganisation' => $personne->getAppartenirOrganisation() ?? "",
                        'photo' => $this->formatFile($personne->getPhoto()),
                        'cv' => $this->formatFile($personne->getCv()),
                        'casier' => $this->formatFile($personne->getCasier()),
                        'certificat' => $this->formatFile($personne->getCertificat()),
                        'diplomeFile' => $this->formatFile($personne->getDiplomeFile()),
                        'cni' => $this->formatFile($personne->getCni()),
                    ]

                ];
            }, $professionnels));

            return $this->responseData(array_values($formattedProfessionnels), 'group_pro', ['Content-Type' => 'application/json']);
        } catch (\Exception $e) {
            return $this->json(['error' => 'Une erreur est survenue'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }






    #[Route('/', methods: ['GET'])]
    /**
     * Retourne la liste des professionnels.
     * 
     */
    #[OA\Response(
        response: 200,
        description: ' Retourne la liste des professionnels',
        content: new OA\JsonContent(
            type: 'array',
            items: new OA\Items(ref: new Model(type: Professionnel::class, groups: ['full']))
        )
    )]
    #[OA\Tag(name: 'professionnel')]
    public function index(ProfessionnelRepository $professionnelRepository, UserRepository $userRepository, ProfessionRepository $professionRepository): Response
    {

        try {
            //$professionnels = $userRepository->findActiveProfessionnelsByImputationWithouParam();
            $professionnels = $userRepository->findBy(['typeUser' => 'PROFESSIONNEL'], ['id' => 'DESC']);

            // dd($professionnels);

            $formattedProfessionnels = array_map(function ($professionnel) use ($professionRepository) {
                $personne = $professionnel->getPersonne();
                if (!$personne) return null;
                // $profession = $personne->getProfession() ? $professionRepository->findOneByCode($personne->getProfession()) : null;

                return [
                    'username' => $professionnel->getUsername(),
                    'id' => $professionnel->getId(),
                    'email' => $professionnel->getEmail(),
                    'typeUser' => $professionnel->getTypeUser(),
                    'personne' => [
                        'profession' => $this->formatEntityProfession($personne->getProfession()),
                        'id' => $personne->getId(),
                        'imputation' => $personne->getImputation() ? $personne->getImputation()->getId() : null,
                        'imputationData' => $personne->getImputation() ? [
                            'id' =>  $personne->getImputation()->getId(),
                            'username' =>  $personne->getImputation()->getUsername(),
                            'nom' => $personne->getImputation()->getPersonne()?->getNom(),
                            'prenoms' => $personne->getImputation()->getPersonne()?->getPrenoms(),
                            'email' =>  $personne->getImputation()->getEmail(),
                        ] : null,
                        'appartenirOrdre' => $personne->getAppartenirOrdre() ?? "",
                        'numeroInscription' => $personne->getNumeroInscription() ?? "",
                        'emailPro' => $personne->getEmailPro(),
                        'nom' => $personne->getNom(),
                        'lieuDiplome' => $personne->getLieuDiplome(),
                        'code' => $personne->getCode(),
                        'prenoms' => $personne->getPrenoms(),
                        'number' => $personne->getNumber(),
                        'email' => $personne->getEmail(),
                        'type' => "professionnel",
                        'status' => $personne->getStatus(),
                        'latitude' => $personne->getLatitude(),
                        'longitude' => $personne->getLongitude(),
                        'quartier' => $personne->getQuartier(),
                        'reason' => $personne->getReason() ?? "",
                        'professionnel' => $personne->getProfessionnel() ?? "",
                        'civilite' => $this->formatEntity($personne->getCivilite()),
                        'ordre' => $personne->getOrdre() ? $this->formatEntity($personne->getOrdre()) : null,
                        'region' => $this->formatEntity($personne->getRegion()),
                        'district' => $this->formatEntity($personne->getDistrict()),
                        'commune' => $this->formatEntity($personne->getCommune()),
                        'ville' => $this->formatEntity($personne->getVille()),
                        'nationate' => $this->formatEntity($personne->getNationate()),
                        'typeDiplome' => $this->formatEntity($personne->getTypeDiplome()) ?? "",
                        'situationPro' => $this->formatEntity($personne->getSituationPro()),
                        'dateNaissance' => $this->formatDate($personne->getDateNaissance()),
                        'dateDiplome' => $this->formatDate($personne->getDateDiplome()),
                        'diplome' => $personne->getDiplome() ?? "",
                        'poleSanitaire' => $personne->getPoleSanitaire() ?? "",
                        'organisationNom' => $personne->getOrganisationNom() ?? "",
                        'poleSanitairePro' => $personne->getPoleSanitairePro() ?? "",
                        'lieuExercicePro' => $personne->getLieuExercicePro() ?? "",
                        'datePremierDiplome' => $this->formatDate($personne->getDatePremierDiplome()),
                        'situation' => $personne->getSituation() ?? "",
                        'appartenirOrganisation' => $personne->getAppartenirOrganisation() ?? "",
                        'photo' => $this->formatFile($personne->getPhoto()),
                        'cv' => $this->formatFile($personne->getCv()),
                        'casier' => $this->formatFile($personne->getCasier()),
                        'certificat' => $this->formatFile($personne->getCertificat()),
                        'diplomeFile' => $this->formatFile($personne->getDiplomeFile()),
                        'cni' => $this->formatFile($personne->getCni()),
                    ]

                ];
            }, $professionnels);

            // Pour retourner en JSON (dans un contrôleur Symfony par exemple)

            $response = $this->responseData(array_values(array_filter($formattedProfessionnels)), 'group_pro', ['Content-Type' => 'application/json']);
        } catch (\Exception $exception) {
            $this->setMessage("");
            $this->response('[]');
            $response = $this->response('[]');
        }

        // On envoie la réponse
        return $response;
    }


    #[Route('/{status}', methods: ['GET'])]
    /**
     * Retourne la liste des professionnels par status.
     * 
     */
    #[OA\Response(
        response: 200,
        description: ' Retourne la liste des professionnels',
        content: new OA\JsonContent(
            type: 'array',
            items: new OA\Items(ref: new Model(type: Professionnel::class, groups: ['full']))
        )
    )]

    #[OA\Tag(name: 'professionnel')]
    public function indexEtat(ProfessionnelRepository $professionnelRepository, string $status, UserRepository $userRepository, ProfessionRepository $professionRepository): Response
    {
        try {


            $professionnels = $userRepository->getProfessionnelByetat($status);



            $formattedProfessionnels = array_map(function ($professionnel) use ($professionRepository) {
                $personne = $professionnel->getPersonne();
                if (!$personne) return null;
                //$profession = $personne->getProfession() ? $professionRepository->findOneByCode($personne->getProfession()) : null;

                return [
                    'username' => $professionnel->getUsername(),
                    'id' => $professionnel->getId(),
                    'email' => $professionnel->getEmail(),
                    'typeUser' => $professionnel->getTypeUser(),
                    'personne' => [
                        'profession' => $this->formatEntityProfession($personne->getProfession()),
                        'id' => $personne->getId(),
                        'imputation' => $personne->getImputation() ? $personne->getImputation()->getId() : null,
                        'imputationData' => $personne->getImputation() ? [
                            'id' =>  $personne->getImputation()->getId(),
                            'username' =>  $personne->getImputation()->getUsername(),
                            'nom' => $personne->getImputation()->getPersonne()?->getNom(),
                            'prenoms' => $personne->getImputation()->getPersonne()?->getPrenoms(),
                            'email' =>  $personne->getImputation()->getEmail(),
                        ] : null,
                        'appartenirOrdre' => $personne->getAppartenirOrdre() ?? "",
                        'numeroInscription' => $personne->getNumeroInscription() ?? "",
                        'emailPro' => $personne->getEmailPro(),
                        'nom' => $personne->getNom(),
                        'lieuDiplome' => $personne->getLieuDiplome(),
                        'code' => $personne->getCode(),
                        'prenoms' => $personne->getPrenoms(),
                        'number' => $personne->getNumber(),
                        'email' => $personne->getEmail(),
                        'type' => "professionnel",
                        'status' => $personne->getStatus(),
                        'latitude' => $personne->getLatitude(),
                        'longitude' => $personne->getLongitude(),
                        'quartier' => $personne->getQuartier(),
                        'reason' => $personne->getReason() ?? "",
                        'professionnel' => $personne->getProfessionnel() ?? "",
                        'typeDiplome' => $this->formatEntity($personne->getTypeDiplome()) ?? "",
                        'civilite' => $this->formatEntity($personne->getCivilite()),
                        'ordre' => $personne->getOrdre() ? $this->formatEntity($personne->getOrdre()) : null,
                        'region' => $this->formatEntity($personne->getRegion()),
                        'district' => $this->formatEntity($personne->getDistrict()),
                        'commune' => $this->formatEntity($personne->getCommune()),
                        'ville' => $this->formatEntity($personne->getVille()),
                        'nationate' => $this->formatEntity($personne->getNationate()),
                        'situationPro' => $this->formatEntity($personne->getSituationPro()),
                        'dateNaissance' => $this->formatDate($personne->getDateNaissance()),
                        'dateDiplome' => $this->formatDate($personne->getDateDiplome()),
                        'diplome' => $personne->getDiplome() ?? "",
                        'poleSanitaire' => $personne->getPoleSanitaire() ?? "",
                        'organisationNom' => $personne->getOrganisationNom() ?? "",
                        'poleSanitairePro' => $personne->getPoleSanitairePro() ?? "",
                        'lieuExercicePro' => $personne->getLieuExercicePro() ?? "",
                        'datePremierDiplome' => $this->formatDate($personne->getDatePremierDiplome()),
                        'situation' => $personne->getSituation() ?? "",
                        'appartenirOrganisation' => $personne->getAppartenirOrganisation() ?? "",
                        'photo' => $this->formatFile($personne->getPhoto()),
                        'cv' => $this->formatFile($personne->getCv()),
                        'casier' => $this->formatFile($personne->getCasier()),
                        'certificat' => $this->formatFile($personne->getCertificat()),
                        'diplomeFile' => $this->formatFile($personne->getDiplomeFile()),
                        'cni' => $this->formatFile($personne->getCni()),
                    ]

                ];
            }, $professionnels);

            $response = $this->responseData(array_values(array_filter($formattedProfessionnels)), 'group_pro', ['Content-Type' => 'application/json']);
        } catch (\Exception $exception) {
            $this->setMessage("");
            $response = $this->response('[]');
        }

        // On envoie la réponse
        return $response;
    }

    public function numeroGeneration($professionnel, $professionCode, $racine)
    {

        $civilite = $professionnel->getCivilite()->getCodeGeneration();
        $anneeInscription = $professionnel->getCreatedAt()->format('y');
        $jour = $professionnel->getDateNaissance()->format('d');
        $annee = $professionnel->getDateNaissance()->format('y');


        $query = $this->em->createQueryBuilder();
        $query->select("COUNT(a.id) as total")
            ->from(Professionnel::class, 'a');

        $nb = intval($query->getQuery()->getSingleScalarResult());


        $nb = ($nb + 1) % 10000;
        if ($nb == 0) {
            $nb = 1;
        }

        return sprintf(
            "%s%s0%s%s%s%s.%04d",
            $racine,
            $civilite,
            $anneeInscription,
            $professionCode,
            $jour,
            $annee,
            $nb
        );
    }



    #[Route('/active/{id}', methods: ['PUT', 'POST'])]
    #[OA\Post(
        summary: "Accepter ou refuser un professionnel",
        description: "Permet d'accepter ou de refuser un professionnel.",
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: "status", type: "string"),
                    new OA\Property(property: "raison", type: "string", nullable: true),
                    new OA\Property(property: "email", type: "string", nullable: true),

                ],
                type: "object"
            )
        ),
        responses: [
            new OA\Response(response: 400, description: "Données invalides"),
            new OA\Response(response: 404, description: "Professionnel non trouvé"),
            new OA\Response(response: 200, description: "Mise à jour réussie")
        ]
    )]
    #[OA\Tag(name: 'professionnel')]
    public function active(
        Request $request,
        Professionnel $professionnel,
        ProfessionnelRepository $professionnelRepository,
        UserRepository $userRepository,
        ValidatorInterface $validator,
        Registry $workflowRegistry,
        ProfessionRepository $professionRepository,
        Utils $utils,
        RacineSequenceRepository $racineSequenceRepository,
        SendMailService $sendMailService
    ): Response {
        try {
            $data = json_decode($request->getContent(), true);

            $dto = new ActiveProfessionnelRequest();
            $dto->status = $data['status'] ?? null;
            $dto->raison = $data['raison'] ?? null;
            $dto->typeAutreDocuments = $data['typeAutreDocuments'] ?? [];

            $errors = $validator->validate($dto);
            if (count($errors) > 0) {
                $errorMessages = [];
                foreach ($errors as $error) {
                    $errorMessages[] = $error->getMessage();
                }
                return $this->json(['errors' => $errorMessages], Response::HTTP_BAD_REQUEST);
            }

            $validationCompteWorkflow = $workflowRegistry->get($professionnel, 'validation_compte');

            // Vérifier la transition du workflow
            if (!$validationCompteWorkflow->can($professionnel, $dto->status)) {
                return new JsonResponse([
                    'error' => "Transition non valide depuis l'état actuel"
                ], Response::HTTP_BAD_REQUEST);
            }

            $user = $userRepository->find($data['userUpdate'] ?? null);
            if (!$user) {
                return $this->json(['error' => 'Utilisateur non trouvé'], Response::HTTP_BAD_REQUEST);
            }

            $previousStatus = $professionnel->getStatus();
            $validationCompteWorkflow->apply($professionnel, $dto->status);

            if ($dto->status === 'demande_document_supplementaire' && !empty($dto->typeAutreDocuments)) {
                $typeAutreDocRepo = $this->em->getRepository(\App\Entity\TypeAutreDocument::class);
                $autreDocRepo = $this->em->getRepository(\App\Entity\AutreDocumentProfessionnel::class);
                foreach ($dto->typeAutreDocuments as $typeId) {
                    $typeDoc = $typeAutreDocRepo->find($typeId);
                    if ($typeDoc) {
                        $existingDoc = $autreDocRepo->findOneBy([
                            'professionnel' => $professionnel,
                            'typeAutreDocument' => $typeDoc
                        ]);

                        if (!$existingDoc) {
                            $autreDoc = new \App\Entity\AutreDocumentProfessionnel();
                            $autreDoc->setTypeAutreDocument($typeDoc);
                            $autreDoc->setProfessionnel($professionnel);
                            $autreDoc->setEtape($previousStatus);
                            $this->em->persist($autreDoc);
                        }
                    }
                }
            }

            $profession = $professionnel->getProfession();
            if (!$profession) {
                return $this->json(['error' => 'Profession non définie'], Response::HTTP_BAD_REQUEST);
            }

            if ($dto->status == "validation") {
                // Sécuriser toutes les valeurs avant génération du code
                $civilite = $professionnel->getCivilite();
                $codeCivilite = $civilite ? $civilite->getCodeGeneration() : 'XX';

                $dateNaissance = $professionnel->getDateNaissance() ? \DateTime::createFromInterface($professionnel->getDateNaissance()) : new \DateTime();
                $createdAt = $professionnel->getCreatedAt();
                $dateCreation = $createdAt ? \DateTime::createFromInterface($createdAt) : new \DateTime();

                $racineSequence = $racineSequenceRepository->findOneBySomeField();
                $racineCode = $racineSequence ? $racineSequence->getCode() : 'DEF';

                $professionCode = $profession->getCodeGeneration() ?? '00';
                $professionMaxCode = $profession->getMaxCode() ?? '0';
                $code = $profession->getCode() ?? 'DEFAULT';

                try {
                    $numeroGenere = $utils->numeroGeneration(
                        $codeCivilite,
                        $dateNaissance,
                        $dateCreation,
                        $racineCode,
                        $professionMaxCode,
                        "new",
                        $professionCode,
                        $code,
                        $professionnel->getNationate(),   // NI flag
                        $profession                       // chronoMax update
                    );

                    $professionnel->setCode($numeroGenere);
                    $professionnel->setDateValidation((new DateTime())->modify('+1 year'));
                } catch (\Exception $e) {
                    error_log("Erreur génération code: " . $e->getMessage());
                }
            }

            $professionnel->setReason($dto->raison);
            $professionnelRepository->add($professionnel, true);

            $validationWorkflow = new ValidationWorkflow();
            $validationWorkflow->setEtape($dto->status);
            $validationWorkflow->setRaison($dto->raison);
            $validationWorkflow->setPersonne($professionnel);
            $validationWorkflow->setCreatedAtValue(new \DateTimeImmutable());
            $validationWorkflow->setUpdatedAt(new \DateTimeImmutable());
            $validationWorkflow->setCreatedBy($user);
            $validationWorkflow->setUpdatedBy($user);

            $this->em->persist($validationWorkflow);
            $this->em->flush();

            // chronoMax est déjà mis à jour dans Utils::numeroGeneration (flush ci-dessous)

            // Messages selon le statut
            $messages = [
                'acceptation' => "Votre dossier vient de passer l'étape d'acceptation et est en séance d'analyse",
                'rejet' => "Votre dossier a été rejeté pour la raison suivante: " . ($dto->raison ?? 'Non spécifié'),
                'refuse' => "Votre dossier a été refusé pour la raison suivante: " . ($dto->raison ?? 'Non spécifié'),
                'validation' => "Votre dossier a été jugé conforme et est désormais en attente de validation finale. Vous recevrez une notification dès que le processus sera complété.",
                'refuse_mise_a_jour' => "Votre dossier a été refusé pour la raison suivante: " . ($dto->raison ?? 'Non spécifié'),
                'demande_document_supplementaire' => "Des documents supplémentaires sont requis pour l'analyse de votre dossier. Motif : " . ($dto->raison ?? 'Veuillez consulter votre espace pour plus de détails.'),
            ];

            $message = $messages[$dto->status] ?? "Statut du dossier mis à jour";

            $info_user = [
                'user' => $user->getEmail() ?? '',
                'nom' => trim(($professionnel->getNom() ?? '') . ' ' . ($professionnel->getPrenoms() ?? '')),
                'profession' => $profession->getLibelle() ?? 'Non spécifié',
                'etape' => $dto->status ?? '',
                'message' => $message,
                'annee' => $professionnel->getCreatedAt()
                    ? $professionnel->getCreatedAt()->format('Y')
                    : (new DateTime())->format('Y')
            ];

            $context = compact('info_user');

            // Envoi email sécurisé
            try {
                $emailTo = $data['email'] ?? null;
                if ($emailTo && filter_var($emailTo, FILTER_VALIDATE_EMAIL)) {
                    $sendMailService->send(
                        'depps@leadagro.net',
                        $emailTo,
                        'Validation du dossier',
                        'content_validation',
                        $context
                    );
                }

                // Envoi notification
                $professionnelUser = $userRepository->findOneBy(['personne' => $professionnel->getId()]);
                if ($professionnelUser) {
                    $sendMailService->sendNotification(
                        "Votre compte vient d'être validé pour l'étape " . $dto->status,
                        $professionnelUser,
                        $user
                    );
                }
            } catch (\Exception $e) {
                // Log l'erreur d'envoi d'email mais ne bloque pas le processus
                error_log("Erreur envoi email: " . $e->getMessage());
            }

            return $this->responseData($info_user, 'group_pro', ['Content-Type' => 'application/json']);
        } catch (\Exception $exception) {
            // Log l'erreur complète pour le debugging
            error_log("Erreur dans active(): " . $exception->getMessage());
            error_log($exception->getTraceAsString());

            return $this->json([
                "message" => "Une erreur est survenue lors de la validation du dossier"
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/get/one/{id}', methods: ['GET'])]
    #[OA\Response(
        response: 200,
        description: 'Affiche un(e) professionnel en offrant un identifiant',
        content: new OA\JsonContent(
            type: 'array',
            items: new OA\Items(ref: new Model(type: Professionnel::class, groups: ['full']))
        )
    )]
    #[OA\Parameter(
        name: 'code',
        in: 'query',
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Tag(name: 'professionnel')]
    public function getOne(
        ProfessionnelRepository $professionnelRepository,
        UserRepository $userRepository,
        ProfessionRepository $professionRepository,
        $id
    ) {
        try {
            $professionnel = $userRepository->findOneBy(['personne' => $id]);

            if (!$professionnel) {
                $this->setMessage('Cette ressource est inexistante');
                $this->setStatusCode(300);
                return $this->response('[]');
            }

            $personne = $professionnel->getPersonne();
            $profession = $personne->getProfession();

            $responseData = [
                'username' => $professionnel->getUsername(),
                'id' => $professionnel->getId(),
                'email' => $professionnel->getEmail(),
                'typeUser' => $professionnel->getTypeUser(),
                'personne' => [
                    'profession' => $this->formatEntityProfession($profession),
                    'id' => $personne->getId(),
                    /* 'organisationNom' => $personne->getOrganisationNom(), */
                    'emailPro' => $personne->getEmailPro(),
                    'nom' => $personne->getNom(),
                    'lieuDiplome' => $personne->getLieuDiplome(),
                    'code' => $personne->getCode(),
                    'prenoms' => $personne->getPrenoms(),
                    'number' => $personne->getNumber(),
                    'email' => $personne->getEmail(),
                    'type' => "professionnel",
                    'status' => $personne->getStatus(),
                    'quartier' => $personne->getQuartier(),
                    'reason' => $personne->getReason() ?? "",
                    'professionnel' => $personne->getProfessionnel() ?? "",
                    'civilite' => $this->formatEntity($personne->getCivilite()),
                    'ordre' => $personne->getOrdre() ? $this->formatEntity($personne->getOrdre()) : null,
                    'region' => $this->formatEntity($personne->getRegion()),
                    'district' => $this->formatEntity($personne->getDistrict()),
                    'lieuObtentionDiplome' => $personne->getLieuObtentionDiplome() ?? "",
                    'origineDiplome' => $personne->getOrigineDiplome() ? $this->formatEntity($personne->getOrigineDiplome()) : null,
                    'commune' => $personne->getCommune() ?  $this->formatEntity($personne->getCommune()) : null,
                    'ville' => $this->formatEntity($personne->getVille()),
                    'nationate' => $this->formatEntity($personne->getNationate()),
                    'situationPro' => $this->formatEntity($personne->getSituationPro()),
                    'dateNaissance' => $this->formatDate($personne->getDateNaissance()),
                    'dateDiplome' => $this->formatDate($personne->getDateDiplome()),
                    'diplome' => $personne->getDiplome() ?? "",
                    'typeDiplome' => $this->formatEntity($personne->getTypeDiplome()) ?? "",
                    'poleSanitaire' => $personne->getPoleSanitaire() ?? "",
                    'specialiteAutre' => $personne->getSpecialiteAutre() ?? "",
                    'lieuNaissance' => $personne->getLieuNaissance() ?? "",
                    'organisationNom' => $personne->getOrganisationNom() ?? "",
                    'poleSanitairePro' => $personne->getPoleSanitairePro() ?? "",
                    'lieuExercicePro' => $personne->getLieuExercicePro() ?? "",
                    'datePremierDiplome' => $this->formatDate($personne->getDatePremierDiplome()),
                    'situation' => $personne->getSituation() ?? "",
                    'appartenirOrganisation' => $personne->getAppartenirOrganisation() ?? "",
                    'appartenirOrdre' => $personne->getAppartenirOrdre() ?? "",
                    'numeroInscription' => $personne->getNumeroInscription() ?? "",
                    'photo' => $personne->getPhoto() ? $this->formatFile($personne->getPhoto()) : null,
                    'cv' => $personne->getCv() ? $this->formatFile($personne->getCv()) : null,
                    'casier' => $personne->getCasier() ? $this->formatFile($personne->getCasier()) : null,
                    'certificat' => $personne->getCertificat() ? $this->formatFile($personne->getCertificat()) : null,
                    'diplomeFile' => $personne->getDiplomeFile() ? $this->formatFile($personne->getDiplomeFile()) : null,
                    'cni' => $personne->getCni() ? $this->formatFile($personne->getCni()) : null,
                    'etatOld' => $personne->getEtatOld(),
                ]
            ];

            return $this->responseData($responseData, 'group_pro', ['Content-Type' => 'application/json']);
        } catch (\Exception $exception) {
            $this->setMessage($exception->getMessage());
            return $this->response('[]');
        }
    }


    #[Route('/search/by/identifier/{query}', methods: ['GET'])]
    #[OA\Tag(name: 'professionnel')]
    public function searchByIdentifier(string $query, UserRepository $userRepository, ProfessionnelRepository $professionnelRepository): Response
    {
        try {
            $query = trim($query);
            if (!$query) {
                $this->setMessage('Paramètre de recherche manquant');
                $this->setStatusCode(400);
                return $this->response('[]');
            }

            /** @var Professionnel|null $personne */
            $personne = $professionnelRepository->findOneBy(['code' => $query]);
            /** @var \App\Entity\User|null $user */
            $user = null;

            if ($personne) {
                $user = $userRepository->findOneBy(['personne' => $personne->getId()]);
            }

            if (!$personne || !$user) {
                return $this->json([
                    'message' => "Le professionnel n'a pas encore de compte. Il doit s'inscrire pour en obtenir un."
                ], Response::HTTP_BAD_REQUEST);
            }


        
            $profession = $personne->getProfession();

            return $this->responseData([
                'userId'     => $user->getId(),
                'personneId' => $personne->getId(),
                'nom'        => $personne->getNom(),
                'prenoms'    => $personne->getPrenoms(),
                'email'      => $user->getEmail(),
                'number'     => $personne->getNumber(),
                'code'       => $personne->getCode(),
                'status'     => $personne->getStatus(),
                'type'       => $user->getTypeUser(),
                'profession' => $profession ? [
                    'id'                   => $profession->getId(),
                    'libelle'              => $profession->getLibelle(),
                    'montantRenouvellement' => $profession->getMontantRenouvellement(),
                ] : null,
            ], 'group_pro', ['Content-Type' => 'application/json']);

        } catch (\Exception $exception) {
            $this->setMessage($exception->getMessage());
            return $this->response('[]');
        }
    }


    private function formatEntity($entity): ?array
    {
        return $entity ? [
            'libelle' => $entity->getLibelle(),
            'id' => $entity->getId(),
        ] : null;
    }
    private function formatEntityProfession($entity): ?array
    {
        return $entity ? [
            'libelle' => $entity->getLibelle(),
            'id' => $entity->getId(),
            'code' => $entity->getCode(),
            'montantNouvelleDemande' => $entity->getMontantNouvelleDemande(),
            'montantRenouvellement' => $entity->getMontantRenouvellement(),
        ] : null;
    }

    private function formatFile($file): ?array
    {
        return $file ? [
            'path' => $file->getPath(),
            'alt' => $file->getAlt(),
            'url' => $file->getPath() . "/" . $file->getAlt(),
        ] : null;
    }


    private function formatDate($date): ?string
    {
        return $date ? $date->format('Y-m-d') : "";
    }



    private function numero()
    {

        $query = $this->em->createQueryBuilder();
        $query->select("count(a.id)")
            ->from(User::class, 'a');

        $nb = $query->getQuery()->getSingleScalarResult();
        if ($nb == 0) {
            $nb = 1;
        } else {
            $nb = $nb + 1;
        }
        return str_pad($nb, 3, '0', STR_PAD_LEFT);
    }


    #[Route('/create', name: 'create_professionnel', methods: ['POST'])]
    /**
     * Permet de créer un(e) professionnel.
     */
    #[OA\Post(
        summary: "Creation de professionnel",
        description: "Permet de crtéer un professionnel.",

        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: "multipart/form-data",
                schema: new OA\Schema(
                    properties: [
                        // etatpe 1
                        new OA\Property(property: "password", type: "string"), // username
                        new OA\Property(property: "confirmPassword", type: "string"), // username
                        new OA\Property(property: "email", type: "string"),


                        // etatpe 2


                        new OA\Property(property: "code", type: "string"), //pole sanitaire
                        new OA\Property(property: "poleSanitaire", type: "string"), //pole sanitaire
                        new OA\Property(property: "region", type: "string"), //pole sanitaire
                        new OA\Property(property: "district", type: "string"), //pole sanitaire
                        new OA\Property(property: "ville", type: "string"), //pole sanitaire
                        new OA\Property(property: "commune", type: "string"), //pole sanitaire
                        new OA\Property(property: "quartier", type: "string"), //pole sanitaire

                        new OA\Property(property: "nom", type: "string"), //first_name 
                        new OA\Property(property: "professionnel", type: "string"), //professionnel
                        new OA\Property(property: "prenoms", type: "string"),
                        new OA\Property(property: "lieuExercicePro", type: "string"), //lieu_exercice_pro
                        new OA\Property(property: "emailAutre", type: "string"), //email

                        // etatpe 3

                        new OA\Property(property: "profession", type: "string"), //profession bouton radio
                        new OA\Property(property: "civilite", type: "string"), //civilite select
                        new OA\Property(property: "emailPro", type: "string"), //email_pro
                        new OA\Property(property: "dateDiplome", type: "string"), //dateDiplome date
                        new OA\Property(property: "dateNaissance", type: "string"), //dateNaissance date
                        new OA\Property(property: "numero", type: "string"), //contact
                        new OA\Property(property: "lieuDiplome", type: "string"), //lieu au obtention premier diplome
                        new OA\Property(property: "lieuObtentionDiplome", type: "string"), //lieu obtention diplome
                        new OA\Property(property: "origineDiplome", type: "string"), //origine diplome (local, etranger)
                        new OA\Property(property: "nationalite", type: "string"), //nationalite select
                        new OA\Property(property: "situation", type: "string"), //situation matrimonial
                        new OA\Property(property: "datePremierDiplome", type: "string"), //datePremierDiplome
                        new OA\Property(property: "poleSanitairePro", type: "string"), //contactPerso
                        new OA\Property(property: "diplome", type: "string"), //diplome
                        new OA\Property(property: "situationPro", type: "string"), //situation_pro


                        // etatpe 4


                        new OA\Property(property: "photo", type: "string", format: "binary"), //photo
                        new OA\Property(property: "cni", type: "string", format: "binary"), //cni
                        new OA\Property(property: "casier", type: "string", format: "binary"), //casier
                        new OA\Property(property: "diplomeFile", type: "string", format: "binary"), //diplomeFile
                        new OA\Property(property: "certificat", type: "string", format: "binary"), //certificat
                        new OA\Property(property: "cv", type: "string", format: "binary"), //cv

                        // etatpe 5


                        new OA\Property(property: "appartenirOrganisation", type: "boolean"), // oui ou non
                        new OA\Property(property: "organisationNom", type: "string"),
                        new OA\Property(property: "appartenirOrdre", type: "string"),
                        new OA\Property(property: "ordre", type: "string"),
                        new OA\Property(property: "numeroInscription", type: "string"),


                        /*  new OA\Property(property: "organisationNumero", type: "string"),
                        new OA\Property(property: "organisationAnnee", type: "string"), */
                        new OA\Property(property: "reference", type: "string"),
                        new OA\Property(property: "specialiteAutre", type: "string"),


                    ],
                    type: "object"
                )
            )

        ),


        responses: [
            new OA\Response(response: 401, description: "Invalid credentials")
        ]
    )]
    #[OA\Tag(name: 'professionnel')]

    public function create(
        Request $request,
        SessionInterface $session,
        SendMailService $sendMailService,
        TransactionRepository $transactionRepository,
        VilleRepository $villeRepository,
        CiviliteRepository $civiliteRepository,
        SpecialiteRepository $specialiteRepository,
        GenreRepository $genreRepository,
        ProfessionnelRepository $professionnelRepository,
        PaysRepository $paysRepository,
        OrganisationRepository $organisationRepository,
        PaiementService $paiementService,
        SituationProfessionnelleRepository $situationProfessionnelleRepository,
        RegionRepository $regionRepository,
        DistrictRepository $districtRepository,
        CommuneRepository $communeRepository,
        TypeDiplomeRepository $typeDiplomeRepository,
        StatusProRepository $statusProRepository,
        LieuDiplomeRepository $lieuDiplomeRepository,
        CodeGenerateurRepository $codeGenerateurRepository,
        ProfessionRepository $professionRepository,
        OrdreRepository $ordreRepository
    ): Response {


        $names = 'document_' . '01';
        $filePrefix  = str_slug($names);
        $filePath = $this->getUploadDir(self::UPLOAD_PATH, true);



        $user = new User();
        $user->setEmail($request->get('email'));
        $user->setPassword($this->hasher->hashPassword($user, $request->get('password')));
        $user->setRoles(['ROLE_MEMBRE']);
        $user->setTypeUser(User::TYPE['PROFESSIONNEL']);
        $user->setPayement(User::PAYEMENT['payed']);
        $user->setUpdatedAt();
        $user->setCreatedAtValue();


        if ($request->get('password') !== $request->get('confirmPassword')) {
            return $this->errorResponse($user, "Les mots de passe ne sont pas identiques");
        }

        $errorResponse1 = $this->errorResponse($user);
        if ($errorResponse1 !== null) {
            return $errorResponse1;
        } else {
            
            $professionEntity = $professionRepository->find($request->get('profession'));
            if ($professionEntity && $professionEntity->getMontantNouvelleDemande() > 0) {
                // If the user is an admin, we might allow it, but for public registration, we block it.
                if (!$this->isGranted('ROLE_ADMIN')) {
                    return $this->errorResponse($user, "Cette profession nécessite un paiement. Veuillez utiliser le flux approprié.");
                }
            }

            $professionnel = new Professionnel();

            //ETAPE 2
            if ($request->get('code') && $codeGenerateurRepository->findOneBy(['code' => $request->get('code')])) {
                $professionnel->setCode($request->get('code'));
                $professionnel->setStatus("renouvellement");
            } else {
                $professionnel->setStatus("attente");
            }
            $professionnel->setPoleSanitaire($request->get('poleSanitaire'));
            $professionnel->setSpecialiteAutre($request->get('specialiteAutre'));
            $professionnel->setRegion($regionRepository->find($request->get('region')));
            $professionnel->setDistrict($districtRepository->find($request->get('district')));
            $professionnel->setVille($villeRepository->find($request->get('ville')));
            $professionnel->setCommune($communeRepository->find($request->get('commune')));
            $professionnel->setQuartier($request->get('quartier'));
            $professionnel->setNom($request->get('nom'));
            $professionnel->setProfessionnel($request->get('professionnel'));
            $professionnel->setPrenoms($request->get('prenoms'));
            $professionnel->setEmail($request->get('emailAutre'));
            $professionnel->setLieuExercicePro($request->get('lieuExercicePro'));

            //ETAPE 3

            $professionnel->setProfession($professionRepository->find($request->get('profession')));
            $professionnel->setCivilite($civiliteRepository->find($request->get('civilite')));
            $professionnel->setEmailPro($request->get('emailPro'));
            $professionnel->setDateDiplome(new DateTimeImmutable($request->get('dateDiplome')));
            $professionnel->setDateNaissance(new DateTimeImmutable($request->get('dateNaissance')));
            $professionnel->setNumber($request->get('numero'));
            $professionnel->setLieuDiplome($request->get('lieuDiplome'));
            $professionnel->setLieuObtentionDiplome($request->get('lieuObtentionDiplome'));
            if ($request->get('origineDiplome')) {
                $professionnel->setOrigineDiplome($lieuDiplomeRepository->find($request->get('origineDiplome')));
            }
            $professionnel->setNationate($paysRepository->find($request->get('nationalite')));
            $professionnel->setSituation($request->get('situation'));
            $professionnel->setDatePremierDiplome(new DateTimeImmutable($request->get('datePremierDiplome')));
            $professionnel->setPoleSanitairePro($request->get('poleSanitairePro'));
            $professionnel->setDiplome($request->get('diplome'));
            $professionnel->setSituationPro($situationProfessionnelleRepository->find($request->get('situationPro')));
            $professionnel->setStatusPro($statusProRepository->find($request->get('statusPro')));
            $professionnel->setTypeDiplome($typeDiplomeRepository->find($request->get('typeDiplome')));
            $professionnel->setAppartenirOrganisation($request->get('appartenirOrganisation'));
            $professionnel->setAppartenirOrdre($request->get('appartenirOrdre'));
            if ($request->get('appartenirOrganisation') == "oui") {


                $professionnel->setOrganisationNom($request->get('organisationNom'));
            }
            if ($request->get('appartenirOrdre') == "oui") {

                $ordre = $ordreRepository->find($request->get('ordre'));
                if ($ordre) {
                    $professionnel->setOrdre($ordre);
                }
                $professionnel->setNumeroInscription($request->get('numeroInscription'));
            }


            $uploadedPhoto = $request->files->get('photo');
            $uploadedCasier = $request->files->get('casier');
            $uploadedCni = $request->files->get('cni');
            $uploadedDiplome = $request->files->get('diplomeFile');
            $uploadedCertificat = $request->files->get('certificat');
            $uploadedCv = $request->files->get('cv');

            if ($uploadedPhoto) {
                $fichier = $this->utils->sauvegardeFichier($filePath, $filePrefix, $uploadedPhoto, self::UPLOAD_PATH);
                if ($fichier) {
                    $professionnel->setPhoto($fichier);
                }
            }
            if ($uploadedCasier) {
                $fichier = $this->utils->sauvegardeFichier($filePath, $filePrefix, $uploadedCasier, self::UPLOAD_PATH);
                if ($fichier) {
                    $professionnel->setCasier($fichier);
                }
            }
            if ($uploadedCni) {
                $fichier = $this->utils->sauvegardeFichier($filePath, $filePrefix, $uploadedCni, self::UPLOAD_PATH);
                if ($fichier) {
                    $professionnel->setCni($fichier);
                }
            }
            if ($uploadedDiplome) {
                $fichier = $this->utils->sauvegardeFichier($filePath, $filePrefix, $uploadedDiplome, self::UPLOAD_PATH);
                if ($fichier) {
                    $professionnel->setDiplomeFile($fichier);
                }
            }
            if ($uploadedCertificat) {
                $fichier = $this->utils->sauvegardeFichier($filePath, $filePrefix, $uploadedCertificat, self::UPLOAD_PATH);
                if ($fichier) {
                    $professionnel->setCertificat($fichier);
                }
            }
            if ($uploadedCv) {
                $fichier = $this->utils->sauvegardeFichier($filePath, $filePrefix, $uploadedCv, self::UPLOAD_PATH);
                if ($fichier) {
                    $professionnel->setCv($fichier);
                }
            }


            /* $professionnel->setUser($user); */


            $professionnel->setCreatedBy($user);
            $professionnel->setUpdatedBy($user);

            $errorResponse = $this->errorResponse($professionnel);
            if ($errorResponse !== null) {
                return $errorResponse;
            } else {
                // Persiste user et professionnel seulement si tout est valide
                $this->userRepository->add($user, true);
                $professionnelRepository->add($professionnel, true);
                $user->setPersonne($professionnel);
                $this->userRepository->add($user, true);
                $info_user = [
                    'login' => $request->get('email'),

                ];

                $context = compact('info_user');

                // TO DO
                $sendMailService->send(
                    'depps@leadagro.net',
                    $request->get('email'),
                    'Informations',
                    'content_mail',
                    $context
                );
            }
        }


        return $this->responseData([
            'id' => $professionnel->getId(),
            'code' => $professionnel->getCode(),
            'status' => $professionnel->getStatus(),
            'nom' => $professionnel->getNom(),
            'prenom' => $professionnel->getPrenoms(),
            'email' => $professionnel->getEmail(),
            'professionnel' => $professionnel->getProfessionnel(),

        ], 'group_pro', ['Content-Type' => 'application/json']);
    }


    #[Route('/update/{id}', methods: ['PUT', 'POST'])]
    #[OA\Post(
        summary: "Update de professionnel",
        description: "Permet de créer un professionnel.",
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: "multipart/form-data",
                schema: new OA\Schema(
                    properties: [
                        // etatpe 1
                        new OA\Property(property: "password", type: "string"), // username
                        new OA\Property(property: "confirmPassword", type: "string"), // username
                        new OA\Property(property: "email", type: "string"),


                        // etatpe 2


                        new OA\Property(property: "poleSanitaire", type: "string"), //pole sanitaire
                        new OA\Property(property: "region", type: "string"), //pole sanitaire
                        new OA\Property(property: "district", type: "string"), //pole sanitaire
                        new OA\Property(property: "ville", type: "string"), //pole sanitaire
                        new OA\Property(property: "commune", type: "string"), //pole sanitaire
                        new OA\Property(property: "quartier", type: "string"), //pole sanitaire
                        new OA\Property(property: "nom", type: "string"), //first_name 
                        new OA\Property(property: "professionnel", type: "string"), //professionnel
                        new OA\Property(property: "prenoms", type: "string"),
                        new OA\Property(property: "lieuExercicePro", type: "string"), //lieu_exercice_pro
                        new OA\Property(property: "emailAutre", type: "string"), //email

                        // etatpe 3

                        new OA\Property(property: "profession", type: "string"), //profession bouton radio
                        new OA\Property(property: "civilite", type: "string"), //civilite select
                        new OA\Property(property: "emailPro", type: "string"), //email_pro
                        new OA\Property(property: "dateDiplome", type: "string"), //dateDiplome date
                        new OA\Property(property: "dateNaissance", type: "string"), //dateNaissance date
                        new OA\Property(property: "numero", type: "string"), //contact
                        new OA\Property(property: "lieuDiplome", type: "string"), //lieu au obtention premier diplome
                        new OA\Property(property: "lieuObtentionDiplome", type: "string"), //lieu obtention diplome
                        new OA\Property(property: "origineDiplome", type: "string"), //origine diplome (local, etranger)
                        new OA\Property(property: "nationalite", type: "string"), //nationalite select
                        new OA\Property(property: "situation", type: "string"), //situation matrimonial
                        new OA\Property(property: "datePremierDiplome", type: "string"), //datePremierDiplome
                        new OA\Property(property: "poleSanitairePro", type: "string"), //contactPerso
                        new OA\Property(property: "diplome", type: "string"), //diplome
                        new OA\Property(property: "situationPro", type: "string"), //situation_pro


                        // etatpe 4


                        new OA\Property(property: "photo", type: "string", format: "binary"), //photo
                        new OA\Property(property: "cni", type: "string", format: "binary"), //cni
                        new OA\Property(property: "casier", type: "string", format: "binary"), //casier
                        new OA\Property(property: "diplomeFile", type: "string", format: "binary"), //diplomeFile
                        new OA\Property(property: "certificat", type: "string", format: "binary"), //certificat
                        new OA\Property(property: "cv", type: "string", format: "binary"), //cv

                        // etatpe 5


                        new OA\Property(property: "appartenirOrganisation", type: "boolean"), // oui ou non
                        new OA\Property(property: "organisationNom", type: "string"),

                        new OA\Property(property: "reference", type: "string"),
                        new OA\Property(property: "specialiteAutre", type: "string"),




                    ],
                    type: "object"
                )
            )
        ),
        responses: [
            new OA\Response(response: 401, description: "Invalid credentials")
        ]
    )]
    #[OA\Tag(name: 'professionnel')]
    public function update(
        Request $request,
        SituationProfessionnelleRepository $situationProfessionnelleRepository,
        RegionRepository $regionRepository,
        DistrictRepository $districtRepository,
        CommuneRepository $communeRepository,
        VilleRepository $villeRepository,
        PaysRepository $paysRepository,
        CiviliteRepository $civiliteRepository,
        Professionnel $professionnel,
        SpecialiteRepository $specialiteRepository,
        GenreRepository $genreRepository,
        ProfessionnelRepository $professionnelRepository,
        OrganisationRepository $organisationRepository,
        LieuDiplomeRepository $lieuDiplomeRepository,
        TypeDiplomeRepository $typeDiplomeRepository,
        StatusProRepository $statusProRepository,
        OrdreRepository $ordreRepository
    ): Response {
        try {
            $names = 'document_' . '01';
            $filePrefix  = str_slug($names);
            $filePath = $this->getUploadDir(self::UPLOAD_PATH, true);
            /* Type de diplôme *
Origine du diplôme *

Commune *
District sanitaire *
Ville *
Situation professionnelle * */
            //return $this->responseData($professionnel, 'group_pro', ['Content-Type' => 'application/json']);
            if ($professionnel) {
                //ETAPE 2
             
                if (!empty($request->get('poleSanitaire'))) {
                    $professionnel->setPoleSanitaire($request->get('poleSanitaire'));
                }
                if (!empty($request->get('region'))) {
                    $professionnel->setRegion($regionRepository->find($request->get('region')));
                }
                if (!empty($request->get('district'))) {
                    $professionnel->setDistrict($districtRepository->find($request->get('district')));
                }
                if (!empty($request->get('ville'))) {
                    $professionnel->setVille($villeRepository->find($request->get('ville')));
                }
                if (!empty($request->get('commune'))) {
                    $professionnel->setCommune($communeRepository->find($request->get('commune')));
                }
                if (!empty($request->get('quartier'))) {
                    $professionnel->setQuartier($request->get('quartier'));
                }
                if (!empty($request->get('nom'))) {
                    $professionnel->setNom($request->get('nom'));
                }
                if (!empty($request->get('professionnel'))) {
                    $professionnel->setProfessionnel($request->get('professionnel'));
                }
                if (!empty($request->get('prenoms'))) {
                    $professionnel->setPrenoms($request->get('prenoms'));
                }
                if (!empty($request->get('emailAutre'))) {
                    $professionnel->setEmail($request->get('emailAutre'));
                }
                if (!empty($request->get('lieuExercicePro'))) {
                    $professionnel->setLieuExercicePro($request->get('lieuExercicePro'));
                }
                /*   if (!empty($request->get('civilite'))) {
                    $professionnel->setCivilite($civiliteRepository->find($request->get('civilite')));
                } */
                if (!empty($request->get('emailPro'))) {
                    $professionnel->setEmailPro($request->get('emailPro'));
                }
                if (!empty($request->get('dateDiplome'))) {
                    $professionnel->setDateDiplome(new DateTimeImmutable($request->get('dateDiplome')));
                }
                if (!empty($request->get('dateNaissance'))) {
                    $professionnel->setDateNaissance(new DateTimeImmutable($request->get('dateNaissance')));
                }
                if (!empty($request->get('lieuNaissance'))) {
                    $professionnel->setLieuNaissance($request->get('lieuNaissance'));
                }
                if (!empty($request->get('numero'))) {
                    $professionnel->setNumber($request->get('numero'));
                }
                if (!empty($request->get('lieuDiplome'))) {
                    $professionnel->setLieuDiplome($request->get('lieuDiplome'));
                }
                if (!empty($request->get('typeDiplome'))) {

                    $professionnel->setTypeDiplome($typeDiplomeRepository->find($request->get('typeDiplome')));
                }
                /* if (!empty($request->get('statusPro'))) {
                    $professionnel->setStatusPro($statusProRepository->find($request->get('statusPro')));
                }
 */

                if (!empty($request->get('lieuObtentionDiplome'))) {
                    $professionnel->setLieuObtentionDiplome($request->get('lieuObtentionDiplome'));
                }
                if (!empty($request->get('origineDiplome'))) {
                    $professionnel->setOrigineDiplome($lieuDiplomeRepository->find($request->get('origineDiplome')));
                }
                if (!empty($request->get('nationalite'))) {
                    $professionnel->setNationate($paysRepository->find($request->get('nationalite')));
                }
                if (!empty($request->get('situation'))) {
                    $professionnel->setSituation($request->get('situation'));
                }
                if (!empty($request->get('datePremierDiplome'))) {
                    $professionnel->setDatePremierDiplome(new DateTimeImmutable($request->get('datePremierDiplome')));
                }
                if (!empty($request->get('poleSanitairePro'))) {
                    $professionnel->setPoleSanitairePro($request->get('poleSanitairePro'));
                }
                if (!empty($request->get('diplome'))) {
                    $professionnel->setDiplome($request->get('diplome'));
                }
                if (!empty($request->get('diplospecialiteAutreme'))) {
                    $professionnel->setSpecialiteAutre($request->get('specialiteAutre'));
                }
                if (!empty($request->get('situationPro'))) {
                    $professionnel->setSituationPro($situationProfessionnelleRepository->find($request->get('situationPro')));
                }



                $uploadedPhoto = $request->files->get('photo');
                $uploadedCasier = $request->files->get('casier');
                $uploadedCni = $request->files->get('cni');
                $uploadedDiplome = $request->files->get('diplomeFile');
                $uploadedCertificat = $request->files->get('certificat');
                $uploadedCv = $request->files->get('cv');


                  if ($uploadedPhoto) {
                    $fichier = $this->utils->sauvegardeFichier($filePath, $filePrefix, $uploadedPhoto, self::UPLOAD_PATH, $professionnel->getPhoto());
                    if ($fichier) {
                        $professionnel->setPhoto($fichier);
                    }
                }
                if ($uploadedCasier) {
                    $fichier = $this->utils->sauvegardeFichier($filePath, $filePrefix, $uploadedCasier, self::UPLOAD_PATH, $professionnel->getCasier());
                    if ($fichier) {
                        $professionnel->setCasier($fichier);
                    }
                }
                if ($uploadedCni) {
                    $fichier = $this->utils->sauvegardeFichier($filePath, $filePrefix, $uploadedCni, self::UPLOAD_PATH, $professionnel->getCni());
                    if ($fichier) {
                        $professionnel->setCni($fichier);
                    }
                }
                if ($uploadedDiplome) {
                    $fichier = $this->utils->sauvegardeFichier($filePath, $filePrefix, $uploadedDiplome, self::UPLOAD_PATH, $professionnel->getDiplomeFile());
                    if ($fichier) {
                        $professionnel->setDiplomeFile($fichier);
                    }
                }
                if ($uploadedCertificat) {
                    $fichier = $this->utils->sauvegardeFichier($filePath, $filePrefix, $uploadedCertificat, self::UPLOAD_PATH, $professionnel->getCertificat());
                    if ($fichier) {
                        $professionnel->setCertificat($fichier);
                    }
                }
                if ($uploadedCv) {
                    $fichier = $this->utils->sauvegardeFichier($filePath, $filePrefix, $uploadedCv, self::UPLOAD_PATH, $professionnel->getCv());
                    if ($fichier) {
                        $professionnel->setCv($fichier);
                    }
                } 
                if ($request->get('appartenirOrganisation') != null) {

                    $professionnel->setAppartenirOrganisation($request->get('appartenirOrganisation'));
                }
                $professionnel->setAppartenirOrdre($request->get('appartenirOrdre'));

                /* $professionnel->setCreatedBy($this->getUser());
                $professionnel->setUpdatedBy($this->getUser()); */

                $errorResponse = $this->errorResponse($professionnel);

                if ($request->get('appartenirOrganisation') == "oui") {
                    $professionnel->setOrganisationNom($request->get('organisationNom'));
                } else {
                    $professionnel->setOrganisationNom("");
                }

                if ($request->get('appartenirOrdre') == "oui") {

                    $ordreId = $request->get('ordre');
                    if ($ordreId) {
                        $ordre = $ordreRepository->find($ordreId);
                        if ($ordre) {
                            $professionnel->setOrdre($ordre);
                        }
                    }
                    $professionnel->setNumeroInscription($request->get('numeroInscription'));
                } else {

                    $professionnel->setOrdre(null);
                    $professionnel->setNumeroInscription("");
                }

                $professionnelRepository->add($professionnel, true);
                if ($errorResponse !== null) {
                    return $errorResponse; // Retourne la réponse d'erreur si des erreurs sont présentes
                } else {
                    $professionnelRepository->add($professionnel, true);
                }
                $response = $this->responseData([
                    'error' => $errorResponse,
                    'id' => $professionnel->getId(),
                    'code' => $professionnel->getCode(),
                    'status' => $professionnel->getStatus(),
                    'nom' => $professionnel->getNom(),
                    'prenom' => $professionnel->getPrenoms(),
                    'email' => $professionnel->getEmail(),
                    'professionnel' => $professionnel->getProfessionnel(),

                ], 'group_pro', ['Content-Type' => 'application/json']);
            }
        } catch (\Exception $exception) {
            $this->setMessage("");
            $response = $this->response('[]');
        }
        return $response;
    }

    #[Route('/update-all-documents/{id}',  methods: ['PUT', 'POST'])]
    #[OA\Post(
        summary: "Update documents du professionnel",
        description: "Permet de mettre à jour les documents d'un professionnel.",
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: "multipart/form-data",
                schema: new OA\Schema(
                    properties: [
                        new OA\Property(property: "photo", type: "string", format: "binary"), //photo
                        new OA\Property(property: "cni", type: "string", format: "binary"), //cni
                        new OA\Property(property: "casier", type: "string", format: "binary"), //casier
                        new OA\Property(property: "diplomeFile", type: "string", format: "binary"), //diplomeFile
                        new OA\Property(property: "certificat", type: "string", format: "binary"), //certificat
                        new OA\Property(property: "cv", type: "string", format: "binary"), //cv

                    ],
                    type: "object"
                )
            )
        ),
        responses: [
            new OA\Response(response: 401, description: "Invalid credentials")
        ]
    )]
    #[OA\Tag(name: 'professionnel')]
    public function updateAllProfessionnelDocuments(Request $request, Professionnel $professionnel, ProfessionnelRepository $professionnelRepository, Registry $workflowRegistry): Response
    {
        try {
            $names = 'document_' . '01';
            $filePrefix  = str_slug($names);
            $filePath = $this->getUploadDir(self::UPLOAD_PATH, true);

            $uploadedPhoto = $request->files->get('photo');
            $uploadedCasier = $request->files->get('casier');
            $uploadedCni = $request->files->get('cni');
            $uploadedDiplome = $request->files->get('diplomeFile');
            $uploadedCertificat = $request->files->get('certificat');
            $uploadedCv = $request->files->get('cv');

            $errors = [];

            if ($uploadedPhoto) {
                $fichier = $this->utils->sauvegardeFichier($filePath, $filePrefix, $uploadedPhoto, self::UPLOAD_PATH, $professionnel->getPhoto());
                if ($fichier) {
                    $professionnel->setPhoto($fichier);
                } else {
                    $errors[] = 'Erreur lors de l\'upload de la photo.';
                }
            }
            if ($uploadedCasier) {
                $fichier = $this->utils->sauvegardeFichier($filePath, $filePrefix, $uploadedCasier, self::UPLOAD_PATH, $professionnel->getCasier());
                if ($fichier) {
                    $professionnel->setCasier($fichier);
                } else {
                    $errors[] = 'Erreur lors de l\'upload du casier.';
                }
            }
            if ($uploadedCni) {
                $fichier = $this->utils->sauvegardeFichier($filePath, $filePrefix, $uploadedCni, self::UPLOAD_PATH, $professionnel->getCni());
                if ($fichier) {
                    $professionnel->setCni($fichier);
                } else {
                    $errors[] = 'Erreur lors de l\'upload du CNI.';
                }
            }
            if ($uploadedDiplome) {
                $fichier = $this->utils->sauvegardeFichier($filePath, $filePrefix, $uploadedDiplome, self::UPLOAD_PATH, $professionnel->getDiplomeFile());
                if ($fichier) {
                    $professionnel->setDiplomeFile($fichier);
                } else {
                    $errors[] = 'Erreur lors de l\'upload du diplôme.';
                }
            }
            if ($uploadedCertificat) {
                $fichier = $this->utils->sauvegardeFichier($filePath, $filePrefix, $uploadedCertificat, self::UPLOAD_PATH, $professionnel->getCertificat());
                if ($fichier) {
                    $professionnel->setCertificat($fichier);
                } else {
                    $errors[] = 'Erreur lors de l\'upload du certificat.';
                }
            }
            if ($uploadedCv) {
                $fichier = $this->utils->sauvegardeFichier($filePath, $filePrefix, $uploadedCv, self::UPLOAD_PATH, $professionnel->getCv());
                if ($fichier) {
                    $professionnel->setCv($fichier);
                } else {
                    $errors[] = 'Erreur lors de l\'upload du CV.';
                }
            }

           // $professionnel->setStatus("accepte");

            // Transition de workflow selon l'état courant :
            // - inite                  → soumettre_dossier  → soumis_attente_documents
            // - documents_recus_invalide → resoumettre_dossier → soumis_attente_documents
            $etatOld = $professionnel->getEtatOld();
            if (in_array($etatOld, ['inite', 'documents_recus_invalide'], true)) {
                try {
                    $ancienWorkflow = $workflowRegistry->get($professionnel, 'validation_ancien_professionnel');
                    $transition = $etatOld === 'inite' ? 'soumettre_dossier' : 'resoumettre_dossier';
                    if ($ancienWorkflow->can($professionnel, $transition)) {
                        $ancienWorkflow->apply($professionnel, $transition);
                    }
                } catch (\Exception $wfEx) {
                    // Ne pas bloquer l'upload si le workflow échoue
                    $errors[] = 'Avertissement workflow : ' . $wfEx->getMessage();
                }
            }

            $this->em->persist($professionnel);
            $this->em->flush();

            if (count($errors) > 0) {
                $this->setMessage("Opération effectuée avec erreurs : " . implode(' | ', $errors));
            } else {
                $this->setMessage("Operation effectuées avec success");
            }

            $response = $this->responseData([
                'id'           => $professionnel->getId(),
                'code'         => $professionnel->getCode(),
                'status'       => $professionnel->getStatus(),
                'etatOld'      => $professionnel->getEtatOld(),
                'nom'          => $professionnel->getNom(),
                'prenom'       => $professionnel->getPrenoms(),
                'email'        => $professionnel->getEmail(),
                'professionnel' => $professionnel->getProfessionnel(),
                'errors'       => $errors,
            ], 'group_pro', ['Content-Type' => 'application/json']);
        } catch (\Exception $exception) {
            $this->setMessage("Erreur : " . $exception->getMessage());
            $response = $this->response('[]');
        }
        return $response;
    }

    //const TAB_ID = 'parametre-tabs';

    #[Route('/delete/{id}',  methods: ['DELETE'])]
    /**
     * permet de supprimer un(e) professionnel.
     */
    #[OA\Response(
        response: 200,
        description: 'permet de supprimer un(e) professionnel',
        content: new OA\JsonContent(
            type: 'array',
            items: new OA\Items(ref: new Model(type: Professionnel::class, groups: ['full']))
        )
    )]
    #[OA\Tag(name: 'professionnel')]
    //
    public function delete(Request $request, Professionnel $professionnel, ProfessionnelRepository $professionnelRepository): Response
    {
        try {

            if ($professionnel != null) {

                $professionnelRepository->remove($professionnel, true);

                // On retourne la confirmation
                $this->setMessage("Operation effectuées avec success");
                $response = $this->responseData([

                    'id' => $professionnel->getId(),
                    'code' => $professionnel->getCode(),
                    'status' => $professionnel->getStatus(),
                    'nom' => $professionnel->getNom(),
                    'prenom' => $professionnel->getPrenoms(),
                    'email' => $professionnel->getEmail(),
                    'professionnel' => $professionnel->getProfessionnel(),

                ], 'group_pro', ['Content-Type' => 'application/json']);
            } else {
                $this->setMessage("Cette ressource est inexistante");
                $this->setStatusCode(300);
                $response = $this->response('[]');
            }
        } catch (\Exception $exception) {
            $this->setMessage("");
            $response = $this->response('[]');
        }
        return $response;
    }
    #[Route('/desactive/{id}',  methods: ['PUT', 'POST'])]
    /**
     * permet de supprimer un(e) professionnel.
     */
    #[OA\Response(
        response: 200,
        description: 'permet de supprimer un(e) professionnel',
        content: new OA\JsonContent(
            type: 'array',
            items: new OA\Items(ref: new Model(type: Professionnel::class, groups: ['full']))
        )
    )]
    #[OA\Tag(name: 'professionnel')]
    //
    public function desactive(Request $request, Professionnel $professionnel, ProfessionnelRepository $professionnelRepository): Response
    {
        try {

            if ($professionnel != null) {

                $professionnel->setActived(false);

                $professionnelRepository->add($professionnel, true);

                // On retourne la confirmation
                $this->setMessage("Operation effectuées avec success");

                $response = $this->responseData([

                    'id' => $professionnel->getId(),
                    'code' => $professionnel->getCode(),
                    'status' => $professionnel->getStatus(),
                    'nom' => $professionnel->getNom(),
                    'prenom' => $professionnel->getPrenoms(),
                    'email' => $professionnel->getEmail(),
                    'professionnel' => $professionnel->getProfessionnel(),

                ], 'group_pro', ['Content-Type' => 'application/json']);
            } else {
                $this->setMessage("Cette ressource est inexistante");
                $this->setStatusCode(300);
                $response = $this->response('[]');
            }
        } catch (\Exception $exception) {
            $this->setMessage("");
            $response = $this->response('[]');
        }
        return $response;
    }

    #[Route('/delete/all',  methods: ['DELETE'])]
    /**
     * Permet de supprimer plusieurs professionnel.
     */
    #[OA\Response(
        response: 200,
        description: 'Returns the rewards of an user',
        content: new OA\JsonContent(
            type: 'array',
            items: new OA\Items(ref: new Model(type: Professionnel::class, groups: ['full']))
        )
    )]
    #[OA\Tag(name: 'professionnel')]

    public function deleteAll(Request $request, ProfessionnelRepository $villeRepository): Response
    {
        try {
            $data = json_decode($request->getContent());

            foreach ($data->ids as $key => $value) {
                $professionnel = $villeRepository->find($value['id']);

                if ($professionnel != null) {
                    $villeRepository->remove($professionnel);
                }
            }
            $this->setMessage("Operation effectuées avec success");
            $response = $this->response('[]');
        } catch (\Exception $exception) {
            $this->setMessage("");
            $response = $this->response('[]');
        }
        return $response;
    }



    #[Route('/anciens/{id}/transition', name: 'api_anciens_professionnels_transition', methods: ['POST'])]
    public function transitionAncienProfessionnel(
        Request $request,
        Professionnel $professionnel,
        ProfessionnelRepository $professionnelRepository,
        Registry $workflowRegistry,
        SendMailService $sendMailService,
        UserRepository $userRepository,
    ): Response {
        try {
            if ($professionnel->getEtatOld() === null) {
                return $this->json(['code' => 400, 'message' => 'Ce professionnel n\'est pas un ancien professionnel.'], Response::HTTP_BAD_REQUEST);
            }

            $data       = json_decode($request->getContent(), true);
            $transition = $data['transition'] ?? null;

            if (!$transition) {
                return $this->json(['code' => 400, 'message' => 'Transition manquante.'], Response::HTTP_BAD_REQUEST);
            }

            $workflow = $workflowRegistry->get($professionnel, 'validation_ancien_professionnel');

            if (!$workflow->can($professionnel, $transition)) {
                return $this->json([
                    'code'    => 400,
                    'message' => sprintf('Transition "%s" impossible depuis l\'état "%s".', $transition, $professionnel->getEtatOld()),
                ], Response::HTTP_BAD_REQUEST);
            }

            $workflow->apply($professionnel, $transition);
            $professionnelRepository->add($professionnel, true);

            // Envoi email au professionnel
            try {
                $emailTo = $professionnel->getEmail();

                // Fallback : email du compte User lié
                if (!$emailTo || !filter_var($emailTo, FILTER_VALIDATE_EMAIL)) {
                    $linkedUser = $userRepository->findOneBy(['personne' => $professionnel->getId()]);
                    $emailTo = $linkedUser?->getEmail();
                }

                if ($emailTo && filter_var($emailTo, FILTER_VALIDATE_EMAIL)) {
                    $sendMailService->send(
                        'depps@leadagro.net',
                        $emailTo,
                        $this->getMailSubject($transition),
                        'ancien_professionnel_transition',
                        [
                            'professionnel' => [
                                'nom'       => $professionnel->getNom(),
                                'prenoms'   => $professionnel->getPrenoms(),
                                'civilite'  => $professionnel->getCivilite()?->getLibelle() ?? '',
                                'profession' => $professionnel->getProfession()?->getLibelle() ?? '',
                            ],
                            'transition' => $transition,
                        ]
                    );
                }

                // Notification interne
                $linkedUser = $linkedUser ?? $userRepository->findOneBy(['personne' => $professionnel->getId()]);
                $adminUser  = $this->getUser();
                if ($linkedUser && $adminUser) {
                    $sendMailService->sendNotification(
                        $this->getNotificationMessage($transition),
                        $linkedUser,
                        $adminUser
                    );
                }
            } catch (\Exception $e) {
                error_log("Erreur envoi email ancien professionnel: " . $e->getMessage());
            }

            return $this->json([
                'code'    => 200,
                'message' => 'Transition appliquée avec succès.',
                'data'    => ['etatOld' => $professionnel->getEtatOld()],
            ]);
        } catch (\Exception $e) {
            return $this->json(['code' => 500, 'message' => $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Liste paginée des professionnels pour le retrait des cartes.
     * Un professionnel est "à jour" lorsque l'année en cours figure dans son numéro
     * d'identification (ex : MS2026OPTLO0198.0787 en 2026).
     * Tous les filtres avancés sont appliqués côté serveur en DQL.
     */
    #[Route('/cartes/filtres', methods: ['GET'])]
    #[OA\Tag(name: 'professionnel')]
    public function filtresCartes(
        ProfessionRepository $professionRepository,
        RegionRepository $regionRepository,
        DistrictRepository $districtRepository,
        VilleRepository $villeRepository,
        CommuneRepository $communeRepository,
        CiviliteRepository $civiliteRepository,
        ProfessionnelRepository $professionnelRepository
    ): Response {
        try {
            $professions = array_map(
                static fn ($item) => ['id' => $item->getId(), 'libelle' => $item->getLibelle()],
                $professionRepository->findBy([], ['libelle' => 'ASC'])
            );

            $regions = array_map(
                static fn ($item) => ['id' => $item->getId(), 'libelle' => $item->getLibelle()],
                $regionRepository->findBy([], ['libelle' => 'ASC'])
            );

            $districts = array_map(
                static fn ($item) => [
                    'id' => $item->getId(),
                    'libelle' => $item->getLibelle(),
                    'regionId' => $item->getRegion()?->getId(),
                ],
                $districtRepository->findBy([], ['libelle' => 'ASC'])
            );

            $villes = array_map(
                static fn ($item) => [
                    'id' => $item->getId(),
                    'libelle' => $item->getLibelle(),
                    'districtId' => $item->getDistrict()?->getId(),
                ],
                $villeRepository->findBy([], ['libelle' => 'ASC'])
            );

            $communes = array_map(
                static fn ($item) => [
                    'id' => $item->getId(),
                    'libelle' => $item->getLibelle(),
                    'villeId' => $item->getVille()?->getId(),
                ],
                $communeRepository->findBy([], ['libelle' => 'ASC'])
            );

            $civilites = array_map(
                static fn ($item) => ['id' => $item->getId(), 'libelle' => $item->getLibelle()],
                $civiliteRepository->findBy([], ['libelle' => 'ASC'])
            );

            $rawAnnees = $professionnelRepository->createQueryBuilder('p')
                ->select('DISTINCT SUBSTRING(p.code, 3, 4) AS annee')
                ->where("p.code LIKE 'MS20%'")
                ->orderBy('annee', 'DESC')
                ->getQuery()
                ->getScalarResult();

            $anneesCode = [];
            foreach ($rawAnnees as $r) {
                $val = trim((string) ($r['annee'] ?? ''));
                if (preg_match('/^\d{4}$/', $val)) {
                    $anneesCode[] = $val;
                }
            }

            $rawModeles = $professionnelRepository->createQueryBuilder('p')
                ->select('DISTINCT p.dernierModeleRetrait AS modele')
                ->where('p.dernierModeleRetrait IS NOT NULL')
                ->andWhere("p.dernierModeleRetrait <> ''")
                ->orderBy('p.dernierModeleRetrait', 'ASC')
                ->getQuery()
                ->getScalarResult();

            $modelesEnvoyes = array_values(array_filter(array_map(
                static fn ($r) => trim((string) ($r['modele'] ?? '')),
                $rawModeles
            )));

            return $this->json([
                'code' => 200,
                'data' => [
                    'professions'    => $professions,
                    'regions'        => $regions,
                    'districts'      => $districts,
                    'villes'         => $villes,
                    'communes'       => $communes,
                    'civilites'      => $civilites,
                    'anneesCode'     => $anneesCode,
                    'modelesEnvoyes' => $modelesEnvoyes,
                ],
            ]);
        } catch (\Exception $e) {
            return $this->json(['code' => 500, 'message' => $e->getMessage(), 'data' => []], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/cartes/liste', methods: ['GET'])]
    #[OA\Tag(name: 'professionnel')]
    public function listeCartes(Request $request, ProfessionnelRepository $professionnelRepository, UserRepository $userRepository): Response
    {
        try {
            $rawEtat = (string) $request->query->get('etat', 'a_jour');
            $etat = \in_array($rawEtat, ['a_jour', 'a_jour_n1', 'non_a_jour', 'emails_envoyes'], true) ? $rawEtat : 'a_jour';
            $statutRetrait = (string) $request->query->get('statut_retrait', 'tous');
            if (!\in_array($statutRetrait, ['tous', 'non_retiree', 'retiree'], true)) {
                $statutRetrait = 'tous';
            }

            $page   = max(1, (int) $request->query->get('page', 1));
            $limit  = min(100, max(1, (int) $request->query->get('limit', 10)));
            $search = trim((string) $request->query->get('search', ''));
            $annee  = (new \DateTime())->format('Y');

            // Filtres avancés côté serveur
            $professionId     = (int) $request->query->get('profession_id', 0);
            $regionId         = (int) $request->query->get('region_id', 0);
            $districtId       = (int) $request->query->get('district_id', 0);
            $villeId          = (int) $request->query->get('ville_id', 0);
            $communeId        = (int) $request->query->get('commune_id', 0);
            $civiliteId       = (int) $request->query->get('civilite_id', 0);
            $anneeCode        = trim((string) $request->query->get('annee_code', ''));
            $etatNotification = trim((string) $request->query->get('etat_notification', ''));
            $modeleEnvoye     = trim((string) $request->query->get('modele_envoye', ''));
            $dateEnvoiDebut   = trim((string) $request->query->get('date_envoi_debut', ''));
            $dateEnvoiFin     = trim((string) $request->query->get('date_envoi_fin', ''));
            $dateRetraitDebut = trim((string) $request->query->get('date_retrait_debut', ''));
            $dateRetraitFin   = trim((string) $request->query->get('date_retrait_fin', ''));
            $tri              = trim((string) $request->query->get('tri', 'recent'));

            $parseDateBound = static function (string $val, bool $endOfDay): ?\DateTime {
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $val)) {
                    return null;
                }
                try {
                    return new \DateTime($val . ($endOfDay ? ' 23:59:59' : ' 00:00:00'));
                } catch (\Exception) {
                    return null;
                }
            };

            $dtEnvoiDebut   = $parseDateBound($dateEnvoiDebut, false);
            $dtEnvoiFin     = $parseDateBound($dateEnvoiFin, true);
            $dtRetraitDebut = $parseDateBound($dateRetraitDebut, false);
            $dtRetraitFin   = $parseDateBound($dateRetraitFin, true);

            $build = function (string $mode, string $subRetrait = 'tous', bool $applyRetraitOnOtherTabs = false) use (
                $professionnelRepository,
                $annee,
                $search,
                $professionId,
                $regionId,
                $districtId,
                $villeId,
                $communeId,
                $civiliteId,
                $anneeCode,
                $etatNotification,
                $modeleEnvoye,
                $dtEnvoiDebut,
                $dtEnvoiFin,
                $dtRetraitDebut,
                $dtRetraitFin,
                $tri
            ) {
                $qb = $professionnelRepository->createQueryBuilder('p');

                if ($mode === 'emails_envoyes') {
                    $qb->andWhere('p.emailRetraitEnvoyeAt IS NOT NULL');

                    if ($subRetrait === 'non_retiree') {
                        $qb->andWhere('(p.carteRetiree IS NULL OR p.carteRetiree = false)');
                    } elseif ($subRetrait === 'retiree') {
                        $qb->andWhere('p.carteRetiree = true');
                    }
                } else {
                    $qb->andWhere('p.code IS NOT NULL')
                        ->andWhere("p.code <> ''")
                        ->andWhere('p.status NOT IN (:exclus)')
                        ->setParameter('exclus', ['attente', 'rejete', 'refuse', 'accepte']);

                    // À jour : année du numéro (MSaaaa…) >= année en cours.
                    // Année du numéro : MS<aaaa>… ou MS<2 lettres><aaaa>… (ex. MSNI2025…).
                    $anneeCodeExpr = "(CASE WHEN SUBSTRING(p.code, 3, 1) < 'A' THEN SUBSTRING(p.code, 3, 4) ELSE SUBSTRING(p.code, 5, 4) END)";
                    if ($mode === 'a_jour') {
                        $qb->andWhere("p.code LIKE 'MS%' AND " . $anneeCodeExpr . " >= :annee");
                    } elseif ($mode === 'a_jour_n1') {
                        // Déjà payé pour l'année suivante (N+1) ou au-delà.
                        // Année exactement égale à N+1. Le numéro est MS<aaaa>… ou MS<2 lettres><aaaa>… (ex. MSNI2025…).
                        $qb->andWhere("(p.code LIKE :n1a OR p.code LIKE :n1b)")
                            ->setParameter('n1a', 'MS' . ((int) $annee + 1) . '%')
                            ->setParameter('n1b', 'MS__' . ((int) $annee + 1) . '%');
                    } else {
                        $qb->andWhere("(p.code NOT LIKE 'MS%' OR " . $anneeCodeExpr . " < :annee)");
                    }
                    if ($mode !== 'a_jour_n1') {
                        $qb->setParameter('annee', $annee);
                    }

                    if ($applyRetraitOnOtherTabs) {
                        if ($subRetrait === 'non_retiree') {
                            $qb->andWhere('(p.carteRetiree IS NULL OR p.carteRetiree = false)');
                        } elseif ($subRetrait === 'retiree') {
                            $qb->andWhere('p.carteRetiree = true');
                        }
                    }
                }

                // Recherche globale texte
                if ($search !== '') {
                    $qb->andWhere(
                        "(p.nom LIKE :s OR p.prenoms LIKE :s OR CONCAT(COALESCE(p.nom, ''), ' ', COALESCE(p.prenoms, '')) LIKE :s OR p.code LIKE :s OR p.email LIKE :s OR p.number LIKE :s OR p.lieuExercicePro LIKE :s OR p.organisationNom LIKE :s)"
                    )->setParameter('s', '%' . $search . '%');
                }

                // Critères avancés serveur
                if ($professionId > 0) {
                    $qb->andWhere('IDENTITY(p.profession) = :professionId')
                        ->setParameter('professionId', $professionId);
                }
                if ($regionId > 0) {
                    $qb->andWhere('IDENTITY(p.region) = :regionId')
                        ->setParameter('regionId', $regionId);
                }
                if ($districtId > 0) {
                    $qb->andWhere('IDENTITY(p.district) = :districtId')
                        ->setParameter('districtId', $districtId);
                }
                if ($villeId > 0) {
                    $qb->andWhere('IDENTITY(p.ville) = :villeId')
                        ->setParameter('villeId', $villeId);
                }
                if ($communeId > 0) {
                    $qb->andWhere('IDENTITY(p.commune) = :communeId')
                        ->setParameter('communeId', $communeId);
                }
                if ($civiliteId > 0) {
                    $qb->andWhere('IDENTITY(p.civilite) = :civiliteId')
                        ->setParameter('civiliteId', $civiliteId);
                }
                if ($anneeCode !== '' && preg_match('/^\d{4}$/', $anneeCode)) {
                    $qb->andWhere('(p.code LIKE :anneeCodeA OR p.code LIKE :anneeCodeB)')
                        ->setParameter('anneeCodeA', 'MS' . $anneeCode . '%')
                        ->setParameter('anneeCodeB', 'MS__' . $anneeCode . '%');
                }
                if ($mode !== 'emails_envoyes') {
                    if ($etatNotification === 'notifie') {
                        $qb->andWhere('p.emailRetraitEnvoyeAt IS NOT NULL');
                    } elseif ($etatNotification === 'non_notifie') {
                        $qb->andWhere('p.emailRetraitEnvoyeAt IS NULL');
                    }
                }
                if ($modeleEnvoye !== '') {
                    $qb->andWhere('p.dernierModeleRetrait = :modeleEnvoye')
                        ->setParameter('modeleEnvoye', $modeleEnvoye);
                }
                if ($dtEnvoiDebut !== null) {
                    $qb->andWhere('p.emailRetraitEnvoyeAt >= :dtEnvoiDebut')
                        ->setParameter('dtEnvoiDebut', $dtEnvoiDebut);
                }
                if ($dtEnvoiFin !== null) {
                    $qb->andWhere('p.emailRetraitEnvoyeAt <= :dtEnvoiFin')
                        ->setParameter('dtEnvoiFin', $dtEnvoiFin);
                }
                if ($dtRetraitDebut !== null) {
                    $qb->andWhere('p.carteRetireeAt >= :dtRetraitDebut')
                        ->setParameter('dtRetraitDebut', $dtRetraitDebut);
                }
                if ($dtRetraitFin !== null) {
                    $qb->andWhere('p.carteRetireeAt <= :dtRetraitFin')
                        ->setParameter('dtRetraitFin', $dtRetraitFin);
                }

                // Tri côté serveur
                switch ($tri) {
                    case 'nom_asc':
                        $qb->orderBy('p.nom', 'ASC')->addOrderBy('p.prenoms', 'ASC');
                        break;
                    case 'nom_desc':
                        $qb->orderBy('p.nom', 'DESC')->addOrderBy('p.prenoms', 'DESC');
                        break;
                    case 'envoi_desc':
                        $qb->orderBy('p.emailRetraitEnvoyeAt', 'DESC')->addOrderBy('p.id', 'DESC');
                        break;
                    case 'retrait_desc':
                        $qb->orderBy('p.carteRetireeAt', 'DESC')->addOrderBy('p.id', 'DESC');
                        break;
                    case 'code_asc':
                        $qb->orderBy('p.code', 'ASC');
                        break;
                    case 'recent':
                    default:
                        if ($mode === 'emails_envoyes') {
                            $qb->orderBy('p.emailRetraitEnvoyeAt', 'DESC')->addOrderBy('p.id', 'DESC');
                        } else {
                            $qb->orderBy('p.id', 'DESC');
                        }
                        break;
                }

                return $qb;
            };

            $count = static fn (string $mode, string $subRetrait = 'tous', bool $applyRetraitOnOtherTabs = false) => (int) (clone $build($mode, $subRetrait, $applyRetraitOnOtherTabs))
                ->select('COUNT(p.id)')
                ->resetDQLPart('orderBy')
                ->getQuery()
                ->getSingleScalarResult();

            $total = $count($etat, $statutRetrait, true);

            $rows = $build($etat, $statutRetrait, true)
                ->setFirstResult(($page - 1) * $limit)
                ->setMaxResults($limit)
                ->getQuery()
                ->getResult();

            $items = array_map(function ($p) use ($userRepository) {
                $user = $userRepository->findOneBy(['personne' => $p->getId()]);

                return [
                    'id'    => $user?->getId(),
                    'email' => $user?->getEmail() ?: $p->getEmail(),
                    'personne' => [
                        'id'                   => $p->getId(),
                        'nom'                  => $p->getNom(),
                        'prenoms'              => $p->getPrenoms(),
                        'code'                 => $p->getCode(),
                        'number'               => $p->getNumber(),
                        'status'               => $p->getStatus(),
                        'profession'           => ['libelle' => $p->getProfession()?->getLibelle()],
                        'region'               => $p->getRegion()?->getLibelle(),
                        'ville'                => $p->getVille()?->getLibelle(),
                        'commune'              => $p->getCommune()?->getLibelle(),
                        'emailRetraitEnvoyeAt' => $p->getEmailRetraitEnvoyeAt()?->format(\DateTimeInterface::ATOM),
                        'nbRelancesRetrait'    => $p->getNbRelancesRetrait() ?? 0,
                        'dernierModeleRetrait' => $p->getDernierModeleRetrait(),
                        'carteRetiree'         => (bool) $p->isCarteRetiree(),
                        'carteRetireeAt'       => $p->getCarteRetireeAt()?->format(\DateTimeInterface::ATOM),
                        'carteRetireePar'      => $p->getCarteRetireePar(),
                        'retraitObservation'   => $p->getRetraitObservation(),
                    ],
                ];
            }, $rows);

            return $this->json([
                'code'       => 200,
                'data'       => $items,
                'pagination' => ['currentPage' => $page, 'totalItems' => $total, 'itemsPerPage' => $limit],
                'tabCounts'  => [
                    'a_jour'             => $count('a_jour', $statutRetrait, true),
                    'a_jour_n1'          => $count('a_jour_n1', $statutRetrait, true),
                    'non_a_jour'         => $count('non_a_jour', $statutRetrait, true),
                    'emails_envoyes'     => $count('emails_envoyes', 'tous'),
                    'en_attente_retrait' => $count('emails_envoyes', 'non_retiree'),
                    'cartes_retirees'    => $count('emails_envoyes', 'retiree'),
                ],
                'annee'      => (int) (new \DateTime())->format('Y'),
            ]);
        } catch (\Exception $e) {
            return $this->json(['code' => 500, 'message' => $e->getMessage(), 'data' => []], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Enregistre qu'un ou plusieurs professionnels sont venus retirer leur carte (ou annule en cas d'erreur).
     * Body : { "ids": [personneId, ...], "retiree": true|false, "observation": "..." }
     */
    #[Route('/cartes/marquer-retrait', methods: ['POST', 'PUT'])]
    #[OA\Tag(name: 'professionnel')]
    public function marquerRetraitCarte(Request $request, ProfessionnelRepository $professionnelRepository): Response
    {
        $admin = $this->getUser();
        if (!$admin || \in_array($admin->getTypeUser(), ['PROFESSIONNEL', 'ETABLISSEMENT'], true)) {
            return $this->json(['code' => 403, 'message' => 'Action non autorisée.'], Response::HTTP_FORBIDDEN);
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $ids = array_values(array_unique(array_filter((array) ($data['ids'] ?? []), 'is_numeric')));
        $retiree = array_key_exists('retiree', $data) ? (bool) $data['retiree'] : true;
        $observation = trim((string) ($data['observation'] ?? ''));

        if ($ids === []) {
            return $this->json(['code' => 400, 'message' => 'Aucun professionnel sélectionné.'], Response::HTTP_BAD_REQUEST);
        }

        $now = new \DateTime();
        $agentIdentifier = $admin->getUserIdentifier();
        $updated = 0;

        foreach ($ids as $id) {
            $pro = $professionnelRepository->find((int) $id);
            if (!$pro) {
                continue;
            }

            $pro->setCarteRetiree($retiree);
            if ($retiree) {
                $pro->setCarteRetireeAt($now);
                $pro->setCarteRetireePar($agentIdentifier ?: 'Administration DEPPS');
                $pro->setRetraitObservation($observation !== '' ? mb_substr($observation, 0, 255) : null);
                if ($pro->getEmailRetraitEnvoyeAt() === null) {
                    $pro->setEmailRetraitEnvoyeAt($now);
                }
            } else {
                $pro->setCarteRetireeAt(null);
                $pro->setCarteRetireePar(null);
                $pro->setRetraitObservation(null);
            }
            $pro->setUpdatedAt();
            $this->em->persist($pro);
            $updated++;
        }

        $this->em->flush();

        return $this->json([
            'code' => 200,
            'message' => $retiree
                ? sprintf('%d carte(s) marquée(s) comme retirée(s).', $updated)
                : sprintf('Retrait annulé pour %d carte(s).', $updated),
            'data' => ['updated' => $updated, 'retiree' => $retiree],
        ]);
    }

    /**
     * Envoie (mail + notification) à un ou plusieurs professionnels que leur carte est prête.
     * Body : { "ids": [personneId, ...], "modeleId"?: int, "sujet"?: string, "contenu"?: string }
     */
    #[Route('/notifier/carte-prete', methods: ['POST'])]
    #[OA\Tag(name: 'professionnel')]
    public function notifierCartePrete(
        Request $request,
        UserRepository $userRepository,
        ProfessionnelRepository $professionnelRepository,
        \App\Repository\ModeleMessageRetraitRepository $modeleRepository,
        SendMailService $sendMailService
    ): Response {
        return $this->notifierProfessionnels($request, $userRepository, $professionnelRepository, $modeleRepository, $sendMailService, 'carte_prete');
    }

    /**
     * Envoie (mail + notification) à un ou plusieurs professionnels que leur dossier est incomplet.
     * Body : { "ids": [personneId, ...], "motif"?: string, "modeleId"?: int, "sujet"?: string, "contenu"?: string }
     */
    #[Route('/notifier/dossier-incomplet', methods: ['POST'])]
    #[OA\Tag(name: 'professionnel')]
    public function notifierDossierIncomplet(
        Request $request,
        UserRepository $userRepository,
        ProfessionnelRepository $professionnelRepository,
        \App\Repository\ModeleMessageRetraitRepository $modeleRepository,
        SendMailService $sendMailService
    ): Response {
        return $this->notifierProfessionnels($request, $userRepository, $professionnelRepository, $modeleRepository, $sendMailService, 'dossier_incomplet');
    }

    private function notifierProfessionnels(
        Request $request,
        UserRepository $userRepository,
        ProfessionnelRepository $professionnelRepository,
        \App\Repository\ModeleMessageRetraitRepository $modeleRepository,
        SendMailService $sendMailService,
        string $type
    ): Response {
        $admin = $this->getUser();
        if (!$admin || \in_array($admin->getTypeUser(), ['PROFESSIONNEL', 'ETABLISSEMENT'], true)) {
            return $this->json(['code' => 403, 'message' => 'Action non autorisée.'], Response::HTTP_FORBIDDEN);
        }

        $data         = json_decode($request->getContent(), true) ?? [];
        $ids          = array_values(array_unique(array_filter((array) ($data['ids'] ?? []), 'is_numeric')));
        $motif        = trim((string) ($data['motif'] ?? ''));
        $modeleId     = isset($data['modeleId']) && is_numeric($data['modeleId']) ? (int) $data['modeleId'] : null;
        $customSujet  = trim((string) ($data['sujet'] ?? ''));
        $customCorps  = trim((string) ($data['contenu'] ?? ''));

        if (empty($ids)) {
            return $this->json(['code' => 400, 'message' => 'Aucun professionnel sélectionné.'], Response::HTTP_BAD_REQUEST);
        }

        $modele = $modeleId !== null ? $modeleRepository->find($modeleId) : null;

        $sujetTemplate = $customSujet !== ''
            ? $customSujet
            : ($modele?->getSujet() ?: ($type === 'carte_prete'
                ? 'Votre carte professionnelle est prête - DEPPS'
                : 'Votre dossier est incomplet - DEPPS'));

        $corpsTemplate = $customCorps !== '' ? $customCorps : ($modele?->getContenu() ?? '');
        $badgeLabel = $modele?->getBadge();
        $nomModeleTrace = $modele?->getTitre() ?? ($customCorps !== '' ? 'Message personnalisé' : ($type === 'carte_prete' ? 'Carte prête (standard)' : 'Dossier incomplet'));

        $envoyes = 0;
        $echecs  = [];
        $now     = new \DateTime();

        foreach ($ids as $id) {
            $pro = $professionnelRepository->find((int) $id);
            $user = $userRepository->findOneBy(['personne' => (int) $id]);
            $personne = $pro ?? $user?->getPersonne();

            if (!$personne) {
                $echecs[] = ['id' => (int) $id, 'raison' => 'Professionnel introuvable'];
                continue;
            }

            $civilite = method_exists($personne, 'getCivilite') ? ($personne->getCivilite()?->getLibelle() ?? '') : '';
            $nom = (string) ($personne->getNom() ?? '');
            $prenoms = (string) ($personne->getPrenoms() ?? '');
            $nomComplet = trim($civilite . ' ' . $nom . ' ' . $prenoms);
            $codePro = method_exists($personne, 'getCode') ? (string) ($personne->getCode() ?? '') : '';
            $profLibelle = method_exists($personne, 'getProfession') ? (string) ($personne->getProfession()?->getLibelle() ?? '') : '';

            $vars = [
                '{nom_complet}' => $nomComplet,
                '{nom}'         => $nom,
                '{prenoms}'     => $prenoms,
                '{civilite}'    => $civilite,
                '{code}'        => $codePro !== '' ? $codePro : 'N/A',
                '{profession}'  => $profLibelle !== '' ? $profLibelle : 'Professionnel de santé',
                '{motif}'       => $motif !== '' ? ('Précision : ' . $motif) : '',
            ];

            $sujetFinal = trim(strtr($sujetTemplate, $vars));
            $paragraphes = [];

            if ($corpsTemplate !== '') {
                $renderedCorps = strtr($corpsTemplate, $vars);
                foreach (preg_split('/\R{2,}|\R/u', $renderedCorps) ?: [] as $line) {
                    $trimmedLine = trim($line);
                    if ($trimmedLine !== '') {
                        $paragraphes[] = $trimmedLine;
                    }
                }
                $notifText = 'Bonjour ' . $nomComplet . ', ' . implode(' ', $paragraphes);
            } elseif ($type === 'carte_prete') {
                $notifText = sprintf(
                    'Bonjour %s, à l\'issue de la session du comité de recensement, votre demande a obtenu une suite favorable. Veuillez passer à la DEPPS (porte 16) retirer votre carte professionnelle.',
                    $nomComplet
                );
            } else {
                $notifText = sprintf('Bonjour %s, votre dossier est incomplet.', $nomComplet);
                if ($motif !== '') {
                    $notifText .= ' Motif : ' . $motif;
                }
                $notifText .= ' Veuillez le compléter.';
            }

            if ($user) {
                try {
                    $sendMailService->sendNotification(mb_strimwidth($notifText, 0, 255, '…'), $user, $admin);
                } catch (\Exception $e) {
                    $echecs[] = ['id' => (int) $id, 'raison' => 'Notification: ' . $e->getMessage()];
                }
            }

            $emailTo = method_exists($personne, 'getEmail') ? $personne->getEmail() : null;
            if (!$emailTo || !filter_var($emailTo, FILTER_VALIDATE_EMAIL)) {
                $emailTo = $user?->getEmail();
            }

            // Si c'est un envoi "carte_prete", on trace l'envoi sur le professionnel même si le mail SMTP rencontre un souci ou dès l'envoi réussi
            $mailSentOk = false;
            if (!$emailTo || !filter_var($emailTo, FILTER_VALIDATE_EMAIL)) {
                $echecs[] = ['id' => (int) $id, 'raison' => 'Aucune adresse e-mail valide'];
            } else {
                try {
                    $sendMailService->send('depps@leadagro.net', $emailTo, $sujetFinal, 'notification_professionnel', [
                        'type'        => $type,
                        'nomComplet'  => $nomComplet,
                        'motif'       => $motif,
                        'badgeLabel'  => $badgeLabel,
                        'paragraphes' => $paragraphes,
                    ]);
                    $envoyes++;
                    $mailSentOk = true;
                } catch (\Exception $e) {
                    $echecs[] = ['id' => (int) $id, 'raison' => 'Échec e-mail: ' . $e->getMessage()];
                }
            }

            if ($type === 'carte_prete' && $personne instanceof \App\Entity\Professionnel && ($mailSentOk || $user !== null)) {
                $personne->setEmailRetraitEnvoyeAt($now);
                $personne->setNbRelancesRetrait(($personne->getNbRelancesRetrait() ?? 0) + 1);
                $personne->setDernierModeleRetrait(mb_substr($nomModeleTrace, 0, 255));
                if ($personne->isCarteRetiree() === null) {
                    $personne->setCarteRetiree(false);
                }
                $this->em->persist($personne);
            }
        }

        $this->em->flush();

        return $this->json([
            'code'    => 200,
            'message' => sprintf('%d e-mail(s) envoyé(s) sur %d.', $envoyes, \count($ids)),
            'data'    => ['envoyes' => $envoyes, 'total' => \count($ids), 'echecs' => $echecs],
        ]);
    }

    private function getMailSubject(string $transition): string
    {
        return match ($transition) {
            'soumettre_dossier' => 'Votre dossier est en cours de validation - DEPPS',
            'accepter_ancien'   => 'Félicitations ! Votre dossier a été accepté - DEPPS',
            'refuser_ancien'    => 'Information concernant votre dossier - DEPPS',
            'reinitialiser'     => 'Votre dossier a été réinitialisé - DEPPS',
            default             => 'Mise à jour de votre dossier - DEPPS',
        };
    }

    private function getNotificationMessage(string $transition): string
    {
        return match ($transition) {
            'soumettre_dossier' => 'Votre dossier ancien professionnel a été soumis à validation.',
            'accepter_ancien'   => 'Votre dossier ancien professionnel a été accepté.',
            'refuser_ancien'    => 'Votre dossier ancien professionnel a été refusé.',
            'reinitialiser'     => 'Votre dossier ancien professionnel a été réinitialisé.',
            default             => 'Votre dossier a été mis à jour.',
        };
    }
}
