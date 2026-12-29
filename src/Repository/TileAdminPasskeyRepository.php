<?php declare(strict_types=1);

namespace App\Repository;

use App\Entity\TileAdminPasskey;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Serializer\SerializerInterface;
use Webauthn\Bundle\Repository\CredentialRecordRepositoryInterface;
use Webauthn\CredentialRecord;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * @extends ServiceEntityRepository<TileAdminPasskey>
 */
class TileAdminPasskeyRepository extends ServiceEntityRepository implements CredentialRecordRepositoryInterface
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly SerializerInterface $serializer,
    ) {
        parent::__construct($registry, TileAdminPasskey::class);
    }

    public function findOneByCredentialId(string $publicKeyCredentialId): ?CredentialRecord
    {
        $passkey = $this->findOneBy(['credentialId' => self::encodeId($publicKeyCredentialId)]);

        return null === $passkey ? null : $this->toRecord($passkey);
    }

    /**
     * Alle Passkeys gehören demselben Admin.
     */
    public function findAllForUserEntity(PublicKeyCredentialUserEntity $publicKeyCredentialUserEntity): array
    {
        return array_map($this->toRecord(...), $this->findAll());
    }

    public function add(CredentialRecord $record, string $name): void
    {
        $this->getEntityManager()->persist(new TileAdminPasskey(
            self::encodeId($record->publicKeyCredentialId),
            $name,
            $this->serializer->serialize($record, 'json'),
        ));
        $this->getEntityManager()->flush();
    }

    /**
     * Nach einer Anmeldung: Zähler und Sicherungsstand des Passkeys haben sich geändert.
     */
    public function markUsed(CredentialRecord $record): void
    {
        $this->findOneBy(['credentialId' => self::encodeId($record->publicKeyCredentialId)])
            ?->markUsed($this->serializer->serialize($record, 'json'));
        $this->getEntityManager()->flush();
    }

    /**
     * Den letzten Passkey nicht: danach käme niemand mehr hinein.
     */
    public function removeUnlessLast(int $id): bool
    {
        return $this->getEntityManager()->wrapInTransaction(function ($entityManager) use ($id): bool {
            // Alle Zeilen sperren, sonst löschten zwei gleichzeitige Anfragen je einen von zweien.
            $passkeys = $this->createQueryBuilder('p')->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->getResult();

            // Per DQL statt remove(): das nähme dem Objekt in der Sitzung die Nummer, und die nächste Anfrage liefe auf einen Fehler.
            return \count($passkeys) > 1
                && 1 === $entityManager->createQuery('DELETE FROM ' . TileAdminPasskey::class . ' p WHERE p.id = :id')->execute(['id' => $id]);
        });
    }

    private static function encodeId(string $id): string
    {
        return rtrim(strtr(base64_encode($id), '+/', '-_'), '=');
    }

    private function toRecord(TileAdminPasskey $passkey): CredentialRecord
    {
        return $this->serializer->deserialize($passkey->getRecord(), CredentialRecord::class, 'json');
    }
}
