<?php declare(strict_types=1);

namespace App\Service\Tiles;

/**
 * OpenFreeMap hat geantwortet, aber ohne einen Planet-Stand (Wartungsseite, leere Liste).
 */
final class PlanetListUnusable extends \RuntimeException
{
}
