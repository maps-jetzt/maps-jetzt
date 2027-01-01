<?php declare(strict_types=1);

namespace App\Command;

use App\Service\Tiles\TileRequestImporter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Gehört in den Cron (alle fünf Minuten), als der Benutzer, unter dem PHP-FPM läuft.
 * Fehler und Warnungen gehen nach stderr: der Cron verwirft nur die Erfolgsmeldung.
 */
#[AsCommand(
    name: 'app:tiles:stats-flush',
    description: 'Move the logged tile requests into the database',
)]
class TilesStatsFlushCommand extends Command
{
    public function __construct(private readonly TileRequestImporter $importer)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        try {
            $result = $this->importer->flush();
        } catch (\Throwable $exception) {
            // Nichts verloren: die Datei liegt noch da, der nächste Lauf macht weiter.
            $errors->writeln(\sprintf('<error>Flush failed, the next run will retry: %s</error>', $exception->getMessage()));

            return Command::FAILURE;
        }

        if (null === $result) {
            $errors->writeln('<comment>Another flush is still running.</comment>');

            return Command::SUCCESS;
        }

        if ($result['skipped'] > 0) {
            $errors->writeln(\sprintf('<comment>%d unreadable lines skipped.</comment>', $result['skipped']));
        }

        if ($result['full']) {
            $errors->writeln('<comment>The log had reached its size limit, further requests were not counted. Run this command more often.</comment>');
        }

        $output->writeln(\sprintf('<info>%d requests counted.</info>', $result['requests']));

        return Command::SUCCESS;
    }
}
