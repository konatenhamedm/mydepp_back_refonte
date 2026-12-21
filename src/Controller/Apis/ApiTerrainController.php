<?php

declare(strict_types=1);

namespace App\Controller\Apis;

use App\Controller\Apis\Config\ApiInterface;
use App\Entity\Etablissement;
use App\Entity\EtablissementTerrain;
use App\Entity\Fichier;
use App\Entity\GeolocalisationTerrain;
use App\Entity\PlaqueImmatriculation;
use App\Enum\TypeTerrain;
use App\Repository\GeolocalisationTerrainRepository;
use App\Service\PlaqueGeolocalisation;
use App\Repository\CommuneRepository;
use App\Repository\EtablissementRepository;
use App\Repository\EtablissementTerrainRepository;
use App\Repository\PlaqueImmatriculationRepository;
use Psr\Cache\CacheItemPoolInterface;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Missions terrain des agents DEPPS :
 *  - géolocaliser précisément un établissement déjà en base ;
 *  - enregistrer un établissement inconnu (infos, GPS, photos) dans une table tampon.
 */
#[Route('/api/terrain')]
class ApiTerrainController extends ApiInterface
{
    use \App\Controller\Apis\Config\PagineTrait;

    private const UPLOAD_SUBDIR = 'media_deeps/terrain';
    private const MAX_PHOTO_OCTETS = 8 * 1024 * 1024;
    private const MIMES_PHOTO = ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif'];

    private const TOKEN_VALIDITE = 12 * 3600;
    private const ESSAIS_MAX = 5;
    private const FENETRE_SECONDES = 900;

    private function passphraseConfiguree(): string
    {
        return trim((string) ($_ENV['TERRAIN_PASSPHRASE'] ?? $_SERVER['TERRAIN_PASSPHRASE'] ?? ''));
    }

    private function signer(string $payload): string
    {
        return hash_hmac('sha256', $payload, (string) $this->getParameter('kernel.secret') . '|terrain|' . $this->passphraseConfiguree());
    }

    private function genererToken(string $agent): string
    {
        $exp = (string) (time() + self::TOKEN_VALIDITE);
        $a = rtrim(strtr(base64_encode($agent), '+/', '-_'), '=');

        return $exp . '.' . $a . '.' . $this->signer($exp . '.' . $a);
    }

    /** Accès public protégé par jeton (passe-phrase + nom de l'agent, saisis une seule fois). */
    private function checkAgentAccess(Request $request): ?Response
    {
        $token = (string) $request->headers->get('X-Terrain-Token', '');
        [$exp, $a, $sig] = array_pad(explode('.', $token, 3), 3, '');
        if ($this->passphraseConfiguree() === ''
            || !ctype_digit($exp) || (int) $exp < time()
            || !hash_equals($this->signer($exp . '.' . $a), $sig)) {
            return $this->json(['code' => 401, 'message' => 'Accès expiré ou non autorisé. Saisissez de nouveau la passe-phrase.'], Response::HTTP_UNAUTHORIZED);
        }
        $agent = (string) base64_decode(strtr($a, '-_', '+/'), true);
        if ($agent === '') {
            return $this->json(['code' => 401, 'message' => 'Agent non identifié. Saisissez de nouveau vos informations.'], Response::HTTP_UNAUTHORIZED);
        }
        $request->attributes->set('terrain_agent', $agent);

        return null;
    }

    #[Route('/public/acces', methods: ['POST'])]
    #[OA\Post(summary: 'Vérifie la passe-phrase et délivre un jeton d’accès temporaire (12 h)')]
    #[OA\Tag(name: 'terrain')]
    public function acces(Request $request, CacheItemPoolInterface $cache): Response
    {
        $attendue = $this->passphraseConfiguree();
        if ($attendue === '') {
            return $this->json(['code' => 403, 'message' => 'Cet espace est actuellement fermé.'], Response::HTTP_FORBIDDEN);
        }

        $item = $cache->getItem('terrain_pp_' . hash('sha256', (string) $request->getClientIp()));
        $essais = $item->isHit() ? (int) $item->get() : 0;
        if ($essais >= self::ESSAIS_MAX) {
            return $this->json(['code' => 429, 'message' => 'Trop de tentatives. Réessayez dans 15 minutes.'], Response::HTTP_TOO_MANY_REQUESTS);
        }

        $body = json_decode($request->getContent(), true) ?: [];
        $saisie = trim((string) ($body['passphrase'] ?? ''));
        $agent = mb_substr($this->majuscules($body['agentNom'] ?? ''), 0, 150);
        if ($agent === '') {
            return $this->json(['code' => 422, 'message' => 'Le nom de l’agent est obligatoire.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if (!hash_equals(mb_strtolower($attendue), mb_strtolower($saisie))) {
            $item->set($essais + 1);
            $item->expiresAfter(self::FENETRE_SECONDES);
            $cache->save($item);

            return $this->json(['code' => 403, 'message' => 'Passe-phrase incorrecte.'], Response::HTTP_FORBIDDEN);
        }

        $cache->deleteItem($item->getKey());

        return $this->json(['code' => 200, 'data' => ['token' => $this->genererToken($agent), 'agentNom' => $agent, 'expiresIn' => self::TOKEN_VALIDITE]]);
    }

    /** Types de mission proposés à l'agent. */
    #[Route('/public/types', methods: ['GET'])]
    #[OA\Tag(name: 'terrain')]
    public function types(): Response
    {
        return $this->json(['code' => 200, 'data' => TypeTerrain::liste()]);
    }

    /**
     * @param array<string, bool> $champs nom du champ => obligatoire ?
     * @return array<string, UploadedFile>|Response
     */
    private function lirePhotos(Request $request, array $champs): array|Response
    {
        $fichiers = [];
        foreach ($champs as $champ => $obligatoire) {
            $file = $request->files->get($champ);
            if (!$file instanceof UploadedFile) {
                if ($obligatoire) {
                    return $this->json(['code' => 422, 'message' => 'La photo de la façade est obligatoire.'], Response::HTTP_UNPROCESSABLE_ENTITY);
                }
                continue;
            }
            if (!$file->isValid() || $file->getSize() > self::MAX_PHOTO_OCTETS || !\in_array($file->getMimeType(), self::MIMES_PHOTO, true)) {
                return $this->json(['code' => 422, 'message' => sprintf('Photo invalide (%s) : image de 8 Mo maximum attendue.', $champ)], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $fichiers[$champ] = $file;
        }

        return $fichiers;
    }

    /** @param array<string, UploadedFile> $fichiers */
    private function enregistrerPhotos(object $cible, array $fichiers): void
    {
        $dossier = $this->getUploadDir(self::UPLOAD_SUBDIR, true);
        foreach ($fichiers as $champ => $file) {
            $ancien = $cible->{'get' . ucfirst($champ)}();
            $fichier = $this->utils->sauvegardeFichier($dossier, 'terrain_' . uniqid(), $file, self::UPLOAD_SUBDIR, $ancien);
            if ($fichier) {
                $cible->{'set' . ucfirst($champ)}($fichier);
            }
        }
    }

    private function checkAdminAccess(): ?Response
    {
        $user = $this->getUser();
        if (!$user || ($user->getTypeUser() !== 'ADMINISTRATEUR' && !\in_array('ROLE_ADMIN', $user->getRoles(), true) && !\in_array('ROLE_SUPER_ADMIN', $user->getRoles(), true))) {
            return $this->json(['code' => 403, 'message' => 'Action réservée à l’administrateur.'], Response::HTTP_FORBIDDEN);
        }

        return null;
    }

    /**
     * @return array{0: float, 1: float}|string  [lat, lng] ou message d'erreur
     */
    private function lireCoordonnees(mixed $lat, mixed $lng): array|string
    {
        if (!is_numeric($lat) || !is_numeric($lng)) {
            return 'Latitude et longitude numériques attendues.';
        }
        $lat = (float) $lat;
        $lng = (float) $lng;
        if ($lat < 3.5 || $lat > 11.5 || $lng < -9.5 || $lng > -1.5) {
            return 'Position hors de la Côte d’Ivoire.';
        }

        return [round($lat, 6), round($lng, 6)];
    }

    /**
     * Type de mission terrain envoyé par l'agent (multipart ou JSON).
     *
     * @return string|Response|null code validé, erreur 422, ou null si absent et facultatif
     */
    private function lireTypeTerrain(Request $request, bool $obligatoire): string|Response|null
    {
        $valeur = $request->request->get('typeTerrain');
        if ($valeur === null) {
            $body = json_decode($request->getContent(), true);
            $valeur = \is_array($body) ? ($body['typeTerrain'] ?? null) : null;
        }
        $valeur = strtoupper(trim((string) ($valeur ?? '')));
        if ($valeur === '') {
            return $obligatoire
                ? $this->json(['code' => 422, 'message' => 'Choisissez le type de mission (IGS, contrôle ou conformité).'], Response::HTTP_UNPROCESSABLE_ENTITY)
                : null;
        }
        $type = TypeTerrain::tryFrom($valeur);
        if ($type === null) {
            return $this->json(['code' => 422, 'message' => 'Type de mission inconnu.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if (!$type->concerneEtablissements()) {
            return $this->json(['code' => 422, 'message' => 'La pose de plaque se géolocalise depuis la plaque, pas depuis un établissement.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $valeur;
    }

    private function libelleTypeTerrain(?string $code): ?string
    {
        return $code !== null ? TypeTerrain::tryFrom($code)?->libelle() : null;
    }

    private function urlFichier(?Fichier $f): ?string
    {
        if (!$f || !$f->getAlt()) {
            return null;
        }

        return '/uploads/' . ltrim((string) $f->getPath(), '/') . '/' . $f->getAlt();
    }

    private function serializeTerrain(EtablissementTerrain $t): array
    {
        return [
            'id' => $t->getId(),
            'nom' => $t->getNom(),
            'adresse' => $t->getAdresse(),
            'commune' => $t->getCommune(),
            'quartier' => $t->getQuartier(),
            'whatsapp' => $t->getWhatsapp(),
            'latitude' => $t->getLatitude() !== null ? (float) $t->getLatitude() : null,
            'longitude' => $t->getLongitude() !== null ? (float) $t->getLongitude() : null,
            'precisionMetres' => $t->getPrecisionMetres(),
            'typeTerrain' => $t->getTypeTerrain(),
            'typeTerrainLibelle' => $this->libelleTypeTerrain($t->getTypeTerrain()),
            'photoFacade' => $this->urlFichier($t->getPhotoFacade()),
            'photoInterieur1' => $this->urlFichier($t->getPhotoInterieur1()),
            'photoInterieur2' => $this->urlFichier($t->getPhotoInterieur2()),
            'statut' => $t->getStatut(),
            'commentaire' => $t->getCommentaire(),
            'etablissementIntegreId' => $t->getEtablissementIntegre()?->getId(),
            'createdAt' => $t->getCreatedAt()?->format(\DateTimeInterface::ATOM),
            'agentNom' => $t->getAgentNom(),
        ];
    }

    private function serializeEtablissement(Etablissement $e): array
    {
        $aPosition = is_numeric($e->getLatitude()) && is_numeric($e->getLongitude());

        return [
            'id' => $e->getId(),
            'code' => $e->getCode(),
            'denomination' => $e->getDenomination(),
            'adresse' => $e->getAdresse(),
            'commune' => $e->getCommune(),
            'quartier' => $e->getQuartier(),
            'villeVillage' => $e->getVilleVillage(),
            'latitude' => $aPosition ? (float) $e->getLatitude() : null,
            'longitude' => $aPosition ? (float) $e->getLongitude() : null,
            'precisionGeolocalisation' => $e->getPrecisionGeolocalisation(),
            'geolocaliseSurTerrain' => $e->getPrecisionGeolocalisation() === 'gps_terrain',
        ];
    }

    #[Route('/public/communes', methods: ['GET'])]
    #[OA\Tag(name: 'terrain')]
    public function communes(Request $request, CommuneRepository $repository): Response
    {
        if ($denied = $this->checkAgentAccess($request)) {
            return $denied;
        }

        $data = [];
        foreach ($repository->findBy([], ['libelle' => 'ASC']) as $c) {
            $data[] = ['id' => $c->getId(), 'libelle' => mb_strtoupper((string) $c->getLibelle()), 'ville' => $c->getVille()?->getLibelle()];
        }

        return $this->json(['code' => 200, 'data' => $data]);
    }

    #[Route('/communes', methods: ['GET'])]
    #[OA\Tag(name: 'terrain')]
    public function communesAdmin(CommuneRepository $repository): Response
    {
        if ($denied = $this->checkAdminAccess()) {
            return $denied;
        }
        $data = [];
        foreach ($repository->findBy([], ['libelle' => 'ASC']) as $c) {
            $data[] = ['id' => $c->getId(), 'libelle' => mb_strtoupper((string) $c->getLibelle()), 'ville' => $c->getVille()?->getLibelle()];
        }

        return $this->json(['code' => 200, 'data' => $data]);
    }

    #[Route('/public/etablissements/recherche', methods: ['GET'])]
    #[OA\Tag(name: 'terrain')]
    public function rechercher(Request $request, EtablissementRepository $repository): Response
    {
        if ($denied = $this->checkAgentAccess($request)) {
            return $denied;
        }

        $q = trim((string) $request->query->get('q', ''));
        if (mb_strlen($q) < 2) {
            return $this->json(['code' => 200, 'data' => []]);
        }

        $qb = $repository->createQueryBuilder('e')
            ->where('e.denomination LIKE :q OR e.code LIKE :q OR e.commune LIKE :q OR e.quartier LIKE :q OR e.numeroDossier LIKE :q')
            ->setParameter('q', '%' . addcslashes($q, '%_\\') . '%')
            ->orderBy('e.denomination', 'ASC')
            ->setMaxResults(20);

        return $this->json([
            'code' => 200,
            'data' => array_map(fn (Etablissement $e) => $this->serializeEtablissement($e), $qb->getQuery()->getResult()),
        ]);
    }

    #[Route('/public/etablissements/{id}/geolocaliser', methods: ['POST', 'PUT'], requirements: ['id' => '\d+'])]
    #[OA\Tag(name: 'terrain')]
    public function geolocaliser(int $id, Request $request, EtablissementRepository $repository, GeolocalisationTerrainRepository $journalRepository): Response
    {
        if ($denied = $this->checkAgentAccess($request)) {
            return $denied;
        }

        $etab = $repository->find($id);
        if (!$etab) {
            return $this->json(['code' => 404, 'message' => 'Établissement introuvable.'], Response::HTTP_NOT_FOUND);
        }

        $typeTerrain = $this->lireTypeTerrain($request, true);
        if ($typeTerrain instanceof Response) {
            return $typeTerrain;
        }
        $coords = $this->lireCoordonnees($request->request->get('latitude'), $request->request->get('longitude'));
        if (\is_string($coords)) {
            return $this->json(['code' => 422, 'message' => $coords], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $fichiers = $this->lirePhotos($request, ['photoFacade' => false, 'photoInterieur1' => false, 'photoInterieur2' => false]);
        if ($fichiers instanceof Response) {
            return $fichiers;
        }

        $etab->setLatitude((string) $coords[0]);
        $etab->setLongitude((string) $coords[1]);
        $etab->setPrecisionGeolocalisation('gps_terrain');
        $etab->setUpdatedAt();
        $repository->add($etab, true);

        $journal = (new GeolocalisationTerrain())
            ->setEtablissement($etab)
            ->setTypeTerrain($typeTerrain)
            ->setAgentNom((string) $request->attributes->get('terrain_agent'))
            ->setLatitude((string) $coords[0])
            ->setLongitude((string) $coords[1])
            ->setPrecisionMetres(is_numeric($request->request->get('precisionMetres')) ? (float) $request->request->get('precisionMetres') : null);
        $this->enregistrerPhotos($journal, $fichiers);
        $journalRepository->add($journal, true);

        return $this->json([
            'code' => 200,
            'message' => 'Position enregistrée.',
            'data' => $this->serializeEtablissement($etab),
        ]);
    }

    #[Route('/public/etablissements-inconnus/create', methods: ['POST'])]
    #[OA\Post(
        summary: 'Enregistrement terrain d’un établissement absent de la base',
        description: 'Multipart : nom, adresse, commune?, quartier?, whatsapp?, latitude, longitude, precisionMetres?, photoFacade, photoInterieur1, photoInterieur2.',
    )]
    #[OA\Tag(name: 'terrain')]
    public function creerInconnu(Request $request, EtablissementTerrainRepository $repository, CommuneRepository $communeRepository): Response
    {
        if ($denied = $this->checkAgentAccess($request)) {
            return $denied;
        }

        $nom = $this->majuscules($request->request->get('nom'));
        $adresse = $this->majuscules($request->request->get('adresse'));
        $agentNom = (string) $request->attributes->get('terrain_agent', '');
        $whatsapp = trim((string) $request->request->get('whatsapp', ''));
        $typeTerrain = $this->lireTypeTerrain($request, true);
        if ($typeTerrain instanceof Response) {
            return $typeTerrain;
        }
        if ($agentNom === '' || $nom === '' || $adresse === '' || $whatsapp === '') {
            return $this->json(['code' => 422, 'message' => 'Le nom de l’agent, le nom de l’établissement, l’adresse et le numéro WhatsApp sont obligatoires.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $commune = $this->majuscules($request->request->get('commune'));
        if ($commune === '') {
            return $this->json(['code' => 422, 'message' => 'La commune est obligatoire.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $communeBase = $communeRepository->createQueryBuilder('c')
            ->where('UPPER(c.libelle) = :l')->setParameter('l', $commune)
            ->setMaxResults(1)->getQuery()->getOneOrNullResult();
        if (!$communeBase) {
            return $this->json(['code' => 422, 'message' => 'Commune inconnue : choisissez-la dans la liste.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if (!preg_match('/^\+?[0-9 .\-]{8,20}$/', $whatsapp)) {
            return $this->json(['code' => 422, 'message' => 'Numéro WhatsApp invalide.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $coords = $this->lireCoordonnees($request->request->get('latitude'), $request->request->get('longitude'));
        if (\is_string($coords)) {
            return $this->json(['code' => 422, 'message' => $coords], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $fichiers = $this->lirePhotos($request, ['photoFacade' => true, 'photoInterieur1' => false, 'photoInterieur2' => false]);
        if ($fichiers instanceof Response) {
            return $fichiers;
        }

        $terrain = (new EtablissementTerrain())
            ->setNom(mb_substr($nom, 0, 255))
            ->setAdresse(mb_substr($adresse, 0, 500))
            ->setCommune(mb_substr($commune, 0, 100))
            ->setQuartier($this->texteOuNull($this->majuscules($request->request->get('quartier')), 100))
            ->setWhatsapp(mb_substr($whatsapp, 0, 50))
            ->setLatitude((string) $coords[0])
            ->setLongitude((string) $coords[1])
            ->setPrecisionMetres(is_numeric($request->request->get('precisionMetres')) ? (float) $request->request->get('precisionMetres') : null)
            ->setTypeTerrain($typeTerrain)
            ->setAgentNom(mb_substr($agentNom, 0, 150))
            ->setCommentaire($this->texteOuNull($this->majuscules($request->request->get('commentaire')), 2000));

        $this->enregistrerPhotos($terrain, $fichiers);

        $repository->add($terrain, true);

        return $this->json([
            'code' => 200,
            'message' => 'Établissement enregistré. Il sera examiné par la DEPPS.',
            'data' => $this->serializeTerrain($terrain),
        ]);
    }

    private function majuscules(mixed $v): string
    {
        return mb_strtoupper(trim((string) ($v ?? '')));
    }

    private function texteOuNull(mixed $v, int $max): ?string
    {
        $v = trim((string) ($v ?? ''));

        return $v === '' ? null : mb_substr($v, 0, $max);
    }

    #[Route('/etablissements-inconnus', methods: ['GET'])]
    #[OA\Tag(name: 'terrain')]
    public function listerInconnus(Request $request, EtablissementTerrainRepository $repository): Response
    {
        if ($denied = $this->checkAdminAccess()) {
            return $denied;
        }

        $statut = trim((string) $request->query->get('statut', ''));
        $type = strtoupper(trim((string) $request->query->get('typeTerrain', '')));

        // Recherche, filtres et pagination en SQL
        [$items, $pagination] = $this->paginerRequete(
            $repository->queryByStatut($statut !== '' ? $statut : null, $type !== '' ? $type : null, $this->termeRecherche($request)),
            $request,
            't'
        );

        return $this->json(array_filter([
            'code' => 200,
            'data' => array_map(fn (EtablissementTerrain $t) => $this->serializeTerrain($t), $items),
            'pagination' => $pagination,
        ], static fn ($v) => $v !== null));
    }

    /** Compteurs des onglets de la page Mission terrain (sans charger les listes). */
    #[Route('/compteurs', methods: ['GET'])]
    #[OA\Tag(name: 'terrain')]
    public function compteurs(EtablissementTerrainRepository $repository, EtablissementRepository $etablissementRepository, PlaqueImmatriculationRepository $plaqueRepository): Response
    {
        if ($denied = $this->checkAdminAccess()) {
            return $denied;
        }

        $compte = static fn (\Doctrine\ORM\QueryBuilder $qb, string $a): int => (int) $qb->select('COUNT(' . $a . '.id)')->resetDQLPart('orderBy')->getQuery()->getSingleScalarResult();

        return $this->json(['code' => 200, 'data' => [
            'releves' => $compte($repository->queryByStatut(), 't'),
            'geoloc' => $compte($etablissementRepository->createQueryBuilder('e')->where('e.precisionGeolocalisation = :p')->setParameter('p', 'gps_terrain'), 'e'),
            'plaques' => $compte($plaqueRepository->queryAvecPose(), 'p'),
        ]]);
    }

    /** Plaques dont la pose a été géolocalisée : liste paginée (recherche en SQL). */
    #[Route('/plaques-posees', methods: ['GET'])]
    #[OA\Tag(name: 'terrain')]
    public function listerPlaquesPosees(Request $request, PlaqueImmatriculationRepository $repository): Response
    {
        if ($denied = $this->checkAdminAccess()) {
            return $denied;
        }

        [$items, $pagination] = $this->paginerRequete($repository->queryAvecPose($this->termeRecherche($request)), $request, 'p');

        return $this->json(array_filter([
            'code' => 200,
            'data' => array_map(fn (PlaqueImmatriculation $p) => [
                'id' => $p->getId(),
                'source' => 'plaque',
                'nom' => $p->getDenomination(),
                'code' => $p->getImmatriculation(),
                'adresse' => $p->getLocalisation(),
                'latitude' => $p->getPoseLatitude(),
                'longitude' => $p->getPoseLongitude(),
                'agentNom' => $p->getPoseAgentNom(),
                'date' => $p->getPoseDate()?->format(\DateTimeInterface::ATOM),
                'telephone' => $p->getTelephoneEtablissement(),
            ], $items),
            'pagination' => $pagination,
        ], static fn ($v) => $v !== null));
    }

    #[Route('/etablissements-inconnus/{id}/statut', methods: ['PUT', 'POST'], requirements: ['id' => '\d+'])]
    #[OA\Tag(name: 'terrain')]
    public function changerStatut(int $id, Request $request, EtablissementTerrainRepository $repository): Response
    {
        if ($denied = $this->checkAdminAccess()) {
            return $denied;
        }

        $terrain = $repository->find($id);
        if (!$terrain) {
            return $this->json(['code' => 404, 'message' => 'Relevé introuvable.'], Response::HTTP_NOT_FOUND);
        }

        $body = json_decode($request->getContent(), true) ?: [];
        $statut = (string) ($body['statut'] ?? '');
        if (!\in_array($statut, [EtablissementTerrain::STATUT_EN_ATTENTE, EtablissementTerrain::STATUT_INTEGRE, EtablissementTerrain::STATUT_REJETE], true)) {
            return $this->json(['code' => 422, 'message' => 'Statut invalide.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $terrain->setStatut($statut);
        if (isset($body['commentaire'])) {
            $terrain->setCommentaire($this->texteOuNull($body['commentaire'], 2000));
        }
        $terrain->setUpdatedBy($this->getUser());
        $terrain->setUpdatedAt();
        $repository->add($terrain, true);

        return $this->json(['code' => 200, 'data' => $this->serializeTerrain($terrain)]);
    }

    /** Établissements officiels dont la position a été relevée sur le terrain (à contrôler / réinitialiser). */
    #[Route('/geolocalisations', methods: ['GET'])]
    #[OA\Tag(name: 'terrain')]
    public function listerGeolocalisations(Request $request, EtablissementRepository $repository, GeolocalisationTerrainRepository $journalRepository): Response
    {
        if ($denied = $this->checkAdminAccess()) {
            return $denied;
        }

        $qb = $repository->createQueryBuilder('e')
            ->where('e.precisionGeolocalisation = :p')
            ->setParameter('p', 'gps_terrain')
            ->orderBy('e.updatedAt', 'DESC');

        if ($q = $this->termeRecherche($request)) {
            $qb->andWhere('e.denomination LIKE :q OR e.code LIKE :q OR e.commune LIKE :q OR e.quartier LIKE :q
                OR e.id IN (SELECT IDENTITY(ga.etablissement) FROM App\Entity\GeolocalisationTerrain ga WHERE ga.agentNom LIKE :q)')
                ->setParameter('q', $q);
        }
        // Type de mission = celui du dernier relevé de l'établissement
        $type = strtoupper(trim((string) $request->query->get('typeTerrain', '')));
        if ($type !== '') {
            $qb->andWhere('e.id IN (SELECT IDENTITY(gt.etablissement) FROM App\Entity\GeolocalisationTerrain gt
                WHERE ' . ($type === 'NON_RENSEIGNE' ? 'gt.typeTerrain IS NULL' : 'gt.typeTerrain = :type') . '
                AND gt.id = (SELECT MAX(gm.id) FROM App\Entity\GeolocalisationTerrain gm WHERE gm.etablissement = gt.etablissement))');
            if ($type !== 'NON_RENSEIGNE') {
                $qb->setParameter('type', $type);
            }
        }

        if ($request->query->get('with_pagination') !== 'true') {
            $qb->setMaxResults(500);
        }
        [$etabs, $pagination] = $this->paginerRequete($qb, $request, 'e');

        $derniers = $journalRepository->derniersParEtablissement(array_map(fn (Etablissement $e) => (int) $e->getId(), $etabs));

        return $this->json(array_filter([
            'code' => 200,
            'data' => array_map(function (Etablissement $e) use ($derniers) {
                $g = $derniers[$e->getId()] ?? null;

                return $this->serializeEtablissement($e) + [
                    'updatedAt' => $e->getUpdatedAt()?->format(\DateTimeInterface::ATOM),
                    'agentNom' => $g?->getAgentNom(),
                    'typeTerrain' => $g?->getTypeTerrain(),
                    'typeTerrainLibelle' => $this->libelleTypeTerrain($g?->getTypeTerrain()),
                    'precisionMetres' => $g?->getPrecisionMetres(),
                    'photoFacade' => $this->urlFichier($g?->getPhotoFacade()),
                    'photoInterieur1' => $this->urlFichier($g?->getPhotoInterieur1()),
                    'photoInterieur2' => $this->urlFichier($g?->getPhotoInterieur2()),
                ];
            }, $etabs),
            'pagination' => $pagination,
        ], static fn ($v) => $v !== null));
    }

    /** Efface la position relevée sur le terrain et rétablit l'estimation automatique. */
    #[Route('/geolocalisations/{id}/reinitialiser', methods: ['POST', 'PUT'], requirements: ['id' => '\d+'])]
    #[OA\Tag(name: 'terrain')]
    public function reinitialiserGeolocalisation(int $id, EtablissementRepository $repository): Response
    {
        if ($denied = $this->checkAdminAccess()) {
            return $denied;
        }

        $etab = $repository->find($id);
        if (!$etab) {
            return $this->json(['code' => 404, 'message' => 'Établissement introuvable.'], Response::HTTP_NOT_FOUND);
        }

        $geo = PlaqueGeolocalisation::estimerAvecContexte(
            $etab->getAdresse(),
            $etab->getImmatriculation(),
            $etab->getDistrict()?->getLibelle(),
            $etab->getRegion()?->getLibelle(),
            ($etab->getNumeroDossier() ?? '') . '|' . ($etab->getDenomination() ?? '')
        );
        $etab->setLatitude($geo !== null ? (string) $geo['latitude'] : null);
        $etab->setLongitude($geo !== null ? (string) $geo['longitude'] : null);
        $etab->setLieuGeolocalisation($geo['lieu'] ?? null);
        $etab->setPrecisionGeolocalisation($geo['precision'] ?? null);
        $etab->setUpdatedBy($this->getUser());
        $etab->setUpdatedAt();
        $repository->add($etab, true);

        return $this->json(['code' => 200, 'message' => 'Géolocalisation réinitialisée.', 'data' => $this->serializeEtablissement($etab)]);
    }

    /** Modification d'un relevé « nouvel établissement » (administrateur). */
    #[Route('/etablissements-inconnus/{id}/modifier', methods: ['POST', 'PUT'], requirements: ['id' => '\d+'])]
    #[OA\Tag(name: 'terrain')]
    public function modifierInconnu(int $id, Request $request, EtablissementTerrainRepository $repository, CommuneRepository $communeRepository): Response
    {
        if ($denied = $this->checkAdminAccess()) {
            return $denied;
        }
        $terrain = $repository->find($id);
        if (!$terrain) {
            return $this->json(['code' => 404, 'message' => 'Relevé introuvable.'], Response::HTTP_NOT_FOUND);
        }

        $nom = $this->majuscules($request->request->get('nom'));
        $adresse = $this->majuscules($request->request->get('adresse'));
        $agentNom = $this->majuscules($request->request->get('agentNom'));
        $whatsapp = trim((string) $request->request->get('whatsapp', ''));
        $commune = $this->majuscules($request->request->get('commune'));
        if ($nom === '' || $adresse === '' || $agentNom === '' || $whatsapp === '' || $commune === '') {
            return $this->json(['code' => 422, 'message' => 'Agent, établissement, commune, adresse et WhatsApp sont obligatoires.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $typeTerrain = $this->lireTypeTerrain($request, false);
        if ($typeTerrain instanceof Response) {
            return $typeTerrain;
        }
        if (!preg_match('/^\+?[0-9 .\-]{8,20}$/', $whatsapp)) {
            return $this->json(['code' => 422, 'message' => 'Numéro WhatsApp invalide.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $communeBase = $communeRepository->createQueryBuilder('c')
            ->where('UPPER(c.libelle) = :l')->setParameter('l', $commune)
            ->setMaxResults(1)->getQuery()->getOneOrNullResult();
        if (!$communeBase) {
            return $this->json(['code' => 422, 'message' => 'Commune inconnue : choisissez-la dans la liste.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $coords = $this->lireCoordonnees($request->request->get('latitude'), $request->request->get('longitude'));
        if (\is_string($coords)) {
            return $this->json(['code' => 422, 'message' => $coords], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $fichiers = $this->lirePhotos($request, ['photoFacade' => false, 'photoInterieur1' => false, 'photoInterieur2' => false]);
        if ($fichiers instanceof Response) {
            return $fichiers;
        }

        $terrain->setNom(mb_substr($nom, 0, 255))
            ->setAdresse(mb_substr($adresse, 0, 500))
            ->setAgentNom(mb_substr($agentNom, 0, 150))
            ->setCommune(mb_substr($commune, 0, 100))
            ->setQuartier($this->texteOuNull($this->majuscules($request->request->get('quartier')), 100))
            ->setWhatsapp(mb_substr($whatsapp, 0, 50))
            ->setLatitude((string) $coords[0])
            ->setLongitude((string) $coords[1])
            ->setCommentaire($this->texteOuNull($this->majuscules($request->request->get('commentaire')), 2000));
        if ($typeTerrain !== null) {
            $terrain->setTypeTerrain($typeTerrain);
        }
        $this->enregistrerPhotos($terrain, $fichiers);
        $terrain->setUpdatedBy($this->getUser());
        $terrain->setUpdatedAt();
        $repository->add($terrain, true);

        return $this->json(['code' => 200, 'message' => 'Relevé modifié.', 'data' => $this->serializeTerrain($terrain)]);
    }

    /** Modification d'une géolocalisation terrain d'un établissement existant (administrateur). */
    #[Route('/geolocalisations/{id}/modifier', methods: ['POST', 'PUT'], requirements: ['id' => '\d+'])]
    #[OA\Tag(name: 'terrain')]
    public function modifierGeolocalisation(int $id, Request $request, EtablissementRepository $repository, GeolocalisationTerrainRepository $journalRepository): Response
    {
        if ($denied = $this->checkAdminAccess()) {
            return $denied;
        }
        $etab = $repository->find($id);
        if (!$etab) {
            return $this->json(['code' => 404, 'message' => 'Établissement introuvable.'], Response::HTTP_NOT_FOUND);
        }
        $agentNom = $this->majuscules($request->request->get('agentNom'));
        if ($agentNom === '') {
            return $this->json(['code' => 422, 'message' => 'Le nom de l’agent est obligatoire.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $typeTerrain = $this->lireTypeTerrain($request, false);
        if ($typeTerrain instanceof Response) {
            return $typeTerrain;
        }
        $coords = $this->lireCoordonnees($request->request->get('latitude'), $request->request->get('longitude'));
        if (\is_string($coords)) {
            return $this->json(['code' => 422, 'message' => $coords], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $fichiers = $this->lirePhotos($request, ['photoFacade' => false, 'photoInterieur1' => false, 'photoInterieur2' => false]);
        if ($fichiers instanceof Response) {
            return $fichiers;
        }

        $etab->setLatitude((string) $coords[0]);
        $etab->setLongitude((string) $coords[1]);
        $etab->setPrecisionGeolocalisation('gps_terrain');
        $etab->setUpdatedBy($this->getUser());
        $etab->setUpdatedAt();
        $repository->add($etab, true);

        $journal = $journalRepository->derniersParEtablissement([$id])[$id] ?? (new GeolocalisationTerrain())->setEtablissement($etab);
        $journal->setAgentNom(mb_substr($agentNom, 0, 150))
            ->setLatitude((string) $coords[0])
            ->setLongitude((string) $coords[1]);
        if ($typeTerrain !== null) {
            $journal->setTypeTerrain($typeTerrain);
        }
        $this->enregistrerPhotos($journal, $fichiers);
        $journalRepository->add($journal, true);

        return $this->json(['code' => 200, 'message' => 'Géolocalisation modifiée.', 'data' => $this->serializeEtablissement($etab)]);
    }

    /* ───────────── Mission « géolocalisation de pose de plaque d'immatriculation » ───────────── */

    private function serializePlaque(PlaqueImmatriculation $p): array
    {
        return [
            'id' => $p->getId(),
            'denomination' => $p->getDenomination(),
            'nature' => $p->getNature(),
            'immatriculation' => $p->getImmatriculation(),
            'numeroDossier' => $p->getNumeroDossier(),
            'localisation' => $p->getLocalisation(),
            'telephoneEtablissement' => $p->getTelephoneEtablissement(),
            'pose' => $p->estPoseGeolocalisee() ? [
                'latitude' => $p->getPoseLatitude(),
                'longitude' => $p->getPoseLongitude(),
                'precisionMetres' => $p->getPosePrecisionMetres(),
                'agentNom' => $p->getPoseAgentNom(),
                'date' => $p->getPoseDate()?->format(\DateTimeInterface::ATOM),
            ] : null,
        ];
    }

    /** Téléphone de l'établissement : 8 à 15 chiffres, « + » initial accepté ; espaces, points et tirets retirés. */
    private function lireTelephone(mixed $valeur): ?string
    {
        $tel = preg_replace('/[\s.\-()\/]+/', '', trim((string) ($valeur ?? '')));

        return preg_match('/^\+?\d{8,15}$/', (string) $tel) ? $tel : null;
    }

    #[Route('/public/plaques/recherche', methods: ['GET'])]
    #[OA\Get(summary: 'Recherche d’une plaque d’immatriculation (nom, immatriculation, dossier, localisation)')]
    #[OA\Tag(name: 'terrain')]
    public function rechercherPlaques(Request $request, PlaqueImmatriculationRepository $repository): Response
    {
        if ($denied = $this->checkAgentAccess($request)) {
            return $denied;
        }

        $q = trim((string) $request->query->get('q', ''));
        if (mb_strlen($q) < 2) {
            return $this->json(['code' => 200, 'data' => []]);
        }

        $plaques = $repository->createQueryBuilder('p')
            ->where('p.denomination LIKE :q OR p.immatriculation LIKE :q OR p.numeroDossier LIKE :q OR p.localisation LIKE :q')
            ->setParameter('q', '%' . addcslashes($q, '%_\\') . '%')
            ->orderBy('p.denomination', 'ASC')
            ->setMaxResults(20)
            ->getQuery()->getResult();

        return $this->json(['code' => 200, 'data' => array_map(fn (PlaqueImmatriculation $p) => $this->serializePlaque($p), $plaques)]);
    }

    /** L'agent enregistre la position GPS de la plaque posée et le téléphone de l'établissement (JSON). */
    #[Route('/public/plaques/{id}/pose', methods: ['POST', 'PUT'], requirements: ['id' => '\d+'])]
    #[OA\Post(summary: 'Géolocalisation de la pose d’une plaque d’immatriculation')]
    #[OA\Tag(name: 'terrain')]
    public function geolocaliserPosePlaque(int $id, Request $request, PlaqueImmatriculationRepository $repository): Response
    {
        if ($denied = $this->checkAgentAccess($request)) {
            return $denied;
        }
        $plaque = $repository->find($id);
        if (!$plaque) {
            return $this->json(['code' => 404, 'message' => 'Plaque introuvable.'], Response::HTTP_NOT_FOUND);
        }

        $body = json_decode($request->getContent(), true);
        $body = \is_array($body) ? $body : $request->request->all();
        $telephone = $this->lireTelephone($body['telephone'] ?? null);
        if ($telephone === null) {
            return $this->json(['code' => 422, 'message' => 'Numéro de téléphone de l’établissement invalide (8 à 15 chiffres).'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $coords = $this->lireCoordonnees($body['latitude'] ?? null, $body['longitude'] ?? null);
        if (\is_string($coords)) {
            return $this->json(['code' => 422, 'message' => $coords], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $precision = $body['precisionMetres'] ?? null;

        $plaque->setPose(
            $coords[0],
            $coords[1],
            is_numeric($precision) ? round((float) $precision, 1) : null,
            mb_substr((string) $request->attributes->get('terrain_agent'), 0, 150),
            new \DateTimeImmutable(),
        );
        $plaque->setTelephoneEtablissement($telephone);
        $repository->enregistrerPose($plaque);

        return $this->json(['code' => 200, 'message' => 'Position de la plaque enregistrée.', 'data' => $this->serializePlaque($plaque)]);
    }

    /**
     * Carte des missions terrain (administrateur) : établissements existants géolocalisés
     * (dernier relevé par établissement et par type de mission) et nouveaux établissements relevés.
     * et plaques d'immatriculation dont la pose a été géolocalisée.
     * Filtre facultatif : ?typeTerrain=IGS|MISSION_TERRAIN_CONTROLE|MISSION_TERRAIN_CONFORMITE|GEOLOCALISATION_POSE_PLAQUE|NON_RENSEIGNE
     */
    #[Route('/carte', methods: ['GET'])]
    #[OA\Tag(name: 'terrain')]
    public function carte(Request $request, GeolocalisationTerrainRepository $journalRepository, EtablissementTerrainRepository $terrainRepository, PlaqueImmatriculationRepository $plaqueRepository): Response
    {
        if ($denied = $this->checkAdminAccess()) {
            return $denied;
        }

        $filtre = strtoupper(trim((string) $request->query->get('typeTerrain', '')));
        $garder = static fn (?string $type): bool => $filtre === ''
            || ($filtre === 'NON_RENSEIGNE' ? $type === null : $type === $filtre);

        $points = [];
        foreach ($journalRepository->pointsCarte() as $g) {
            if (!$garder($g['typeTerrain'])) {
                continue;
            }
            $points[] = [
                'cle' => 'existant-' . $g['etablissementId'] . '-' . ($g['typeTerrain'] ?? 'NR'),
                'source' => 'existant',
                'id' => (int) $g['etablissementId'],
                'nom' => $g['denomination'],
                'code' => $g['code'],
                'commune' => $g['commune'],
                'quartier' => $g['quartier'],
                'adresse' => $g['adresse'],
                'latitude' => (float) $g['latitude'],
                'longitude' => (float) $g['longitude'],
                'typeTerrain' => $g['typeTerrain'],
                'typeTerrainLibelle' => $this->libelleTypeTerrain($g['typeTerrain']),
                'statut' => null,
                'agentNom' => $g['agentNom'],
                'date' => $g['createdAt'] instanceof \DateTimeInterface ? $g['createdAt']->format(\DateTimeInterface::ATOM) : null,
                'photoFacade' => $g['photoAlt'] ? '/uploads/' . ltrim((string) $g['photoPath'], '/') . '/' . $g['photoAlt'] : null,
            ];
        }

        foreach ($terrainRepository->findByStatut(null) as $t) {
            if ($t->getLatitude() === null || $t->getLongitude() === null || !$garder($t->getTypeTerrain())) {
                continue;
            }
            $points[] = [
                'cle' => 'nouveau-' . $t->getId(),
                'source' => 'nouveau',
                'id' => $t->getId(),
                'nom' => $t->getNom(),
                'code' => null,
                'commune' => $t->getCommune(),
                'quartier' => $t->getQuartier(),
                'adresse' => $t->getAdresse(),
                'latitude' => (float) $t->getLatitude(),
                'longitude' => (float) $t->getLongitude(),
                'typeTerrain' => $t->getTypeTerrain(),
                'typeTerrainLibelle' => $this->libelleTypeTerrain($t->getTypeTerrain()),
                'statut' => $t->getStatut(),
                'agentNom' => $t->getAgentNom(),
                'date' => $t->getCreatedAt()?->format(\DateTimeInterface::ATOM),
                'photoFacade' => $this->urlFichier($t->getPhotoFacade()),
            ];
        }

        if ($garder(TypeTerrain::POSE_PLAQUE->value)) {
            foreach ($plaqueRepository->findAvecPose() as $p) {
                $points[] = [
                    'cle' => 'plaque-' . $p->getId(),
                    'source' => 'plaque',
                    'id' => $p->getId(),
                    'nom' => $p->getDenomination(),
                    'code' => $p->getImmatriculation(),
                    'commune' => null,
                    'quartier' => null,
                    'adresse' => $p->getLocalisation(),
                    'latitude' => $p->getPoseLatitude(),
                    'longitude' => $p->getPoseLongitude(),
                    'typeTerrain' => TypeTerrain::POSE_PLAQUE->value,
                    'typeTerrainLibelle' => TypeTerrain::POSE_PLAQUE->libelle(),
                    'statut' => null,
                    'agentNom' => $p->getPoseAgentNom(),
                    'date' => $p->getPoseDate()?->format(\DateTimeInterface::ATOM),
                    'photoFacade' => null,
                    'telephone' => $p->getTelephoneEtablissement(),
                ];
            }
        }

        return $this->json(['code' => 200, 'data' => ['types' => TypeTerrain::liste(), 'points' => $points]]);
    }
}
