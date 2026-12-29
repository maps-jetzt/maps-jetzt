<?php declare(strict_types=1);

namespace App\Command;

use App\Service\Tiles\CityImporter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

#[AsCommand(
    name: 'app:tiles:cities',
    description: 'Fetch the cities from criticalmass.in for the tile admin area',
)]
class TilesCitiesCommand extends Command
{
    public function __construct(private readonly CityImporter $importer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('force', null, InputOption::VALUE_NONE, 'Accept an answer in which more than half of the known cities are missing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $result = $this->importer->import($input->getOption('force'));
        } catch (ExceptionInterface|\RuntimeException $exception) {
            $output->writeln('<error>' . $exception->getMessage() . '</error>');

            return Command::FAILURE;
        }

        $output->writeln(\sprintf('<info>%d cities, %d of them new. %d known ones are missing upstream, %d entries were unusable.</info>', $result['total'], $result['new'], $result['missing'], $result['skipped']));

        return Command::SUCCESS;
    }
}
