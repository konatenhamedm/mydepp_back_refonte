<?php

namespace App\Controller\Apis;

use App\Controller\Apis\Config\ApiInterface;
use App\Entity\TarifEtablissement;
use App\Repository\NatureEtablissementRepository;
use App\Repository\NiveauInterventionRepository;
use App\Repository\TarifEtablissementRepository;
use App\Service\TarifEtablissementService;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/tarifEtablissement')]
class ApiTarifEtablissementController extends ApiInterface
{
    /** Liste des tarifs (utilisée par le formulaire d'inscription et par l'écran d'administration). */
    #[Route('/', methods: ['GET'])]
    #[OA\Tag(name: 'tarifEtablissement')]
    public function index(TarifEtablissementRepository $repository): Response
    {
        try {
            return $this->responseData($this->listeSource($repository), 'group1', ['Content-Type' => 'application/json']);
        } catch (\Exception) {
            return $this->responseData([], 'group1', ['Content-Type' => 'application/json']);
        }
    }

    /** Montant applicable à un couple niveau / nature : GET /montant?niveau=1&nature=2 */
    #[Route('/montant', methods: ['GET'])]
    #[OA\Tag(name: 'tarifEtablissement')]
    public function montant(Request $request, TarifEtablissementService $service): Response
    {
        $niveau = $request->query->get('niveau');
        $nature = $request->query->get('nature');

        return $this->json([
            'code' => 200,
            'data' => [
                'montant' => $service->montantInscription($niveau, $nature),
                'montantRenouvellement' => $service->montantRenouvellement($niveau, $nature),
            ],
        ]);
    }

    #[Route('/create', methods: ['POST'])]
    #[OA\Tag(name: 'tarifEtablissement')]
    public function create(
        Request $request,
        TarifEtablissementRepository $repository,
        NiveauInterventionRepository $niveaux,
        NatureEtablissementRepository $natures,
    ): Response {
        $data = json_decode($request->getContent(), true) ?? [];

        $niveau = $niveaux->find($data['niveauIntervention'] ?? 0);
        $nature = $natures->find($data['natureEtablissement'] ?? 0);
        if (!$niveau || !$nature || !isset($data['montant']) || !is_numeric($data['montant'])) {
            return $this->json(['code' => 400, 'message' => "Niveau, nature et montant sont obligatoires."], Response::HTTP_BAD_REQUEST);
        }
        if ($repository->findOneBy(['niveauIntervention' => $niveau, 'natureEtablissement' => $nature])) {
            return $this->json(['code' => 409, 'message' => "Un tarif existe déjà pour ce niveau et cette nature."], Response::HTTP_CONFLICT);
        }

        $tarif = (new TarifEtablissement())
            ->setNiveauIntervention($niveau)
            ->setNatureEtablissement($nature)
            ->setMontant((string) $data['montant'])
            ->setMontantRenouvellement(isset($data['montantRenouvellement']) && $data['montantRenouvellement'] !== '' ? (string) $data['montantRenouvellement'] : null);
        $tarif->setCreatedBy($this->getUser());
        $tarif->setUpdatedBy($this->getUser());
        $repository->add($tarif, true);

        return $this->responseData($tarif, 'group1', ['Content-Type' => 'application/json']);
    }

    #[Route('/update/{id}', methods: ['PUT', 'POST'])]
    #[OA\Tag(name: 'tarifEtablissement')]
    public function update(Request $request, TarifEtablissement $tarif, TarifEtablissementRepository $repository): Response
    {
        $data = json_decode($request->getContent(), true) ?? [];
        if (!isset($data['montant']) || !is_numeric($data['montant'])) {
            return $this->json(['code' => 400, 'message' => 'Montant invalide.'], Response::HTTP_BAD_REQUEST);
        }

        $tarif->setMontant((string) $data['montant']);
        $tarif->setMontantRenouvellement(isset($data['montantRenouvellement']) && $data['montantRenouvellement'] !== '' ? (string) $data['montantRenouvellement'] : null);
        $tarif->setUpdatedBy($this->getUser());
        $repository->add($tarif, true);

        return $this->responseData($tarif, 'group1', ['Content-Type' => 'application/json']);
    }

    #[Route('/delete/{id}', methods: ['DELETE'])]
    #[OA\Tag(name: 'tarifEtablissement')]
    public function delete(TarifEtablissement $tarif, TarifEtablissementRepository $repository): Response
    {
        $repository->remove($tarif, true);

        return $this->json(['code' => 200, 'message' => 'Tarif supprimé.']);
    }
}
