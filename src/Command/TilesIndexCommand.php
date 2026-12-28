<?php declare(strict_types=1);

namespace App\Command;

use App\Service\Tiles\TileIndexBuilder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:tiles:index',
    description: 'Baut den Index des Kachel-Spiegels aus den Archiven in TILES_DIR neu',
)]
class TilesIndexCommand extends Command
{
    public function __construct(private readonly TileIndexBuilder $builder)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $result = $this->builder->rebuild();

        new Table($output)
            ->setHeaders(['Slug', 'Art', 'Stand', 'Zoom', 'Name'])
            ->setRows(array_map(static fn (array $area): array => [
                $area['slug'], $area['kind'], $area['version'] ?: '?', $area['minzoom'] . '-' . $area['maxzoom'], $area['name'],
            ], $result['areas']))
            ->render();

        foreach ($result['warnings'] as $warning) {
            $output->writeln("<comment>$warning</comment>");
        }

        $output->writeln(\sprintf('<info>%d Archive im Index.</info>', \count($result['areas'])));

        return Command::SUCCESS;
    }
}
