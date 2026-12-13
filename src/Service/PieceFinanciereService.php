<?php

namespace App\Service;

use App\Entity\PieceFinanciere;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\HeaderUtils;

class PieceFinanciereService
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * Enregistre la pièce envoyée (non flushée). Renvoie un message d'erreur si le fichier
     * est absent ou invalide.
     */
    public function creer(?UploadedFile $fichier, ?string $deposePar, string $libelle): PieceFinanciere|string
    {
        if (!$fichier) {
            return sprintf('%s est obligatoire (PDF ou image).', $libelle);
        }
        if (!$fichier->isValid()) {
            return sprintf('%s n’a pas pu être téléversé.', $libelle);
        }
        if (!$fichier->getSize()) {
            return sprintf('%s est vide.', $libelle);
        }
        if ($fichier->getSize() > PieceFinanciere::TAILLE_MAX) {
            return sprintf('%s dépasse 8 Mo.', $libelle);
        }
        $mime = $fichier->getMimeType() ?: 'application/octet-stream';
        if (!\in_array($mime, PieceFinanciere::TYPES_MIME, true)) {
            return sprintf('%s doit être un PDF ou une image (JPEG, PNG, WebP).', $libelle);
        }
        $contenu = file_get_contents($fichier->getPathname());
        if ($contenu === false || $contenu === '') {
            return sprintf('%s est vide.', $libelle);
        }

        $piece = new PieceFinanciere($fichier->getClientOriginalName() ?: 'piece', $mime, $contenu, $deposePar);
        $this->em->persist($piece);

        return $piece;
    }

    public function reponse(PieceFinanciere $piece): Response
    {
        $reponse = new Response($piece->getContenu());
        $reponse->headers->set('Content-Type', $piece->getTypeMime());
        $reponse->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_INLINE,
            $piece->getNomFichier(),
            preg_replace('/[^A-Za-z0-9._-]/', '_', $piece->getNomFichier()) ?: 'piece'
        ));
        $reponse->headers->set('X-Content-Type-Options', 'nosniff');
        $reponse->headers->set('Cache-Control', 'private, no-store');
        return $reponse;
    }
}
