<?php declare(strict_types=1);

namespace App\Tests\Controller;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class HomeControllerTest extends WebTestCase
{
    public function testHomeLinksToHeatmapAndApi(): void
    {
        $client = static::createClient([], ['HTTP_HOST' => 'maps.jetzt']);
        $crawler = $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('main a[href="/heatmap/criticalmass-hamburg"]'));
        self::assertCount(1, $crawler->filter('main a[href="/api/doc"]'));
    }

    #[TestWith(['heat.maps.jetzt'])]
    #[TestWith(['static.maps.jetzt'])]
    #[TestWith(['tiles.maps.jetzt'])]
    public function testSubdomainsRedirectHome(string $host): void
    {
        $client = static::createClient([], ['HTTP_HOST' => $host]);
        $client->request('GET', '/');

        self::assertResponseRedirects('https://maps.jetzt/', 302);
    }
}
