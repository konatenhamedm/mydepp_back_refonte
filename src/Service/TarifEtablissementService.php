<?php

namespace App\Service;

use App\Entity\NiveauIntervention;
use App\Repository\NiveauInterventionRepository;
use App\Repository\TarifEtablissementRepository;

/**
 * Calcule le montant à payer par un établissement.
 * Priorité : tarif du couple (niveau, nature) ; à défaut, montant du niveau d'intervention.
 */
class TarifEtablissementService
{
    public function __construct(
        private readonly TarifEtablissementRepository $tarifs,
        private readonly NiveauInterventionRepository $niveaux,
    ) {
    }

    /** Montant d'inscription (première demande). */
    public function montantInscription(int|string|null $niveauId, int|string|null $natureId): ?string
    {
        return $this->calculer($niveauId, $natureId, false);
    }

    /** Montant de renouvellement. */
    public function montantRenouvellement(int|string|null $niveauId, int|string|null $natureId): ?string
    {
        return $this->calculer($niveauId, $natureId, true);
    }

    private function calculer(int|string|null $niveauId, int|string|null $natureId, bool $renouvellement): ?string
    {
        if (!$niveauId) {
            return null;
        }

        if ($natureId) {
            $tarif = $this->tarifs->findOneBy([
                'niveauIntervention' => (int) $niveauId,
                'natureEtablissement' => (int) $natureId,
            ]);
            if ($tarif) {
                $montant = $renouvellement ? ($tarif->getMontantRenouvellement() ?? $tarif->getMontant()) : $tarif->getMontant();
                if ($montant !== null && $montant !== '') {
                    return (string) $montant;
                }
            }
        }

        /** @var NiveauIntervention|null $niveau */
        $niveau = $this->niveaux->find((int) $niveauId);
        if (!$niveau) {
            return null;
        }

        return $renouvellement ? $niveau->getMontantRenouvellement() : $niveau->getMontant();
    }
}
