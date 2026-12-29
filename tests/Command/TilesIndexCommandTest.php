<?php declare(strict_types=1);

namespace App\Tests\Command;

use App\Service\Tiles\TileIndex;
use App\Tests\Tiles\TileFixtures;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

class TilesIndexCommandTest extends KernelTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TileFixtures::tempDir();
        TileFixtures::setEnv(['TILES_DIR' => $this->dir]);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        TileFixtures::restoreEnv();
        TileFixtures::removeDir($this->dir);
    }

    public function testIndexCommandWritesTheIndex(): void
    {
        TileFixtures::copyTo($this->dir);
        file_put_contents($this->dir . '/kaputt.pmtiles', 'kein Archiv');

        $tester = new CommandTester(new Application(self::bootKernel())->find('app:tiles:index'));
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('3 archives in the index', $tester->getDisplay());
        self::assertStringContainsString('kaputt.pmtiles', $tester->getDisplay());
        self::assertSame(['city', 'region'], array_column((include $this->dir . '/' . TileIndex::FILE)['areas'], 'slug'));
    }

    /**
     * Die übrigen Kommandos laufen in ihren Tests ohne Kernel; hier nur: der Container baut sie zusammen.
     */
    public function testExtractCommandIsWiredAndRejectsBadSlugs(): void
    {
        $application = new Application(self::bootKernel());
        $tester = new CommandTester($application->find('app:tiles:extract'));

        self::assertSame(2, $tester->execute(['slug' => 'Nicht_Erlaubt', '--bbox' => '9.95,53.5,10.05,53.56']));
        self::assertSame([], glob($this->dir . '/*'));

        foreach (['app:tiles:latest', 'app:tiles:upstream'] as $name) {
            self::assertSame($name, $application->find($name)->getName());
        }
    }
}
