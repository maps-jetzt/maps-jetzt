<?php declare(strict_types=1);

namespace App\Command;

use App\Service\Tiles\TileIndex;
use App\Service\Tiles\TileRequestLog;
use App\Service\Tiles\TileStatistics;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Helper\TableSeparator;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:tiles:stats',
    description: 'Show how often tiles were requested, per area, in the last 7 and 30 days',
)]
class TilesStatsCommand extends Command
{
    public function __construct(
        private readonly TileStatistics $statistics,
        private readonly TileIndex $index,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('zoom', null, InputOption::VALUE_NONE, 'Split every area by zoom level');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $week = $this->statistics->totalsByZoom(7);
        $month = $this->statistics->totalsByZoom(30);
        // Auch Gebiete ohne eine einzige Anfrage zeigen: gerade die sind für die Auswahl interessant.
        $index = $this->index->data();
        $slugs = array_column(array_filter([$index['base'], ...$index['areas']]), 'slug');
        $totals = $this->statistics->totals(30) + array_fill_keys($slugs, 0);
        // Umleitungen sind kein Gebiet; sie stehen am Ende für sich.
        unset($totals[TileRequestLog::UPSTREAM]);

        $rows = [];

        foreach ([...array_keys($totals), null, TileRequestLog::UPSTREAM] as $area) {
            if (null === $area) {
                $rows[] = new TableSeparator();
                continue;
            }

            $rows[] = [TileRequestLog::UPSTREAM === $area ? 'redirected (no local tile)' : $area, 'all', array_sum($week[$area] ?? []), array_sum($month[$area] ?? [])];

            if ($input->getOption('zoom')) {
                foreach ($month[$area] ?? [] as $zoom => $requests) {
                    $rows[] = ['', $zoom, $week[$area][$zoom] ?? 0, $requests];
                }
            }
        }

        new Table($output)->setHeaders(['Area', 'Zoom', 'Last 7 days', 'Last 30 days'])->setRows($rows)->render();
        $output->writeln('Days are UTC and include today. Requests since the last app:tiles:stats-flush are missing.');

        return Command::SUCCESS;
    }
}
