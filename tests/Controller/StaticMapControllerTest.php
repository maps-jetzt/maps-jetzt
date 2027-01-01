<?php declare(strict_types=1);

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class StaticMapControllerTest extends WebTestCase
{
    private const array AUTH = ['HTTP_AUTHORIZATION' => 'Bearer test-token-b'];

    private const array MARKER_MAP = [
        'width' => 300,
        'height' => 120,
        'elements' => [
            ['type' => 'marker', 'lat' => 48.79687, 'lon' => 9.20515, 'icon' => 'bicycle'],
            ['type' => 'polyline', 'data' => 'myyeI}r_|@aCyAg@qPOkYO_H_LtB', 'color' => '#0000FF'],
        ],
    ];

    public function testGenerateWithoutTokenIsRejected(): void
    {
        $client = static::createClient();
        $this->postJson($client, self::MARKER_MAP, []);

        self::assertSame(401, $client->getResponse()->getStatusCode());
    }

    public function testGenerateWithWrongTokenIsRejected(): void
    {
        $client = static::createClient();
        $this->postJson($client, self::MARKER_MAP, ['HTTP_AUTHORIZATION' => 'Bearer falsch']);

        self::assertSame(401, $client->getResponse()->getStatusCode());
    }

    public function testDeleteWithoutTokenIsRejected(): void
    {
        $client = static::createClient();
        $client->request('DELETE', '/api/maps/00000000000000000000000000000000.png');

        self::assertSame(401, $client->getResponse()->getStatusCode());
    }

    public function testUnknownFormatIsRejected(): void
    {
        $client = static::createClient();
        $this->postJson($client, self::MARKER_MAP + ['format' => 'gif'], self::AUTH);

        self::assertSame(400, $client->getResponse()->getStatusCode());
    }

    /**
     * Zeichnet wirklich: Marker, Linie und die Namensnennung mit der
     * mitgelieferten Schrift. Kacheln fallen auf Platzhalter zurueck.
     */
    public function testGenerateWebpAndServeIt(): void
    {
        $client = static::createClient();
        $map = self::MARKER_MAP;
        $map['width'] = 300 + random_int(0, 50);
        $this->postJson($client, $map + ['format' => 'webp'], self::AUTH);

        self::assertSame(200, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
        $url = json_decode((string) $client->getResponse()->getContent(), true)['url'];
        self::assertMatchesRegularExpression('#/maps/[a-f0-9]{32}\.webp$#', $url);

        $path = (string) parse_url($url, PHP_URL_PATH);
        $file = static::getContainer()->getParameter('kernel.project_dir') . '/public' . $path;
        self::assertFileExists($file);
        self::assertSame([$map['width'], 120], array_slice(getimagesize($file), 0, 2));
        self::assertSame([], glob(dirname($file) . '/*.tmp'));

        $client->request('GET', $path);
        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertSame('image/webp', $client->getResponse()->headers->get('Content-Type'));

        unlink($file);
    }

    private function postJson($client, array $body, array $server): void
    {
        $client->request('POST', '/api/static-map', server: $server + ['CONTENT_TYPE' => 'application/json'], content: json_encode($body));
    }

    public function testDeleteStaticMap(): void
    {
        $client = static::createClient();
        $publicDir = static::getContainer()->getParameter('kernel.project_dir') . '/public';
        $mapsDir = $publicDir . '/maps';

        if (!is_dir($mapsDir)) {
            mkdir($mapsDir, 0755, true);
        }

        // Create a fake map file
        $hash = md5('test-delete-' . uniqid());
        $filename = $hash . '.png';
        file_put_contents($mapsDir . '/' . $filename, 'fake-png');

        $client->request('DELETE', "/api/maps/{$filename}", server: self::AUTH);

        self::assertSame(204, $client->getResponse()->getStatusCode());
        self::assertFileDoesNotExist($mapsDir . '/' . $filename);
    }

    public function testDeleteNonExistentStaticMapReturns404(): void
    {
        $client = static::createClient();

        $client->request('DELETE', '/api/maps/00000000000000000000000000000000.png', server: self::AUTH);

        self::assertSame(404, $client->getResponse()->getStatusCode());
    }

    public function testDeleteStaticMapInvalidFilenameReturns404(): void
    {
        $client = static::createClient();

        $client->request('DELETE', '/api/maps/not-a-valid-hash.png', server: self::AUTH);

        self::assertSame(404, $client->getResponse()->getStatusCode());
    }

    public function testSubdomainNeedsTokenToo(): void
    {
        $client = static::createClient([], ['HTTP_HOST' => 'static.maps.jetzt']);
        $file = $this->fakeMap();

        $client->request('POST', '/', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(self::MARKER_MAP));
        self::assertSame(401, $client->getResponse()->getStatusCode());

        $client->request('DELETE', '/' . basename($file));
        self::assertSame(401, $client->getResponse()->getStatusCode());
        self::assertFileExists($file);

        unlink($file);
    }

    public function testSubdomainGeneratesServesAndDeletes(): void
    {
        $client = static::createClient([], ['HTTP_HOST' => 'static.maps.jetzt']);
        $map = self::MARKER_MAP;
        $map['width'] = 400 + random_int(0, 50);
        $client->request('POST', '/', server: self::AUTH + ['CONTENT_TYPE' => 'application/json'], content: json_encode($map));
        self::assertSame(200, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());

        $name = basename(json_decode((string) $client->getResponse()->getContent(), true)['url']);
        $client->request('GET', '/' . $name);
        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertSame('image/png', $client->getResponse()->headers->get('Content-Type'));

        $client->request('DELETE', '/' . $name, server: self::AUTH);
        self::assertSame(204, $client->getResponse()->getStatusCode());
    }

    public function testShortAddressesExistOnlyOnTheirSubdomain(): void
    {
        $client = static::createClient([], ['HTTP_HOST' => 'maps.jetzt']);
        $file = $this->fakeMap();

        $client->request('GET', '/' . basename($file));
        self::assertSame(404, $client->getResponse()->getStatusCode());
        $client->request('DELETE', '/' . basename($file), server: self::AUTH);
        self::assertSame(404, $client->getResponse()->getStatusCode());
        self::assertFileExists($file);

        unlink($file);
    }

    /**
     * Ohne Datenbank: nur die Zuordnung der Adressen.
     */
    public function testHeatmapSubdomainRoute(): void
    {
        $router = static::getContainer()->get('router');
        $router->getContext()->setHost('heat.maps.jetzt');
        self::assertSame('app_heatmap_subdomain', $router->match('/criticalmass-hamburg')['_route']);
        self::assertSame('heatmap_tiles', $router->match('/tiles/heatmaps/criticalmass-hamburg/10/540/330.mvt')['_route']);

        $this->expectException(\Symfony\Component\Routing\Exception\ResourceNotFoundException::class);
        $router->match('/favicon.ico');
    }

    private function fakeMap(): string
    {
        $dir = static::getContainer()->getParameter('kernel.project_dir') . '/public/maps';

        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $file = $dir . '/' . md5('test-' . uniqid('', true)) . '.png';
        file_put_contents($file, 'fake-png');

        return $file;
    }
}
