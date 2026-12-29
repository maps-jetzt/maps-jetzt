<?php declare(strict_types=1);

namespace App\Service\Tiles;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Baut den Index für TileIndex aus dem, was im Kachelverzeichnis liegt.
 *
 * Die Archive sind die Wahrheit: Zoomstufen und Kompression kommen aus dem
 * Archivkopf, Name, Art, Rechteck und Stand aus der Begleitdatei <slug>.json.
 * Unlesbare Archive werden mit einer Warnung ausgelassen, statt den Aufbau
 * abzubrechen.
 */
final class TileIndexBuilder
{
    /** Mit D: ohne den Schalter ließe "$" einen Zeilenumbruch am Ende durch. */
    public const string SLUG_PATTERN = '/^[a-z0-9-]+$/D';

    public function __construct(
        private readonly TileIndex $index,
        #[Autowire('%tiles.dir%')]
        private readonly string $dir,
    ) {
    }

    /**
     * @return array{areas: list<array<string, mixed>>, warnings: list<string>}
     */
    public function rebuild(): array
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            throw new \RuntimeException('Cannot create tile directory: ' . $this->dir);
        }

        $found = [];
        $warnings = [];

        foreach (glob($this->dir . '/*.pmtiles') ?: [] as $file) {
            $slug = basename($file, '.pmtiles');

            if (1 !== preg_match(self::SLUG_PATTERN, $slug)) {
                $warnings[] = \sprintf('%s: file name is not a valid slug, skipped', basename($file));
                continue;
            }

            try {
                $found[] = $this->describe($file, $slug, $warnings);
            } catch (\Throwable $exception) {
                // Auch Unerwartetes trifft nur dieses eine Archiv, nicht den Index aller anderen.
                $warnings[] = \sprintf('%s: %s, skipped', basename($file), $exception->getMessage());
            }
        }

        // Neuester Stand zuerst; bei gleichem Stand das zuletzt ausgeschnittene Gebiet.
        usort($found, static fn (array $a, array $b): int => [$b['area']['version'], $b['area']['extracted_at'], $a['area']['slug']] <=> [$a['area']['version'], $a['area']['extracted_at'], $b['area']['slug']]);

        $base = null;
        $areas = [];
        $grid = [];
        $tileJson = [];

        foreach ($found as ['area' => $area, 'metadata' => $metadata]) {
            if ([] === $tileJson && isset($metadata['vector_layers'])) {
                $tileJson = ['attribution' => (string) ($metadata['attribution'] ?? ''), 'vector_layers' => $metadata['vector_layers']];
            }

            if ('base' === $area['kind']) {
                $base ??= $area;

                if ($base !== $area) {
                    $warnings[] = \sprintf('%s.pmtiles: second base archive, %s stays in use', $area['slug'], $base['slug']);
                }

                continue;
            }

            $id = \count($areas);
            $areas[] = $area;
            $shift = TileIndex::MAX_ZOOM - TileIndex::GRID_ZOOM;

            for ($x = $area['range'][0] >> $shift; $x <= $area['range'][1] >> $shift; ++$x) {
                for ($y = $area['range'][2] >> $shift; $y <= $area['range'][3] >> $shift; ++$y) {
                    $grid[($x << TileIndex::GRID_ZOOM) | $y][] = $id;
                }
            }
        }

        $data = [
            'format' => TileIndex::FORMAT,
            'built_at' => date(\DATE_ATOM),
            'base' => $base,
            'base_maxzoom' => $base['maxzoom'] ?? -1,
            'areas' => $areas,
            'grid' => $grid,
            'tilejson' => $tileJson,
        ];

        $file = $this->dir . '/' . TileIndex::FILE;
        self::writeAtomically($file, '<?php return ' . var_export($data, true) . ";\n");

        // Hilft nur im selben Prozess bzw. bei gemeinsamem OPcache; PHP-FPM hat
        // einen eigenen und merkt die Änderung über validate_timestamps oder einen Reload.
        if (\function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }

        $this->index->reset();

        return ['areas' => null === $base ? $areas : [$base, ...$areas], 'warnings' => $warnings];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function readSidecar(string $slug): ?array
    {
        $json = @file_get_contents($this->dir . '/' . $slug . '.json');
        $sidecar = false === $json ? null : json_decode($json, true);

        return \is_array($sidecar) ? $sidecar : null;
    }

    /**
     * Erst daneben schreiben, dann umbenennen: Leser sehen nie eine halbe Datei.
     */
    public static function writeAtomically(string $file, string $content): void
    {
        $temporary = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';

        // Festes Recht statt umask: im Debug-Modus setzt Symfony die auf 0, und der Index ist PHP-Code.
        if (false === @file_put_contents($temporary, $content) || !@chmod($temporary, 0644) || !@rename($temporary, $file)) {
            @unlink($temporary);

            throw new \RuntimeException('Cannot write: ' . $file);
        }
    }

    /**
     * Kachelbereich des Rechtecks auf der größten Zoomstufe: x0, x1, y0, y1.
     * Dieselbe Rechnung wie "pmtiles extract --bbox": jede berührte Kachel zählt.
     *
     * @param array{0: float|int, 1: float|int, 2: float|int, 3: float|int} $bbox minLon, minLat, maxLon, maxLat
     *
     * @return array{0: int, 1: int, 2: int, 3: int}
     */
    public static function tileRange(array $bbox): array
    {
        $tiles = 1 << TileIndex::MAX_ZOOM;
        $clamp = static fn (float $value): int => max(0, min($tiles - 1, (int) floor($value * $tiles)));
        $x = static fn (float $lon): int => $clamp(($lon + 180) / 360);
        $y = static fn (float $lat): int => $clamp((1 - asinh(tan(deg2rad(max(-85.0511287, min(85.0511287, $lat))))) / M_PI) / 2);

        return [$x((float) $bbox[0]), $x((float) $bbox[2]), $y((float) $bbox[3]), $y((float) $bbox[1])];
    }

    /**
     * Was der Index über ein Archiv wissen muss. Wirft, wenn es fehlt oder sich nicht ausliefern lässt.
     *
     * @param list<string> $warnings
     *
     * @return array{area: array<string, mixed>, metadata: array<string, mixed>}
     */
    public function describe(string $file, string $slug, array &$warnings): array
    {
        $reader = new PmtilesReader($file, useApcu: false);
        $header = $reader->header();
        // Ein abgeschnittenes Archiv würde sonst Kandidat und fiele erst bei jeder einzelnen Kachel auf.
        $reader->assertComplete();
        $metadata = $reader->metadata();

        // Die Auslieferung reicht die gepackten Bytes durch; etwas anderes als gzip liefert OpenFreeMap nicht.
        if (PmtilesReader::TILE_TYPE_MVT !== $header['tileType'] || PmtilesReader::COMPRESSION_GZIP !== $header['tileCompression']) {
            throw new \RuntimeException('only gzip-compressed vector tiles are supported');
        }

        $sidecar = $this->readSidecar($slug);

        if (null === $sidecar) {
            $warnings[] = \sprintf('%s: no sidecar %s.json, using the archive header', basename($file), $slug);
            $sidecar = [];
        }

        // Begleitdateien lassen sich von Hand ändern: nur übernehmen, was die erwartete Form hat.
        $text = static fn (string $key, string $default = ''): string => \is_scalar($sidecar[$key] ?? null) ? (string) $sidecar[$key] : $default;
        $bbox = $sidecar['bbox'] ?? null;

        if (!\is_array($bbox) || !array_is_list($bbox) || 4 !== \count($bbox) || $bbox !== array_filter($bbox, is_numeric(...)) || $bbox[0] >= $bbox[2] || $bbox[1] >= $bbox[3]) {
            if (null !== $bbox) {
                $warnings[] = \sprintf('%s.json: bbox is not minLon,minLat,maxLon,maxLat, using the archive header', $slug);
            }

            $bbox = [$header['minLon'], $header['minLat'], $header['maxLon'], $header['maxLat']];
        }

        $version = $text('source_version');

        return [
            'area' => [
                'slug' => $slug,
                'name' => $text('name', $slug),
                'kind' => 'base' === ($sidecar['kind'] ?? null) ? 'base' : 'area',
                'version' => $version,
                'extracted_at' => $text('extracted_at'),
                // Teil des ETags: ändert sich mit jedem ersetzten Archiv, auch bei gleichem Stand.
                'etag' => substr(hash('xxh3', $slug . '|' . $version . '|' . filemtime($file) . '|' . filesize($file)), 0, 10),
                'minzoom' => $header['minZoom'],
                'maxzoom' => $header['maxZoom'],
                'range' => self::tileRange($bbox),
                // Per Rechteck ausgeschnitten: was dort fehlt, fehlt auch in der Quelle.
                'exact' => false === ($sidecar['region'] ?? null),
            ],
            'metadata' => $metadata,
        ];
    }
}
