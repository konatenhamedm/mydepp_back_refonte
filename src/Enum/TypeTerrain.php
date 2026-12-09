<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Type de mission terrain choisi par l'agent (enregistré sur chaque relevé :
 * geolocalisation_terrain pour les établissements existants, etablissement_terrain pour les nouveaux).
 * POSE_PLAQUE est à part : l'agent géolocalise l'emplacement d'une plaque d'immatriculation posée,
 * enregistré directement sur plaque_immatriculation.
 */
enum TypeTerrain: string
{
    case IGS = 'IGS';
    case CONTROLE = 'MISSION_TERRAIN_CONTROLE';
    case CONFORMITE = 'MISSION_TERRAIN_CONFORMITE';
    case POSE_PLAQUE = 'GEOLOCALISATION_POSE_PLAQUE';

    public function libelle(): string
    {
        return match ($this) {
            self::IGS => 'IGS',
            self::CONTROLE => 'Mission terrain contrôle',
            self::CONFORMITE => 'Mission terrain conformité',
            self::POSE_PLAQUE => 'Géolocalisation de pose de plaque d’immatriculation',
        };
    }

    /** Vrai pour les missions qui relèvent des établissements (et non des plaques). */
    public function concerneEtablissements(): bool
    {
        return $this !== self::POSE_PLAQUE;
    }

    /** @return list<array{code: string, libelle: string}> */
    public static function liste(): array
    {
        return array_map(fn (self $t) => ['code' => $t->value, 'libelle' => $t->libelle()], self::cases());
    }
}
