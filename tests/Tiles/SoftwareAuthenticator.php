<?php declare(strict_types=1);

namespace App\Tests\Tiles;

use CBOR\ByteStringObject;
use CBOR\MapObject;
use CBOR\NegativeIntegerObject;
use CBOR\TextStringObject;
use CBOR\UnsignedIntegerObject;

/**
 * Ein Passkey in Software: nimmt die Optionen des Servers und antwortet wie
 * navigator.credentials.create() und get() nach toJSON(), mit echtem
 * P-256-Schlüssel und echter Signatur. Jede Abweichung lässt sich einstellen,
 * damit die Tests auch das Ablehnen prüfen können.
 */
final class SoftwareAuthenticator
{
    private const int USER_PRESENT = 0x01;
    private const int USER_VERIFIED = 0x04;
    private const int ATTESTED_DATA = 0x40;

    public bool $userVerified = true;
    public int $counter = 0;
    /** null = die RP-ID aus den Optionen. */
    public ?string $rpId = null;

    private readonly \OpenSSLAsymmetricKey $key;
    private readonly string $id;
    private string $userHandle = '';

    public function __construct(public string $origin)
    {
        $this->key = openssl_pkey_new(['private_key_type' => \OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->id = random_bytes(32);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public function create(array $options): array
    {
        $this->userHandle = self::decode($options['user']['id']);
        $point = openssl_pkey_get_details($this->key)['ec'];
        $coseKey = MapObject::create()
            ->add(UnsignedIntegerObject::create(1), UnsignedIntegerObject::create(2))
            ->add(UnsignedIntegerObject::create(3), NegativeIntegerObject::create(-7))
            ->add(NegativeIntegerObject::create(-1), UnsignedIntegerObject::create(1))
            ->add(NegativeIntegerObject::create(-2), ByteStringObject::create(str_pad($point['x'], 32, "\0", \STR_PAD_LEFT)))
            ->add(NegativeIntegerObject::create(-3), ByteStringObject::create(str_pad($point['y'], 32, "\0", \STR_PAD_LEFT)));
        $attested = str_repeat("\0", 16) . pack('n', \strlen($this->id)) . $this->id . $coseKey;

        return $this->credential([
            'clientDataJSON' => self::encode($this->clientData('webauthn.create', $options['challenge'])),
            'attestationObject' => self::encode((string) MapObject::create()
                ->add(TextStringObject::create('fmt'), TextStringObject::create('none'))
                ->add(TextStringObject::create('attStmt'), MapObject::create())
                ->add(TextStringObject::create('authData'), ByteStringObject::create($this->authData($options['rp']['id'], self::ATTESTED_DATA) . $attested))),
            'transports' => ['internal'],
        ]);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public function get(array $options): array
    {
        $clientData = $this->clientData('webauthn.get', $options['challenge']);
        $authData = $this->authData($options['rpId']);
        openssl_sign($authData . hash('sha256', $clientData, true), $signature, $this->key, \OPENSSL_ALGO_SHA256);

        return $this->credential([
            'clientDataJSON' => self::encode($clientData),
            'authenticatorData' => self::encode($authData),
            'signature' => self::encode($signature),
            'userHandle' => self::encode($this->userHandle),
        ]);
    }

    public function credentialId(): string
    {
        return self::encode($this->id);
    }

    private function clientData(string $type, string $challenge): string
    {
        return json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $this->origin, 'crossOrigin' => false], \JSON_UNESCAPED_SLASHES);
    }

    private function authData(string $rpId, int $flags = 0): string
    {
        $flags |= self::USER_PRESENT | ($this->userVerified ? self::USER_VERIFIED : 0);

        return hash('sha256', $this->rpId ?? $rpId, true) . \chr($flags) . pack('N', $this->counter);
    }

    /**
     * @param array<string, mixed> $response
     *
     * @return array<string, mixed>
     */
    private function credential(array $response): array
    {
        return ['id' => $this->credentialId(), 'rawId' => $this->credentialId(), 'type' => 'public-key', 'authenticatorAttachment' => 'platform', 'clientExtensionResults' => [], 'response' => $response];
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $text): string
    {
        return base64_decode(strtr($text, '-_', '+/'));
    }
}
