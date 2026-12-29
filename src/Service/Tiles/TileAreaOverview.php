<?php declare(strict_types=1);

namespace App\Service\Tiles;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Alle Gebiete mit Alter, Größe, Anfragen und Zustand für den Adminbereich.
 *
 * Maßgeblich ist wie beim Index, was im Kachelverzeichnis liegt. Dazu kommen
 * Gebiete, die nur noch der Index, eine Begleitdatei oder die Statistik kennt:
 * gerade ein verschwundenes Archiv soll auffallen.
 */
final class TileAreaOverview
{
    public const array SORTS = ['week', 'month', 'name', 'age', 'size', 'status'];
    /** Zustände, der dringendste zuerst. */
    private const array STATUSES = ['damaged', 'missing', 'unindexed', 'outdated', 'unknown', 'current', 'removed'];

    public function __construct(
        private readonly TileIndex $index,
        private readonly TileIndexBuilder $builder,
        private readonly TileStatistics $statistics,
        private readonly PlanetLocator $planet,
        #[Autowire('%tiles.dir%')]
        private readonly string $dir,
    ) {
    }

    /**
     * @return array{areas: list<array{slug: string, name: string, kind: string, version: string, date: ?\DateTimeImmutable, days: ?int, size: ?int, week: int, month: int, status: string}>, unusable: ?string, redirected: array{week: int, month: int}, total: array{week: int, month: int}, planet: array{version: string, date: ?\DateTimeImmutable, checked_at: int}|null}
     */
    public function build(string $sort): array
    {
        $week = $this->statistics->totals(7);
        $month = $this->statistics->totals(30);
        $planet = $this->planet->lastKnown();
        $index = $this->index->data();
        $indexed = array_column(array_filter([$index['base'], ...$index['areas']]), null, 'slug');

        $files = array_map(static fn (string $file): string => pathinfo($file, \PATHINFO_FILENAME), [...glob($this->dir . '/*.pmtiles') ?: [], ...glob($this->dir . '/*.json') ?: []]);
        // array_keys macht aus einem Slug wie "2026" eine Zahl.
        $slugs = array_map(strval(...), array_unique([...array_keys($indexed), ...$files, ...array_keys($month)]));
        $areas = [];

        foreach ($slugs as $slug) {
            if (1 === preg_match(TileIndexBuilder::SLUG_PATTERN, $slug)) {
                $areas[] = $this->describe($slug, $indexed[$slug] ?? null, $planet['version'] ?? null) + ['week' => $week[$slug] ?? 0, 'month' => $month[$slug] ?? 0];
            }
        }

        // Je Spalte die Richtung, in der das Interessante oben steht.
        $key = match ($sort) {
            'month' => static fn (array $area): array => [-$area['month'], -$area['week']],
            'name' => static fn (array $area): array => [],
            'age' => static fn (array $area): array => [-($area['days'] ?? -1)],
            'size' => static fn (array $area): array => [-($area['size'] ?? -1)],
            'status' => static fn (array $area): array => [array_search($area['status'], self::STATUSES, true), -$area['week']],
            default => static fn (array $area): array => [-$area['week'], -$area['month']],
        };
        usort($areas, static fn (array $a, array $b): int => [...$key($a), mb_strtolower($a['name'])] <=> [...$key($b), mb_strtolower($b['name'])]);

        return [
            'areas' => $areas,
            // Dann liefert der Spiegel gar nichts aus, und nicht die einzelnen Gebiete sind das Problem.
            'unusable' => match (true) {
                !is_dir($this->dir) || !is_readable($this->dir) || !is_executable($this->dir) => 'directory',
                [] !== $areas && !is_file($this->dir . '/' . TileIndex::FILE) => 'index',
                default => null,
            },
            'redirected' => ['week' => $week[TileRequestLog::UPSTREAM] ?? 0, 'month' => $month[TileRequestLog::UPSTREAM] ?? 0],
            'total' => ['week' => array_sum($week), 'month' => array_sum($month)],
            'planet' => null === $planet ? null : $planet + ['date' => self::date($planet['version'])],
        ];
    }

    /**
     * @param array<string, mixed>|null $indexed
     *
     * @return array<string, mixed>
     */
    private function describe(string $slug, ?array $indexed, ?string $newest): array
    {
        $file = $this->index->archivePath($slug);
        $sidecar = $this->builder->readSidecar($slug);
        $warnings = [];

        try {
            $area = $this->builder->describe($file, $slug, $warnings)['area'];
            // Der ETag nennt Archivdatei und Stand: weicht er ab, kennt der Index noch den Vorgänger.
            $status = match (true) {
                ($indexed['etag'] ?? null) !== $area['etag'] => 'unindexed',
                '' === $area['version'] || null === $newest => 'unknown',
                $area['version'] < $newest => 'outdated',
                default => 'current',
            };
        } catch (\Throwable) {
            $known = $indexed ?? $sidecar ?? [];
            $area = [
                'name' => \is_string($known['name'] ?? null) ? $known['name'] : $slug,
                'kind' => 'base' === ($known['kind'] ?? null) ? 'base' : 'area',
                'version' => $indexed['version'] ?? (\is_string($known['source_version'] ?? null) ? $known['source_version'] : ''),
            ];
            // Weder Archiv noch Begleitdatei noch Index: absichtlich gelöscht, nur die Statistik kennt es noch.
            $status = is_file($file) ? 'damaged' : (null === $indexed && null === $sidecar ? 'removed' : 'missing');
        }

        $date = self::date($area['version']);

        return [
            'slug' => $slug,
            'name' => $area['name'],
            'kind' => $area['kind'],
            'version' => $area['version'],
            'date' => $date,
            'days' => null === $date ? null : (int) $date->diff(new \DateTimeImmutable('today', new \DateTimeZone('UTC')))->format('%r%a'),
            'size' => is_file($file) ? (int) filesize($file) : null,
            'status' => $status,
        ];
    }

    /**
     * Tag des Planet-Stands, z. B. 20261227_080001_pt.
     */
    private static function date(string $version): ?\DateTimeImmutable
    {
        return 1 === preg_match('/^\d{8}(?=_)/', $version, $match) ? \DateTimeImmutable::createFromFormat('!Ymd', $match[0], new \DateTimeZone('UTC')) ?: null : null;
    }
}
