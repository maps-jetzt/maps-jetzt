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
}
