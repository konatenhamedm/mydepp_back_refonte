<?php

declare(strict_types=1);

namespace App\Controller\Apis\Config;

use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpFoundation\Request;

/**
 * Pagination exécutée en SQL pour les listes d'administration.
 * `?with_pagination=true&page=1&limit=10` : seule la page demandée est chargée.
 * Sans `with_pagination` : liste complète (exports), avec les mêmes recherche / filtres.
 */
trait PagineTrait
{
    /**
     * @return array{0: array, 1: array<string, int>|null} [éléments, méta de pagination ou null]
     */
    protected function paginerRequete(QueryBuilder $qb, Request $request, string $alias): array
    {
        if ($request->query->get('with_pagination') !== 'true') {
            return [$qb->getQuery()->getResult(), null];
        }

        $page = max(1, (int) $request->query->get('page', 1));
        $limit = min(100, max(1, (int) $request->query->get('limit', 10)));

        $total = (int) (clone $qb)
            ->select('COUNT(' . $alias . '.id)')
            ->resetDQLPart('orderBy')
            ->setFirstResult(null)
            ->setMaxResults(null)
            ->getQuery()
            ->getSingleScalarResult();

        $items = $qb->setFirstResult(($page - 1) * $limit)->setMaxResults($limit)->getQuery()->getResult();

        return [$items, [
            'currentPage' => $page,
            'totalItems' => $total,
            'itemsPerPage' => $limit,
            'totalPages' => (int) ceil($total / $limit),
        ]];
    }

    /** Terme de recherche nettoyé (null si vide) pour un LIKE %…%. */
    protected function termeRecherche(Request $request): ?string
    {
        $q = trim((string) ($request->query->get('search') ?? $request->query->get('q') ?? ''));

        return $q === '' ? null : '%' . addcslashes($q, '%_') . '%';
    }
}
