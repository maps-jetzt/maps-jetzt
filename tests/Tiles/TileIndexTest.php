<?php declare(strict_types=1);

namespace App\Tests\Tiles;

use App\Service\Tiles\TileIndex;
use App\Service\Tiles\TileIndexBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

class TileIndexTest extends TestCase
{
    private string $dir;
    private TileIndex $index;
    private TileIndexBuilder $builder;

    protected function setUp(): void
    {
        $this->dir = TileFixtures::tempDir();
        $this->index = new TileIndex($this->dir);
        $this->builder = new TileIndexBuilder($this->index, $this->dir);
    }

    protected function tearDown(): void
    {
        TileFixtures::removeDir($this->dir);
    }

    public function testMissingIndexMeansNoAreas(): void
    {
        self::assertSame([], $this->index->candidates(3, 4, 2));
        self::assertSame([], $this->index->candidates(...TileFixtures::TILE_IN_BOTH));
        self::assertSame([], $this->index->data()['tilejson']);
    }

    public function testForeignOrOutdatedIndexFileMeansNoAreas(): void
    {
        file_put_contents($this->dir . '/' . TileIndex::FILE, '<?php return "kaputt";');
        self::assertSame([], $this->index->candidates(...TileFixtures::TILE_IN_BOTH));

        file_put_contents($this->dir . '/' . TileIndex::FILE, '<?php return ["format" => 0, "areas" => [["slug" => "alt"]]];');
        self::assertSame([], new TileIndex($this->dir)->candidates(...TileFixtures::TILE_IN_BOTH));
    }

    /**
     * Von außen beschädigt (halb kopiert, von Hand geändert): jede Kachel wäre sonst ein 500.
     */
    public function testUnparsableOrIncompleteIndexFileMeansNoAreasAndIsLogged(): void
    {
        foreach (['<?php return array ( "format" => 1, "areas" => array ( 0 => array ( "slug" =>', '<?php return ["format" => 1];', '<?php return ["format" => 1, "areas" => "x", "grid" => []];'] as $content) {
            file_put_contents($this->dir . '/' . TileIndex::FILE, $content);
            $logger = new class extends AbstractLogger {
                /** @var list<string> */
                public array $errors = [];

                public function log($level, string|\Stringable $message, array $context = []): void
                {
                    $this->errors[] = $level . ': ' . $context['reason'];
                }
            };
            $index = new TileIndex($this->dir, $logger);

            self::assertSame([], $index->candidates(...TileFixtures::TILE_IN_BOTH), $content);
            self::assertSame([], $index->candidates(3, 4, 2), $content);
            self::assertSame([], $index->data()['tilejson']);
            self::assertCount(1, $logger->errors, 'einmal je Anfrage melden, nicht je Zugriff');
            self::assertStringStartsWith('error: ', $logger->errors[0]);
        }
    }

    public function testIndexWithoutOptionalKeysIsCompleted(): void
    {
        file_put_contents($this->dir . '/' . TileIndex::FILE, '<?php return ["format" => 1, "areas" => [], "grid" => []];');

        self::assertSame(['base' => null, 'base_maxzoom' => -1, 'tilejson' => []], array_diff_key($this->index->data(), ['format' => 1, 'areas' => 1, 'grid' => 1]));
        self::assertSame([], $this->index->candidates(0, 0, 0));
    }

    public function testRebuildListsArchivesNewestFirst(): void
    {
        TileFixtures::copyTo($this->dir);
        $result = $this->builder->rebuild();

        self::assertSame([], $result['warnings']);
        self::assertSame(['world', 'city', 'region'], array_column($result['areas'], 'slug'));

        $data = $this->index->data();
        self::assertSame('world', $data['base']['slug']);
        self::assertSame(5, $data['base_maxzoom']);
        self::assertSame(['city', 'region'], array_column($data['areas'], 'slug'));
        self::assertSame(['20261227_080001_pt', '20261220_080001_pt'], array_column($data['areas'], 'version'));
        // city ist per Polygon ausgeschnitten, region per Rechteck.
        self::assertSame([false, true], array_column($data['areas'], 'exact'));
        self::assertSame([8644, 8649, 5294, 5299], $data['areas'][0]['range']);
        self::assertSame('water', $data['tilejson']['vector_layers'][0]['id']);
        self::assertStringContainsString('OpenStreetMap', $data['tilejson']['attribution']);

        // Atomar geschrieben: nur die Indexdatei, keine Reste.
        self::assertSame([], glob($this->dir . '/*.tmp'));
        self::assertFileExists($this->dir . '/' . TileIndex::FILE);
    }

    /**
     * Der Index ist PHP-Code, den jede Kachelanfrage einbindet. Konsole und Tests laufen im
     * Debug-Modus mit umask(0): ohne festes Recht wäre er dann für alle schreibbar.
     */
    public function testIndexFileIsNeverWorldWritable(): void
    {
        $umask = umask(0);

        try {
            $this->builder->rebuild();
        } finally {
            umask($umask);
        }

        clearstatcache();
        self::assertSame('644', decoct(fileperms($this->dir . '/' . TileIndex::FILE) & 0777));
    }

    public function testLowZoomsComeFromTheBaseArchiveOnly(): void
    {
        TileFixtures::copyTo($this->dir);
        $this->builder->rebuild();

        foreach ([[0, 0, 0], [3, 4, 2], [5, 16, 10], [5, 0, 31]] as [$z, $x, $y]) {
            self::assertSame(['world'], $this->slugs($z, $x, $y));
        }
    }

    public function testAreasAnswerAboveTheBaseArchive(): void
    {
        TileFixtures::copyTo($this->dir);
        $this->builder->rebuild();

        self::assertSame(['city', 'region'], $this->slugs(...TileFixtures::TILE_IN_BOTH));
        self::assertSame(['city', 'region'], $this->slugs(...TileFixtures::TILE_CITY_HOLE), 'der Index kennt nur Rechtecke; ob die Kachel fehlt, zeigt erst das Archiv');
        self::assertSame(['region'], $this->slugs(...TileFixtures::TILE_REGION_ONLY));
        self::assertSame([], $this->slugs(...TileFixtures::TILE_OUTSIDE));
        // Gleiche Rasterzelle wie city, aber außerhalb beider Rechtecke.
        self::assertSame([], $this->slugs(14, 8700, 5294));
        self::assertSame(['city', 'region'], $this->slugs(8, 135, 82));
        self::assertSame(['region'], $this->slugs(8, 134, 82));
        self::assertSame([], $this->slugs(8, 136, 82));
    }

    public function testZoomsBetweenBaseAndGridScanAllAreas(): void
    {
        TileFixtures::copyTo($this->dir);
        $this->builder->rebuild();

        // z6 und z7 liegen über der Grundkarte (z5) und unter dem Raster (z8).
        self::assertSame(['city', 'region'], $this->slugs(7, 67, 41));
        self::assertSame(['city', 'region'], $this->slugs(6, 33, 20));
        self::assertSame([], $this->slugs(6, 10, 10));
    }

    public function testWithoutBaseArchiveLowZoomsComeFromAreas(): void
    {
        TileFixtures::copyTo($this->dir, ['region', 'city']);
        $this->builder->rebuild();

        self::assertSame(['city', 'region'], $this->slugs(0, 0, 0));
        self::assertSame(['city', 'region'], $this->slugs(5, 16, 10));
        self::assertSame([], $this->slugs(5, 0, 0));
    }

    public function testZoomsAboveTheMaximumHaveNoCandidates(): void
    {
        TileFixtures::copyTo($this->dir);
        $this->builder->rebuild();

        self::assertSame([], $this->slugs(15, 17294, 10588));
    }

    public function testSameVersionPrefersTheLatestExtraction(): void
    {
        TileFixtures::copyTo($this->dir, ['region', 'city']);
        $this->patchSidecar('city', ['source_version' => '20261220_080001_pt', 'extracted_at' => '2026-12-01T00:00:00+00:00']);
        $this->builder->rebuild();

        self::assertSame(['region', 'city'], $this->slugs(...TileFixtures::TILE_IN_BOTH));
    }

    public function testDamagedAndMisnamedArchivesAreSkippedWithAWarning(): void
    {
        TileFixtures::copyTo($this->dir);
        file_put_contents($this->dir . '/kaputt.pmtiles', 'kein Archiv');
        copy(TileFixtures::DIR . '/city.pmtiles', $this->dir . '/Falscher_Name.pmtiles');

        $result = $this->builder->rebuild();

        self::assertSame(['world', 'city', 'region'], array_column($result['areas'], 'slug'));
        self::assertCount(2, $result['warnings']);
        self::assertStringContainsString('Falscher_Name.pmtiles', $result['warnings'][0]);
        self::assertStringContainsString('kaputt.pmtiles', $result['warnings'][1]);
    }

    public function testTruncatedArchiveIsSkippedWithAWarning(): void
    {
        TileFixtures::copyTo($this->dir, ['city']);
        // Kopf, Verzeichnisse und Metadaten sind da, die Kacheldaten nicht.
        file_put_contents($this->dir . '/halb.pmtiles', substr(file_get_contents(TileFixtures::DIR . '/region.pmtiles'), 0, 3000));

        $result = $this->builder->rebuild();

        self::assertSame(['city'], array_column($result['areas'], 'slug'));
        self::assertCount(1, $result['warnings']);
        self::assertStringContainsString('halb.pmtiles', $result['warnings'][0]);
        self::assertStringContainsString('shorter', $result['warnings'][0]);
    }

    public function testArchiveWithUncompressedTilesIsSkippedWithAWarning(): void
    {
        TileFixtures::copyTo($this->dir, ['city']);
        // Byte 98 des Kopfes ist die Kompression der Kacheln: 1 = keine.
        file_put_contents($this->dir . '/roh.pmtiles', substr_replace(file_get_contents(TileFixtures::DIR . '/city.pmtiles'), "\x01", 98, 1));

        $result = $this->builder->rebuild();

        self::assertSame(['city'], array_column($result['areas'], 'slug'));
        self::assertStringContainsString('roh.pmtiles: only gzip-compressed', $result['warnings'][0]);
    }

    public function testSecondBaseArchiveIsReportedAndTheFirstStays(): void
    {
        TileFixtures::copyTo($this->dir);
        copy(TileFixtures::DIR . '/world.pmtiles', $this->dir . '/zweite.pmtiles');
        copy(TileFixtures::DIR . '/world.json', $this->dir . '/zweite.json');

        $result = $this->builder->rebuild();

        self::assertSame('world', $this->index->data()['base']['slug']);
        self::assertSame(['world', 'city', 'region'], array_column($result['areas'], 'slug'));
        self::assertCount(1, $result['warnings']);
        self::assertStringContainsString('zweite.pmtiles: second base archive', $result['warnings'][0]);
    }

    public static function invalidSidecars(): array
    {
        return [
            'falsche Typen' => ['{"bbox":"foo","source_version":["x"],"name":{"a":1},"extracted_at":[2026]}'],
            'zwei Zahlen' => ['{"bbox":[1,2],"kind":"area"}'],
            'Text statt Zahlen' => ['{"bbox":["a","b","c","d"]}'],
            'verdreht' => ['{"bbox":[10.05,53.5,9.95,53.56]}'],
            'kein Feld, sondern Objekt' => ['{"bbox":{"minLon":9.95,"minLat":53.5,"maxLon":10.05,"maxLat":53.56}}'],
        ];
    }

    /**
     * Eine von Hand verdorbene Begleitdatei darf weder den Aufbau abbrechen (dann bekäme kein
     * Gebiet mehr einen neuen Index) noch ein Gebiet mit unsinnigem Kachelbereich hinterlassen.
     */
    #[DataProvider('invalidSidecars')]
    public function testInvalidSidecarValuesFallBackToTheArchiveHeader(string $sidecar): void
    {
        TileFixtures::copyTo($this->dir, ['region', 'city']);
        file_put_contents($this->dir . '/city.json', $sidecar);

        $result = $this->builder->rebuild();

        self::assertSame(['city.json: bbox is not minLon,minLat,maxLon,maxLat, using the archive header'], $result['warnings']);
        $city = $this->index->data()['areas'][1];
        self::assertSame(['city', 'city', '', ''], [$city['slug'], $city['name'], $city['version'], $city['extracted_at']]);
        self::assertSame([8644, 8649, 5294, 5299], $city['range']);
        self::assertSame(['region', 'city'], $this->slugs(...TileFixtures::TILE_IN_BOTH));
    }

    public function testArchiveWithoutSidecarUsesItsHeader(): void
    {
        copy(TileFixtures::DIR . '/region.pmtiles', $this->dir . '/ohne.pmtiles');
        $result = $this->builder->rebuild();

        self::assertCount(1, $result['warnings']);
        $area = $this->index->candidates(...TileFixtures::TILE_REGION_ONLY)[0];
        self::assertSame(['ohne', 'area', '', false], [$area['slug'], $area['kind'], $area['version'], $area['exact']]);
        self::assertSame([8638, 8656, 5291, 5306], $area['range']);
    }

    public function testReplacedArchiveGetsANewEtagToken(): void
    {
        TileFixtures::copyTo($this->dir, ['city']);
        $this->builder->rebuild();
        $before = $this->index->data()['areas'][0]['etag'];

        touch($this->dir . '/city.pmtiles', time() + 60);
        clearstatcache();
        $this->builder->rebuild();

        self::assertMatchesRegularExpression('/^[a-f0-9]{10}$/', $before);
        self::assertNotSame($before, $this->index->data()['areas'][0]['etag']);
    }

    public function testRebuildCreatesTheDirectory(): void
    {
        $dir = $this->dir . '/neu';
        $result = new TileIndexBuilder(new TileIndex($dir), $dir)->rebuild();

        self::assertSame([], $result['areas']);
        self::assertFileExists($dir . '/' . TileIndex::FILE);

        unlink($dir . '/' . TileIndex::FILE);
        rmdir($dir);
    }

    public function testTileRangeMatchesTheFixtureMath(): void
    {
        foreach (TileFixtures::ARCHIVES as $archive) {
            self::assertSame(TileFixtures::range($archive['bbox'], 14), TileIndexBuilder::tileRange($archive['bbox']));
        }
    }

    /**
     * @return list<string>
     */
    private function slugs(int $z, int $x, int $y): array
    {
        return array_column($this->index->candidates($z, $x, $y), 'slug');
    }

    private function patchSidecar(string $slug, array $values): void
    {
        $file = $this->dir . "/$slug.json";
        file_put_contents($file, json_encode($values + json_decode(file_get_contents($file), true)));
    }
}
