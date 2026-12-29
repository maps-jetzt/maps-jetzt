<?php declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\Bundle\Service\WebauthnOptionsResponse;
use Webauthn\Bundle\Service\WebauthnResponseVerifier;
use Webauthn\CredentialRecord;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * Anmelden und Registrieren mit Passkey, mit allen Vorgaben an einer Stelle:
 * gültig nur für TILES_HOST und nur von dessen eigener Adresse aus, und immer
 * mit Benutzerprüfung (Fingerabdruck, Gesicht oder PIN).
 *
 * Die Aufgabe (Challenge) liegt in der Sitzung und gilt einmal. Das schützt
 * zugleich vor fremden Seiten, die eine Anfrage unterschieben wollen.
 */
final class PasskeyCeremony
{
    private const string SCOPE_LOGIN = 'tiles-admin-login';
    private const string SCOPE_REGISTER = 'tiles-admin-register';
    private const string USER = 'tiles-admin';

    public function __construct(
        private readonly WebauthnOptionsResponse $options,
        private readonly WebauthnResponseVerifier $verifier,
        #[Autowire('%tiles.host%')]
        private readonly string $host,
        #[Autowire('%env(TILES_PUBLIC_URL)%')]
        private readonly string $publicUrl,
    ) {
    }

    /**
     * Adresse des Kachel-Hosts. TILES_PUBLIC_URL weicht nur beim Entwickeln ab (http, Port).
     */
    public function origin(): string
    {
        return rtrim($this->publicUrl, '/') ?: 'https://' . $this->host;
    }

    public function loginOptions(Request $request): JsonResponse
    {
        return $this->options->forRequest($this->host)
            // Kein Benutzername, also auch nichts zu verschleiern: der Browser bietet die gespeicherten Passkeys an.
            ->withFakeCredentialGenerator(null)
            ->withUserVerification(AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED)
            ->withScope(self::SCOPE_LOGIN)
            ->build($request);
    }

    public function verifyLogin(Request $request): CredentialRecord
    {
        $record = $this->verifier->forAssertion($this->host)
            ->withAllowedOrigins([$this->origin()])
            ->withScope(self::SCOPE_LOGIN)
            ->verify($request)
            ->credentialRecord;

        // Die verbrauchte Aufgabe sofort aus der Sitzungsdatei streichen. Sonst löscht der Wechsel der Sitzungskennung
        // die Datei, ohne sie vorher zu schreiben, und gleichzeitige Anfragen, die auf sie warten, lesen darin noch die
        // Aufgabe. Eine leere Sitzung würde ebenso nur gelöscht, deshalb der Eintrag.
        $request->getSession()->set(self::SCOPE_LOGIN, true);
        $request->getSession()->save();

        return $record;
    }

    public function registrationOptions(Request $request): JsonResponse
    {
        return $this->options->forCreation($this->host, PublicKeyCredentialUserEntity::create(self::USER, self::USER, 'Kachel-Admin'))
            ->withAuthenticatorSelectionCriteria(AuthenticatorSelectionCriteria::create(
                userVerification: AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED,
                residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_REQUIRED,
            ))
            ->withScope(self::SCOPE_REGISTER)
            ->build($request);
    }

    /**
     * Prüft nur; gespeichert wird zusammen mit dem Einlösen des Einmal-Links.
     */
    public function verifyRegistration(Request $request): CredentialRecord
    {
        return $this->verifier->forAttestation($this->host)
            ->withAllowedOrigins([$this->origin()])
            ->withScope(self::SCOPE_REGISTER)
            ->withSaveCredential(false)
            ->verify($request)
            ->credentialRecord;
    }
}
