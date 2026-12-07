<?php

declare(strict_types=1);

namespace App\Controller\Apis;

use App\Controller\Apis\Config\ApiInterface;
use App\Entity\ModeleMessageRetrait;
use App\Repository\ModeleMessageRetraitRepository;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/modele-message-retrait')]
class ApiModeleMessageRetraitController extends ApiInterface
{
    private function checkStaffAccess(): ?Response
    {
        $user = $this->getUser();
        if (!$user || \in_array($user->getTypeUser(), ['PROFESSIONNEL', 'ETABLISSEMENT'], true)) {
            return $this->json(['code' => 403, 'message' => 'Action non autorisée.'], Response::HTTP_FORBIDDEN);
        }

        return null;
    }

    private function serializeModele(ModeleMessageRetrait $m): array
    {
        return [
            'id' => $m->getId(),
            'titre' => $m->getTitre(),
            'type' => $m->getType(),
            'sujet' => $m->getSujet(),
            'badge' => $m->getBadge(),
            'contenu' => $m->getContenu(),
            'estParDefaut' => $m->isEstParDefaut(),
            'actif' => $m->isActif(),
            'updatedAt' => $m->getUpdatedAt()?->format(\DateTimeInterface::ATOM),
        ];
    }

    #[Route('', methods: ['GET'])]
    #[Route('/', methods: ['GET'])]
    #[OA\Tag(name: 'modele-message-retrait')]
    public function index(Request $request, ModeleMessageRetraitRepository $repository): Response
    {
        if ($denied = $this->checkStaffAccess()) {
            return $denied;
        }

        $type = trim((string) $request->query->get('type', ''));
        $items = $repository->findAllWithDefaults($type !== '' ? $type : null);

        return $this->json([
            'code' => 200,
            'data' => array_map(fn (ModeleMessageRetrait $m) => $this->serializeModele($m), $items),
        ]);
    }

    #[Route('/create', methods: ['POST'])]
    #[OA\Tag(name: 'modele-message-retrait')]
    public function create(Request $request, ModeleMessageRetraitRepository $repository): Response
    {
        if ($denied = $this->checkStaffAccess()) {
            return $denied;
        }

        $body = json_decode($request->getContent(), true) ?? [];
        $titre = trim((string) ($body['titre'] ?? ''));
        $type = \in_array($body['type'] ?? '', [ModeleMessageRetrait::TYPE_CARTE_PRETE, ModeleMessageRetrait::TYPE_DOSSIER_INCOMPLET], true)
            ? (string) $body['type']
            : ModeleMessageRetrait::TYPE_CARTE_PRETE;
        $sujet = trim((string) ($body['sujet'] ?? ''));
        $badge = trim((string) ($body['badge'] ?? ''));
        $contenu = trim((string) ($body['contenu'] ?? ''));
        $estParDefaut = (bool) ($body['estParDefaut'] ?? false);

        if ($titre === '' || $sujet === '' || $contenu === '') {
            return $this->json([
                'code' => 422,
                'message' => 'Le titre, le sujet et le contenu du modèle sont obligatoires.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($estParDefaut) {
            $repository->clearDefaultForType($type);
        }

        $modele = new ModeleMessageRetrait();
        $modele->setTitre(mb_substr($titre, 0, 150));
        $modele->setType($type);
        $modele->setSujet(mb_substr($sujet, 0, 255));
        $modele->setBadge($badge !== '' ? mb_substr($badge, 0, 100) : null);
        $modele->setContenu($contenu);
        $modele->setEstParDefaut($estParDefaut);
        $modele->setActif(true);
        $modele->setCreatedBy($this->getUser());
        $modele->setUpdatedBy($this->getUser());
        $modele->setCreatedAtValue();
        $modele->setUpdatedAt();

        $repository->add($modele, true);

        return $this->json([
            'code' => 201,
            'message' => 'Modèle de message enregistré.',
            'data' => $this->serializeModele($modele),
        ], Response::HTTP_CREATED);
    }

    #[Route('/update/{id}', methods: ['PUT', 'POST'], requirements: ['id' => '\d+'])]
    #[OA\Tag(name: 'modele-message-retrait')]
    public function update(int $id, Request $request, ModeleMessageRetraitRepository $repository): Response
    {
        if ($denied = $this->checkStaffAccess()) {
            return $denied;
        }

        $modele = $repository->find($id);
        if (!$modele) {
            return $this->json(['code' => 404, 'message' => 'Modèle introuvable.'], Response::HTTP_NOT_FOUND);
        }

        $body = json_decode($request->getContent(), true) ?? [];
        $titre = trim((string) ($body['titre'] ?? $modele->getTitre()));
        $type = \in_array($body['type'] ?? '', [ModeleMessageRetrait::TYPE_CARTE_PRETE, ModeleMessageRetrait::TYPE_DOSSIER_INCOMPLET], true)
            ? (string) $body['type']
            : $modele->getType();
        $sujet = trim((string) ($body['sujet'] ?? $modele->getSujet()));
        $badge = array_key_exists('badge', $body) ? trim((string) $body['badge']) : (string) ($modele->getBadge() ?? '');
        $contenu = trim((string) ($body['contenu'] ?? $modele->getContenu()));
        $estParDefaut = array_key_exists('estParDefaut', $body) ? (bool) $body['estParDefaut'] : $modele->isEstParDefaut();

        if ($titre === '' || $sujet === '' || $contenu === '') {
            return $this->json([
                'code' => 422,
                'message' => 'Le titre, le sujet et le contenu du modèle sont obligatoires.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($estParDefaut) {
            $repository->clearDefaultForType($type, $modele->getId());
        }

        $modele->setTitre(mb_substr($titre, 0, 150));
        $modele->setType($type);
        $modele->setSujet(mb_substr($sujet, 0, 255));
        $modele->setBadge($badge !== '' ? mb_substr($badge, 0, 100) : null);
        $modele->setContenu($contenu);
        $modele->setEstParDefaut($estParDefaut);
        $modele->setUpdatedBy($this->getUser());
        $modele->setUpdatedAt();

        $repository->add($modele, true);

        return $this->json([
            'code' => 200,
            'message' => 'Modèle de message mis à jour.',
            'data' => $this->serializeModele($modele),
        ]);
    }

    #[Route('/delete/{id}', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    #[OA\Tag(name: 'modele-message-retrait')]
    public function delete(int $id, ModeleMessageRetraitRepository $repository): Response
    {
        if ($denied = $this->checkStaffAccess()) {
            return $denied;
        }

        $modele = $repository->find($id);
        if (!$modele) {
            return $this->json(['code' => 404, 'message' => 'Modèle introuvable.'], Response::HTTP_NOT_FOUND);
        }

        $repository->remove($modele, true);

        return $this->json([
            'code' => 200,
            'message' => 'Modèle de message supprimé.',
        ]);
    }
}
