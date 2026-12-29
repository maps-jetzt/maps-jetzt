<?php declare(strict_types=1);

namespace App\Controller;

use App\Repository\TileAdminPasskeyRepository;
use App\Repository\TileCityRepository;
use App\Service\Tiles\PlanetLocator;
use App\Service\Tiles\TileAreaNotRefreshable;
use App\Service\Tiles\TileAreaOverview;
use App\Service\Tiles\TileAreaParameters;
use App\Service\Tiles\TileIndexBuilder;
use App\Service\Tiles\TileQueue;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Adminbereich des Kachel-Spiegels. Gibt es nur auf dem Kachel-Host: als
 * Bedingung statt als "host", weil der Router den Wert sonst in seinen Cache schriebe
 * und eine Änderung von TILES_HOST erst nach cache:clear gälte.
 */
#[Route('/admin', name: 'tiles_admin_', condition: self::ON_TILES_HOST)]
#[IsGranted('ROLE_TILES_ADMIN')]
class TileAdminController extends AbstractController
{
    public const string ON_TILES_HOST = "request.getHost() === env('TILES_HOST')";

    #[Route('', name: 'overview', methods: ['GET'])]
    public function overview(Request $request, TileAreaOverview $overview): Response
    {
        $sort = self::sort($request)['sort'];

        return $this->render('tiles_admin/overview.html.twig', $overview->build($sort) + ['sort' => $sort]);
    }

    /**
     * Trägt nur ein, ausgeschnitten wird in app:tiles:work.
     */
    #[Route('/areas/refresh', name: 'area_refresh', methods: ['POST'])]
    #[IsCsrfTokenValid('tiles_admin_areas')]
    public function refresh(Request $request, TileAreaParameters $parameters, TileCityRepository $cities, TileQueue $queue, PlanetLocator $planet): Response
    {
        $slug = $request->request->getString('area');

        if (1 !== preg_match(TileIndexBuilder::SLUG_PATTERN, $slug) || \strlen($slug) > 255) {
            throw new BadRequestHttpException();
        }

        try {
            $name = $parameters->resolve($slug, $cities->findOneBy(['area' => $slug]))['name'];

            if ($queue->request($slug, $planet->lastKnown()['version'] ?? null)) {
                $this->addFlash('success', $name . ' wird aktualisiert, sobald die Warteschlange drankommt. Bis dahin gilt das bisherige Archiv.');
            } else {
                $this->addFlash('warning', $name . ' ist gerade in Arbeit.');
            }
        } catch (TileAreaNotRefreshable $exception) {
            $this->addFlash('danger', $slug . ' lässt sich nicht aktualisieren. ' . $exception->german);
        }

        return $this->redirectToRoute('tiles_admin_overview', self::sort($request));
    }

    #[Route('/areas/refresh-outdated', name: 'areas_refresh_outdated', methods: ['POST'])]
    #[IsCsrfTokenValid('tiles_admin_areas')]
    public function refreshOutdated(Request $request, TileAreaOverview $overview, TileQueue $queue): Response
    {
        ['areas' => $areas, 'planet' => $planet, 'unusable' => $unusable] = $overview->build(TileAreaOverview::SORTS[0]);
        $queued = 0;

        if (null === $unusable) {
            foreach ($areas as $area) {
                $queued += (int) ($area['due'] && $queue->request($area['slug'], $planet['version'] ?? null));
            }
        }

        $this->addFlash($queued > 0 ? 'success' : 'warning', match ($queued) {
            0 => 'Nichts angefordert: Kein Gebiet ist veraltet, oder alle stehen schon in der Warteschlange.',
            1 => 'Ein Gebiet steht jetzt in der Warteschlange.',
            default => $queued . ' Gebiete stehen jetzt in der Warteschlange, alle mit demselben Planet-Stand.',
        });

        return $this->redirectToRoute('tiles_admin_overview', self::sort($request));
    }

    #[Route('/passkeys', name: 'passkeys', methods: ['GET'])]
    public function passkeys(TileAdminPasskeyRepository $passkeys): Response
    {
        return $this->render('tiles_admin/passkeys.html.twig', ['passkeys' => $passkeys->findBy([], ['id' => 'ASC'])]);
    }

    #[Route('/passkeys/{id<\d{1,9}>}/remove', name: 'passkey_remove', methods: ['POST'])]
    #[IsCsrfTokenValid('tiles_admin_passkey_remove')]
    public function removePasskey(int $id, TileAdminPasskeyRepository $passkeys): Response
    {
        if ($passkeys->removeUnlessLast($id)) {
            $this->addFlash('success', 'Passkey entfernt. Auf dem Gerät selbst musst du ihn getrennt löschen.');
        } else {
            $this->addFlash('danger', 'Nicht entfernt: Es gibt diesen Passkey nicht mehr, oder er ist der letzte.');
        }

        return $this->redirectToRoute('tiles_admin_passkeys');
    }

    /**
     * Beantwortet die Firewall; die Route muss es trotzdem geben.
     */
    #[Route('/logout', name: 'logout', methods: ['POST'])]
    public function logout(): never
    {
        throw new \LogicException('Handled by the firewall.');
    }

    /**
     * @return array{sort: string}
     */
    private static function sort(Request $request): array
    {
        $sort = $request->query->getString('sort');

        return ['sort' => \in_array($sort, TileAreaOverview::SORTS, true) ? $sort : TileAreaOverview::SORTS[0]];
    }
}
