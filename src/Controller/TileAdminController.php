<?php declare(strict_types=1);

namespace App\Controller;

use App\Repository\TileAdminPasskeyRepository;
use App\Service\Tiles\TileAreaOverview;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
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
        $sort = $request->query->getString('sort');
        $sort = \in_array($sort, TileAreaOverview::SORTS, true) ? $sort : TileAreaOverview::SORTS[0];

        return $this->render('tiles_admin/overview.html.twig', $overview->build($sort) + ['sort' => $sort]);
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
}
