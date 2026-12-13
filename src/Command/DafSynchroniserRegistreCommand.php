<?php

namespace App\Command;

use App\Entity\MouvementFinancier;
use App\Service\RegistreFinancier;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Reprise de l'historique : écrit dans le registre les encaissements et frais de tous les
 * paiements réussis (et les reversements exécutés), puis affiche les totaux à faire valider
 * par le DAF. Idempotente : relancée, elle n'ajoute que ce qui manque.
 */
#[AsCommand(name: 'daf:synchroniser-registre', description: 'Alimente le registre des mouvements et affiche le solde (reprise de l’historique)')]
class DafSynchroniserRegistreCommand extends Command
{
    public function __construct(private readonly RegistreFinancier $registre)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $ajoutees = $this->registre->synchroniser();
        $io->success(sprintf('%d ligne(s) ajoutée(s) au registre.', $ajoutees));

        $t = ['ENCAISSEMENT' => [0, 0], 'FRAIS' => [0, 0], 'REVERSEMENT' => [0, 0], 'AJUSTEMENT' => [0, 0], 'REMBOURSEMENT' => [0, 0]];
        foreach ($this->registre->lignes() as $l) {
            $t[$l['type']][0]++;
            $t[$l['type']][1] += $l['sens'] * $l['montant'];
        }
        $f = fn (int $v) => number_format($v, 0, ',', ' ');
        $io->table(['Type', 'Lignes', 'Montant (FCFA)'], array_map(
            fn ($type, $v) => [MouvementFinancier::TYPES[$type]['libelle'] ?? $type, $v[0], $f($v[1])],
            array_keys($t),
            $t
        ));
        $io->writeln(sprintf('<info>Solde du compte de collecte : %s FCFA</info>', $f($this->registre->soldeActuel())));
        $io->note('Faites valider ce solde par le DAF en le comparant au relevé du compte de collecte.');

        return Command::SUCCESS;
    }
}
