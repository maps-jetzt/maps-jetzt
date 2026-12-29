<?php declare(strict_types=1);

namespace App\Security;

use App\Repository\TileAdminPasskeyRepository;
use Symfony\Component\HttpFoundation\Exception\RequestExceptionInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\CustomCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;
use Webauthn\Bundle\Security\Authentication\Exception\WebauthnAuthenticationFailureException;

final class TileAdminAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    public function __construct(
        private readonly PasskeyCeremony $ceremony,
        private readonly TileAdminPasskeyRepository $passkeys,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public function supports(Request $request): bool
    {
        return 'tiles_admin_login_check' === $request->attributes->get('_route');
    }

    public function authenticate(Request $request): Passport
    {
        try {
            $credentialId = $request->getPayload()->getString('id');
        } catch (RequestExceptionInterface $exception) {
            throw new BadCredentialsException(previous: $exception);
        }

        // So schreibt der Browser die Kennung (Base64url). Anderes, etwa ungültiges UTF-8 aus einem Formular, wäre für PostgreSQL ein Fehler.
        if (1 !== preg_match('/^[A-Za-z0-9_-]+$/D', $credentialId)) {
            throw new BadCredentialsException();
        }

        // Geprüft wird erst als Credentials, nicht schon hier: so greift vorher die Begrenzung der Versuche.
        return new Passport(new UserBadge($credentialId), new CustomCredentials(function () use ($request): bool {
            try {
                $this->passkeys->markUsed($this->ceremony->verifyLogin($request));
            } catch (WebauthnAuthenticationFailureException|BadRequestHttpException $exception) {
                throw new BadCredentialsException(previous: $exception);
            }

            return true;
        }, null));
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): Response
    {
        return new JsonResponse(['redirect' => $this->urls->generate('tiles_admin_overview')]);
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        if ($exception instanceof TooManyLoginAttemptsAuthenticationException) {
            return new JsonResponse(['error' => 'Zu viele Versuche. Bitte in einer Minute noch einmal.'], Response::HTTP_TOO_MANY_REQUESTS);
        }

        return new JsonResponse(['error' => 'Die Anmeldung hat nicht geklappt. Gehört der Passkey zu diesem Adminbereich?'], Response::HTTP_UNAUTHORIZED);
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return new RedirectResponse($this->urls->generate('tiles_admin_login'));
    }
}
