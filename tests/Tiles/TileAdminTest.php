<?php declare(strict_types=1);

namespace App\Tests\Tiles;

use App\Entity\TileAdminInvitation;
use App\Entity\TileAdminPasskey;
use App\Entity\TileCity;
use App\Entity\TileJob;
use App\Entity\TileRequestCount;
use App\Repository\TileAdminInvitationRepository;
use App\Repository\TileAdminPasskeyRepository;
use App\Service\Tiles\PlanetLocator;
use App\Service\Tiles\TileIndex;
use App\Service\Tiles\TileIndexBuilder;
use App\Service\Tiles\TileRequestLog;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Http\Event\AuthenticationTokenCreatedEvent;

/**
 * Der Adminbereich von außen, vom Einmal-Link über die Anmeldung bis zur Übersicht.
 * Läuft auf einer SQLite-Datei; die Migration prüft dieser Test nicht.
 */
class TileAdminTest extends WebTestCase
{
    private const string HOST = 'tiles.maps.jetzt';
    private const string ORIGIN = 'https://' . self::HOST;

    private string $dir;
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->dir = TileFixtures::tempDir();
        TileFixtures::setEnv([
            'TILES_DIR' => $this->dir,
            'TILES_STATS_DIR' => $this->dir . '/stats',
            'TILES_HOST' => self::HOST,
            'TILES_PUBLIC_URL' => '',
            'DATABASE_URL' => 'sqlite:///' . $this->dir . '/test.sqlite',
        ]);
        $this->client = static::createClient([], ['HTTP_HOST' => self::HOST, 'HTTPS' => 'on']);
        // Zähler der Anmeldeversuche liegen im Dateicache und überdauern sonst den Testlauf.
        self::getContainer()->get('cache.rate_limiter')->clear();

        // Vor dem ersten Schreiben: nie versehentlich in die Datenbank des Projekts.
        self::assertInstanceOf(SQLitePlatform::class, $this->connection()->getDatabasePlatform());
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->getConfiguration()->setUseSchemaEditorApi(true);
        new SchemaTool($entityManager)->createSchema(array_map($entityManager->getClassMetadata(...), [TileRequestCount::class, TileAdminPasskey::class, TileAdminInvitation::class, TileCity::class, TileJob::class]));
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        TileFixtures::restoreEnv();
        TileFixtures::removeDir($this->dir);
    }

    public function testRegisterWithTheLinkAndLogIn(): void
    {
        $passkey = new SoftwareAuthenticator(self::ORIGIN);
        $token = $this->invite();

        $options = $this->post('/admin/register/options', ['token' => $token]);
        self::assertSame(self::HOST, $options['rp']['id']);
        self::assertSame('required', $options['authenticatorSelection']['userVerification']);
        self::assertSame('required', $options['authenticatorSelection']['residentKey']);
        self::assertSame(['redirect' => '/admin/login'], $this->post('/admin/register', $passkey->create($options) + ['token' => $token, 'name' => 'Telefon']));

        // Registrieren allein meldet nicht an.
        $this->client->request('GET', '/admin');
        self::assertResponseRedirects('/admin/login');

        $options = $this->post('/admin/login/options');
        self::assertSame(self::HOST, $options['rpId']);
        self::assertSame('required', $options['userVerification']);
        self::assertSame([], $options['allowCredentials'] ?? []);
        $before = $this->client->getCookieJar()->all()[0]->getValue();
        $passkey->counter = 7;
        self::assertSame(['redirect' => '/admin'], $this->post('/admin/login', $passkey->get($options)));
        self::assertNotSame($before, $this->client->getCookieJar()->all()[0]->getValue(), 'neue Sitzungskennung nach der Anmeldung');

        $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Gebiete');

        // Der neue Zählerstand ist gespeichert.
        self::assertSame(7, json_decode($this->connection()->fetchOne('SELECT record FROM tile_admin_passkey'), true)['counter']);
        self::assertNotNull($this->connection()->fetchOne('SELECT last_used_at FROM tile_admin_passkey'));

        // Eine Anmeldung gibt es nur einmal: dieselbe Antwort noch einmal geschickt gilt nichts.
        $this->post('/admin/login', $passkey->get($options), 401);
    }

    /**
     * Gleichzeitige Anfragen warten auf die Sitzungsdatei. Sie dürfen die Aufgabe dort nicht mehr finden,
     * auch wenn die erste Anfrage die Datei gleich danach löscht.
     */
    public function testChallengeIsGoneFromTheSessionFileBeforeTheSessionChanges(): void
    {
        $passkey = $this->register($this->invite());
        // Neue Sitzung, in der nur die Aufgabe liegt: ohne sie wäre die Sitzung leer.
        $this->client->getCookieJar()->clear();
        $answer = $passkey->get($this->post('/admin/login/options'));
        $file = self::getContainer()->getParameter('kernel.cache_dir') . '/sessions/' . $this->client->getCookieJar()->all()[0]->getValue() . '.mocksess';
        self::assertStringContainsString('WEBAUTHN_PUBLIC_KEY_OPTIONS', file_get_contents($file));

        $contents = null;
        $this->client->disableReboot();
        self::getContainer()->get('security.event_dispatcher.tiles_admin')->addListener(AuthenticationTokenCreatedEvent::class, static function () use ($file, &$contents): void {
            $contents = is_file($file) ? file_get_contents($file) : 'gelöscht, ohne sie zu schreiben';
        });
        $this->post('/admin/login', $answer);

        self::assertNotNull($contents);
        self::assertStringNotContainsString('WEBAUTHN_PUBLIC_KEY_OPTIONS', $contents);
        self::assertStringNotContainsString('gelöscht', $contents);
    }

    public function testLinkIsStoredHashedExpiresAndWorksOnce(): void
    {
        $token = $this->invite();
        self::assertSame([hash('sha256', $token)], $this->connection()->fetchFirstColumn('SELECT token_hash FROM tile_admin_invitation'));

        foreach (['', 'falsch', hash('sha256', $token)] as $wrong) {
            $this->post('/admin/register/options', ['token' => $wrong], 403);
        }

        // Zwei Anläufe mit demselben Link, beide schon mit einer Aufgabe versorgt: nur einer kommt durch.
        $first = new SoftwareAuthenticator(self::ORIGIN)->create($this->post('/admin/register/options', ['token' => $token]));
        $second = new SoftwareAuthenticator(self::ORIGIN)->create($this->post('/admin/register/options', ['token' => $token]));
        $this->post('/admin/register', $first + ['token' => $token]);
        $this->post('/admin/register', $second + ['token' => $token], 403);
        $this->post('/admin/register/options', ['token' => $token], 403);
        self::assertSame(1, $this->passkeyCount());

        $token = $this->invite();
        $late = new SoftwareAuthenticator(self::ORIGIN)->create($this->post('/admin/register/options', ['token' => $token]));
        $this->connection()->executeStatement('UPDATE tile_admin_invitation SET expires_at = ?', [time()]);
        $this->post('/admin/register', $late + ['token' => $token], 403);
        $this->post('/admin/register/options', ['token' => $token], 403);
        self::assertSame(1, $this->passkeyCount());
    }

    public function testANewLinkVoidsTheOldOne(): void
    {
        $old = $this->invite();
        $new = $this->invite();

        $this->post('/admin/register/options', ['token' => $old], 403);
        $this->post('/admin/register/options', ['token' => $new]);
        // Eine Viertelstunde, nicht länger. Ein paar Sekunden Spielraum für den Testlauf.
        self::assertEqualsWithDelta(time() + 15 * 60, (int) $this->connection()->fetchOne('SELECT expires_at FROM tile_admin_invitation'), 10);
    }

    /**
     * @param \Closure(SoftwareAuthenticator): mixed $tamper
     */
    #[DataProvider('rejected')]
    public function testCeremonyIsRejected(\Closure $tamper): void
    {
        $token = $this->invite();
        $passkey = new SoftwareAuthenticator(self::ORIGIN);
        $tamper($passkey);
        $this->post('/admin/register', $passkey->create($this->post('/admin/register/options', ['token' => $token])) + ['token' => $token], 400);
        self::assertSame(0, $this->passkeyCount());

        // Der Link ist nach einem gescheiterten Versuch noch gut.
        $passkey = $this->register($token);
        $tamper($passkey);
        $this->post('/admin/login', $passkey->get($this->post('/admin/login/options')), 401);
        $this->client->request('GET', '/admin');
        self::assertResponseRedirects('/admin/login');
    }

    /**
     * @return iterable<string, array{\Closure}>
     */
    public static function rejected(): iterable
    {
        yield 'ohne Benutzerprüfung' => [static fn (SoftwareAuthenticator $passkey) => $passkey->userVerified = false];
        yield 'andere Seite' => [static fn (SoftwareAuthenticator $passkey) => $passkey->origin = 'https://maps.jetzt'];
        yield 'Unterdomain' => [static fn (SoftwareAuthenticator $passkey) => $passkey->origin = 'https://x.tiles.maps.jetzt'];
        yield 'http' => [static fn (SoftwareAuthenticator $passkey) => $passkey->origin = 'http://tiles.maps.jetzt'];
        yield 'anderer Port' => [static fn (SoftwareAuthenticator $passkey) => $passkey->origin = 'https://tiles.maps.jetzt:8443'];
        yield 'andere RP-ID' => [static fn (SoftwareAuthenticator $passkey) => $passkey->rpId = 'maps.jetzt'];
    }

    public function testLoginRejectsUnknownPasskeyForgedSignatureAndCounterRollback(): void
    {
        $passkey = $this->register($this->invite());

        $this->post('/admin/login', new SoftwareAuthenticator(self::ORIGIN)->get($this->post('/admin/login/options')), 401);

        $forged = $passkey->get($this->post('/admin/login/options'));
        $forged['response']['signature'] = new SoftwareAuthenticator(self::ORIGIN)->get($this->post('/admin/login/options'))['response']['signature'];
        $this->post('/admin/login', $forged, 401);

        $passkey->counter = 5;
        $this->post('/admin/login', $passkey->get($this->post('/admin/login/options')));
        $this->client->getCookieJar()->clear();
        $passkey->counter = 4;
        $this->post('/admin/login', $passkey->get($this->post('/admin/login/options')), 401);

        // Unsinn ist ein Fehlschlag, kein Absturz.
        $this->post('/admin/login', ['id' => []], 401);
        $this->client->request('POST', '/admin/login', server: ['CONTENT_TYPE' => 'application/json'], content: '{kaputt');
        self::assertResponseStatusCodeSame(401);
    }

    /**
     * Die beiden Aufgaben sind nicht austauschbar, auch wenn sonst alles stimmt.
     */
    public function testChallengesOnlyFitTheirOwnCeremony(): void
    {
        $passkey = $this->register($this->invite());
        $token = $this->invite();

        $registration = $this->post('/admin/register/options', ['token' => $token]);
        $this->post('/admin/login', $passkey->get(['challenge' => $registration['challenge'], 'rpId' => self::HOST]), 401);

        $login = $this->post('/admin/login/options');
        $this->post('/admin/register', new SoftwareAuthenticator(self::ORIGIN)->create(['challenge' => $login['challenge']] + $registration) + ['token' => $token], 400);
        self::assertSame(1, $this->passkeyCount());
    }

    /**
     * PostgreSQL lehnt ungültiges UTF-8 mit einem Fehler ab, SQLite nicht. Geprüft wird deshalb, dass gar keine Abfrage losgeht.
     */
    public function testMalformedCredentialIdsNeverReachTheDatabase(): void
    {
        $this->connection()->executeStatement('DROP TABLE tile_admin_passkey');

        foreach (['', "\xff", "a\0b", "abc\n", 'a b', '%'] as $id) {
            $this->client->request('POST', '/admin/login', ['id' => $id]);
            self::assertResponseStatusCodeSame(401, rawurlencode($id));
        }
    }

    public function testLoginAttemptsAreThrottled(): void
    {
        $passkey = $this->register($this->invite());
        $passkey->userVerified = false;

        for ($i = 0; $i < 5; ++$i) {
            $this->post('/admin/login', $passkey->get($this->post('/admin/login/options')), 401);
        }

        $passkey->userVerified = true;
        $answer = $this->post('/admin/login', $passkey->get($this->post('/admin/login/options')), 429);
        self::assertStringContainsString('Zu viele Versuche', $answer['error']);
    }

    /**
     * Wer für jeden Versuch eine andere Kennung erfindet, läuft in die Grenze je IP-Adresse.
     */
    public function testThrottlingAlsoCountsPerAddress(): void
    {
        for ($i = 0; $i < 25; ++$i) {
            $this->post('/admin/login', ['id' => 'erfunden' . $i], 401);
        }

        $this->post('/admin/login', ['id' => 'erfunden'], 429);
    }

    public function testSecondPasskeyAndRemoval(): void
    {
        $first = $this->register($this->invite());
        $this->logIn($first);
        $crawler = $this->client->request('GET', '/admin/passkeys');
        self::assertStringContainsString('nur einen Passkey', $crawler->text());
        self::assertCount(0, $crawler->selectButton('Entfernen'), 'der letzte lässt sich nicht entfernen');

        // Angemeldet geht es ohne Link; vorhandene Passkeys werden dem Browser zum Ausschließen genannt.
        $options = $this->post('/admin/register/options');
        self::assertSame([$first->credentialId()], array_column($options['excludeCredentials'], 'id'));
        $second = new SoftwareAuthenticator(self::ORIGIN);
        self::assertSame(['redirect' => '/admin/passkeys'], $this->post('/admin/register', $second->create($options) + ['name' => '  <b>YubiKey</b> ' . str_repeat('ä', 200)]));
        $this->post('/admin/register', $second->create($this->post('/admin/register/options')), 409);

        $crawler = $this->client->request('GET', '/admin/passkeys');
        self::assertCount(2, $buttons = $crawler->selectButton('Entfernen'));
        self::assertStringContainsString('&lt;b&gt;YubiKey', $this->client->getResponse()->getContent());
        self::assertSame(100, mb_strlen($crawler->filter('strong')->eq(1)->text()));

        // Den eigenen Passkey entfernt: die Sitzung ist damit zu Ende.
        $this->client->submit($buttons->eq(0)->form());
        self::assertSame(1, $this->passkeyCount());
        self::assertResponseRedirects('/admin/passkeys');
        $this->client->followRedirect();
        self::assertResponseRedirects('/admin/login');

        $this->client->getCookieJar()->clear();
        $this->post('/admin/login', $first->get($this->post('/admin/login/options')), 401);
        $this->logIn($second);

        // Auch an der Oberfläche vorbei bleibt der letzte.
        $id = (int) $this->connection()->fetchOne('SELECT id FROM tile_admin_passkey');
        self::assertFalse(self::getContainer()->get(TileAdminPasskeyRepository::class)->removeUnlessLast($id));
        self::assertSame(1, $this->passkeyCount());
    }

    public function testRemovalAndLogoutNeedTheCsrfToken(): void
    {
        $this->logIn($this->register($this->invite()));
        $this->post('/admin/register', new SoftwareAuthenticator(self::ORIGIN)->create($this->post('/admin/register/options')));
        $id = (int) $this->connection()->fetchOne('SELECT MIN(id) FROM tile_admin_passkey');

        foreach ([[], ['_token' => 'falsch']] as $parameters) {
            $this->client->request('POST', "/admin/passkeys/$id/remove", $parameters);
            self::assertResponseStatusCodeSame(403);
            $this->client->request('POST', '/admin/logout', $parameters);
            self::assertResponseStatusCodeSame(403);
        }

        self::assertSame(2, $this->passkeyCount());
        $this->client->request('GET', '/admin/logout');
        self::assertResponseStatusCodeSame(405);

        $crawler = $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('Abmelden')->form());
        self::assertResponseRedirects();
        $this->client->request('GET', '/admin');
        self::assertResponseRedirects('/admin/login');
    }

    public function testEverythingButLoginAndRegistrationNeedsLogin(): void
    {
        foreach (['/admin', '/admin/', '/%61dmin', '/admin/passkeys', '/admin/cities', '/admin/cities/1', '/admin/gibtsnicht'] as $path) {
            $this->client->request('GET', $path);
            self::assertContains($this->client->getResponse()->getStatusCode(), [301, 302, 404], $path);
        }

        foreach (['/admin/passkeys/1/remove', '/admin/areas/refresh', '/admin/areas/refresh-outdated', '/admin/cities/sync', '/admin/cities/choose', '/admin/cities/1/radius', '/admin/cities/1/delete-archive'] as $path) {
            $this->client->request('POST', $path);
            self::assertResponseRedirects('/admin/login', message: $path);
        }

        $this->post('/admin/register/options', [], 403);

        $this->client->getCookieJar()->clear();

        foreach (['/admin/login', '/admin/register'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertSame([], $this->client->getCookieJar()->all(), 'ansehen allein legt keine Sitzung an');
        }
    }

    public function testAdminExistsOnlyOnTheTilesHost(): void
    {
        foreach (['maps.jetzt', 'x.tiles.maps.jetzt', 'tilesXmaps.jetzt', 'tiles.maps.jetzt.example.org'] as $host) {
            foreach (['/admin', '/admin/login', '/admin/register', '/admin/passkeys', '/admin/cities', '/admin/cities/1'] as $path) {
                $this->client->request('GET', $path, server: ['HTTP_HOST' => $host]);
                self::assertResponseStatusCodeSame(404, $host . $path);
                self::assertStringNotContainsString('no-store', $this->client->getResponse()->headers->get('Cache-Control'));
            }

            foreach (['/admin/login', '/admin/login/options', '/admin/register/options', '/admin/logout', '/admin/areas/refresh', '/admin/cities/sync'] as $path) {
                $this->client->request('POST', $path, server: ['HTTP_HOST' => $host, 'CONTENT_TYPE' => 'application/json'], content: '{}');
                self::assertResponseStatusCodeSame(404, $host . $path);
            }
        }
    }

    public function testPagesAreNeitherCachedNorIndexedNorFramed(): void
    {
        $this->client->request('GET', '/admin');
        $responses = [$this->client->getResponse()];
        $this->client->request('GET', '/admin/login');
        $responses[] = $this->client->getResponse();
        $this->client->request('GET', '/admin/gibts/nicht');
        $responses[] = $this->client->getResponse();
        $this->logIn($this->register($this->invite()));
        $cookie = $this->client->getCookieJar()->all()[0];
        $this->client->request('GET', '/admin');
        $responses[] = $this->client->getResponse();

        foreach ($responses as $response) {
            self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            self::assertStringNotContainsString('public', $response->headers->get('Cache-Control'));
            self::assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));

            // Fehlerseiten verlieren den Kopf im Debug-Modus wieder (ErrorListener).
            if (404 !== $response->getStatusCode()) {
                self::assertSame("frame-ancestors 'none'", $response->headers->get('Content-Security-Policy'));
            }
        }

        self::assertTrue($cookie->isSecure());
        self::assertTrue($cookie->isHttpOnly());
        // Bei "strict" beendete ein Link von einer anderen Seite die Anmeldung.
        self::assertSame('lax', $cookie->getSameSite());
    }

    /**
     * Auch mit "lax" kommt ein Formular von einer fremden Seite ohne Cookie an. Eine Sitzung, die es
     * beginnt, ersetzte im Browser die angemeldete.
     */
    public function testAFormOnAnotherSiteCannotReplaceTheSession(): void
    {
        foreach (['/admin/login/options', '/admin/login', '/admin/register/options', '/admin/register', '/admin/logout', '/admin/passkeys/1/remove'] as $path) {
            foreach (['application/x-www-form-urlencoded', 'text/plain'] as $type) {
                $this->client->request('POST', $path, server: ['CONTENT_TYPE' => $type], content: '{}');
                self::assertFalse($this->client->getResponse()->isSuccessful(), $path);
                self::assertSame([], $this->client->getCookieJar()->all(), "$path mit $type");
            }
        }
    }

    public function testPagesDeclareTheirLanguageAndHaveTheirOwnTitle(): void
    {
        $titles = [];
        $read = function (string $path) use (&$titles): void {
            $crawler = $this->client->request('GET', $path);
            self::assertSame('de', $crawler->filter('html')->attr('lang'), $path);
            $titles[] = $title = $crawler->filter('title')->text();
            self::assertStringEndsWith(' – Kachel-Admin – maps.jetzt', $title);
            self::assertStringStartsWith($crawler->filter('h1')->text() . ' – ', $title);
        };
        $read('/admin/login');
        $read('/admin/register');
        $this->logIn($this->register($this->invite()));
        $read('/admin');
        $read('/admin/passkeys');
        $read('/admin/cities');
        self::assertCount(5, array_unique($titles));
    }

    /**
     * Ein Prozess, der mehrere Anfragen bedient: die Köpfe des Adminbereichs dürfen nicht an einer Kachel hängen bleiben,
     * und eine Kachel startet keine Sitzung, auch nicht mit dem Cookie eines angemeldeten Browsers.
     */
    public function testTilesAreUntouchedByTheAdminArea(): void
    {
        TileFixtures::copyTo($this->dir);
        new TileIndexBuilder(new TileIndex($this->dir), $this->dir)->rebuild();
        $this->logIn($this->register($this->invite()));
        $this->client->disableReboot();
        $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();

        // Die nächste Anfrage im selben Prozess, hier an die Hauptseite.
        $this->client->request('GET', '/gibt/es/nicht', server: ['HTTP_HOST' => 'maps.jetzt']);
        self::assertStringNotContainsString('no-store', $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertNotSame('noindex, nofollow', $this->client->getResponse()->headers->get('X-Robots-Tag'));

        // Hinter TileRequestSubscriber hört für eine Kachel niemand mehr zu, auch nicht Firewall und WebAuthn-Bundle.
        $heard = [];
        self::getContainer()->get('event_dispatcher')->addListener(KernelEvents::RESPONSE, static function (ResponseEvent $event) use (&$heard): void {
            $heard[] = $event->getRequest()->getPathInfo();
        }, 10000);
        $this->client->request('GET', '/admin/login');
        $this->client->request('GET', '/14/8647/5294.pbf');
        self::assertSame(['/admin/login'], $heard);
        $response = $this->client->getResponse();
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('max-age=86400, public', $response->headers->get('Cache-Control'));
        self::assertFalse($response->headers->has('Content-Security-Policy'));
        self::assertSame([], $response->headers->getCookies());
        self::assertFalse($this->client->getRequest()->hasSession());
        self::assertNull($this->client->getRequest()->attributes->get('_firewall_context'));
    }

    /**
     * Das WebAuthn-Bundle bringt den Serializer mit, der Fehlerseiten sonst überall nach dem Accept-Kopf ausgäbe.
     */
    public function testErrorPagesOfOtherHostsStayHtml(): void
    {
        $this->client->request('GET', '/gibt/es/nicht', server: ['HTTP_HOST' => 'maps.jetzt', 'HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'text/html; charset=UTF-8');
    }

    public function testOverviewShowsAgeRequestsAndStatus(): void
    {
        TileFixtures::copyTo($this->dir);

        foreach (['beschaedigt', 'verschwunden', 'nachgelegt', 'ohnestand'] as $slug) {
            copy($this->dir . '/city.pmtiles', $this->dir . "/$slug.pmtiles");
            file_put_contents($this->dir . "/$slug.json", json_encode(['name' => ucfirst($slug), 'source_version' => 'ohnestand' === $slug ? '' : '20261227_080001_pt'] + json_decode(file_get_contents($this->dir . '/city.json'), true)));
        }

        rename($this->dir . '/nachgelegt.pmtiles', $this->dir . '/nachgelegt.tmp');
        new TileIndexBuilder(new TileIndex($this->dir), $this->dir)->rebuild();
        rename($this->dir . '/nachgelegt.tmp', $this->dir . '/nachgelegt.pmtiles');
        unlink($this->dir . '/verschwunden.pmtiles');
        file_put_contents($this->dir . '/beschaedigt.pmtiles', substr(file_get_contents($this->dir . '/city.pmtiles'), 0, 3000));
        $this->remember('20261227_080001_pt');

        // An den Rändern der Zeiträume: sieben Tage sind heute und die sechs davor, 30 entsprechend.
        $this->requests(6, 'region', 20);
        $this->requests(7, 'region', 1000);
        $this->requests(29, 'region', 300);
        $this->requests(30, 'region', 7);
        $this->requests(1, 'city', 30);
        $this->requests(10, 'geloescht', 5);
        $this->requests(1, TileRequestLog::UPSTREAM, 50);
        $this->requests(10, TileRequestLog::UPSTREAM, 345);

        $this->logIn($this->register($this->invite()));
        $crawler = $this->client->request('GET', '/admin');
        $rows = $this->rows($crawler);

        self::assertSame('aktuell', $rows['Stadt'][6]);
        self::assertSame('veraltet', $rows['Region'][6]);
        self::assertSame('Archiv beschädigt', $rows['Beschaedigt'][6]);
        self::assertSame('Archiv fehlt', $rows['Verschwunden'][6]);
        self::assertSame('nicht im Index', $rows['Nachgelegt'][6]);
        self::assertSame('Stand unklar', $rows['Ohnestand'][6]);
        self::assertSame('entfernt', $rows['geloescht'][6]);
        self::assertSame(['Grundkarte', '14 KB', '0', '0'], [$rows['Welt'][1], $rows['Welt'][3], $rows['Welt'][4], $rows['Welt'][5]]);

        $days = (int) new \DateTimeImmutable('2026-12-20', new \DateTimeZone('UTC'))->diff(new \DateTimeImmutable('today', new \DateTimeZone('UTC')))->days;
        self::assertSame("$days Tage 20.12.26", $rows['Region'][2]);
        self::assertSame(['20', '1.320'], [$rows['Region'][4], $rows['Region'][5]]);

        // Meistgefragte der letzten sieben Tage zuerst, andere Spalten auf Wunsch.
        self::assertSame(['Stadt', 'Region'], \array_slice(array_keys($rows), 0, 2));
        self::assertSame(['Region', 'Stadt'], \array_slice(array_keys($this->rows($this->client->request('GET', '/admin?sort=month'))), 0, 2));
        self::assertSame(['Beschaedigt', 'Verschwunden', 'Nachgelegt', 'Region'], \array_slice(array_keys($this->rows($this->client->request('GET', '/admin?sort=status'))), 0, 4));

        // Älteste und größte zuerst, Unbekanntes ans Ende, bei Gleichstand nach Name.
        foreach ([
            'name' => ['Beschaedigt', 'geloescht', 'Nachgelegt', 'Ohnestand', 'Region', 'Stadt', 'Verschwunden', 'Welt'],
            'age' => ['Region', 'Welt', 'Beschaedigt', 'Nachgelegt', 'Stadt', 'Verschwunden', 'geloescht', 'Ohnestand'],
            'size' => ['Region', 'Welt', 'Nachgelegt', 'Ohnestand', 'Stadt', 'Beschaedigt', 'geloescht', 'Verschwunden'],
            'quatsch' => array_keys($rows),
        ] as $sort => $expected) {
            self::assertSame($expected, array_keys($this->rows($this->client->request('GET', '/admin?sort=' . $sort))), $sort);
        }

        self::assertSame(
            ['Gebiet' => 'name', 'Alter' => 'age', 'Größe' => 'size', '7 Tage' => 'week', '30 Tage' => 'month', 'Status' => 'status'],
            array_map(static fn (string $url): string => substr($url, \strlen('/admin?sort=')), array_column($crawler->filter('.areas thead a')->extract(['_text', 'href']), 1, 0)),
        );

        self::assertSame(['27.12.2026', '50 in 7 Tagen'], $crawler->filter('.card .h4')->each(static fn (Crawler $node): string => $node->text()));
        self::assertStringContainsString('395 in 30 Tagen, 23 % aller Anfragen', $crawler->filter('.card')->eq(1)->text());
    }

    /**
     * Die Seite fragt nie im Netz: der Stand kommt aus der Datei, die app:tiles:latest hinterlässt.
     */
    public function testOverviewWithoutKnownPlanetVersion(): void
    {
        TileFixtures::copyTo($this->dir, ['city']);
        new TileIndexBuilder(new TileIndex($this->dir), $this->dir)->rebuild();
        $this->logIn($this->register($this->invite()));

        $crawler = $this->client->request('GET', '/admin');
        self::assertSame('unbekannt', $crawler->filter('.card .h4')->eq(0)->text());
        self::assertSame('Stand unklar', $this->rows($crawler)['Stadt'][6]);

        $this->remember('20261227_080001_pt', time() - 3 * 86400);
        $crawler = $this->client->request('GET', '/admin');
        self::assertStringContainsString('Seit über zwei Tagen nicht geprüft', $crawler->filter('.card')->eq(0)->text());
        self::assertSame('aktuell', $this->rows($crawler)['Stadt'][6]);

        file_put_contents($this->dir . '/' . PlanetLocator::FILE, '{"version":');
        $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
    }

    /**
     * Fällt das ganze Verzeichnis aus, sähen die Gebiete sonst wie absichtlich gelöscht aus.
     */
    public function testOverviewWarnsWhenTheTilesDirectoryIsUnusable(): void
    {
        TileFixtures::copyTo($this->dir, ['city']);
        new TileIndexBuilder(new TileIndex($this->dir), $this->dir)->rebuild();
        $this->logIn($this->register($this->invite()));
        self::assertCount(0, $this->client->request('GET', '/admin')->filter('.alert-danger'));

        $empty = $this->dir . '/leer';
        mkdir($empty);
        $useDir = function (string $dir): Crawler {
            self::ensureKernelShutdown();
            TileFixtures::setEnv(['TILES_DIR' => $dir]);
            $cookies = $this->client->getCookieJar();
            $this->client = static::createClient([], ['HTTP_HOST' => self::HOST, 'HTTPS' => 'on']);
            $this->client->getCookieJar()->updateFromSetCookie(array_map(strval(...), $cookies->all()), self::ORIGIN);

            return $this->client->request('GET', '/admin');
        };

        // Frisch eingerichtet: leeres Verzeichnis, keine Anfragen. Kein Grund zur Warnung.
        $crawler = $useDir($empty);
        self::assertCount(0, $crawler->filter('.alert-danger'));
        self::assertStringContainsString('Es gibt noch keine Gebiete', $crawler->text());

        $crawler = $useDir($this->dir . '/fehlt');
        self::assertStringContainsString('fehlt oder ist für den Webserver nicht lesbar', $crawler->filter('.alert-danger')->text());
        self::assertStringNotContainsString('Es gibt noch keine Gebiete', $crawler->text());
        self::assertStringNotContainsString('Noch nie geprüft', $crawler->text());

        // Nicht eingehängt: nur der leere Einhängepunkt ist da.
        $this->requests(1, 'city', 30);
        self::assertStringContainsString('liegt kein Index', $useDir($empty)->filter('.alert-danger')->text());
    }

    /**
     * Beim Entwickeln: anderer Host, http und Port. Eine Änderung gilt sofort, ohne cache:clear.
     */
    public function testHostAndOriginAreConfigurable(): void
    {
        self::ensureKernelShutdown();
        TileFixtures::setEnv(['TILES_HOST' => 'localhost', 'TILES_PUBLIC_URL' => 'http://localhost:8130/']);
        $this->client = static::createClient([], ['HTTP_HOST' => 'localhost:8130', 'HTTPS' => 'on']);

        $display = $this->createLink();
        self::assertStringStartsWith('http://localhost:8130/admin/register#', $display);
        $token = explode('#', strtok($display, "\n"))[1];
        $passkey = new SoftwareAuthenticator('http://localhost:8130');
        $this->post('/admin/register', $passkey->create($this->post('/admin/register/options', ['token' => $token])) + ['token' => $token]);
        $this->logIn($passkey);

        $this->client->request('GET', '/admin/login', server: ['HTTP_HOST' => self::HOST]);
        self::assertResponseStatusCodeSame(404);
    }

    private function createLink(): string
    {
        $tester = new CommandTester(new Application(self::$kernel)->find('app:tiles:admin-link'));
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Valid once, for ' . TileAdminInvitationRepository::LIFETIME_MINUTES . ' minutes', $tester->getDisplay());

        return $tester->getDisplay();
    }

    private function invite(): string
    {
        self::assertMatchesRegularExpression('~^https://tiles\.maps\.jetzt/admin/register#[\w-]{43}\n~', $display = $this->createLink());

        return substr(strtok($display, "\n"), -43);
    }

    private function register(string $token): SoftwareAuthenticator
    {
        $passkey = new SoftwareAuthenticator(self::ORIGIN);
        $this->post('/admin/register', $passkey->create($this->post('/admin/register/options', ['token' => $token])) + ['token' => $token]);

        return $passkey;
    }

    private function logIn(SoftwareAuthenticator $passkey): void
    {
        self::assertSame(['redirect' => '/admin'], $this->post('/admin/login', $passkey->get($this->post('/admin/login/options'))));
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function post(string $path, array $data = [], int $status = Response::HTTP_OK): array
    {
        $this->client->jsonRequest('POST', $path, $data);
        self::assertResponseStatusCodeSame($status);

        return json_decode($this->client->getResponse()->getContent(), true);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function passkeyCount(): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM tile_admin_passkey');
    }

    private function remember(string $version, ?int $checkedAt = null): void
    {
        file_put_contents($this->dir . '/' . PlanetLocator::FILE, json_encode(['version' => $version, 'checked_at' => $checkedAt ?? time()]));
    }

    private function requests(int $daysAgo, string $area, int $requests): void
    {
        $this->connection()->insert('tile_request_count', ['day' => gmdate('Y-m-d', time() - $daysAgo * 86400), 'area' => $area, 'zoom' => 14, 'requests' => $requests, 'last_batch' => '']);
    }

    /**
     * @return array<string, list<string>> Name => Zellen der Zeile
     */
    private function rows(Crawler $crawler): array
    {
        $rows = [];

        foreach ($crawler->filter('.areas tbody tr:not(.note)')->each(static fn (Crawler $row): array => $row->children()->each(static fn (Crawler $cell): string => $cell->text())) as $cells) {
            $rows[explode(' ', $cells[0])[0]] = $cells;
        }

        return $rows;
    }
}
