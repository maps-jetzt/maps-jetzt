<?php declare(strict_types=1);

namespace App\Tests\Tiles;

use App\Service\Tiles\PmtilesReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

class PmtilesReaderTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = TileFixtures::tempDir();
    }

    protected function tearDown(): void
    {
        TileFixtures::removeDir($this->tmp);
    }

    public static function archives(): array
    {
        return ['world' => ['world'], 'region' => ['region'], 'city' => ['city']];
    }

    public function testTileIdFollowsTheHilbertCurve(): void
    {
        self::assertSame(0, PmtilesReader::zxyToTileId(0, 0, 0));
        self::assertSame([1, 2, 3, 4], [
            PmtilesReader::zxyToTileId(1, 0, 0),
            PmtilesReader::zxyToTileId(1, 0, 1),
            PmtilesReader::zxyToTileId(1, 1, 1),
            PmtilesReader::zxyToTileId(1, 1, 0),
        ]);
        self::assertSame(5, PmtilesReader::zxyToTileId(2, 0, 0));
        // Beispiel aus den Tests von go-pmtiles.
        self::assertSame(19078479, PmtilesReader::zxyToTileId(12, 3423, 1763));
    }

    public function testHeaderAndMetadata(): void
    {
        $reader = new PmtilesReader(TileFixtures::DIR . '/region.pmtiles');
        $header = $reader->header();

        self::assertSame([0, 14], [$header['minZoom'], $header['maxZoom']]);
        self::assertSame([9.8, 53.4, 10.2, 53.6], [$header['minLon'], $header['minLat'], $header['maxLon'], $header['maxLat']]);
        self::assertSame(PmtilesReader::COMPRESSION_GZIP, $header['tileCompression']);
        self::assertSame(PmtilesReader::TILE_TYPE_MVT, $header['tileType']);
        self::assertSame(453, $header['addressedTiles']);

        $metadata = $reader->metadata();
        self::assertSame('2026-12-20', $metadata['osm_date']);
        self::assertSame('water', $metadata['vector_layers'][0]['id']);

        // Negative Koordinaten: vorzeichenbehaftete 32-Bit-Werte.
        self::assertSame(-180.0, new PmtilesReader(TileFixtures::DIR . '/world.pmtiles')->header()['minLon']);
    }

    /**
     * Jede Kachel jedes Archivs, über Wurzel, Blätter und Läufe hinweg.
     */
    #[DataProvider('archives')]
    public function testEveryTileIsFound(string $slug): void
    {
        $reader = new PmtilesReader(TileFixtures::DIR . "/$slug.pmtiles", useApcu: false);
        $tiles = TileFixtures::tiles($slug);

        foreach ($tiles as [$z, $x, $y]) {
            $stored = $reader->getTile($z, $x, $y);
            self::assertNotNull($stored, "$slug $z/$x/$y fehlt");
            self::assertSame(TileFixtures::body($slug, $z, $x, $y), gzdecode($stored), "$slug $z/$x/$y");
        }

        self::assertSame(\count($tiles), $reader->verify());

        foreach (TileFixtures::ARCHIVES[$slug]['holes'] as [$z, $x, $y]) {
            self::assertNull($reader->findTile($z, $x, $y));
        }
    }

    public function testTilesOutsideTheArchiveAreAbsent(): void
    {
        $reader = new PmtilesReader(TileFixtures::DIR . '/region.pmtiles');
        [$x0, $x1, $y0, $y1] = TileFixtures::range(TileFixtures::ARCHIVES['region']['bbox'], 14);

        self::assertNotNull($reader->findTile(14, $x0, $y0));
        self::assertNull($reader->findTile(14, $x0 - 1, $y0));
        self::assertNull($reader->findTile(14, $x1 + 1, $y1));
        self::assertNull($reader->findTile(14, 0, 0));
        self::assertNull($reader->findTile(14, 16383, 16383));
        self::assertNull($reader->findTile(15, 17290, 10586), 'über der größten Zoomstufe');
        self::assertNull($reader->findTile(3, 8, 0), 'x außerhalb der Zoomstufe');
        self::assertNull($reader->findTile(3, -1, 0));
        self::assertNull(new PmtilesReader(TileFixtures::DIR . '/world.pmtiles')->findTile(6, 33, 20), 'Grundkarte endet bei z5');
    }

    public function testFixturesContainLeafDirectoriesAndRuns(): void
    {
        [, $runLengths] = $this->rootDirectory('region');
        self::assertCount(7, $runLengths);
        self::assertSame([0], array_values(array_unique($runLengths)), 'Wurzel von region verweist nur auf Blätter');

        [, $runLengths] = $this->rootDirectory('world');
        self::assertGreaterThan(100, max($runLengths));
    }

    /**
     * Die gepackte Form (APCu) muss für jede ID dasselbe liefern wie die Listen.
     */
    #[DataProvider('archives')]
    public function testPackedDirectoryFindsTheSameEntries(string $slug): void
    {
        $lists = $this->rootDirectory($slug);
        $packed = PmtilesReader::packDirectory($lists);

        self::assertSame(8 * \count($lists[0]), \strlen($packed[0]));
        self::assertNull(PmtilesReader::searchDirectory($packed, -1));

        foreach ($lists[0] as $id) {
            foreach ([$id - 1, $id, $id + 1] as $probe) {
                self::assertSame(PmtilesReader::searchDirectory($lists, $probe), PmtilesReader::searchDirectory($packed, $probe));
            }
        }

        self::assertSame(['', '', '', ''], PmtilesReader::packDirectory([[], [], [], []]));
        self::assertNull(PmtilesReader::searchDirectory(['', '', '', ''], 5));
    }

    public function testOffsetsBeyondFourGigabytesSurvivePacking(): void
    {
        $lists = [[7, 9], [1, 3], [100, 4000000000], [5000000000, 6000000000]];

        self::assertSame([9, 3, 4000000000, 6000000000], PmtilesReader::searchDirectory(PmtilesReader::packDirectory($lists), 11));
    }

    #[RequiresPhpExtension('apcu')]
    public function testDirectoriesFromApcuGiveTheSameTiles(): void
    {
        if (!apcu_enabled()) {
            self::markTestSkipped('APCu ist für die Kommandozeile abgeschaltet (apc.enable_cli).');
        }

        $file = $this->tmp . '/region.pmtiles';
        copy(TileFixtures::DIR . '/region.pmtiles', $file);

        // Der erste Reader füllt den Cache, der zweite liest nur noch daraus.
        foreach ([1, 2] as $round) {
            $reader = new PmtilesReader($file);

            foreach (TileFixtures::tiles('region') as [$z, $x, $y]) {
                self::assertSame(TileFixtures::body('region', $z, $x, $y), gzdecode((string) $reader->getTile($z, $x, $y)), "Runde $round: $z/$x/$y");
            }

            self::assertNull($reader->findTile(...TileFixtures::TILE_REGION_HOLE));
        }

        self::assertIsArray(apcu_fetch('pmtiles:' . $file . ':' . filemtime($file) . ':' . filesize($file)));
    }

    public function testVerifyDetectsTruncatedArchive(): void
    {
        $bytes = file_get_contents(TileFixtures::DIR . '/region.pmtiles');
        file_put_contents($this->tmp . '/short.pmtiles', substr($bytes, 0, \strlen($bytes) - 100));

        $this->expectException(\RuntimeException::class);
        new PmtilesReader($this->tmp . '/short.pmtiles')->verify();
    }

    public function testDamagedDirectoryThrows(): void
    {
        $bytes = file_get_contents(TileFixtures::DIR . '/city.pmtiles');
        // Mitten ins gzip-gepackte Wurzelverzeichnis schreiben.
        file_put_contents($this->tmp . '/damaged.pmtiles', substr_replace($bytes, str_repeat("\xFF", 40), 140, 40));

        $this->expectException(\RuntimeException::class);
        new PmtilesReader($this->tmp . '/damaged.pmtiles')->findTile(...TileFixtures::TILE_IN_BOTH);
    }

    public function testDamagedLeafThrows(): void
    {
        $bytes = file_get_contents(TileFixtures::DIR . '/region.pmtiles');
        $header = new PmtilesReader(TileFixtures::DIR . '/region.pmtiles')->header();
        file_put_contents($this->tmp . '/leaf.pmtiles', substr_replace($bytes, str_repeat("\0", $header['leafDirectoryLength']), $header['leafDirectoryOffset'], $header['leafDirectoryLength']));

        $this->expectException(\RuntimeException::class);
        new PmtilesReader($this->tmp . '/leaf.pmtiles')->findTile(...TileFixtures::TILE_REGION_ONLY);
    }

    public function testTruncatedDirectoryBytesThrow(): void
    {
        $this->expectException(\RuntimeException::class);
        // Drei Einträge angekündigt, aber nur ein Byte Daten.
        PmtilesReader::decodeDirectory("\x03\x01");
    }

    public function testForeignFileThrows(): void
    {
        file_put_contents($this->tmp . '/text.pmtiles', str_repeat('kein Archiv ', 50));

        $this->expectException(\RuntimeException::class);
        new PmtilesReader($this->tmp . '/text.pmtiles')->header();
    }

    public function testMissingFileThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        new PmtilesReader($this->tmp . '/gibt-es-nicht.pmtiles')->findTile(0, 0, 0);
    }

    /**
     * Dekodiert das Wurzelverzeichnis unabhängig vom Reader-Objekt.
     *
     * @return array{0: list<int>, 1: list<int>, 2: list<int>, 3: list<int>}
     */
    private function rootDirectory(string $slug): array
    {
        $file = TileFixtures::DIR . "/$slug.pmtiles";
        $header = new PmtilesReader($file)->header();

        return PmtilesReader::decodeDirectory(gzdecode(file_get_contents($file, false, null, $header['rootDirectoryOffset'], $header['rootDirectoryLength'])));
    }
}
