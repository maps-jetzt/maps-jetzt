# Testarchive für den Kachel-Spiegel

Drei kleine PMTiles-v3-Archive samt Begleitdatei (`<slug>.json`), zusammen rund 75 KB.
Die Kacheln sind keine echten Vektorkacheln, sondern gzip-gepackter Text wie
`city:14/8647/5294` plus Füllbytes – der Leser und die Auslieferung reichen Bytes
nur durch, auf den Inhalt kommt es nicht an.

| Archiv | Inhalt | deckt ab |
|---|---|---|
| `world.pmtiles` | Grundkarte z0–5, 1365 Kacheln in 143 Einträgen | `run_length > 1` (längster Lauf 672), mehrfach genutzte Inhalte |
| `region.pmtiles` | z0–14, 452 Kacheln, Stand `20261220_080001_pt` | 7 Blattverzeichnisse, Läufe auf z12, zwei fehlende Kacheln im Rechteck (innen und am Rand) |
| `city.pmtiles` | z0–14, 63 Kacheln, liegt in `region`, Stand `20261227_080001_pt` | Überlappung, Polygon-Ausschnitt mit zwei fehlenden Kacheln |

Was in welchem Archiv liegt, steht in `tests/Tiles/TileFixtures.php`; der Generator und
die Tests rechnen beide daraus.

## Neu erzeugen

```bash
php tests/Fixtures/tiles/generate.php
```

`generate.php` enthält einen eigenen kleinen PMTiles-Schreiber. go-pmtiles legt
Blattverzeichnisse erst an, wenn das Wurzelverzeichnis nicht mehr in 16 KiB passt – dafür
bräuchte es mehrere tausend Kacheln. Der eigene Schreiber teilt schon nach 64 Einträgen.

## Gegen go-pmtiles geprüft

Damit die Archive nicht nur zum eigenen Leser passen, prüft sie die Referenzimplementierung
(go-pmtiles 1.31.2):

```bash
php tests/Fixtures/tiles/generate.php --verify=/pfad/zu/pmtiles
```

Das ruft je Archiv `pmtiles verify` auf und holt jede einzelne Kachel (und jedes Loch) mit
`pmtiles tile <archiv> <z> <x> <y>`; die Bytes müssen dem entsprechen, was der Generator
geschrieben hat. Ausgabe des letzten Laufs:

```
world   14307 Bytes, 1365 Kacheln, 143 Einträge (20 mit run_length > 1, längster Lauf 672), 123 Inhalte, 0 Blätter
  go-pmtiles: verify ok, 1365 Kacheln byteweise verglichen
region  50850 Bytes,  452 Kacheln, 429 Einträge (6 mit run_length > 1, längster Lauf 18), 423 Inhalte, 7 Blätter
  go-pmtiles: verify ok, 454 Kacheln byteweise verglichen
city     7828 Bytes,   63 Kacheln,  63 Einträge (0 mit run_length > 1, längster Lauf 1), 63 Inhalte, 0 Blätter
  go-pmtiles: verify ok, 65 Kacheln byteweise verglichen
```

In der umgekehrten Richtung wurde `PmtilesReader` byteweise mit `pmtiles tile` verglichen:
an einem echten OpenFreeMap-Ausschnitt (Hamburg, 653 Kacheln, alle), an einem mit go-pmtiles
erzeugten Archiv mit 317 618 Kacheln in 78 Blattverzeichnissen und an einem mit Läufen und
mehrfach genutzten Inhalten (je 600 zufällige Kacheln samt Rand), jeweils mit und ohne APCu.
