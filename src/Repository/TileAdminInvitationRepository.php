<?php declare(strict_types=1);

namespace App\Repository;

use App\Entity\TileAdminInvitation;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TileAdminInvitation>
 */
class TileAdminInvitationRepository extends ServiceEntityRepository
{
    public const int LIFETIME_MINUTES = 15;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TileAdminInvitation::class);
    }

    /**
     * Es gilt immer nur der zuletzt erzeugte Link.
     */
    public function issue(): string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        $this->getEntityManager()->wrapInTransaction(function ($entityManager) use ($token): void {
            $entityManager->createQuery('DELETE FROM ' . TileAdminInvitation::class)->execute();
            $entityManager->persist(new TileAdminInvitation(self::hash($token), time() + self::LIFETIME_MINUTES * 60));
        });

        return $token;
    }

    public function isValid(string $token): bool
    {
        return 0 < (int) $this->getEntityManager()
            ->createQuery('SELECT COUNT(i.tokenHash) FROM ' . TileAdminInvitation::class . ' i WHERE i.tokenHash = :hash AND i.expiresAt > :now')
            ->execute(['hash' => self::hash($token), 'now' => time()], Query::HYDRATE_SINGLE_SCALAR);
    }

    /**
     * Prüfen und Verbrauchen in einer Anweisung: von zwei gleichzeitigen Anfragen gewinnt eine.
     */
    public function redeem(string $token): bool
    {
        return 1 === $this->getEntityManager()
            ->createQuery('DELETE FROM ' . TileAdminInvitation::class . ' i WHERE i.tokenHash = :hash AND i.expiresAt > :now')
            ->execute(['hash' => self::hash($token), 'now' => time()]);
    }

    /**
     * Ohne Salz und Streckung: 256 Zufallsbit lassen sich nicht erraten.
     */
    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
