<?php declare(strict_types=1);

namespace App\Command;

use App\Service\Tiles\PlanetLocator;
use App\Service\Tiles\TileExtractor;
use App\Service\Tiles\TileIndex;
use App\Service\Tiles\TileIndexBuilder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * Schneidet mit go-pmtiles ein Gebiet aus dem Planet-Archiv von OpenFreeMap.
 */
#[AsCommand(
    name: 'app:tiles:extract',
    description: 'Extract an area from the planet archive and add it to the tile mirror',
)]
class TilesExtractCommand extends Command
{
    public function __construct(
        private readonly TileIndexBuilder $builder,
        private readonly PlanetLocator $planet,
        private readonly TileExtractor $extractor,
        #[Autowire('%env(TILES_SOURCE)%')]
        private readonly string $defaultSource,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('slug', InputArgument::REQUIRED, 'Area identifier, also used as file name ([a-z0-9-]+)')
            ->addOption('bbox', null, InputOption::VALUE_REQUIRED, 'Bounding box: minLon,minLat,maxLon,maxLat')
            ->addOption('region', null, InputOption::VALUE_REQUIRED, 'GeoJSON file with a polygon, instead of (or in addition to) --bbox')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Display name (default: the slug)')
            ->addOption('kind', null, InputOption::VALUE_REQUIRED, '"area" or "base" (world-wide archive for the low zoom levels)', 'area')
            ->addOption('minzoom', null, InputOption::VALUE_REQUIRED, 'Minimum zoom level')
            ->addOption('maxzoom', null, InputOption::VALUE_REQUIRED, 'Maximum zoom level (default for "base": ' . TileExtractor::BASE_MAXZOOM . ')')
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'Planet archive as URL or path, "latest" looks up the newest version (default: TILES_SOURCE)')
            ->addOption('criticalmass-id', null, InputOption::VALUE_REQUIRED, 'City id at criticalmass.in')
            ->addOption('criticalmass-slug', null, InputOption::VALUE_REQUIRED, 'City slug at criticalmass.in')
            ->addOption('no-index', null, InputOption::VALUE_NONE, 'Do not rebuild the index (for a batch of extractions: run app:tiles:index once at the end)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $slug = (string) $input->getArgument('slug');
        $kind = (string) $input->getOption('kind');
        $region = $input->getOption('region');

        try {
            // Der Slug wird Dateiname: nichts durchlassen, was aus dem Verzeichnis herausführt.
            if (1 !== preg_match(TileIndexBuilder::SLUG_PATTERN, $slug)) {
                throw new \InvalidArgumentException('Invalid slug, allowed is [a-z0-9-]+: ' . $slug);
            }

            if (!\in_array($kind, ['area', 'base'], true)) {
                throw new \InvalidArgumentException('--kind must be "area" or "base".');
            }

            if (null !== $region && !is_file($region)) {
                throw new \InvalidArgumentException('--region: file not found: ' . $region);
            }

            $bbox = self::parseBbox($input->getOption('bbox'));

            if ('area' === $kind && null === $bbox && null === $region) {
                throw new \InvalidArgumentException('An area needs --bbox or --region.');
            }

            $zooms = [];

            foreach (['minzoom', 'maxzoom'] as $option) {
                $value = $input->getOption($option) ?? ('base' === $kind && 'maxzoom' === $option ? (string) TileExtractor::BASE_MAXZOOM : null);

                if (null !== $value && (!ctype_digit($value) || (int) $value > TileIndex::MAX_ZOOM)) {
                    throw new \InvalidArgumentException("--$option must be between 0 and 14.");
                }

                $zooms[$option] = null === $value ? null : (int) $value;
            }
        } catch (\InvalidArgumentException $exception) {
            $output->writeln('<error>' . $exception->getMessage() . '</error>');

            return Command::INVALID;
        }

        try {
            $source = (string) ($input->getOption('source') ?? $this->defaultSource);

            if ('' === $source || 'latest' === $source) {
                $source = $this->planet->latest();
                $output->writeln("Latest planet: <info>$source</info>");
            }

            $id = $input->getOption('criticalmass-id');
            $city = $input->getOption('criticalmass-slug');
            $sidecar = $this->extractor->extract($source, [
                'slug' => $slug,
                'name' => (string) ($input->getOption('name') ?? $slug),
                'kind' => $kind,
                'bbox' => $bbox,
                'minzoom' => $zooms['minzoom'],
                'maxzoom' => $zooms['maxzoom'],
                'criticalmass' => null === $id && null === $city ? null : ['id' => null === $id ? null : (int) $id, 'slug' => $city],
            ], static fn (string $text) => $output->write($text, false, OutputInterface::OUTPUT_RAW), $region);

            // Jeder neue Index lässt im OPcache der Web-Prozesse den alten als Abfall zurück (bei 400
            // Gebieten 317 KB): eine Runde über alle Gebiete baut ihn besser einmal am Ende.
            $result = $input->getOption('no-index') ? null : $this->builder->rebuild();
        } catch (ExceptionInterface|\RuntimeException $exception) {
            $output->writeln('<error>' . $exception->getMessage() . '</error>');

            return Command::FAILURE;
        }

        foreach ($result['warnings'] ?? [] as $warning) {
            $output->writeln("<comment>$warning</comment>");
        }

        $output->writeln(\sprintf(
            '<info>%s: %d tiles, %.1f MB, version %s. %s</info>',
            $slug,
            $sidecar['tile_count'],
            $sidecar['file_size'] / 1048576,
            $sidecar['source_version'] ?? 'unknown',
            null === $result ? 'Index not rebuilt, run app:tiles:index.' : \count($result['areas']) . ' archives in the index.',
        ));

        return Command::SUCCESS;
    }

    /**
     * @return array{0: float, 1: float, 2: float, 3: float}|null
     */
    private static function parseBbox(?string $option): ?array
    {
        if (null === $option) {
            return null;
        }

        $parts = explode(',', $option);

        if (4 !== \count($parts) || $parts !== array_filter($parts, is_numeric(...))) {
            throw new \InvalidArgumentException('--bbox expects four numbers: minLon,minLat,maxLon,maxLat');
        }

        $bbox = array_map(floatval(...), $parts);

        if (!TileExtractor::isValidBbox($bbox)) {
            throw new \InvalidArgumentException('--bbox is out of range or reversed: minLon,minLat,maxLon,maxLat');
        }

        return $bbox;
    }
}
