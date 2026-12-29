<?php declare(strict_types=1);

namespace App\Service\Tiles;

use App\Entity\TileCity;

/**
 * Womit wird ein Gebiet neu ausgeschnitten? Eine gespiegelte Stadt nach Lage und
 * Umkreis, alles andere so, wie es die Begleitdatei vom letzten Mal beschreibt.
 */
final class TileAreaParameters
{
    public function __construct(private readonly TileIndexBuilder $builder)
    {
    }

    /**
     * @param TileCity|null $city die Stadt, der das Gebiet gehört
     *
     * @return array{slug: string, name: string, kind: string, bbox: ?list<float|int>, minzoom: ?int, maxzoom: ?int, criticalmass: ?array{id: ?int, slug: ?string}}
     *
     * @throws TileAreaNotRefreshable
     */
    public function resolve(string $slug, ?TileCity $city): array
    {
        if (true === $city?->isMirrored()) {
            return [
                'slug' => $slug,
                'name' => $city->getName(),
                'kind' => 'area',
                'bbox' => $city->bbox(),
                'minzoom' => null,
                'maxzoom' => null,
                'criticalmass' => ['id' => $city->getId(), 'slug' => $city->getSlug()],
            ];
        }

        $sidecar = $this->builder->readSidecar($slug) ?? throw TileAreaNotRefreshable::noSidecar();

        if (false !== ($sidecar['region'] ?? null)) {
            throw true === ($sidecar['region'] ?? null) ? TileAreaNotRefreshable::polygon() : TileAreaNotRefreshable::incomplete();
        }

        ['kind' => $kind, 'bbox' => $bbox, 'minzoom' => $minzoom, 'maxzoom' => $maxzoom] = $sidecar + ['kind' => null, 'bbox' => null, 'minzoom' => null, 'maxzoom' => null];

        if (!\in_array($kind, ['area', 'base'], true) || !\is_array($bbox) || !TileExtractor::isValidBbox($bbox) || !\is_int($minzoom) || !\is_int($maxzoom) || $minzoom < 0 || $minzoom > $maxzoom || $maxzoom > TileIndex::MAX_ZOOM) {
            throw TileAreaNotRefreshable::incomplete();
        }

        $criticalmass = $sidecar['criticalmass'] ?? null;

        return [
            'slug' => $slug,
            'name' => \is_string($sidecar['name'] ?? null) ? $sidecar['name'] : $slug,
            'kind' => $kind,
            // Eine Grundkarte ohne eigenes Rechteck wurde ohne --bbox ausgeschnitten; die Begleitdatei nennt dann die ganze Welt.
            'bbox' => 'base' === $kind && TileExtractor::WORLD == $bbox ? null : $bbox,
            'minzoom' => $minzoom,
            'maxzoom' => $maxzoom,
            'criticalmass' => \is_array($criticalmass) ? [
                'id' => \is_int($criticalmass['id'] ?? null) ? $criticalmass['id'] : null,
                'slug' => \is_string($criticalmass['slug'] ?? null) ? $criticalmass['slug'] : null,
            ] : null,
        ];
    }
}
