<?php declare(strict_types=1);

namespace App\Service\Tiles;

/**
 * Das Gebiet lässt sich nicht ausschneiden, und ein neuer Versuch änderte daran nichts.
 */
final class TileAreaNotRefreshable extends \RuntimeException
{
    /**
     * @param string $message für Kommandozeile und Warteschlange
     * @param string $german für den Adminbereich
     */
    private function __construct(string $message, public readonly string $german)
    {
        parent::__construct($message);
    }

    public static function noSidecar(): self
    {
        return new self('There is no readable sidecar, so the bounding box is unknown. Run app:tiles:extract with --bbox.', 'Die Begleitdatei fehlt oder ist unlesbar, der Ausschnitt ist deshalb unbekannt. Hier hilft nur app:tiles:extract.');
    }

    public static function polygon(): self
    {
        return new self('The area was cut along a polygon, which the sidecar does not contain. Run app:tiles:extract with --region.', 'Entlang eines Polygons ausgeschnitten, und das steht nicht in der Begleitdatei. Hier hilft nur app:tiles:extract mit --region.');
    }

    public static function incomplete(): self
    {
        return new self('The sidecar lacks a valid kind, bbox, minzoom or maxzoom. Run app:tiles:extract.', 'In der Begleitdatei fehlen Art, Rechteck oder Zoomstufen, oder sie sind ungültig. Hier hilft nur app:tiles:extract.');
    }

    public static function noPosition(): self
    {
        return new self('criticalmass.in has no coordinates for this city.', 'criticalmass.in nennt für diese Stadt keine Koordinaten.');
    }

    public static function atTheEdge(): self
    {
        return new self('The area would cross the date line or leave the map (85 degrees north or south).', 'Das Gebiet reichte über die Datumsgrenze oder über den Kartenrand (85° Nord oder Süd). Ein kleinerer Umkreis kann helfen.');
    }
}
