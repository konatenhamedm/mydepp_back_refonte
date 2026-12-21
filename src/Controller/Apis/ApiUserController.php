<?php

namespace  App\Controller\Apis;

use App\Controller\Apis\Config\ApiInterface;
use App\DTO\UserDTO;
use App\Entity\Administrateur;
use Symfony\Component\HttpFoundation\JsonResponse;
use App\Entity\User;
use App\Repository\AdministrateurRepository;
use App\Repository\ProfessionnelRepository;
use App\Repository\ProfessionRepository;
use App\Repository\ResetPasswordTokenRepository;
use App\Repository\UserRepository;
use App\Service\ResetPasswordService;
use App\Service\SendMailService;
use DateTime;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use OpenApi\Attributes as OA;
use Nelmio\ApiDocBundle\Attribute\Model;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;

#[Route('/api/user')]
class ApiUserController extends ApiInterface
{

    #[Route('/', methods: ['GET'])]
    /**
     * Retourne la liste des users.
     * 
     */
    #[OA\Response(
        response: 200,
        description: 'Returns the rewards of an user',
        content: new OA\JsonContent(
            type: 'array',
            items: new OA\Items(ref: new Model(type: User::class, groups: ['full']))
        )
    )]
    #[OA\Tag(name: 'user')]
    // 
    public function index(UserRepository $userRepository): Response
    {
        try {
            $users = $this->listeSource($userRepository);
            return $this->responseData($users, 'group_pro', ['Content-Type' => 'application/json']);
        } catch (\Exception $exception) {
            return $this->responseData([], 'group_pro', ['Content-Type' => 'application/json']);
        }
    }



    #[Route('/liste/instructeur', methods: ['GET'])]
    /**
     * Retourne la liste des users.
     * 
     */
    #[OA\Response(
        response: 200,
        description: 'Returns the rewards of an user',
        content: new OA\JsonContent(
            type: 'array',
            items: new OA\Items(ref: new Model(type: User::class, groups: ['full']))
        )
    )]
    #[OA\Tag(name: 'user')]
    // 
    public function indexInstructeur(UserRepository $userRepository): Response
    {
        try {
            $users = $userRepository->findUserByTypeCode();
            $formatted = array_map(fn($u) => [
                'id'      => $u->getId(),
                'email'   => $u->getEmail(),
                'nom'     => $u->getPersonne()?->getNom(),
                'prenoms' => $u->getPersonne()?->getPrenoms(),
            ], $users);
            $response = $this->responseData($formatted, 'group_user', ['Content-Type' => 'application/json']);
        } catch (\Exception $exception) {
            $this->setMessage("");
            $response = $this->response('[]');
        }

        return $response;
    }
    #[Route('/liste/instructeur/etablissement', methods: ['GET'])]
    /**
     * Retourne la liste des users.
     * 
     */
    #[OA\Response(
        response: 200,
        description: 'Returns the rewards of an user',
        content: new OA\JsonContent(
            type: 'array',
            items: new OA\Items(ref: new Model(type: User::class, groups: ['full']))
        )
    )]
    #[OA\Tag(name: 'user')]
    // 
    public function indexInstructeurEtab(UserRepository $userRepository): Response
    {
        try {
            $users = $userRepository->findUserByTypeCodeEtab();
            $formatted = array_map(fn($u) => [
                'id'      => $u->getId(),
                'email'   => $u->getEmail(),
                'nom'     => $u->getPersonne()?->getNom(),
                'prenoms' => $u->getPersonne()?->getPrenoms(),
            ], $users);
            $response = $this->responseData($formatted, 'group_user', ['Content-Type' => 'application/json']);
        } catch (\Exception $exception) {
            $this->setMessage("");
            $response = $this->response('[]');
        }

        return $response;
    }

    #[Route('/check/email/existe/{email}', methods: ['GET'])]
    /**
     * Affiche un(e) specialite en offrant un identifiant.
     */
    #[OA\Response(
        response: 200,
        description: 'Affiche etat paiement de la specialite',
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
    #[OA\Tag(name: 'specialite')]
    //
    public function getPaiementStatus($email, UserRepository $userRepository)
    {
        try {

            $user = $userRepository->findOneBy(['email' => $email]);
            if ($user != null) {
                $response = $this->response(true);
            } else {

                $response = $this->response(false);
            }
        } catch (\Exception $exception) {
            $this->setMessage($exception->getMessage());
            $response = $this->response('[]');
        }


        return $response;
    }

    #[Route('/get/admin', methods: ['GET'])]
    /**
     * Retourne la liste des users admin.
     * 
     */
    #[OA\Response(
        response: 200,
        description: 'Returns the rewards of an user',
        content: new OA\JsonContent(
            type: 'array',
            items: new OA\Items(ref: new Model(type: User::class, groups: ['full']))
        )
    )]
    #[OA\Tag(name: 'user')]
    // 
    public function indexAdmin(UserRepository $userRepository): Response
    {
        try {


            $users = $userRepository->getUserByRole();

            $response = $this->responseData($users, 'group_user', ['Content-Type' => 'application/json']);
        } catch (\Exception $exception) {
            $this->setMessage("");
            $response = $this->response('[]');
        }

        // On envoie la réponse
        return $response;
    }
    #[Route('/get/user/externe', methods: ['GET'])]
    /**
     * Retourne la liste des users admin.
     * 
     */
    #[OA\Response(
        response: 200,
        description: 'Returns the rewards of an user',
        content: new OA\JsonContent(
            type: 'array',
            items: new OA\Items(ref: new Model(type: User::class, groups: ['full']))
        )
    )]
    #[OA\Tag(name: 'user')]
    // 
    public function indexUserExterne(Request $request, UserRepository $userRepository, \Psr\Log\LoggerInterface $logger): Response
    {
        try {
            $qb = $userRepository->queryUserExterne($request->query->get('search'));

            // Pagination SQL (LIMIT/OFFSET) : seule la page demandée est chargée et sérialisée.
            if ($request->query->get('with_pagination') === 'true') {
                $page = max(1, (int) $request->query->get('page', 1));
                $limit = min(100, max(1, (int) $request->query->get('limit', 10)));
                $data = $this->paginationService->paginate($qb, $page, $limit);
            } else {
                $data = $qb->getQuery()->getResult();
            }

            $response = $this->responseData(
                $data,
                'group_user',
                ['Content-Type' => 'application/json'],
                $data instanceof \Knp\Component\Pager\Pagination\PaginationInterface
            );
        } catch (\Throwable $exception) {
            // Ne plus masquer l'erreur : sans trace, une liste vide ne permet pas de diagnostiquer (colonne manquante, sérialisation...).
            $logger->error('Liste des utilisateurs externes impossible : ' . $exception->getMessage(), ['exception' => $exception]);
            $this->setMessage("");
            $response = $this->response('[]');
        }

        // On envoie la réponse
        return $response;
    }


    #[Route('/get/one/{id}', methods: ['GET'])]
    /**
     * Affiche un(e) user en offrant un identifiant.
     */
    #[OA\Response(
        response: 200,
        description: 'Affiche un(e) user en offrant un identifiant',
        content: new OA\JsonContent(
            type: 'array',
            items: new OA\Items(ref: new Model(type: User::class, groups: ['full']))
        )
    )]
    #[OA\Parameter(
        name: 'id',
        in: 'query',
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Tag(name: 'user')]
    //
    public function getOne(?User $user)
    {
        try {
            if ($user) {
                $response = $this->responseData($user, 'group_user', ['Content-Type' => 'application/json']);
            } else {
                $this->setMessage('Cette ressource est inexistante');
                $this->setStatusCode(300);
            }
        } catch (\Exception $exception) {
            $this->setMessage($exception->getMessage());
            $response = $this->response('[]');
        }


        return $response;
    }


    #[Route('/admin/create',  methods: ['POST'])]
    /**
     * Permet de créer un(e) user.
     */
    #[OA\Post(
        summary: "Creation user admin",
        description: "Génère un token JWT pour les administrateurs.",
        requestBody: new OA\RequestBody(
            required: true,

            content: new OA\MediaType(
                mediaType: "multipart/form-data",
                schema: new OA\Schema(
                    properties: [


                        new OA\Property(property: "nom", type: "string"),
                        new OA\Property(property: "prenoms", type: "string"),
                        new OA\Property(property: "password", type: "string"),
                        new OA\Property(property: "confirmPassword", type: "string"),
                        new OA\Property(property: "email", type: "string"),
                        new OA\Property(property: "typeUser", type: "string"),
                        new OA\Property(property: "avatar", type: "string", format: "binary"),

                    ],
                    type: "object"
                )
            )
        ),
        responses: [
            new OA\Response(response: 401, description: "Invalid credentials")
        ]
    )]
    #[OA\Tag(name: 'user')]
    public function create(Request $request, UserRepository $userRepository, SendMailService $sendMailService): Response
    {

        $names = 'document_' . '01';
        $filePrefix  = str_slug($names);
        $filePath = $this->getUploadDir(self::UPLOAD_PATH, true);
        ///$uploadedFile = $request->files->get('avatar');

        try {
            $data = json_decode($request->getContent(), true);

            $personne = new Administrateur();
            $personne->setNom($request->get('nom'));
            $personne->setPrenoms($request->get('prenoms'));


            $personne->setUpdatedAt();
            $personne->setCreatedAtValue();


            $this->em->persist($personne);
            $this->em->flush();

            $typeUser = $request->get('typeUser');

            $user = new User();
            // SUPER_ADMIN cumule ROLE_ADMIN (accès admin classique) et ROLE_SUPER_ADMIN
            // (validation des décaissements de retrait, cf. ApiRetraitController::valider()).
            // Ce typeUser n'est volontairement PAS proposé dans le select du formulaire
            // de création de compte admin standard — sa création se fait à part.
            $user->setRoles($typeUser === 'SUPER_ADMIN' ? ["ROLE_SUPER_ADMIN", "ROLE_ADMIN"] : ["ROLE_ADMIN"]);
            $user->setEmail($request->get('email'));
            $user->setPayement("payed");
            $user->setTypeUser($typeUser);
            $user->setPersonne($personne);
            if ($request->get('password') != "")
                $user->setPassword($this->hasher->hashPassword($user,  $request->get('password')));

            $user->setUpdatedBy($this->getUser());
            $user->setUpdatedAt();
            $user->setCreatedAtValue();
            // $user->setCreatedBy($this->getUser());

            /* if ($uploadedFile) {
                $fichier = $this->utils->sauvegardeFichier($filePath, $filePrefix, $uploadedFile, self::UPLOAD_PATH);
                if ($fichier) {
                    $user->setAvatar($fichier);
                }
            } */

            //$errorResponse = $this->errorResponse($user);

            $errorResponse = $request->get('password') !== $request->get('confirmPassword') ?  $this->errorResponse($user, "Les mots de passe ne sont pas identiques") :  $this->errorResponse($user);
            if ($errorResponse !== null) {
                return $errorResponse; // Retourne la réponse d'erreur si des erreurs sont présentes
            } else {
                $userRepository->add($user, true);


                $personne->setUpdatedBy($user);
                $personne->setCreatedBy($user);
                $this->em->persist($personne);
                $this->em->flush();
            }

            $sendMailService->send(
                "depps@leadagro.net",
                $user->getEmail(),
                "Nouvelle inscription",
                "new",
                [
                    "user" => [
                        "nom" => $user->getPersonne()->getNom(),
                        "prenoms" => $user->getPersonne()->getPrenoms()
                    ],
                    "password" => $request->get('password'),
                    "login_url" => "https://mydepps.net/login"
                ]
            );

            $response = $this->responseData($user, 'group_user', ['Content-Type' => 'application/json']);
        } catch (\Throwable $th) {
            $this->setMessage("");
            $response = $this->response('[]');
        }

        return $response;
    }

    #[Route('/membre/create',  methods: ['POST'])]
    /**
     * Permet de créer un(e) user.
     */
    #[OA\Post(
        summary: "Creation user memnbre",
        description: "Creation user memnbre",
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [

                    new OA\Property(property: "password", type: "string"),
                    new OA\Property(property: "nom", type: "string"),
                    new OA\Property(property: "prenoms", type: "string"),
                    new OA\Property(property: "phone", type: "string"),
                    new OA\Property(property: "confirmPassword", type: "string"),
                    new OA\Property(property: "email", type: "string"),

                ],
                type: "object"
            )
        ),
        responses: [
            new OA\Response(response: 401, description: "Invalid credentials")
        ]
    )]
    #[OA\Tag(name: 'user')]

    public function createMembre(Request $request, UserRepository $userRepository): Response
    {

        try {
            $data = json_decode($request->getContent(), true);
            $user = new User();
            $user->setEmail($data['email']);
            $user->setPassword($this->hasher->hashPassword($user,  $data['password']));
            $user->setRoles(['ROLE_MEMBRE']);

            $errorResponse = $data['password'] !== $data['confirmPassword'] ?  $this->errorResponse($user, "Les mots de passe ne sont pas identiques") :  $this->errorResponse($user);
            if ($errorResponse !== null) {
                return $errorResponse; // Retourne la réponse d'erreur si des erreurs sont présentes
            } else {

                $userRepository->add($user, true);
            }

            $response = $this->responseData($user, 'group_user', ['Content-Type' => 'application/json']);
        } catch (\Throwable $th) {
            $this->setMessage("");
            $response = $this->response('[]');
        }

        return $response;
    }
    #[Route('/modifier/passeword', methods: ['POST'])]
    #[OA\Post(
        summary: "modification mot de passe",
        description: "modification mot de passe",
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: "ancien_mot_de_passe", type: "string"),
                    new OA\Property(property: "nouveau_mot_de_passe", type: "string"),
                    new OA\Property(property: "confirmer_mot_de_passe", type: "string"),
                    new OA\Property(property: "username", type: "string"),
                ],
                type: "object"
            )
        ),
        responses: [
            new OA\Response(response: 401, description: "Invalid credentials")
        ]
    )]
    #[OA\Tag(name: 'user')]

    public function ModificationMotPasse(
        Request $request,
        UserRepository $userRepository,
        UserPasswordHasherInterface $passwordHasher
    ) {
        try {
            $data = json_decode($request->getContent(), true);

            if (
                empty($data['username']) ||
                empty($data['ancien_mot_de_passe']) ||
                empty($data['nouveau_mot_de_passe']) ||
                empty($data['confirmer_mot_de_passe'])
            ) {
                return $this->setStatusCode(400)->setMessage("Champs manquants")->response('[]');
            }

            $user = $userRepository->findOneBy(['username' => $data['username']]);

            if (!$user) {
                return $this->setStatusCode(404)->setMessage("Utilisateur non trouvé")->response('[]');
            }

            // Vérifier l'ancien mot de passe
            if (!$passwordHasher->isPasswordValid($user, $data['ancien_mot_de_passe'])) {
                return $this->setStatusCode(401)->setMessage("L'ancien mot de passe est incorrect")->response('[]');
            }

            if ($data['nouveau_mot_de_passe'] !== $data['confirmer_mot_de_passe']) {
                return $this->setStatusCode(400)->setMessage("Les mots de passe ne sont pas identiques")->response('[]');
            }

            // Mise à jour du mot de passe
            $user->setPassword($this->hasher->hashPassword($user, $data['nouveau_mot_de_passe']));
            $userRepository->add($user, true);

            return $this->setStatusCode(200)->setMessage("Mot de passe mis à jour avec succès")->responseData($user, 'group_user');
        } catch (\Throwable $th) {
            return $this->setStatusCode(500)->setMessage("Une erreur est survenue")->response('[]');
        }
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

    #[Route('/admin/update/{id}', methods: ['POST', 'PUT'])]
    #[OA\Post(
        summary: "Modification user admin",
        description: "Permet de créer un user.",
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: "multipart/form-data",
                schema: new OA\Schema(
                    properties: [

                        new OA\Property(property: "nom", type: "string"),
                        new OA\Property(property: "prenoms", type: "string"),
                        new OA\Property(property: "password", type: "string"),
                        new OA\Property(property: "typeUser", type: "string"),



                    ],
                    type: "object"
                )
            )

        ),
        responses: [
            new OA\Response(response: 401, description: "Invalid credentials")
        ]
    )]
    #[OA\Tag(name: 'user')]
    public function update(
        Request $request,
        SendMailService $sendMailService,
        User $user,
        UserRepository $userRepository,
        AdministrateurRepository $administrateurRepository
    ): Response {
        try {
            if (!$user) {
                $this->setMessage("Cette ressource est inexistante");
                $this->setStatusCode(404);
                return $this->response('[]');
            }

            $nom = (string) $request->get('nom', '');
            $prenoms = (string) $request->get('prenoms', '');
            $typeUser = (string) $request->get('typeUser', '');
            $password = (string) $request->get('password', '');
            $email = (string) $request->get('email', '');
            $isActive = $request->get('isActive');

            if ($nom === '' || $prenoms === '' || $typeUser === '') {
                $this->setMessage("Champs obligatoires manquants");
                $this->setStatusCode(400);
                return $this->response('[]');
            }

            // Vérification de l'unicité de l'email si modifié
            if ($email !== '' && $email !== $user->getEmail()) {
                $existingUser = $userRepository->findOneBy(['email' => $email]);
                if ($existingUser !== null && $existingUser->getId() !== $user->getId()) {
                    $this->setMessage("Cet email est déjà utilisé par un autre compte. Veuillez en choisir un autre.");
                    $this->setStatusCode(400);
                    return $this->response('[]');
                }
                $user->setEmail($email);
            }

            $personne = $administrateurRepository->find($user->getPersonne()->getId());
            if (!$personne) {
                $this->setMessage("Aucune personne associée à cet utilisateur");
                $this->setStatusCode(404);
                return $this->response('[]');
            }

            $personne->setNom($nom);
            $personne->setPrenoms($prenoms);
            // $personne->setUpdatedBy($this->getUser());
            $personne->setUpdatedAt(new \DateTimeImmutable());

            $user->setTypeUser($typeUser);
            if ($password !== '') {
                $user->setPassword($this->hasher->hashPassword($user, $password));
            }

            // Mise à jour du statut actif/inactif
            if ($isActive !== null) {
                $isActiveBool = filter_var($isActive, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($isActiveBool !== null) {
                    $user->setIsActive($isActiveBool);
                }
            }

            //$user->setUpdatedBy($this->getUser());
            $user->setUpdatedAt(new \DateTimeImmutable());

            $errorResponse = $this->errorResponse($user);
            if ($errorResponse !== null) {
                return $errorResponse;
            }

            $administrateurRepository->add($personne, true);
            $userRepository->add($user, true);

            if ($password !== '') {
                $sendMailService->send(
                    "depps@leadagro.net",
                    $user->getEmail(),
                    "Modification du mot de passe",
                    "edit",
                    [
                        "user" => [
                            "nom" => $user->getPersonne()->getNom(),
                            "prenoms" => $user->getPersonne()->getPrenoms(),
                            "email" => $user->getEmail(),
                        ],
                        "password" => $password,
                    ]
                );
            }

            $response = $this->responseData([
                "message" => "Utilisateur modifié avec succès",
                "id" => $user->getId(),
                "nom" => $user->getPersonne()->getNom(),
                "prenoms" => $user->getPersonne()->getPrenoms(),
                "email" => $user->getEmail(),
            ], 'group_user', ['Content-Type' => 'application/json']);
        } catch (\Exception $exception) {
            $this->setMessage($exception->getMessage());
            $this->setStatusCode(500);
            $response = $this->response('[]');
        }

        return $response;
    }

    #[Route('/profil/update/{id}', methods: ['PUT', 'POST'])]
    #[OA\Post(
        summary: "Modification user membre",
        description: "Permet de modifier un user MEMBRE.",
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: "multipart/form-data",
                schema: new OA\Schema(
                    properties: [
                        new OA\Property(property: "password", type: "string"),
                        new OA\Property(property: "newPassword", type: "string"),

                        new OA\Property(property: "email", type: "string"),
                        new OA\Property(property: "avatar", type: "string", format: "binary"),
                        new OA\Property(property: "username", type: "string"),

                    ],
                    type: "object"
                )
            )

        ),
        responses: [
            new OA\Response(response: 401, description: "Invalid credentials")
        ]
    )]
    #[OA\Tag(name: 'user')]

    public function updateMembre(Request $request, User $user, UserRepository $userRepository): Response
    {
        try {
            $names = 'document_' . '01';
            $filePrefix  = str_slug($names);
            $filePath = $this->getUploadDir(self::UPLOAD_PATH, true);
            $uploadedFile = $request->files->get('avatar');

            if ($user !== null) {

                $password = $request->get('password');
                $newPassword = $request->get('newPassword');
                /* $userUpdateId = $request->get('userUpdate'); */
               // $userUpdate = $userUpdateId ? $this->userRepository->find($userUpdateId) : null;

                if (!empty($password) && !empty($newPassword)) {
                    if (!$this->hasher->isPasswordValid($user, $password)) {
                        return $this->errorResponse($user, "L'ancien mot de passe ne correspond pas à celui qui existe en base");
                    }
                    $user->setPassword($this->hasher->hashPassword($user, $newPassword));
                }

                // Mise à jour des informations utilisateur
                /* if ($userUpdate) {
                    } */
               $user->setUpdatedBy($this->getUser());
                $user->setUpdatedAt();

                // Gestion de l'upload de l'avatar
                if ($uploadedFile) {
                    if ($fichier = $this->utils->sauvegardeFichier($filePath, $filePrefix, $uploadedFile, self::UPLOAD_PATH, $user->getAvatar())) {
                        $user->setAvatar($fichier);
                    }
                }

                $userRepository->add($user, true);

                // Retour de la réponse
                return $this->responseData($user, 'group_user', ['Content-Type' => 'application/json']);
            } else {
                $this->setMessage("Cette ressource est inexsitante");
                $this->setStatusCode(300);
                $response = $this->response('[]');
            }
        } catch (\Exception $exception) {
            $this->setMessage("Erreur : " . $exception->getMessage());
            $response = $this->response('[]');
        }
        return $response;
    }

    #[Route('/membre/mot/passe/oublie', methods: ['PUT', 'POST'])]
    #[OA\Post(
        summary: "Mot passe oublié",
        description: "Permet de modifier le mot de passe.",
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: "newPassword", type: "string"),
                    new OA\Property(property: "email", type: "string"),
                ],
                type: "object"
            )
        ),
        responses: [
            new OA\Response(response: 401, description: "Invalid credentials")
        ]
    )]
    #[OA\Tag(name: 'user')]

    public function motPasseOublie(Request $request, UserRepository $userRepository): Response
    {
        try {
            $data = json_decode($request->getContent());

            $user = $userRepository->findOneBy(['email' => $data["email"]]);

            if ($user != null) {
                $user->setPassword($this->hasher->hashPassword($user, $data["newPassword"]));
                $userRepository->add($user, true);
                $response = $this->responseData($user, 'group_user', ['Content-Type' => 'application/json']);
            } else {
                $this->setMessage("Cet email n'existe pas");
                $this->setStatusCode(300);
                $response = $this->response('[]');
            }
        } catch (\Throwable $th) {
            $this->setMessage("erreur serveur");
            $response = $this->response('[]');
        }

        return $response;
    }



    #[Route('/delete/{id}',  methods: ['DELETE'])]
    /**
     * permet de supprimer un(e) user.
     */
    #[OA\Response(
        response: 200,
        description: 'permet de supprimer un(e) user',
        content: new OA\JsonContent(
            type: 'array',
            items: new OA\Items(ref: new Model(type: User::class, groups: ['full']))
        )
    )]
    #[OA\Tag(name: 'user')]
    //
    public function delete(Request $request, User $user, UserRepository $userRepository): Response
    {
        try {

            if ($user != null) {

                $user->setDeleteAt(new DateTime());
                $user->setEmail($user->getUserIdentifier() . '.' . $user->getId());
                $userRepository->add($user, true);

                // On retourne la confirmation
                $this->setMessage("Operation effectuées avec success");
                $response = $this->response($user->getId());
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
    #[Route('/delete/user/externe/{id}',  methods: ['DELETE'])]
    /**
     * permet de supprimer un(e) user.
     */
    #[OA\Response(
        response: 200,
        description: 'permet de supprimer un(e) user',
        content: new OA\JsonContent(
            type: 'array',
            items: new OA\Items(ref: new Model(type: User::class, groups: ['full']))
        )
    )]
    #[OA\Tag(name: 'user')]
    //
    public function deleteUserExterne(Request $request, User $user, UserRepository $userRepository): Response
    {
        try {

            if ($user != null) {

                $user->setDeleteAt(new DateTime());
                $user->setEmail($user->getUserIdentifier() . '.' . $user->getId());
                $userRepository->add($user, true);

                // On retourne la confirmation
                $this->setMessage("Operation effectuées avec success");
                $response = $this->response($user->getId());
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
     * Permet de supprimer plusieurs user.
     */
    #[OA\Response(
        response: 200,
        description: 'Returns the rewards of an user',
        content: new OA\JsonContent(
            type: 'array',
            items: new OA\Items(ref: new Model(type: User::class, groups: ['full']))
        )
    )]
    #[OA\Tag(name: 'user')]

    public function deleteAll(Request $request, UserRepository $villeRepository): Response
    {
        try {
            $data = json_decode($request->getContent());

            foreach ($data->ids as $key => $value) {
                $user = $villeRepository->find($value['id']);

                if ($user != null) {
                    $villeRepository->remove($user);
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



    #[Route('/api/reset-password-request', methods: ['POST'])]
    public function requestResetPassword(Request $request, UserRepository $userRepo, ResetPasswordService $resetPasswordService): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $email = $data['email'] ?? '';

        $user = $userRepo->findOneBy(['email' => $email]);

        if (!$user) {
            return $this->json(['message' => 'Utilisateur non trouvé'], 404);
        }

        $resetPasswordService->sendResetPasswordEmail($user);

        return $this->json(['message' => 'Email de réinitialisation envoyé']);
    }



    #[Route('/api/reset-password', methods: ['POST'])]
    public function resetPassword(Request $request, ResetPasswordTokenRepository $tokenRepo, UserPasswordHasherInterface $passwordHasher, EntityManagerInterface $em): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $token = $data['token'] ?? '';
        $newPassword = $data['password'] ?? '';

        $resetToken = $tokenRepo->findOneBy(['token' => $token]);

        if (!$resetToken || $resetToken->isExpired()) {
            return $this->json(['message' => 'Token invalide ou expiré'], 400);
        }

        $user = $resetToken->getUser();
        $user->setPassword($passwordHasher->hashPassword($user, $newPassword));

        $em->remove($resetToken); // On supprime le token après utilisation
        $em->flush();

        return $this->json(['message' => 'Mot de passe mis à jour avec succès']);
    }


    #[Route('/api/create-new-user', methods: ['POST'])]
    #[OA\Post(
        summary: "Creation user admin",
        description: "Génère un token JWT pour les administrateurs.",
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: "multipart/form-data",
                schema: new OA\Schema(
                    properties: [
                        new OA\Property(property: "email", type: "string"),
                        new OA\Property(property: "password", type: "string"),
                        new OA\Property(property: "confirmPassword", type: "string"),
                        new OA\Property(property: "code", type: "string"),
                    ]
                )
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Utilisateur créé avec succès',
                content: new OA\JsonContent(
                    type: 'array',
                    items: new OA\Items(ref: new Model(type: User::class, groups: ['full']))
                )
            )
        ]
    )]
    public function  createNewUser(Request $request, SendMailService $sendMailService, UserRepository $userRepo, UserPasswordHasherInterface $passwordHasher, EntityManagerInterface $em, ProfessionnelRepository $professionnelRepository): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $email = $data['email'] ?? '';
        $password = $data['password'] ?? '';
        $confirmPassword = $data['confirmPassword'] ?? '';

        $professionnel = $professionnelRepository->findOneBy(['code' => $data['code']]);

        if ($professionnel == null) {
            return $this->json(['message' => 'Professionnel non trouvée'], 400);
        }

        if ($password !== $confirmPassword) {
            return $this->json(['message' => 'Les mots de passe ne correspondent pas'], 400);
        }

        $user = new User();
        $user->setEmail($email);
        $user->setPassword($passwordHasher->hashPassword($user, $password));
        $user->setRoles(['ROLE_MEMBRE']);
        $user->setTypeUser("PROFESSIONNEL");
        $user->setPersonne($professionnel);

        $em->persist($user);
        $em->flush();


        $sendMailService->send(
            "depps@leadagro.net",
            $user->getEmail(),
            "Nouvelle inscription",
            "new_professionnel",
            [
                "user" => [
                    "email" => $email,
                    "password" => $password,
                ],
                "login_url" => "https://mydepps.net/login"
            ]
        );



        return $this->json(['message' => 'Utilisateur créé avec succès']);
    }


    #[Route('/api/create-new-user-with-code', methods: ['POST'])]
    #[OA\Post(
        summary: "Creation user admin avec code",
        description: "Création d'un utilisateur avec un code.",
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: "multipart/form-data",
                schema: new OA\Schema(
                    properties: [
                        new OA\Property(property: "code", type: "string"),
                        new OA\Property(property: "email", type: "string"),
                        new OA\Property(property: "password", type: "string"),
                    ]
                )
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Utilisateur créé avec succès',
                content: new OA\JsonContent(
                    type: 'array',
                    items: new OA\Items(ref: new Model(type: User::class, groups: ['full']))
                )
            )
        ]
    )]
    public function createUserWithCode(Request $request, ProfessionnelRepository $professionnelRepository, SendMailService $sendMailService, UserRepository $userRepo, UserPasswordHasherInterface $passwordHasher,)
    {
        $data = json_decode($request->getContent(), true);
        $professionnel = $professionnelRepository->findOneBy(['code' => $data['code']]);

        if ($professionnel == null) {
            return $this->json(['message' => 'Professionnel non trouvée'], 400);
        }

        try {
            $professionnel->setStatus("a_jour");

            $professionnelRepository->add($professionnel, true);

            $user = new User();
            $user->setEmail($data['email']);
            $user->setPayement("payed");
            $user->setPassword($passwordHasher->hashPassword($user, $data['password']));
            $user->setRoles(['ROLE_MEMBRE']);
            $user->setTypeUser("PROFESSIONNEL");
            $user->setPersonne($professionnel);
            $userRepo->add($user, true);

            try {
                $sendMailService->send(
                    "depps@leadagro.net",
                    $user->getEmail(),
                    "Nouvelle inscription",
                    "new_professionnel_code",
                    [
                        "user" => [
                            "email" => $data['email'],
                            "password" => $data['password'],
                        ],
                        "login_url" => "https://mydepps.net/connexion"
                    ]
                );
            } catch (\Exception $mailException) {
                // L'envoi du mail est secondaire : le compte est déjà créé, on ne bloque pas la réponse pour autant.
            }
        } catch (UniqueConstraintViolationException $exception) {
            return $this->json(['message' => 'Cet email est déjà utilisé par un autre compte. Veuillez en choisir un autre.'], 400);
        } catch (\Exception $exception) {
            return $this->json(['message' => 'Une erreur est survenue lors de la création de votre compte. Veuillez réessayer.'], 500);
        }

        return $this->json(['message' => 'Utilisateur créé avec succès']);
    }

    #[Route('/update/location/{id}', methods: ['POST', 'PUT'])]
    #[OA\Post(
        summary: "Mettre à jour la géolocalisation d'une entité",
        description: "Permet d'enregistrer la latitude et la longitude pour une entité (professionnel ou établissement) par son identifiant.",
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: "latitude", type: "string"),
                    new OA\Property(property: "longitude", type: "string"),
                ],
                type: "object"
            )
        ),
        responses: [
            new OA\Response(response: 200, description: "Géolocalisation mise à jour avec succès"),
            new OA\Response(response: 404, description: "Entité non trouvée"),
            new OA\Response(response: 500, description: "Erreur interne du serveur")
        ]
    )]
    #[OA\Tag(name: 'user')]
    public function updateLocation(int $id, Request $request, \App\Repository\EntiteRepository $entiteRepository): Response
    {
        try {
            $entite = $entiteRepository->find($id);
            if (!$entite) {
                $this->setMessage("Entité non trouvée");
                $this->setStatusCode(404);
                return $this->response('[]');
            }

            $data = json_decode($request->getContent(), true);
            $latitude = $data['latitude'] ?? null;
            $longitude = $data['longitude'] ?? null;

            if ($latitude === null || $longitude === null) {
                $this->setMessage("Latitude et Longitude sont requises");
                $this->setStatusCode(400);
                return $this->response('[]');
            }

            $entite->setLatitude($latitude);
            $entite->setLongitude($longitude);
            $entite->setUpdatedAt(new \DateTimeImmutable());

            $this->em->flush();

            return $this->responseData([
                'success' => true,
                'id' => $entite->getId(),
                'latitude' => $entite->getLatitude(),
                'longitude' => $entite->getLongitude()
            ], 'group_pro', ['Content-Type' => 'application/json']);

        } catch (\Exception $exception) {
            $this->setMessage($exception->getMessage());
            $this->setStatusCode(500);
            return $this->response('[]');
        }
    }
}

