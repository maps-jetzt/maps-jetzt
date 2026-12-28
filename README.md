# maps.jetzt

A geospatial web application for visualizing heatmaps of GPS tracks and generating static map images. Built with Symfony, PostGIS, and OpenLayers.

## Features

- **Heatmap Visualization** -- Aggregate encoded polylines into heatmaps, rendered from MVT vector tiles with a glow effect, selectable color schemes and clickable tracks
- **Static Map Generation** -- Create PNG or WebP images with polylines and FontAwesome markers via API
- **API Documentation** -- Swagger UI at `/api/doc` with full OpenAPI specs

## Tech Stack

| Layer | Technology |
|---|---|
| Backend | Symfony 8.2, PHP 8.5 |
| Database | PostgreSQL 15, PostGIS 3.3 |
| ORM | Doctrine with `jsor/doctrine-postgis` |
| Frontend | OpenLayers 10, Bootstrap 5.3, Stimulus, Webpack Encore |
| API Docs | NelmioApiDocBundle (Swagger/OpenAPI) |
| Heatmap basemap | OpenFreeMap Liberty style (bundled in `assets/styles/liberty.json`, tiles from `tiles.openfreemap.org`) |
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
| `/heatmap/{identifier}` | Heatmap visualization for a specific identifier |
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

## Project Structure

```
src/
  Controller/
    HeatmapApiController.php      # Heatmap API + tiles
    HeatmapController.php         # Heatmap frontend page
    StaticMapController.php       # Static map generation API
  EventSubscriber/
    ApiWriteAuthenticationSubscriber.php  # Bearer token check for writing API requests
  Entity/
    Heatmap.php                   # Heatmap container with optional viewport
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
