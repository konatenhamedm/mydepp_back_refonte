<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Type de mission terrain choisi par l'agent (enregistré sur chaque relevé :
 * geolocalisation_terrain pour les établissements existants, etablissement_terrain pour les nouveaux).
 */
enum TypeTerrain: string
{
    case IGS = 'IGS';
    case CONTROLE = 'MISSION_TERRAIN_CONTROLE';
    case CONFORMITE = 'MISSION_TERRAIN_CONFORMITE';

    public function libelle(): string
    {
        return match ($this) {
            self::IGS => 'IGS',
            self::CONTROLE => 'Mission terrain contrôle',
            self::CONFORMITE => 'Mission terrain conformité',
        };
    }

    /** @return list<array{code: string, libelle: string}> */
    public static function liste(): array
    {
        return array_map(fn (self $t) => ['code' => $t->value, 'libelle' => $t->libelle()], self::cases());
    }
}
