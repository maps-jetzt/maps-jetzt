<?php declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\TilesUpstreamCommand;
use App\Service\Tiles\UpstreamTemplate;
use App\Tests\Tiles\TileFixtures;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class TilesUpstreamCommandTest extends TestCase
{
    private const string TEMPLATE = 'https://tiles.openfreemap.org/planet/20261227_080001_pt/{z}/{x}/{y}.pbf';

    private string $dir;
    private UpstreamTemplate $upstream;

    protected function setUp(): void
    {
        $this->dir = TileFixtures::tempDir();
        $this->upstream = new UpstreamTemplate($this->dir, 3600);
    }

    protected function tearDown(): void
    {
        TileFixtures::removeDir($this->dir);
    }

    public function testStoresTheTemplateFromTheTileJson(): void
    {
        $requested = [];
        $tester = $this->execute(function (string $method, string $url) use (&$requested): MockResponse {
            $requested[] = "$method $url";

            return new MockResponse(json_encode(['tilejson' => '3.0.0', 'tiles' => [self::TEMPLATE]]));
        });

        $tester->assertCommandIsSuccessful();
        self::assertSame(['GET https://tiles.example.test/planet'], $requested);
        self::assertSame('https://tiles.openfreemap.org/planet/20261227_080001_pt/14/8800/5373.pbf', $this->upstream->tileUrl(14, 8800, 5373));
        self::assertEqualsWithDelta(time(), $this->upstream->read()['fetched_at'], 5);
        self::assertSame([], glob($this->dir . '/*.tmp'));
    }

    public function testFailureKeepsThePreviousTemplate(): void
    {
        $this->upstream->store(self::TEMPLATE);

        foreach ([
            new MockResponse('', ['http_code' => 503]),
            new MockResponse('kein JSON'),
            new MockResponse(json_encode(['tiles' => []])),
            new MockResponse(json_encode(['tiles' => ['http://unverschluesselt.example/{z}/{x}/{y}.pbf']])),
            new MockResponse(json_encode(['tiles' => ['https://ohne-platzhalter.example/tiles.pbf']])),
        ] as $response) {
            $tester = $this->execute(static fn (): MockResponse => $response);

            self::assertSame(1, $tester->getStatusCode());
            self::assertSame(self::TEMPLATE, $this->upstream->read()['template']);
        }
    }

    public function testUnknownAndExpiredTemplatesGiveNoUrl(): void
    {
        self::assertNull($this->upstream->tileUrl(1, 0, 0));

        $this->upstream->store(self::TEMPLATE);
        self::assertNotNull($this->upstream->tileUrl(1, 0, 0));
        self::assertNull(new UpstreamTemplate($this->dir, -1)->tileUrl(1, 0, 0));
    }

    /**
     * Mit APCu liest nicht mehr jede Umleitung die Datei; das Alter der Vorlage zählt trotzdem.
     */
    #[RequiresPhpExtension('apcu')]
    public function testTemplateIsKeptInApcuButStillExpires(): void
    {
        if (!apcu_enabled()) {
            self::markTestSkipped('APCu ist für die Kommandozeile abgeschaltet (apc.enable_cli).');
        }

        $other = 'https://tiles.example.test/planet/20270103_080001_pt/{z}/{x}/{y}.pbf';
        $this->upstream->store(self::TEMPLATE);
        self::assertStringContainsString('20261227_080001_pt', (string) $this->upstream->tileUrl(1, 0, 0));

        // An store() vorbei geschrieben, wie es app:tiles:upstream aus Sicht der Web-Prozesse tut.
        file_put_contents($this->dir . '/' . UpstreamTemplate::FILE, json_encode(['template' => $other, 'fetched_at' => time()]));
        self::assertStringContainsString('20261227_080001_pt', (string) $this->upstream->tileUrl(1, 0, 0), 'kommt aus APCu, nicht aus der Datei');
        self::assertNull(new UpstreamTemplate($this->dir, -1)->tileUrl(1, 0, 0), 'abgelaufen bleibt abgelaufen');

        // Im eigenen Prozess gilt eine neu gespeicherte Vorlage sofort.
        $this->upstream->store($other);
        self::assertSame('https://tiles.example.test/planet/20270103_080001_pt/1/0/0.pbf', $this->upstream->tileUrl(1, 0, 0));
    }

    private function execute(callable $responses): CommandTester
    {
        $tester = new CommandTester(new TilesUpstreamCommand(new MockHttpClient($responses), $this->upstream, 'https://tiles.example.test/planet'));
        $tester->execute([]);

        return $tester;
    }
}
