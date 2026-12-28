<?php declare(strict_types=1);

namespace App\Command;

use App\Service\Tiles\PlanetLocator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

#[AsCommand(
    name: 'app:tiles:latest',
    description: 'Nennt die Adresse des neuesten Planet-Archivs von OpenFreeMap',
)]
class TilesLatestCommand extends Command
{
    public function __construct(private readonly PlanetLocator $planet)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            // Nur die Adresse, damit sich die Ausgabe in Skripten weiterverwenden lässt.
            $output->writeln($this->planet->latest());
        } catch (ExceptionInterface|\RuntimeException $exception) {
            $output->writeln('<error>' . $exception->getMessage() . '</error>');

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
