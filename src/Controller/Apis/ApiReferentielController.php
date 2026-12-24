<?php

namespace App\Controller\Apis;

use App\Controller\Apis\Config\ApiInterface;
use App\Service\ReferentielService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Suppression intelligente et réactivation des référentiels (paramétrage).
 * Un élément déjà utilisé est désactivé (suppression logique), sinon il est supprimé définitivement.
 */
#[Route('/api/referentiel')]
class ApiReferentielController extends ApiInterface
{
    #[Route('/{type}/{id}', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function supprimer(string $type, int $id, ReferentielService $referentiels): Response
    {
        $element = $referentiels->find($type, $id);
        if (!$element) {
            return new JsonResponse(['message' => 'Cet élément est introuvable.', 'status' => 404], 404);
        }

        try {
            $resultat = $referentiels->supprimer($element);
        } catch (\Throwable $e) {
            return new JsonResponse(['message' => 'Suppression impossible : ' . $e->getMessage(), 'status' => 500], 500);
        }

        return new JsonResponse([
            'data' => ['mode' => $resultat['mode'], 'rattachements' => $resultat['rattachements']],
            'message' => $resultat['message'],
            'status' => 200,
        ]);
    }

    #[Route('/{type}/{id}/activer', requirements: ['id' => '\d+'], methods: ['POST', 'PUT'])]
    public function activer(string $type, int $id, ReferentielService $referentiels): Response
    {
        return $this->basculer($type, $id, true, $referentiels);
    }

    #[Route('/{type}/{id}/desactiver', requirements: ['id' => '\d+'], methods: ['POST', 'PUT'])]
    public function desactiver(string $type, int $id, ReferentielService $referentiels): Response
    {
        return $this->basculer($type, $id, false, $referentiels);
    }

    private function basculer(string $type, int $id, bool $actif, ReferentielService $referentiels): Response
    {
        $element = $referentiels->find($type, $id);
        if (!$element) {
            return new JsonResponse(['message' => 'Cet élément est introuvable.', 'status' => 404], 404);
        }

        $referentiels->changerEtat($element, $actif);

        return new JsonResponse([
            'data' => ['actif' => $actif],
            'message' => $actif ? 'Élément réactivé.' : 'Élément désactivé.',
            'status' => 200,
        ]);
    }
}
