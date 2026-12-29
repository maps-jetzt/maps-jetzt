<?php declare(strict_types=1);

namespace App\Command;

use App\Service\Tiles\PlanetLocator;
use App\Service\Tiles\TileAreaOverview;
use App\Service\Tiles\TileQueue;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * Wer die Gebiete von selbst aktuell halten will, nimmt diesen Befehl in den Cron (täglich).
 * Er fragt nur nach dem neuesten Stand und trägt ein; ausgeschnitten wird in app:tiles:work.
 */
#[AsCommand(
    name: 'app:tiles:refresh',
    description: 'Look up the newest planet version and queue all outdated areas',
)]
class TilesRefreshCommand extends Command
{
    public function __construct(
        private readonly PlanetLocator $planet,
        private readonly TileAreaOverview $overview,
        private readonly TileQueue $queue,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $version = $this->planet->versions()[0];
        } catch (ExceptionInterface|\RuntimeException $exception) {
            $output->writeln('<error>' . $exception->getMessage() . '</error>');

            return Command::FAILURE;
        }

        $overview = $this->overview->build('name');

        if (null !== $overview['unusable']) {
            $output->writeln('<error>TILES_DIR is missing, unreadable or has no index. Is it mounted? Nothing was queued. The index is built by app:tiles:index.</error>');

            return Command::FAILURE;
        }

        $queued = 0;

        foreach ($overview['areas'] as $area) {
            if ($area['due'] && $this->queue->request($area['slug'], $version)) {
                ++$queued;
            } elseif (null !== $area['blocked'] && 'outdated' === $area['status']) {
                $output->writeln(\sprintf('<comment>%s is outdated but cannot be refreshed automatically, the admin area says why.</comment>', $area['slug']));
            }
        }

        $output->writeln(\sprintf('<info>Newest planet version %s, %d areas queued.</info>', $version, $queued));

        return Command::SUCCESS;
    }
}
