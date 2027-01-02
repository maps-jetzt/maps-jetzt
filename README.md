# maps.jetzt

A geospatial web application for visualizing heatmaps of GPS tracks and generating static map images. Built with Symfony, PostGIS, and OpenLayers.

## Features

- **Heatmap Visualization** -- Aggregate encoded polylines into heatmaps, rendered from MVT vector tiles with a glow effect, selectable color schemes and clickable tracks
- **Static Map Generation** -- Create PNG or WebP images with polylines and FontAwesome markers via API
- **API Documentation** -- Swagger UI at `/api/doc` with full OpenAPI specs
- **Tile Mirror** -- Vector tiles for selected areas from PMTiles archives on `tiles.maps.jetzt`, everything else redirected to OpenFreeMap
- **Tile Admin** -- Choose cities from criticalmass.in to mirror, refresh tile areas and see their age, size and requests on `tiles.maps.jetzt/admin`, login by passkey only

## Tech Stack

| Layer | Technology |
|---|---|
| Backend | Symfony 8.2, PHP 8.5 |
| Database | PostgreSQL 15, PostGIS 3.3 |
| ORM | Doctrine with `jsor/doctrine-postgis` |
| Frontend | OpenLayers 10, Bootstrap 5.3, Stimulus, Webpack Encore |
| API Docs | NelmioApiDocBundle (Swagger/OpenAPI) |
| Heatmap basemap | OpenFreeMap Liberty style, shown in grayscale by a CSS filter (bundled in `assets/styles/liberty.json`, tiles from the [mirror](#tile-mirror-tilesmapsjetzt) `tiles.maps.jetzt`, sprites, glyphs and relief through the proxy `maps.jetzt/tiles/ofm/`; label fonts (Noto Sans) are part of the asset build) |
| Static map tiles | OpenStreetMap raster tiles, URL configurable via `STATIC_MAP_TILE_URL` |

## Requirements

- PHP 8.5+ with GD extension (including WebP and FreeType support)
- PostgreSQL 15+ with PostGIS
- Node.js 18+
- Composer

## Setup

### 1. Clone and install dependencies

```bash
git clone git@github.com:maps-jetzt/maps-jetzt.git
cd maps-jetzt

composer install
npm install
```

### 2. Start the database

```bash
docker compose up -d postgis
```

This starts a PostGIS container on port **25432** with database `gis`, user `docker`, password `docker`.

### 3. Configure environment

The default `.env` is pre-configured for the Docker setup:

```
DATABASE_URL="pgsql://docker:docker@127.0.0.1:25432/gis?serverVersion=15&charset=utf8"
```

Override locally with `.env.local` if needed. Two more variables matter:

| Variable | Description |
|---|---|
| `STATIC_MAP_API_TOKENS` | Comma-separated list of API tokens for all writing API requests. Empty (the default) means every writing request is rejected, so set real tokens in `.env.local`. |
| `STATIC_MAP_TILE_URL` | Tile URL template for static maps, defaults to `https://tile.openstreetmap.org/{z}/{x}/{y}.png`. In production, point it to a caching tile proxy to spare the OSM servers. |

### 4. Create the database schema

```bash
php bin/console doctrine:migrations:migrate
```

The migration creates the `heatmap` and `heatmap_polyline` tables including the GIST index on the geometry column.

> **Note:** Avoid `doctrine:schema:update --force`: it may fail because it tries to drop `pg_cron` sequences.

### 5. Build frontend assets

```bash
npm run dev       # Development build
npm run watch     # Development build with watch
npm run build     # Production build
```

### 6. Start the web server

```bash
symfony serve
```

The application is now available at `https://127.0.0.1:8000`.

## Usage

### Web Interface

| Route | Description |
|---|---|
| `/` | Home page; on the subdomains a redirect to `maps.jetzt` |
| `/heatmap/{identifier}` | Heatmap visualization for a specific identifier |
| `https://heat.maps.jetzt/{identifier}` | The same page under its short address |
| `/api/doc` | Swagger UI with API documentation |

### CLI Commands

**Seed a heatmap with test data:**

```bash
php bin/console app:seed-heatmap my-heatmap --tracks=200
```

Generates random tracks and stores them in the given heatmap.

### Tests

```bash
php bin/phpunit
```

The heatmap tests need the running PostGIS container and use the database from `.env.test`. Tile requests go to an unreachable address in the test environment, so the static map tests run without network access.

## API

All endpoints are documented at `/api/doc`. Summary:

### Authentication

Every writing request (`POST`, `PATCH`, `DELETE`, ...) below `/api/` needs one of the tokens from `STATIC_MAP_API_TOKENS`:

```
Authorization: Bearer <token>
```

Without a valid token the API answers with `401`. Reading requests, tiles and generated images are public.

### Heatmaps

| Method | Endpoint | Description |
|---|---|---|
| `POST` | `/api/heatmaps` | Create a new heatmap, optionally with `center` (`[lon, lat]`) and `zoom` |
| `PATCH` | `/api/heatmaps/{identifier}` | Update `center` and `zoom` of a heatmap |
| `POST` | `/api/heatmaps/{identifier}/polylines` | Add Google-encoded polylines, returns their MD5 hashes |
| `GET` | `/api/heatmaps/{identifier}/polylines` | List polylines with hash, creation date and bounding box |
| `DELETE` | `/api/heatmaps/{identifier}/polylines/{hash}` | Delete a polyline by its hash |
| `GET` | `/tiles/heatmaps/{identifier}/{z}/{x}/{y}.mvt` | MVT vector tiles for a heatmap (with `ETag`, cached for one hour) |

**Create a heatmap and add polylines:**

```bash
# Create heatmap
curl -X POST https://127.0.0.1:8000/api/heatmaps \
  -H 'Authorization: Bearer <token>' \
  -H 'Content-Type: application/json' \
  -d '{"identifier": "my-heatmap", "center": [9.99, 53.55], "zoom": 12}'

# Add polylines (Google Encoded Polyline format)
curl -X POST https://127.0.0.1:8000/api/heatmaps/my-heatmap/polylines \
  -H 'Authorization: Bearer <token>' \
  -H 'Content-Type: application/json' \
  -d '{"polylines": ["myyeI}r_|@aCyAg@qP..."]}'
```

### Static Map

| Method | Endpoint | Description |
|---|---|---|
| `POST` | `/api/static-map` | Generate a map image with polylines and markers |
| `GET` | `/maps/{filename}` | Fetch a generated image |
| `DELETE` | `/api/maps/{filename}` | Delete a generated image |

On `static.maps.jetzt` the same endpoints have short addresses: `POST /`, `GET /{filename}` and `DELETE /{filename}`. Generating and deleting need a token there as well.

**Generate a static map:**

```bash
curl -X POST https://127.0.0.1:8000/api/static-map \
  -H 'Authorization: Bearer <token>' \
  -H 'Content-Type: application/json' \
  -d '{
    "width": 800,
    "height": 600,
    "format": "webp",
    "elements": [
      {
        "type": "polyline",
        "data": "myyeI}r_|@aCyAg@qPOkYO_H_LtB",
        "color": "#FF0000",
        "strokeWidth": 3
      },
      {
        "type": "marker",
        "lat": 53.549,
        "lon": 9.997,
        "icon": "location-dot",
        "color": "#FF0000"
      }
    ]
  }'
```

`width` and `height` must be between 100 and 2000 pixels, `format` is `png` (default) or `webp`, and a request may contain up to 100 elements. The response is JSON with the URL of the generated image. Images are cached by content hash in `public/maps/`.

## Tile Mirror (tiles.maps.jetzt)

Vector tiles for the areas we care about, served from our own host instead of OpenFreeMap. The tiles come from [PMTiles](https://docs.protomaps.com/pmtiles/) archives cut out of the OpenFreeMap planet; everything outside those areas is redirected to OpenFreeMap. Serving tiles involves no database: the archive files and their JSON sidecars are the source of truth. Only the [request statistics](#request-statistics) end up in one.

### How it answers

Only requests whose host is `TILES_HOST` are handled; the same paths on any other host are ordinary 404s, and every other path on the tiles host (`/maps/...`, `/api/...`) goes through the normal routes.

| Request | Answer |
|---|---|
| `GET /{z}/{x}/{y}.pbf`, tile in an archive | `200`, `application/vnd.mapbox-vector-tile`, stored gzip bytes passed through (`Content-Encoding: gzip`), unpacked for clients that do not accept gzip |
| same, `If-None-Match` matches | `304` |
| tile in no archive | `302` to the same tile on OpenFreeMap, `Cache-Control: public, max-age=300` |
| tile in no archive, no fresh upstream template | `404` |
| tile missing inside an area that was cut by bounding box | `204` (see below) |
| `z` above 14, or `x`/`y` outside the zoom level | `404` (clients overzoom from z14) |
| `GET /planet` | TileJSON for the style's source `url` |

All answers carry `Access-Control-Allow-Origin: *`. Tiles get `Cache-Control: public, max-age=86400` and `Vary: Accept-Encoding`: the URLs are not versioned and archives are replaced at most weekly, so a client keeps a tile for a day and then revalidates, which is usually a `304`. The ETag is strong and built from the archive (slug, source version, file time and size) and the tile's offset and length; the gzip and the unpacked representation have different ETags.

Which archive answers:

- Zoom levels up to the base archive's maximum (z7) come from the base archive only.
- Above that, every area whose bounding box touches the tile is a candidate, newest source version first. If the first candidate does not have the tile, the next one is asked (city areas overlap larger ones).
- A tile that is missing in the middle of an area cut by `--bbox` does not exist in the planet either, so the answer is `204` (an empty tile for MapLibre and OpenLayers) instead of a redirect that would only miss again. This is never assumed for areas cut by `--region` (tiles outside the polygon are missing on purpose) or for the outermost row and column of an area; those fall through to the next candidate and finally to the redirect.
- A damaged or missing archive is logged and skipped; the visitor gets the next candidate or the redirect, never a 500. The same happens to the few requests that are in flight while `app:tiles:extract` replaces an archive (with APCu the directories of the old file are never combined with the bytes of the new one). A damaged `_index.php` is logged and treated like a missing one: everything is redirected until `app:tiles:index` has run.
- Misses are redirected, never proxied through PHP: a proxied miss blocks a worker for 60–80 ms and stalls the local tiles behind it.

The content type is `application/vnd.mapbox-vector-tile`: it is the registered type for vector tiles and the one OpenFreeMap sends, so local and redirected tiles look the same to clients and caches. (The heatmap overlay tiles keep `application/x-protobuf`.)

### Configuration

| Variable | Default | Meaning |
|---|---|---|
| `TILES_HOST` | `tiles.maps.jetzt` | Host that serves tiles (compared with the request's host, without port) |
| `TILES_PUBLIC_URL` | empty | Base of the tile URL in the TileJSON, e.g. `https://tiles.maps.jetzt`. Empty: the request's scheme and `TILES_HOST`, without port |
| `TILES_DIR` | `var/tiles` | Archives, sidecars, index, upstream template |
| `TILES_STATS_DIR` | `var/tiles-stats` | Request log, see [Request statistics](#request-statistics). Must be writable by the PHP-FPM user |
| `TILES_SOURCE` | `latest` | Planet archive (URL or path) for `app:tiles:extract`; `latest` resolves the newest version. The [queue](#cities-and-the-queue) ignores it |
| `PMTILES_BINARY` | `pmtiles` | [go-pmtiles](https://github.com/protomaps/go-pmtiles/releases) binary. Use an absolute path: cron usually searches only `/usr/bin:/bin` |
| `TILES_UPSTREAM` | `https://tiles.openfreemap.org/planet` | TileJSON that names the current upstream tile URL |

`TILES_DIR` contains, per area, `<slug>.pmtiles` and `<slug>.json`, plus `_index.php` (compiled lookup table), `_upstream.json` (redirect target) and `_planet.json` (newest planet version at the last lookup). Put it outside the release directory if deployments replace `var/`. Only the deploy user should be able to write there: `_index.php` is PHP code that every tile request includes.

A sidecar looks like this:

```json
{
    "slug": "hamburg",
    "name": "Hamburg",
    "kind": "area",
    "bbox": [9.77, 53.42, 10.23, 53.68],
    "minzoom": 0,
    "maxzoom": 14,
    "source": "https://btrfs.openfreemap.com/areas/planet/20261227_080001_pt/tiles.pmtiles",
    "source_version": "20261227_080001_pt",
    "osm_date": "2026-12-21",
    "extracted_at": "2026-12-28T23:24:56+00:00",
    "region": false,
    "criticalmass": {"id": null, "slug": "hamburg"},
    "file_size": 31937023,
    "tile_count": 653
}
```

`kind` is `base` for the world-wide low-zoom archive or `area`; `region` is `true` when the area was cut along a polygon. An archive without sidecar is still served, with bounding box and zoom range from its header; the same fallback applies, with a warning, when the sidecar's `bbox` is not four numbers in the order minLon, minLat, maxLon, maxLat. `app:tiles:index` leaves out archives that are unreadable, truncated or not gzip-compressed vector tiles and names each one in a warning.

### Commands

```bash
# World z0-7 (once per planet version)
php bin/console app:tiles:extract world --kind=base --name=World

# An area by bounding box (Hamburg: 653 tiles, 32 MB)
php bin/console app:tiles:extract hamburg --name=Hamburg --bbox=9.77,53.42,10.23,53.68 \
    --criticalmass-slug=hamburg

# An area along a polygon, limited zoom range
php bin/console app:tiles:extract duene --region=duene.geojson --minzoom=10

# Refresh the redirect target (cron, hourly)
php bin/console app:tiles:upstream

# Move the logged requests into the database (cron, every five minutes)
php bin/console app:tiles:stats-flush

# How often were tiles requested, per area, in the last 7 and 30 days? (--zoom: split by zoom level)
php bin/console app:tiles:stats

# Rebuild the index after copying or deleting archives by hand, or after a round with --no-index
php bin/console app:tiles:index

# Which planet version would "latest" use? (cron, daily: the admin area shows the result)
php bin/console app:tiles:latest

# Fetch the cities from criticalmass.in, as the button in the admin area does
php bin/console app:tiles:cities

# Work off the queue of requested areas (cron, every minute; -v shows the progress of go-pmtiles)
php bin/console app:tiles:work

# Look up the newest planet version and queue all outdated areas (cron, daily, optional)
php bin/console app:tiles:refresh

# One-time link to register a passkey for the admin area
php bin/console app:tiles:admin-link
```

`app:tiles:extract` runs `pmtiles extract`, which fetches only the needed byte ranges of the planet archive. The result is written next to the current archive, checked (header, every directory, tile count, file length) and only then renamed into place, followed by the sidecar and the index. If the download fails or the result is incomplete, the previous archive stays untouched. Slugs must match `[a-z0-9-]+`.

A run that is killed (signal, cron timeout) cannot clean up after itself. Its partial file `.<slug>.<random>.pmtiles.tmp` is removed by the next `app:tiles:extract`, once nothing has written to it for an hour. If only the PHP process is killed, go-pmtiles ends at its next progress output; if its download has stalled and it prints nothing, the next extraction stops it.

Only one extraction runs at a time, whether it was started by hand or by the queue; a second one waits. Before and during an extraction 1 GB of disk space has to stay free (plus 1.2 times the size of the archive that is being replaced at the start), otherwise it is aborted. If go-pmtiles prints nothing for 15 minutes, it is stopped.

For a round over many areas, pass `--no-index` to every extraction and build the index once at the end:

```bash
php bin/console app:tiles:extract hamburg --bbox=9.77,53.42,10.23,53.68 --no-index
php bin/console app:tiles:extract berlin --bbox=13.09,52.34,13.76,52.68 --no-index
php bin/console app:tiles:index
```

This is not about the time a rebuild takes (0.13 s for 400 archives). The index is a PHP file in the OPcache of the web processes, and every new version leaves the previous one behind as wasted memory until PHP-FPM is reloaded: measured 317 KB per rebuild with 400 areas, so a round that rebuilds after each of 400 areas would waste about 125 MB, the whole default `opcache.memory_consumption`.

OpenFreeMap publishes each planet version under `https://btrfs.openfreemap.com/areas/planet/<version>/tiles.pmtiles` and lists all files in `https://btrfs.openfreemap.com/files.txt`. `app:tiles:latest` picks the highest version that has a `tiles.pmtiles`; by hand:

```bash
curl -s https://btrfs.openfreemap.com/files.txt | grep -o 'areas/planet/[0-9_]*_pt/tiles.pmtiles' | sort | tail -1
```

Pass `--source=<url or path>` (or set `TILES_SOURCE`) to pin a version, e.g. to extract all areas from the same planet.

OpenFreeMap's tile URLs carry the version (`/planet/20261220_080001_pt/{z}/{x}/{y}.pbf`) and old versions are removed. Redirects therefore use a template that `app:tiles:upstream` reads from the upstream TileJSON and stores in `_upstream.json`; the request path never touches the network. A template older than 24 hours is not used any more (answer: `404`), so run the command from cron.

### Request statistics

Which areas are worth refreshing more often, which cities are missing? Every answered tile request appends one line such as `2026-12-29 14 hamburg` to `TILES_STATS_DIR/requests.log`: day (UTC), zoom level, area. No IP address, user agent, referrer or tile coordinates are stored. `app:tiles:stats-flush` adds the lines up in the table `tile_request_count`, one row per day, area and zoom level.

| Answer | Counted as |
|---|---|
| `200`, `304`, `204` | a request for the area whose archive answered (`204`: the area knows that the tile is empty) |
| `302` | redirected (`_upstream` in the table) |
| `404` because the redirect template is missing or too old | redirected as well: the tile was wanted and is not here |
| `404` for `z` above 14 or impossible `x`/`y`, `HEAD`, `/planet`, other hosts | not counted |

Create the table once with `php bin/console doctrine:migrations:migrate`. If the tables were created by hand as described under Setup, the first migration would fail on them; run only this one instead: `php bin/console doctrine:migrations:execute --up 'DoctrineMigrations\Version20261229120000'`. Then add to the crontab **of the user PHP-FPM runs as** (the command renames, seals and deletes files that the web processes created):

```cron
*/5 * * * * cd /path/to/maps-jetzt && APP_ENV=prod php bin/console app:tiles:stats-flush > /dev/null
```

Only the success message is discarded. Errors and warnings go to stderr, so cron mails them if `MAILTO` and a mail system are set up; otherwise redirect stderr to a log file (`2>> /path/to/file.log`).

Put `TILES_STATS_DIR` on a local file system, outside the release directory if deployments replace `var/`, and not inside `TILES_DIR`: the web processes must be able to write here, and must not be able to write there.

What the numbers do not show:

- Tiles that the browser or a CDN takes from its cache never reach the server. Tiles are cacheable for a day, so the numbers say how often tiles were fetched, not how often they were looked at, and regular visitors are under-represented. Redirects are cacheable for only five minutes and therefore count higher in comparison.
- Redirected requests are known per zoom level only, not by place. They show how much is missing, not which city.
- Requests the client cancels while the tile is being sent are often missing: PHP ends the script when the connection is gone, before it counts. This happens when a map is panned or zoomed quickly, and mostly to large tiles.
- Bots and visitors are not told apart.
- Where areas overlap, only the one that answered is counted.

How it behaves when something goes wrong:

- Counting happens after the response has been sent (PHP-FPM). A directory that is not writable or a full disk costs statistics, never a tile, and is not logged.
- If the cron job never runs, the log stops growing at 64 MB (about three million requests) and further requests are not counted; the next flush warns about it.
- If the flush fails or is killed, the file it was working on stays behind as `requests.<id>.log` and the next run finishes it first, without counting anything twice. While the database is down there is at most one such file next to the active log, so 128 MB in total.
- A second flush at the same time steps aside. Unreadable lines are skipped and reported.

Measured on the development machine (macOS, PHP-FPM behind Caddy, `APP_ENV=prod`, with and without counting alternating request by request, 45 KB tile): with all settings from the next section the client waits 918 µs without and 917 µs with counting (median of 4000 pairs), without them 1532 and 1538 µs. The PHP worker is busy about 0.1 ms longer after the response, almost all of it for opening and closing the file. Linux was not measured. A request writes 15 to 25 bytes, about 220 KB per 10,000 requests; the database sees one small transaction per flush.

### Admin area

`https://tiles.maps.jetzt/admin` lists every area with kind, planet version and age, archive size, requests in the last 7 and 30 days and a status, plus the requests redirected to OpenFreeMap and the newest planet version. Areas can be refreshed there one by one or all outdated ones together, and under "Städte" you choose which cities are mirrored. The routes exist on `TILES_HOST` only and are `404` everywhere else.

| Status | Meaning |
|---|---|
| aktuell | cut from the newest known planet version |
| veraltet | a newer planet version is available |
| Stand unklar | the area has no version, or the newest one is not known yet |
| nicht im Index | the archive is fine, but the index does not know it or still describes its predecessor: run `app:tiles:index` |
| Archiv fehlt | the index or a sidecar names an archive that is not there, or the archive of a chosen city is gone |
| noch kein Archiv | the city is chosen and waits for its first extraction |
| Archiv beschädigt | the archive is unreadable, truncated or in an unsupported format; `app:tiles:index` names the reason |
| entfernt | only the statistics still know the area |

If `TILES_DIR` is missing, not readable for the web server or has no index, for example because the volume is not mounted, a warning above the table says so. The table is then not reliable: areas that only the statistics know show up as "entfernt".

The page never asks OpenFreeMap. It shows what the last successful `app:tiles:latest` (or an `app:tiles:extract` from `latest`) left in `_planet.json`, and says so when that is more than two days old. Run it daily from the crontab of the user who may write to `TILES_DIR` (not needed if `app:tiles:refresh` runs daily, which looks up the version as well):

```cron
17 6 * * * cd /path/to/maps-jetzt && APP_ENV=prod php bin/console app:tiles:latest > /dev/null
```

#### Cities and the queue

"Städte" fetches the list from `https://criticalmass.in/api/city` (743 cities in December 2026). An answer that fails, contains no usable city or lacks more than half of the known ones changes nothing; if such a loss is real, run `app:tiles:cities --force`. Cities that are gone upstream are marked, never deleted, and stay mirrored. Coordinates or population that upstream drops keep their last value. New cities carry a badge for 30 days and have their own filter.

A city's area is the bounding box around a circle of 15 km, or 30 km above 500,000 inhabitants; each city can have its own radius from 5 to 100 km. For most cities criticalmass.in knows no population (567 of 743, among them Milan, Sydney and Boston); they get 15 km. Cities without coordinates, and areas that would cross the date line or 85° north or south, are refused with a reason.

| Action | Effect |
|---|---|
| Spiegeln (choose) | the archive is requested; its name is the city's slug reduced to `[a-z0-9-]`. An existing archive with that name is taken over only if its sidecar names this city, otherwise the city gets a name with its id appended |
| Abwählen (drop) | the archive stays and is still served, but no longer refreshed with all others |
| Archiv löschen (delete) | only for cities that are not chosen, one at a time, with a confirmation |
| Change the radius | a chosen city is extracted again |
| Any of these while the area is being worked on | choosing, deleting, refreshing and a new radius are refused, try again afterwards. A dropped city's running extraction may finish, but is not retried |
| Aktualisieren (refresh) | requests this area. Also offered while a failed job waits for its next attempt, and then starts over at once |
| Alle veralteten aktualisieren | requests every outdated area, and chosen cities whose archive is missing or damaged. Dropped cities are left out |

The web server only writes requests into the table `tile_job`; it neither runs go-pmtiles nor needs write access to `TILES_DIR`. `app:tiles:work` does the work, one area after the other, and ends when nothing is due. A second worker steps aside. There is one row per area, so an area cannot be queued twice.

- **Failure**: the previous archive stays in service. The job is tried three times, after 10 minutes and again after an hour, then it is "gescheitert"; the overview shows the last error. If OpenFreeMap does not answer or lists no planet version, that costs no attempt: the worker stops and the next run asks again.
- **Crash or reboot**: the next worker finds the abandoned job and repeats it. The interrupted attempt counts. If no cron job runs any more, the overview says so: after 15 minutes for a waiting job, after three hours for one that was running.
- **Planet version**: jobs are pinned to the newest version known when they were requested, so a round has one version. If OpenFreeMap has removed it by the time a job runs, all remaining jobs of that version move to the newest one, and the worker says so. Areas finished before that show up as outdated.
- **Areas without a city** (Germany, the world, anything cut by hand) are refreshed with name, kind, bounding box and zoom range from their sidecar. That is impossible without a sidecar, with an incomplete one, and for areas cut by `--region`, because the sidecar does not contain the polygon; the overview says so, and `app:tiles:extract` remains the way.
- **Index**: rebuilt after the first area, then at most every ten minutes and at the end (see above for the reason). If a run dies before that, `.unindexed` in `TILES_DIR` makes the next one do it.
- If `TILES_DIR` has no index, worker and refresh stop: the volume is probably not mounted. On a new server the index comes with the world map (step 5 below), or from `app:tiles:index`.

Crontab of the user who may write to `TILES_DIR`:

```cron
# Required: work off the queue
* * * * * cd /path/to/maps-jetzt && APP_ENV=prod php bin/console app:tiles:work >> /path/to/tiles.log 2>&1
# Optional: refresh everything by itself when a new planet version appears (roughly weekly)
47 5 * * * cd /path/to/maps-jetzt && APP_ENV=prod php bin/console app:tiles:refresh >> /path/to/tiles.log 2>&1
# Optional: notice new cities
27 5 * * 1 cd /path/to/maps-jetzt && APP_ENV=prod php bin/console app:tiles:cities >> /path/to/tiles.log 2>&1
```

The commands write errors to stdout, so send their output to a log file rather than to `/dev/null`; an idle worker prints nothing. Instead of the first line, a loop does the same: `while true; do php bin/console app:tiles:work; sleep 60; done`.

Disk space, from extractions and dry runs with the planet of 2026-12-27:

| Area | Size |
|---|---|
| 15 km: Bozeman / Uelzen / Jena | 4 / 9 / 13 MB |
| 15 km: Greven / Kyoto / Paris | 17 / 27 / 63 MB |
| 30 km: Hamburg / Munich / Berlin / Cologne | 56 / 62 / 75 / 90 MB |
| World z0-7 | 272 MB |

Expect about 20 MB for a small city and 75 MB for a large one: some 3 GB for 100 cities including the world, and by extrapolation 10 to 20 GB for all 742 with coordinates (not measured). Add the largest single archive once more, because the new one is written next to the old, and the 1 GB that must stay free. Hamburg took 9 seconds and Greven 5 on the development machine, so 100 cities take a quarter of an hour or so.

#### Setup

From an empty system to mirrored cities: install [go-pmtiles](https://github.com/protomaps/go-pmtiles/releases) and put its absolute path into `PMTILES_BINARY` (cron does not search `/usr/local/bin`), create `TILES_DIR` as the user who will run the cron jobs, readable for the web server, then follow the steps.

1. Create the tables: `php bin/console doctrine:migrations:migrate`. If the other tables were created by hand, run only `Version20261229120000` (statistics), `Version20261229180000` (passkeys) and `Version20261229210000` (cities and queue), each with `php bin/console doctrine:migrations:execute --up 'DoctrineMigrations\Version...'`. The overview needs all of them, so migrate before the new code serves requests.
2. Build the assets (`npm run build`); `/build` must be reachable on the tiles host.
3. Create the first link on the server and open it on the device that should hold the passkey:

   ```bash
   php bin/console app:tiles:admin-link
   ```

   The link is valid once, for 15 minutes, and voids any earlier one. Only a hash of its token is stored, and the token is behind the `#`, so it does not show up in access logs. Do not send the link through channels others can read: whoever opens it first gets in.
4. Log in and add a second passkey on another device under "Passkeys" (or with another link). The last passkey cannot be removed.
5. On the server, cut the world map for the low zoom levels: `php bin/console app:tiles:extract world --kind=base --name=World`. This also creates the index, without which the queue does not start, and notes the newest planet version.
6. Set up the cron jobs: `app:tiles:work` from [Cities and the queue](#cities-and-the-queue), `app:tiles:upstream` hourly, `app:tiles:stats-flush` every five minutes, and `app:tiles:refresh` or `app:tiles:latest` daily.
7. In the admin area open "Städte", fetch the cities, tick the ones you want and choose "Spiegeln". The overview shows how the queue gets on.

There are no accounts, passwords or public registration: whoever holds one of the passkeys is the admin. A session belongs to the passkey it was started with and ends when that passkey is removed. The device has to verify its user (fingerprint, face or PIN) for every login.

#### Configuration and HTTPS

There are no variables of its own; two existing ones and `APP_SECRET` matter:

| Variable | Meaning here |
|---|---|
| `TILES_HOST` | Host of the admin area and relying party ID of the passkeys. **Changing it invalidates all passkeys.** |
| `TILES_PUBLIC_URL` | The only origin passkey answers are accepted from, and the start of the link. Empty: `https://` plus `TILES_HOST`. If set, its host must be `TILES_HOST` |
| `APP_SECRET` | Must not be empty: the login throttling needs it |

HTTPS is required: browsers offer passkeys only in a secure context, and the session cookie is always `Secure` (and `HttpOnly`, `SameSite=Lax`). Behind a TLS-terminating proxy set `SYMFONY_TRUSTED_PROXIES`; otherwise all visitors share the proxy's IP address, and with it the limit for login attempts (5 per minute for a passkey and address, 25 per address).

`localhost` counts as secure without HTTPS, an IP address does not work as relying party ID. For local development (Chrome and Firefox; Safari refuses `Secure` cookies over http):

```bash
TILES_HOST=localhost TILES_PUBLIC_URL=http://localhost:8130 php -d variables_order=EGPCS -S localhost:8130 -t public
```

Pass the same variables to `app:tiles:admin-link`, or put them into `.env.local`.

#### All passkeys lost

Run `app:tiles:admin-link` on the server, register a new passkey with the link, log in and remove the lost ones. If a device was stolen, remove its passkey first thing; to lock everybody out at once, run `php bin/console dbal:run-sql 'DELETE FROM tile_admin_passkey'` before creating the link. All sessions end with that, too.

### Pointing the map style at the mirror

In `assets/styles/liberty.json` the `openmaptiles` source reads `"url": "https://tiles.maps.jetzt/planet"`: the TileJSON there names `https://tiles.maps.jetzt/{z}/{x}/{y}.pbf`, zoom 0–14, and the attribution and `vector_layers` of the newest archive. Sprites, glyphs and the `ne2_shaded` raster source are not mirrored. They come through `https://maps.jetzt/tiles/ofm/`, a caching nginx proxy in front of OpenFreeMap that does not pass on visitors' IP addresses (configured on the server, not in this repository). In production `TILES_UPSTREAM=https://maps.jetzt/tiles/ofm/planet` sends redirects for missing tiles there as well. To use the map without the mirror, set the source back to `https://tiles.openfreemap.org/planet`. The tile URL in the TileJSON is `TILES_PUBLIC_URL` if that is set. Otherwise it is the request's scheme plus `TILES_HOST`, never the port from the `Host` header: the document is publicly cacheable for an hour, and a port chosen by one client must not end up in what a shared cache hands to everyone else. Set `TILES_PUBLIC_URL` when the mirror is reached on a non-standard port (local trial: `TILES_PUBLIC_URL=http://127.0.0.1:8130`) or behind a TLS-terminating proxy; without it the proxy case needs `SYMFONY_TRUSTED_PROXIES`, otherwise the URL says `http`.

The proxy must pass the original `Host` header on, because tiles are only served when the request's host equals `TILES_HOST`. A proxy that rewrites `Host` and sends `X-Forwarded-Host` instead gets a `404` unless `SYMFONY_TRUSTED_HEADERS` includes `x-forwarded-host` (it is not among Symfony's defaults).

### Deployment and performance

The web server must send every request for the tiles host to `public/index.php` (the bundled `.htaccess` does). A tile request is dominated by booting Symfony, not by reading the tile, so the settings below matter more than anything in the tile code.

Measured on the development machine (PHP 8.5.1, `php -S`, `APP_ENV=prod`, OPcache on, one request at a time, 46 KB tile from a 32 MB city archive unless noted). "In PHP" is the median time from script start to shutdown over 1500 requests; "ab" is the median of `ab -c 1 -n 2000` including the TCP connection. PHP-FPM behind a web server was not measured; expect the same ranking with different absolute numbers.

How the request is answered (this is in the code):

| Variant | In PHP | Files loaded |
|---|---|---|
| Route + controller | 0.87 ms | 238 |
| Listener on `kernel.request`, before router and session | 0.70 ms | 208 |
| Listener, and `kernel.finish_request` stopped for tile requests | 0.60 ms | 167 |

The last step skips the clean-up listeners of router, locale and Webpack Encore, which a tile request never used; Encore's listener alone builds a cache pool and an HTTP client on every request. After it, no HttpClient, router, Twig or Doctrine service is instantiated for a tile (of Doctrine only the bundle class that the kernel creates at boot).

Deployment settings, each one alone on top of the 0.60 ms, and all together:

| Setting | In PHP |
|---|---|
| `composer dump-autoload --classmap-authoritative` | 0.40 ms |
| `opcache.preload=config/preload.php` | 0.35 ms |
| `composer dump-env prod` | 0.55 ms |
| APCu loaded | 0.50 ms (archive with leaf directories: 1.00 → 0.52 ms) |
| `opcache.validate_timestamps=0` | 0.61 ms (no gain) |
| classmap + preload + dump-env + APCu | 0.20 ms |

End to end with `ab`: 1.03 ms for route + controller without any of the settings, 0.33 ms for the listener with all of them (the controller with all of them: 0.47 ms).

What that means for a deployment:

```bash
composer install --no-dev --classmap-authoritative
composer dump-env prod
APP_ENV=prod php bin/console cache:warmup
```

```ini
; php.ini / FPM pool
opcache.preload=/path/to/maps-jetzt/config/preload.php
opcache.preload_user=www-data
extension=apcu
apc.shm_size=128M
```

- **APCu** is optional; the code uses it when it is loaded. Without it every request decodes the archive's directory again, which costs about 0.1 ms for a city and 0.5 ms for an archive with leaf directories (318,000 tiles, the bounding box of Germany). With it the decoded directories live in shared memory as packed strings, 24 bytes per tile entry: about 9 MB for an archive with 318,000 tiles. The default `apc.shm_size=32M` holds Germany plus a few cities; the 128M above leaves room for more. A full cache makes requests slower, not wrong. The redirect template is kept in APCu as well, for one minute: reading and decoding `_upstream.json` on every miss cost 19 µs of a redirect's 215 µs (all settings on, compared request by request over 4000 pairs). After `app:tiles:upstream` the web processes therefore keep redirecting to the previous template for up to a minute.
- **`opcache.validate_timestamps=0`** is *not* recommended here: no measurable gain, and the index is a PHP file that the console rewrites. With the default (`validate_timestamps=1`, `revalidate_freq=2`) FPM picks up a new index within two seconds. If timestamps are switched off anyway, reload PHP-FPM after every `app:tiles:extract` and `app:tiles:index`.
- With preloading, PHP-FPM has to be restarted on every deployment (as always with `opcache.preload`).
- The admin area brought the security and WebAuthn bundles, whose listeners on `kernel.response` would run for every tile (19 more files loaded). `kernel.response` is therefore stopped for tile requests as well: a listener that should see tile responses needs a priority above 16384. CPU instructions per request with and without the admin area (PHP-FPM, `APP_ENV=prod`, 195 KB tile, average of 600 requests): 6.47 against 6.66 million without the settings above, 2.79 against 2.83 million with all of them.
- Also measured and dropped because they did not pay off: stopping `kernel.terminate` (nothing), and moving the listener in front of Symfony's `DebugHandlersListener` (nothing).
- `TILES_HOST` is read at runtime; changing it needs no cache clear.
- Set `TILES_HOST`, `TILES_DIR` and `TILES_STATS_DIR` explicitly, e.g. in `.env.local` before `composer dump-env prod`, even if the values equal the defaults. A variable that is not in the environment is resolved through Symfony's env loaders on every request and only then falls back to the default from `services.yaml`: measured 4–5 µs per request for the first two together (210 against 215 µs for a redirect, all settings on).

### Tests

The tile tests need no database server (the statistics and admin tests use an SQLite file, so `pdo_sqlite` must be loaded), no network and no built assets: `php bin/phpunit tests/Tiles tests/Command`. They run on three small synthetic archives in `tests/Fixtures/tiles` (see the README there for how they were generated and checked against go-pmtiles). The admin tests go through registration and login with a passkey in software (`tests/Tiles/SoftwareAuthenticator.php`). The APCu path is only exercised when the extension is loaded with `apc.enable_cli=1`.

## Project Structure

```
src/
  Controller/
    HeatmapApiController.php      # Heatmap API + tiles
    HeatmapController.php         # Heatmap frontend page
    HomeController.php            # Home page
    StaticMapController.php       # Static map generation API
  EventSubscriber/
    ApiWriteAuthenticationSubscriber.php  # Bearer token check for writing API requests
  Entity/
    Heatmap.php                   # Heatmap container with optional viewport
    TileRequestCount.php          # Tile requests per day, area and zoom
    TileAdminPasskey.php          # Passkey for the tile admin area
    TileAdminInvitation.php       # One-time link to register one
    TileCity.php                  # City from criticalmass.in and whether it is mirrored
    TileJob.php                   # Latest extraction or deletion request per area
    HeatmapPolyline.php           # Polyline in heatmap (LINESTRING, SRID 3857)
  Service/
    GooglePolylineDecoder.php     # Decodes Google Encoded Polylines
    StaticMap/                    # Static map generation pipeline
      StaticMapGenerator.php      # Orchestrator
      TileCalculator.php          # Web Mercator math
      TileFetcher.php             # Parallel tile fetching
      ImageComposer.php           # GD image composition
      MarkerRenderer.php          # FontAwesome marker rendering
      PolylineDecoder.php         # Polyline to pixel coordinates
      BoundingBox.php             # Geographic bounds calculation
      ElementFactory.php          # JSON to DTO conversion
      FontAwesomeIconMap.php      # Icon name to Unicode mapping
  DTO/StaticMap/
    MapElementInterface.php
    PolylineElement.php
    MarkerElement.php
  Command/
    SeedHeatmapCommand.php        # Test data seeder

assets/
  controllers/
    heatmap_controller.js         # Stimulus: heatmap visualization
  styles/
    liberty.json                  # OpenFreeMap Liberty basemap style
  fonts/                          # FontAwesome and DejaVu Sans TTF files
```

## Database Notes

- **HeatmapPolyline** geometry is stored in SRID 3857 (Web Mercator), input in 4326 is transformed via `ST_Transform`
- Polylines are unique per heatmap by the MD5 hash of their encoded string
- MVT tiles are generated with `ST_AsMVT` / `ST_AsMVTGeom` and served as `application/x-protobuf`

## License

Proprietary
