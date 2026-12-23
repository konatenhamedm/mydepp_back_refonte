<?php

namespace App\Controller\Apis;

use App\Command\ImportEsprAutorisesCommand;
use App\Controller\Apis\Config\ApiInterface;
use App\Service\EsprListParser;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Import des établissements autorisés depuis un fichier Excel/CSV normalisé :
 * modèle à télécharger, prévisualisation (sans écriture) puis import.
 */
#[Route('/api/import-etablissement')]
class ApiImportEtablissementController extends ApiInterface
{
    private const EXTENSIONS = ['xlsx', 'xls', 'csv'];
    private const LIGNES_MAX = 500;
    private const TAILLE_MAX = 20 * 1024 * 1024;

    private const COLONNES = [
        ['N°', 'Numéro de ligne (facultatif)', 6],
        ['NATURE', 'Liste déroulante', 28],
        ['NIVEAU D\'INTERVENTION', 'Liste déroulante', 34],
        ['DENOMINATION', 'OBLIGATOIRE – nom de l\'établissement (la ligne 3 est un exemple, ignorée à l\'import ; remplacez-la ou supprimez-la)', 38],
        ['N° DOSSIER', 'Ex : Dossier DEPPS n°102/2021', 28],
        ['REGION SANITAIRE', 'Ex : Abidjan 1', 20],
        ['DISTRICT SANITAIRE', 'Ex : Cocody-Bingerville', 24],
        ['LOCALISATION', 'Commune, quartier, rue, repère…', 40],
        ['FORME JURIDIQUE', 'Liste déroulante', 22],
        ['QUALITE', 'Liste déroulante', 20],
        ['PROMOTEUR / PROPRIETAIRE', 'Nom et prénoms', 32],
        ['RESPONSABLE TECHNIQUE DE SANTE', 'Nom, profession, N° ordre', 36],
        ['RESP. MED. SEXE', 'Femme / Homme', 14],
        ['ARRETE N° ET DATE DE SIGNATURE', 'Ex : N° 123/MSHPCMU/DGS/DEPPS du 11 août 2023', 44],
        ['DATE D\'EXPIRATION', 'Format AAAA-MM-JJ', 18],
        ['CONTACTS', 'Séparer plusieurs numéros par " / "', 28],
        ['CODE IDENTIFIANT', 'Facultatif', 22],
        ['IMMATRICULATION', 'Facultatif', 30],
        ['ACCORD DE PRINCIPE', 'Oui / Non (vide = Oui)', 18],
        ['DATE VALIDITE ACCORD DE PRINCIPE', 'Format AAAA-MM-JJ (facultatif)', 24],
        ['EXPLOITATION AUTORISEE', 'Oui / Non (vide = Oui)', 20],
    ];

    private const LISTES = [
        'NATURE' => ['Médicale', 'Paramédicale', 'Laboratoire', 'Médecine Complémentaire et Alternative', 'Entreprise de Prestation de Service d’Appui à la Santé'],
        'FORME JURIDIQUE' => ['Association-ONG', 'Personne Physique (MME)', 'Personne Physique (MR)', 'SA', 'SARL', 'SARLP', 'SARLU', 'SAS'],
        'QUALITE' => ['Madame', 'Mesdames', 'Monsieur', 'Monsieur et Madame', 'Réligieuse', 'Réligieux'],
        'RESP. MED. SEXE' => ['Femme', 'Homme'],
        'ACCORD DE PRINCIPE' => ['Oui', 'Non'],
        'EXPLOITATION AUTORISEE' => ['Oui', 'Non'],
    ];

    private function reponse(mixed $data, string $message = 'Opération effectuée avec succès', int $statut = 200): JsonResponse
    {
        return $this->json(['data' => $data, 'message' => $message, 'status' => $statut], $statut);
    }

    private function autorise(): bool
    {
        $user = $this->getUser();
        if (!$user) {
            return false;
        }
        $roles = $user->getRoles();

        return $user->getTypeUser() === 'ADMINISTRATEUR'
            || array_intersect($roles, ['ROLE_SUPER_ADMIN', 'ROLE_ADMIN']) !== [];
    }

    #[Route('/modele', name: 'api_import_etab_modele', methods: ['GET'])]
    public function modele(): StreamedResponse|JsonResponse
    {
        if (!$this->autorise()) {
            return $this->reponse(null, 'Action réservée à l\'administrateur.', 403);
        }

        $xl = new Spreadsheet();
        $feuille = $xl->getActiveSheet()->setTitle('Etablissements');
        $aide = $xl->createSheet()->setTitle('Listes');

        // Listes de référence : valeurs existantes en base + valeurs canoniques
        $listes = self::LISTES;
        $listes['NIVEAU D\'INTERVENTION'] = $this->libelles('niveau_intervention');
        $listes['REGION SANITAIRE'] = $this->libelles('region');
        $listes['DISTRICT SANITAIRE'] = $this->libelles('district');

        $colListe = 1;
        $plages = [];
        foreach ($listes as $nom => $valeurs) {
            $valeurs = array_values(array_unique($valeurs));
            $lettre = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colListe);
            $aide->setCellValue($lettre . '1', $nom);
            foreach ($valeurs as $i => $v) {
                $aide->setCellValue($lettre . ($i + 2), $v);
            }
            $plages[$nom] = sprintf("Listes!\$%s\$2:\$%s\$%d", $lettre, $lettre, max(2, count($valeurs) + 1));
            $aide->getColumnDimension($lettre)->setWidth(40);
            ++$colListe;
        }
        $aide->getStyle('A1:' . \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colListe - 1) . '1')->getFont()->setBold(true);

        foreach (self::COLONNES as $i => [$titre, $aideTexte, $largeur]) {
            $lettre = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
            $feuille->setCellValue($lettre . '1', $titre);
            $feuille->setCellValue($lettre . '2', $aideTexte);
            $feuille->getColumnDimension($lettre)->setWidth($largeur);
            $feuille->getStyle($lettre . '3:' . $lettre . '1000')->getNumberFormat()->setFormatCode('@');

            if (isset($plages[$titre])) {
                $v = new DataValidation();
                $v->setType(DataValidation::TYPE_LIST)->setAllowBlank(true)
                    ->setShowDropDown(true)->setShowErrorMessage(false)
                    ->setFormula1($plages[$titre]);
                $feuille->setDataValidation($lettre . '3:' . $lettre . '1000', $v);
            }
        }
        $derniere = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count(self::COLONNES));
        $feuille->getStyle("A1:{$derniere}1")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E5AA8']],
        ]);
        $feuille->getStyle("A2:{$derniere}2")->applyFromArray([
            'font' => ['italic' => true, 'color' => ['rgb' => '666666']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EEF3FA']],
        ]);
        $exemple = [
            '1', 'Médicale', 'Centre Médical', '(EXEMPLE) CENTRE MEDICAL LA PAIX', 'Dossier DEPPS n°102/2021',
            'Abidjan 1', 'Cocody-Bingerville', 'Commune de Cocody, quartier Riviera Palmeraie, rue des Jardins',
            'SARL', 'Monsieur', 'KOUASSI Jean', 'Dr KOUAME Awa, Médecin généraliste, N° ordre 1234', 'Femme',
            'N° 123/MSHPCMU/DGS/DEPPS du 11 août 2023', '2028-08-11', '0102030405 / 0506070809', '', '',
            'Oui', '2024-06-30', 'Oui',
        ];
        foreach ($exemple as $i => $v) {
            $feuille->setCellValueExplicit(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1) . '3', $v, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        }
        $feuille->getStyle("A3:{$derniere}3")->getFont()->getColor()->setRGB('888888');
        $feuille->freezePane('A3');
        $xl->setActiveSheetIndex(0);

        $reponse = new StreamedResponse(static function () use ($xl) {
            (new Xlsx($xl))->save('php://output');
        });
        $reponse->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $reponse->headers->set('Content-Disposition', 'attachment; filename="modele_import_etablissements.xlsx"');

        return $reponse;
    }

    #[Route('/filtres', name: 'api_import_etab_filtres', methods: ['GET'])]
    public function filtres(): JsonResponse
    {
        if (!$this->autorise()) {
            return $this->reponse(null, 'Action réservée à l\'administrateur.', 403);
        }

        return $this->reponse([
            'natures' => $this->libelles('nature_etablissement'),
            'regions' => $this->libelles('region'),
            'max_lignes' => self::LIGNES_MAX,
        ]);
    }

    /** Aperçu : analyse du fichier sans aucune écriture en base. */
    #[Route('/apercu', name: 'api_import_etab_apercu', methods: ['POST'])]
    public function apercu(Request $request, EsprListParser $parser, ImportEsprAutorisesCommand $commande): JsonResponse
    {
        return $this->traiter($request, $parser, $commande, true);
    }

    #[Route('/importer', name: 'api_import_etab_importer', methods: ['POST'])]
    public function importer(Request $request, EsprListParser $parser, ImportEsprAutorisesCommand $commande): JsonResponse
    {
        return $this->traiter($request, $parser, $commande, false);
    }

    private function traiter(Request $request, EsprListParser $parser, ImportEsprAutorisesCommand $commande, bool $apercu): JsonResponse
    {
        if (!$this->autorise()) {
            return $this->reponse(null, 'Action réservée à l\'administrateur.', 403);
        }
        $fichier = $request->files->get('file');
        if (!$fichier) {
            return $this->reponse(null, 'Aucun fichier reçu.', 400);
        }
        $ext = strtolower($fichier->getClientOriginalExtension());
        if (!in_array($ext, self::EXTENSIONS, true) || $fichier->getSize() > self::TAILLE_MAX) {
            return $this->reponse(null, 'Fichier invalide (.xlsx, .xls ou .csv, 20 Mo max).', 400);
        }

        $dossier = sys_get_temp_dir();
        $chemin = $dossier . '/imp_etab_' . bin2hex(random_bytes(8)) . '.' . $ext;
        copy($fichier->getPathname(), $chemin);

        try {
            @set_time_limit(300);
            $lignes = $parser->parseFile($chemin);
            $dedup = $parser->deduplicateAndMergeRenewals($lignes);
            $records = $dedup['records'];

            // Filtres : limitent le fichier à une nature / une région sanitaire
            $norm = static fn (?string $v) => EsprListParser::normalizeKey((string) $v);
            $fNature = trim((string) $request->request->get('nature', ''));
            $fRegion = trim((string) $request->request->get('region', ''));
            $hors = 0;
            if ($fNature !== '' || $fRegion !== '') {
                $avant = count($records);
                $records = array_values(array_filter($records, static function ($r) use ($fNature, $fRegion, $norm) {
                    return ($fNature === '' || $norm($r['natureLibelle'] ?? '') === $norm($fNature))
                        && ($fRegion === '' || $norm($r['regionLibelle'] ?? '') === $norm($fRegion));
                }));
                $hors = $avant - count($records);
            }
            if (count($records) > self::LIGNES_MAX) {
                return $this->reponse(null, sprintf('Fichier trop volumineux : %d établissements (maximum %d par fichier). Découpez-le ou utilisez les filtres nature / région.', count($records), self::LIGNES_MAX), 422);
            }
            $dedup['stats']['filtered_out'] = $hors;
            $dedup['stats']['unique_establishments'] = count($records);

            $presents = $commande->dejaPresents($records);
            $nbExistants = count(array_filter($presents));
            $aujourdhui = new \DateTimeImmutable('today');
            $anomalies = [];
            $apercuLignes = [];
            foreach ($records as $i => $r) {
                $probleme = [];
                if (empty($r['natureLibelle'])) { $probleme[] = 'nature manquante'; }
                if (empty($r['niveauLibelle'])) { $probleme[] = 'niveau d\'intervention manquant'; }
                if (empty($r['numeroDossier'])) { $probleme[] = 'N° dossier manquant'; }
                if (empty($r['telephone']) && empty($r['telephoneMobile']) && empty($r['telephoneFixe'])) { $probleme[] = 'contact manquant'; }
                if (!($r['dateExpirationArrete'] ?? null) instanceof \DateTimeInterface) { $probleme[] = 'date d\'expiration illisible'; }
                if ($probleme) {
                    $anomalies[] = ['ligne' => $r['num'] ?? $i + 1, 'denomination' => $r['denomination'], 'problemes' => $probleme];
                }
                if ($i < 100) {
                    $apercuLignes[] = [
                        'denomination' => $r['denomination'],
                        'nature' => $r['natureLibelle'] ?? null,
                        'niveau' => $r['niveauLibelle'] ?? null,
                        'dossier' => $r['numeroDossier'] ?? null,
                        'region' => $r['regionLibelle'] ?? null,
                        'district' => $r['districtLibelle'] ?? null,
                        'telephone' => $r['telephone'] ?? null,
                        'accord' => ($r['accordPrincipe'] ?? true) ? 'Oui' : 'Non',
                        'exploitation' => ($r['exploitation'] ?? true) ? 'Oui' : 'Non',
                        'a_jour' => ($r['dateExpirationArrete'] ?? null) instanceof \DateTimeInterface && $r['dateExpirationArrete'] >= $aujourdhui ? 'À jour' : 'À renouveler',
                        'existant' => $presents[$i] ? 'Déjà en base (mise à jour)' : 'Nouveau',
                        'expiration' => ($r['dateExpirationArrete'] ?? null) instanceof \DateTimeInterface ? $r['dateExpirationArrete']->format('Y-m-d') : null,
                    ];
                }
            }

            $dedup['stats']['deja_en_base'] = $nbExistants;
            $dedup['stats']['nouveaux'] = count($records) - $nbExistants;
            $resultat = [
                'stats' => $dedup['stats'],
                'anomalies' => array_slice($anomalies, 0, 300),
                'nb_anomalies' => count($anomalies),
                'lignes' => $apercuLignes,
            ];

            if (!$apercu) {
                $import = $commande->persistRecords($records, true, null);
                $resultat['import'] = $import;
                $resultat['referentiels_crees'] = array_filter($commande->getCreatedRefCounts());
            }

            return $this->reponse($resultat, $apercu ? 'Analyse terminée' : 'Import terminé');
        } catch (\Throwable $e) {
            return $this->reponse(null, 'Erreur : ' . $e->getMessage(), 422);
        } finally {
            @unlink($chemin);
        }
    }

    /** @return list<string> */
    private function libelles(string $table): array
    {
        $table = preg_replace('/[^a-z_]/', '', $table);
        try {
            return array_map('strval', $this->em->getConnection()->fetchFirstColumn("SELECT DISTINCT libelle FROM $table WHERE libelle IS NOT NULL ORDER BY libelle"));
        } catch (\Throwable) {
            return [];
        }
    }
}
