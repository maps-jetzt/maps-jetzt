<?php declare(strict_types=1);

namespace App\EventSubscriber;

use Doctrine\DBAL\Exception\TableNotFoundException;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Fehlt einem der app:tiles-Befehle die Tabelle, fehlt eine Migration: das sagen statt einer SQL-Meldung.
 */
#[AsEventListener]
final class TilesMissingTableListener
{
    public function __invoke(ConsoleErrorEvent $event): void
    {
        if ($event->getError() instanceof TableNotFoundException && str_starts_with((string) $event->getCommand()?->getName(), 'app:tiles:')) {
            // Ohne die ursprüngliche Ausnahme: die Konsole gäbe sie sonst mit aus.
            $event->setError(new \RuntimeException('A table of the tile mirror is missing. Create it with: php bin/console doctrine:migrations:migrate (see README, "Tile Mirror").'));
        }
    }
}
