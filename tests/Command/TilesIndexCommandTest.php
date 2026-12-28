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
        $_SERVER['TILES_DIR'] = $this->dir;
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        unset($_SERVER['TILES_DIR']);
        TileFixtures::removeDir($this->dir);
    }

    public function testIndexCommandWritesTheIndex(): void
    {
        TileFixtures::copyTo($this->dir);
        file_put_contents($this->dir . '/kaputt.pmtiles', 'kein Archiv');

        $tester = new CommandTester(new Application(self::bootKernel())->find('app:tiles:index'));
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('3 Archive im Index', $tester->getDisplay());
        self::assertStringContainsString('kaputt.pmtiles', $tester->getDisplay());
        self::assertSame(['city', 'region'], array_column((include $this->dir . '/' . TileIndex::FILE)['areas'], 'slug'));
    }
}
