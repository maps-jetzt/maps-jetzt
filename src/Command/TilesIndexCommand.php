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
    description: 'Rebuild the tile mirror index from the archives in TILES_DIR',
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
            ->setHeaders(['Slug', 'Kind', 'Version', 'Zoom', 'Name'])
            ->setRows(array_map(static fn (array $area): array => [
                $area['slug'], $area['kind'], $area['version'] ?: '?', $area['minzoom'] . '-' . $area['maxzoom'], $area['name'],
            ], $result['areas']))
            ->render();

        foreach ($result['warnings'] as $warning) {
            $output->writeln("<comment>$warning</comment>");
        }

        $output->writeln(\sprintf('<info>%d archives in the index.</info>', \count($result['areas'])));

        return Command::SUCCESS;
    }
}
