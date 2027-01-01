<?php declare(strict_types=1);

namespace App\Service\Tiles;

use App\Entity\TileCity;
use App\Repository\TileCityRepository;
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
    private const array STATUSES = ['damaged', 'missing', 'pending', 'unindexed', 'outdated', 'unknown', 'current', 'removed'];

    public function __construct(
        private readonly TileIndex $index,
        private readonly TileIndexBuilder $builder,
        private readonly TileStatistics $statistics,
        private readonly PlanetLocator $planet,
        private readonly TileCityRepository $cities,
        private readonly TileQueue $queue,
        private readonly TileAreaParameters $parameters,
        #[Autowire('%tiles.dir%')]
        private readonly string $dir,
    ) {
    }

    /**
     * @return array{areas: list<array{slug: string, name: string, kind: string, version: string, date: ?\DateTimeImmutable, days: ?int, size: ?int, week: int, month: int, status: string, city: ?TileCity, job: ?array<string, mixed>, blocked: ?string, due: bool}>, due: int, idle: bool, unusable: ?string, redirected: array{week: int, month: int}, total: array{week: int, month: int}, planet: array{version: string, date: ?\DateTimeImmutable, checked_at: int}|null}
     */
    public function build(string $sort): array
    {
        $week = $this->statistics->totals(7);
        $month = $this->statistics->totals(30);
        $planet = $this->planet->lastKnown();
        $index = $this->index->data();
        $indexed = array_column(array_filter([$index['base'], ...$index['areas']]), null, 'slug');

        $cities = $this->cities->decided();
        $mirrored = array_filter($cities, static fn (TileCity $city): bool => true === $city->isMirrored());
        $jobs = $this->queue->all();

        $files = array_map(static fn (string $file): string => pathinfo($file, \PATHINFO_FILENAME), [...glob($this->dir . '/*.pmtiles') ?: [], ...glob($this->dir . '/*.json') ?: []]);
        // array_keys macht aus einem Slug wie "2026" eine Zahl.
        $slugs = array_map(strval(...), array_unique([...array_keys($indexed), ...$files, ...array_keys($month), ...array_keys($mirrored)]));
        $areas = [];

        foreach ($slugs as $slug) {
            if (1 === preg_match(TileIndexBuilder::SLUG_PATTERN, $slug)) {
                $areas[] = $this->describe($slug, $indexed[$slug] ?? null, $planet['version'] ?? null, $cities[$slug] ?? null, $jobs[$slug] ?? null) + ['week' => $week[$slug] ?? 0, 'month' => $month[$slug] ?? 0];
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
            'due' => \count(array_filter($areas, static fn (array $area): bool => $area['due'])),
            // Fällige Aufträge, aber seit einer Viertelstunde arbeitet niemand. Ein Auftrag, der "läuft", zählt nur begrenzt:
            // liefe der Cronjob noch, hätte er den eines abgestürzten Laufs längst wieder aufgenommen.
            'idle' => [] === ($running = array_filter($jobs, static fn (array $job): bool => 'running' === $job['status']))
                ? array_any($jobs, static fn (array $job): bool => 'waiting' === $job['status'] && $job['not_before'] < time() - 900)
                : array_any($running, static fn (array $job): bool => $job['started_at'] < time() - 3 * 3600),
            // Dann liefert der Spiegel gar nichts aus, und nicht die einzelnen Gebiete sind das Problem.
            'unusable' => match (true) {
                !is_dir($this->dir) || !is_readable($this->dir) || !is_executable($this->dir) => 'directory',
                // Auch auf einem neuen Server: ohne Index arbeitet app:tiles:work nichts ab.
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
     * @param array<string, mixed>|null $job
     *
     * @return array<string, mixed>
     */
    private function describe(string $slug, ?array $indexed, ?string $newest, ?TileCity $city, ?array $job): array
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
                'name' => \is_string($known['name'] ?? null) ? $known['name'] : $city?->getName() ?? $slug,
                'kind' => 'base' === ($known['kind'] ?? null) ? 'base' : 'area',
                'version' => $indexed['version'] ?? (\is_string($known['source_version'] ?? null) ? $known['source_version'] : ''),
            ];
            $status = match (true) {
                is_file($file) => 'damaged',
                null !== $indexed, null !== $sidecar => 'missing',
                // Gewählt, aber noch nie ausgeschnitten – oder doch, und das Archiv ist weg.
                true === $city?->isMirrored() => 'done' === ($job['status'] ?? null) ? 'missing' : 'pending',
                // Absichtlich gelöscht, nur die Statistik kennt es noch.
                default => 'removed',
            };
        }

        $blocked = null;

        try {
            $this->parameters->resolve($slug, $city);
        } catch (TileAreaNotRefreshable $exception) {
            $blocked = $exception->german;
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
            'city' => $city,
            'job' => $job,
            'blocked' => $blocked,
            // Was "alle veralteten" anfordert. Abgewählte Städte nicht, und ein verschwundenes Archiv nur, wenn die Stadt gewählt ist.
            'due' => null === $blocked && false !== $city?->isMirrored() && !\in_array($job['status'] ?? null, ['waiting', 'running'], true)
                && ('outdated' === $status || (null !== $city && \in_array($status, ['missing', 'damaged', 'pending'], true))),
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
