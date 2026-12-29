<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\TileAdminPasskey;
use App\Repository\TileAdminInvitationRepository;
use App\Repository\TileAdminPasskeyRepository;
use App\Security\PasskeyCeremony;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Webauthn\Bundle\Security\Authentication\Exception\WebauthnAuthenticationFailureException;

/**
 * Anmelden und Passkeys registrieren. Registrieren darf, wer angemeldet ist oder
 * einen gültigen Einmal-Link aus app:tiles:admin-link hat.
 *
 * Ohne eigenes CSRF-Token: gespeichert und angemeldet wird nur mit der Antwort
 * eines Passkeys auf eine Aufgabe aus derselben Sitzung, erzeugt auf dieser Adresse.
 */
#[Route('/admin', name: 'tiles_admin_', condition: TileAdminController::ON_TILES_HOST)]
class TileAdminPasskeyController extends AbstractController
{
    public function __construct(
        private readonly PasskeyCeremony $ceremony,
        private readonly TileAdminInvitationRepository $invitations,
        private readonly TileAdminPasskeyRepository $passkeys,
    ) {
    }

    #[Route('/login', name: 'login', methods: ['GET'])]
    public function login(): Response
    {
        return $this->isGranted('ROLE_TILES_ADMIN') ? $this->redirectToRoute('tiles_admin_overview') : $this->render('tiles_admin/login.html.twig');
    }

    /**
     * Nur JSON: das kann ein Formular auf einer fremden Seite nicht schicken. Es käme ohne Cookie an,
     * und die Sitzung, die hier beginnt, überschriebe eine angemeldete.
     */
    #[Route('/login/options', name: 'login_options', methods: ['POST'])]
    public function loginOptions(Request $request): JsonResponse
    {
        if ('json' !== $request->getContentTypeFormat()) {
            throw new UnsupportedMediaTypeHttpException();
        }

        return $this->ceremony->loginOptions($request);
    }

    /**
     * Beantwortet TileAdminAuthenticator; die Route muss es trotzdem geben.
     */
    #[Route('/login', name: 'login_check', methods: ['POST'])]
    public function loginCheck(): never
    {
        throw new \LogicException('Handled by the authenticator.');
    }

    /**
     * Der Token steht im Link hinter "#" und kommt deshalb weder hier noch in einem Zugriffsprotokoll an.
     */
    #[Route('/register', name: 'register', methods: ['GET'])]
    public function register(): Response
    {
        return $this->render('tiles_admin/register.html.twig');
    }

    #[Route('/register/options', name: 'register_options', methods: ['POST'])]
    public function registerOptions(Request $request): JsonResponse
    {
        $token = $request->getPayload()->getString('token');

        if (!$this->isGranted('ROLE_TILES_ADMIN') && !$this->invitations->isValid($token)) {
            return $this->invalidLink();
        }

        return $this->ceremony->registrationOptions($request);
    }

    #[Route('/register', name: 'register_check', methods: ['POST'])]
    public function registerCheck(Request $request, EntityManagerInterface $entityManager): JsonResponse
    {
        $token = $request->getPayload()->getString('token');
        $name = mb_substr(trim($request->getPayload()->getString('name')), 0, TileAdminPasskey::NAME_LENGTH) ?: 'Passkey';
        $loggedIn = $this->isGranted('ROLE_TILES_ADMIN');

        try {
            $record = $this->ceremony->verifyRegistration($request);
        } catch (WebauthnAuthenticationFailureException|BadRequestHttpException) {
            return new JsonResponse(['error' => 'Der Passkey konnte nicht geprüft werden. Bitte noch einmal versuchen.'], Response::HTTP_BAD_REQUEST);
        }

        if (null !== $this->passkeys->findOneByCredentialId($record->publicKeyCredentialId)) {
            return new JsonResponse(['error' => 'Dieser Passkey ist schon gespeichert.'], Response::HTTP_CONFLICT);
        }

        // Zusammen oder gar nicht: scheitert das Speichern, bleibt der Link gültig.
        $saved = $entityManager->wrapInTransaction(function () use ($loggedIn, $token, $record, $name): bool {
            if (!$loggedIn && !$this->invitations->redeem($token)) {
                return false;
            }

            $this->passkeys->add($record, $name);

            return true;
        });

        if (!$saved) {
            return $this->invalidLink();
        }

        $this->addFlash('success', $loggedIn ? 'Passkey hinzugefügt.' : 'Passkey gespeichert. Du kannst dich jetzt damit anmelden.');

        return new JsonResponse(['redirect' => $this->generateUrl($loggedIn ? 'tiles_admin_passkeys' : 'tiles_admin_login')]);
    }

    private function invalidLink(): JsonResponse
    {
        return new JsonResponse(['error' => 'Der Link ist unvollständig, abgelaufen oder schon benutzt. Einen neuen erzeugt app:tiles:admin-link.'], Response::HTTP_FORBIDDEN);
    }
}
