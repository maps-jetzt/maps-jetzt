<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\TileCity;
use App\Repository\TileCityRepository;
use App\Service\Tiles\CityImporter;
use App\Service\Tiles\CityMirror;
use App\Service\Tiles\PlanetLocator;
use App\Service\Tiles\TileAreaNotRefreshable;
use App\Service\Tiles\TileIndex;
use App\Service\Tiles\TileIndexBuilder;
use App\Service\Tiles\TileQueue;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * Welche Städte von criticalmass.in werden gespiegelt?
 */
#[Route('/admin/cities', name: 'tiles_admin_', condition: TileAdminController::ON_TILES_HOST)]
#[IsGranted('ROLE_TILES_ADMIN')]
class TileAdminCityController extends AbstractController
{
    private const int PER_PAGE = 50;

    public function __construct(
        private readonly TileCityRepository $cities,
        private readonly CityMirror $mirror,
        private readonly TileQueue $queue,
    ) {
    }

    #[Route('', name: 'cities', methods: ['GET'])]
    public function list(Request $request): Response
    {
        ['q' => $query, 'filter' => $filter, 'page' => $page] = self::listState($request->query);
        $found = $this->cities->search($query, $filter);
        $pages = max(1, (int) ceil(\count($found) / self::PER_PAGE));
        $page = min($page, $pages);
        $cities = \array_slice($found, ($page - 1) * self::PER_PAGE, self::PER_PAGE);

        return $this->render('tiles_admin/cities.html.twig', [
            'cities' => $cities,
            'jobs' => $this->queue->all(),
            'archives' => array_column(array_map(fn (TileCity $city): array => [$city->getId(), $this->mirror->hasArchive($city)], $cities), 1, 0),
            'found' => \count($found),
            'state' => ['q' => $query, 'filter' => $filter, 'page' => $page],
            'pages' => $pages,
            'filters' => $this->cities->counts(),
            'last_sync' => $this->cities->lastSync(),
        ]);
    }

    #[Route('/sync', name: 'cities_sync', methods: ['POST'])]
    #[IsCsrfTokenValid('tiles_admin_cities')]
    public function sync(CityImporter $importer): Response
    {
        try {
            $result = $importer->import();
            $this->addFlash('success', \sprintf('%d Städte abgerufen, %d davon neu.', $result['total'], $result['new'])
                . ($result['missing'] > 0 ? \sprintf(' %d bekannte fehlen bei criticalmass.in und sind markiert.', $result['missing']) : '')
                . ($result['skipped'] > 0 ? \sprintf(' %d Einträge waren unbrauchbar.', $result['skipped']) : ''));
        } catch (ExceptionInterface|\RuntimeException $exception) {
            $this->addFlash('danger', 'Abruf gescheitert, die gespeicherten Städte sind unverändert. ' . $exception->getMessage());
        }

        return $this->redirectToRoute('tiles_admin_cities');
    }

    #[Route('/choose', name: 'cities_choose', methods: ['POST'])]
    #[IsCsrfTokenValid('tiles_admin_cities')]
    public function choose(Request $request): Response
    {
        $ids = array_map(intval(...), array_filter($request->request->all('ids'), static fn (mixed $id): bool => \is_string($id) && 1 === preg_match('/^\d{1,9}$/D', $id)));
        $cities = [] === $ids ? [] : $this->cities->findBy(['id' => $ids]);

        if ([] === $cities) {
            $this->addFlash('warning', 'Keine Stadt angekreuzt.');
        } elseif ('drop' === $request->request->getString('action')) {
            $dropped = $this->mirror->drop($cities);
            $this->addFlash('success', match ($dropped) {
                0 => 'Nichts geändert: Keine der Städte war gewählt.',
                1 => 'Eine Stadt abgewählt.',
                default => $dropped . ' Städte abgewählt.',
            } . ($dropped > 0 ? ' Vorhandene Archive bleiben und werden weiter ausgeliefert, aber nicht mehr mit allen anderen aktualisiert. Löschen geht einzeln auf der Seite der Stadt.' : ''));
        } else {
            ['chosen' => $chosen, 'refused' => $refused] = $this->mirror->choose($cities);

            if ($chosen > 0 || [] === $refused) {
                $this->addFlash('success', match ($chosen) {
                    0 => 'Nichts geändert: Alle angekreuzten Städte waren schon gewählt.',
                    1 => 'Eine Stadt gewählt. Ihr Archiv steht in der Warteschlange.',
                    default => $chosen . ' Städte gewählt. Ihre Archive stehen in der Warteschlange.',
                });
            }

            foreach ($refused as $name => $reason) {
                $this->addFlash('danger', $name . ' nicht gewählt. ' . $reason);
            }
        }

        return 'city' === $request->request->getString('back') && 1 === \count($cities)
            ? $this->redirectToRoute('tiles_admin_city', ['id' => $cities[0]->getId()])
            : $this->redirectToRoute('tiles_admin_cities', self::listState($request->request));
    }

    #[Route('/{id<\d{1,9}>}', name: 'city', methods: ['GET'])]
    public function city(int $id, TileIndex $index, TileIndexBuilder $builder): Response
    {
        $city = $this->find($id);
        $refusal = null;

        try {
            $bbox = $city->bbox();
        } catch (TileAreaNotRefreshable $exception) {
            $bbox = null;
            $refusal = $exception->german;
        }

        $archive = $this->mirror->hasArchive($city);

        return $this->render('tiles_admin/city.html.twig', [
            'city' => $city,
            'bbox' => $bbox,
            'refusal' => $refusal,
            // Ohne das eine und das andere gehört ein Gebiet dieses Namens jemand anderem.
            'job' => null === $city->isMirrored() && !$archive ? null : $this->queue->find($city->getArea()),
            'size' => $archive ? (int) filesize($index->archivePath($city->getArea())) : null,
            'sidecar' => $archive ? $builder->readSidecar($city->getArea()) : null,
        ]);
    }

    #[Route('/{id<\d{1,9}>}/radius', name: 'city_radius', methods: ['POST'])]
    #[IsCsrfTokenValid('tiles_admin_cities')]
    public function radius(int $id, Request $request, EntityManagerInterface $entityManager, PlanetLocator $planet): Response
    {
        $city = $this->find($id);
        $back = $this->redirectToRoute('tiles_admin_city', ['id' => $id]);
        $input = trim($request->request->getString('radius'));

        if ('' !== $input && (1 !== preg_match('/^\d{1,3}$/D', $input) || (int) $input < TileCity::RADIUS_MIN || (int) $input > TileCity::RADIUS_MAX)) {
            $this->addFlash('danger', \sprintf('Der Umkreis muss eine ganze Zahl zwischen %d und %d km sein.', TileCity::RADIUS_MIN, TileCity::RADIUS_MAX));

            return $back;
        }

        $before = $city->getEffectiveRadius();
        $city->setRadius('' === $input ? null : (int) $input);

        if (true === $city->isMirrored() && $before !== $city->getEffectiveRadius()) {
            try {
                $city->bbox();
            } catch (TileAreaNotRefreshable $exception) {
                $this->addFlash('danger', 'Umkreis nicht geändert. ' . $exception->german);

                return $back;
            }

            // Zusammen: sonst könnte der Auftrag drankommen, bevor der Umkreis gespeichert ist.
            $requested = $entityManager->wrapInTransaction(function () use ($city, $planet, $entityManager): bool {
                if (!$this->queue->request($city->getArea(), $planet->lastKnown()['version'] ?? null)) {
                    $entityManager->clear();

                    return false;
                }

                return true;
            });

            // Der laufende Ausschnitt nähme noch den alten Umkreis, und danach forderte ihn niemand neu an.
            if (!$requested) {
                $this->addFlash('warning', 'Umkreis nicht geändert: Das Gebiet ist gerade in Arbeit. Bitte danach noch einmal versuchen.');

                return $back;
            }

            $this->addFlash('success', 'Umkreis gespeichert. Das Gebiet wird neu ausgeschnitten, sobald die Warteschlange drankommt.');
        } else {
            $entityManager->flush();
            $this->addFlash('success', 'Umkreis gespeichert.');
        }

        return $back;
    }

    /**
     * Trägt nur ein: der Webserver darf im Kachelverzeichnis nichts löschen.
     */
    #[Route('/{id<\d{1,9}>}/delete-archive', name: 'city_delete_archive', methods: ['POST'])]
    #[IsCsrfTokenValid('tiles_admin_cities')]
    public function deleteArchive(int $id, Request $request): Response
    {
        $city = $this->find($id);

        if (true === $city->isMirrored() || !$this->mirror->hasArchive($city)) {
            $this->addFlash('danger', 'Nicht gelöscht: Die Stadt ist noch gewählt, oder es gibt kein Archiv.');
        } elseif ('1' !== $request->request->getString('confirm')) {
            $this->addFlash('danger', 'Nicht gelöscht: Bitte das Häkchen zur Bestätigung setzen.');
        } elseif ($this->queue->request($city->getArea(), null, TileQueue::DELETE)) {
            $this->addFlash('success', 'Das Archiv wird gelöscht, sobald die Warteschlange drankommt.');
        } else {
            $this->addFlash('warning', 'Nicht gelöscht: Das Gebiet ist gerade in Arbeit. Bitte danach noch einmal versuchen.');
        }

        return $this->redirectToRoute('tiles_admin_city', ['id' => $id]);
    }

    private function find(int $id): TileCity
    {
        return $this->cities->find($id) ?? throw $this->createNotFoundException();
    }

    /**
     * @return array{q: string, filter: string, page: int}
     */
    private static function listState(InputBag $input): array
    {
        $filter = $input->getString('filter');

        return [
            'q' => mb_substr(mb_scrub($input->getString('q'), 'UTF-8'), 0, 100),
            'filter' => \in_array($filter, TileCityRepository::FILTERS, true) ? $filter : TileCityRepository::FILTERS[0],
            'page' => max(1, (int) $input->getString('page')),
        ];
    }
}
