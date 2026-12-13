<?php

namespace App\Command;

use App\Entity\PieceFinanciere;
use App\Entity\Retrait;
use App\Service\AuditFinancierService;
use App\Service\RegistreFinancier;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Reprise de l'historique : enregistre un reversement déjà effectué hors plateforme
 * (statut « exécuté » à sa date réelle). La réception en banque est ensuite confirmée par
 * le DAF depuis l'écran Reversements, avec l'avis de crédit.
 *
 * Exemple :
 *   php bin/console daf:reprise-reversement --montant=1500000 --date=2026-09-16 \
 *       --mode=VIREMENT --reference=VIR-XXXX --beneficiaire="RIB DEPPS" --piece=/chemin/ordre.pdf
 */
#[AsCommand(name: 'daf:reprise-reversement', description: 'Enregistre un reversement déjà effectué (reprise de l’historique)')]
class DafRepriseReversementCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RegistreFinancier $registre,
        private readonly AuditFinancierService $audit,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('montant', null, InputOption::VALUE_REQUIRED, 'Montant en FCFA')
            ->addOption('date', null, InputOption::VALUE_REQUIRED, 'Date d’exécution (AAAA-MM-JJ)')
            ->addOption('mode', null, InputOption::VALUE_REQUIRED, 'VIREMENT ou MOBILE_MONEY')
            ->addOption('canal', null, InputOption::VALUE_REQUIRED, 'MTN_MOMO ou MOOV_MONEY (mobile money)', 'MTN_MOMO')
            ->addOption('reference', null, InputOption::VALUE_REQUIRED, 'Référence du virement ou du transfert')
            ->addOption('beneficiaire', null, InputOption::VALUE_REQUIRED, 'RIB DEPPS ou numéro marchand')
            ->addOption('motif', null, InputOption::VALUE_REQUIRED, 'Motif', 'Reprise de l’historique')
            ->addOption('piece', null, InputOption::VALUE_REQUIRED, 'Ordre de virement / preuve de transfert (PDF ou image)')
            ->addOption('par', null, InputOption::VALUE_REQUIRED, 'Nom de la personne qui saisit la reprise', 'Reprise de l’historique')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Affiche sans enregistrer');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $montant = RegistreFinancier::entier($input->getOption('montant'));
        $mode = strtoupper((string) $input->getOption('mode'));
        $reference = trim((string) $input->getOption('reference'));
        $beneficiaire = trim((string) $input->getOption('beneficiaire'));
        $canal = $mode === Retrait::MODE_VIREMENT ? 'VIREMENT' : strtoupper((string) $input->getOption('canal'));
        $par = (string) $input->getOption('par');

        try {
            $date = new \DateTimeImmutable((string) $input->getOption('date') . ' 12:00:00');
        } catch (\Exception) {
            $date = null;
        }

        $erreurs = [];
        if ($montant <= 0) $erreurs[] = '--montant est obligatoire et positif.';
        if (!$date || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $input->getOption('date'))) $erreurs[] = '--date (AAAA-MM-JJ) est obligatoire.';
        elseif ($date > new \DateTimeImmutable()) $erreurs[] = '--date ne peut pas être dans le futur.';
        if (!\in_array($mode, [Retrait::MODE_VIREMENT, Retrait::MODE_MOBILE_MONEY], true)) $erreurs[] = '--mode doit valoir VIREMENT ou MOBILE_MONEY.';
        if ($mode === Retrait::MODE_MOBILE_MONEY && !\in_array($canal, ['MTN_MOMO', 'MOOV_MONEY'], true)) $erreurs[] = '--canal doit valoir MTN_MOMO ou MOOV_MONEY.';
        if ($reference === '') $erreurs[] = '--reference est obligatoire.';
        if ($beneficiaire === '') $erreurs[] = '--beneficiaire est obligatoire.';

        $piece = null;
        if ($chemin = $input->getOption('piece')) {
            $contenu = is_file($chemin) ? file_get_contents($chemin) : false;
            $mime = $contenu !== false ? (mime_content_type($chemin) ?: '') : '';
            if ($contenu === false || $contenu === '') $erreurs[] = 'Pièce illisible : ' . $chemin;
            elseif (!\in_array($mime, PieceFinanciere::TYPES_MIME, true)) $erreurs[] = 'La pièce doit être un PDF ou une image.';
            elseif (strlen($contenu) > PieceFinanciere::TAILLE_MAX) $erreurs[] = 'La pièce dépasse 8 Mo.';
            else $piece = new PieceFinanciere(basename($chemin), $mime, $contenu, $par);
        }

        $doublon = $reference !== '' ? $this->em->getRepository(Retrait::class)->findOneBy(['referenceExecution' => $reference]) : null;
        if ($doublon) $erreurs[] = sprintf('Un reversement porte déjà la référence %s (%s).', $reference, $doublon->numero());

        if ($erreurs) {
            $io->error($erreurs);
            return Command::INVALID;
        }

        $io->definitionList(
            ['Montant' => number_format($montant, 0, ',', ' ') . ' FCFA'],
            ['Exécuté le' => $date->format('d/m/Y')],
            ['Mode' => $mode === Retrait::MODE_VIREMENT ? 'Virement bancaire' : RegistreFinancier::libelleCanal($canal)],
            ['Référence' => $reference],
            ['Bénéficiaire' => $beneficiaire],
            ['Pièce' => $piece ? $piece->getNomFichier() : 'aucune (à joindre par le DAF à la confirmation)'],
        );
        if ($input->getOption('dry-run')) {
            $io->note('Simulation : rien n’a été enregistré.');
            return Command::SUCCESS;
        }

        $retrait = new Retrait();
        $retrait->setMontant((string) $montant);
        $retrait->setMode($mode);
        $retrait->setCanal($canal);
        $retrait->setBeneficiaire($beneficiaire);
        $retrait->setTelephone($mode === Retrait::MODE_MOBILE_MONEY ? mb_substr($beneficiaire, 0, 50) : '');
        $retrait->setMotif((string) $input->getOption('motif'));
        $retrait->setDemandePar($par);
        $retrait->setValideParNom($par);
        $retrait->setValideAt($date);
        $retrait->setExecuteParNom($par);
        $retrait->setExecuteAt($date);
        $retrait->setReferenceExecution(mb_substr($reference, 0, 120));
        $retrait->setStatut(Retrait::STATUT_EXECUTE);
        $retrait->setCreatedAtValue($date);
        $retrait->setUpdatedAt();
        if ($piece) {
            $this->em->persist($piece);
            $retrait->setPieceExecution($piece);
        }
        $this->em->persist($retrait);
        $this->em->flush();

        $this->registre->synchroniser();
        $this->audit->journaliser(null, 'REPRISE', $retrait->numero(), null, sprintf('Exécuté le %s — %s FCFA — réf. %s', $date->format('d/m/Y'), number_format($montant, 0, ',', ' '), $reference));

        $io->success(sprintf('%s enregistré. Solde du compte de collecte : %s FCFA.', $retrait->numero(), number_format($this->registre->soldeActuel(), 0, ',', ' ')));
        return Command::SUCCESS;
    }
}
