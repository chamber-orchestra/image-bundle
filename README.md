# ChamberOrchestra ImageBundle

[![PHP Composer](https://github.com/chamber-orchestra/image-bundle/actions/workflows/php.yml/badge.svg)](https://github.com/chamber-orchestra/image-bundle/actions/workflows/php.yml)
[![PHPStan](https://img.shields.io/badge/PHPStan-max-brightgreen.svg)](https://phpstan.org/)
[![PHP-CS-Fixer](https://img.shields.io/badge/code%20style-PER--CS%20%2F%20Symfony-blue.svg)](https://cs.symfony.com/)
[![Latest Stable Version](https://img.shields.io/packagist/v/chamber-orchestra/image-bundle.svg)](https://packagist.org/packages/chamber-orchestra/image-bundle)
[![Total Downloads](https://img.shields.io/packagist/dt/chamber-orchestra/image-bundle.svg)](https://packagist.org/packages/chamber-orchestra/image-bundle)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)
[![PHP 8.5+](https://img.shields.io/badge/PHP-8.5%2B-777BB4.svg)](https://www.php.net/)
[![Symfony 8.2](https://img.shields.io/badge/Symfony-8.2-000000.svg)](https://symfony.com/)

**On-demand image processing, resizing, AVIF/WebP conversion, and caching for Symfony 8.**

A Symfony 8 bundle for image resizing, cropping, format conversion (AVIF, WebP, PNG, JPEG), and optimisation. Process images on demand through named **filter pipelines** — chains of processors (fit, fill, strip, interlace, optimize, output) and post-processors (avifenc, cwebp, MozJPEG, pngquant). Cache results to the local filesystem or S3-compatible storage and serve them via a controller that issues a `301` redirect to the cached URL. Nginx, Apache, and Caddy can serve cached images directly from disk — zero PHP overhead on cache hits.

Built for PHP 8.5 and Symfony 8. A modern, type-safe alternative to LiipImagineBundle.

---

## Table of contents

- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration) — full reference with all defaults
- [Usage](#usage) — Twig filters, macros, PHP API, serializer attribute
- [Processors](#processors) — fit, fill, optimize, strip, interlace, output
- [Post-processors](#post-processors) — avifenc, cwebp, mozjpeg, pngquant
- [Loaders](#loaders) — filesystem, stream, S3
- [Resolvers](#resolvers) — web_path, S3, PSR-6 cache decorator
- [Runtime filters](#runtime-filters) — HMAC-signed URLs, client SDKs (TypeScript, React, Next.js, Vue, Swift, Kotlin)
- [Cache invalidation](#cache-invalidation)
- [Web server configuration](#web-server-configuration) — nginx, Apache, Caddy
- [Extension points](#extension-points)
- [Testing](#testing)
- [License](#license)

---

## Features

- **On-demand image processing** — images are processed at first request and cached permanently
- **Filter pipelines** — compose processors and post-processors per named filter
- **Processors**: `fit`, `fill`, `strip`, `interlace`, `output`, `optimize` — resize, crop, strip metadata, set format
- **Post-processors**: `avifenc` (AVIF), `cwebp` (WebP), `mozjpeg` (JPEG optimisation), `pngquant` (PNG compression)
- **AVIF and WebP support** — convert images to next-gen formats via CLI post-processors or Imagick
- **Runtime filters** — pass processor options at runtime via HMAC-signed URLs
- **Runtime image URLs** — nginx-cacheable `GET /media/{pathHash}/{optionsHash}/{name}.{format}` endpoint with HMAC-validated parameters, usable from any client with the shared secret
- **Loaders**: `filesystem` (with path-traversal protection), `stream` (any PHP stream wrapper), `s3` (S3-compatible storage)
- **Resolvers**: `web_path` (filesystem + public URL), `s3` (S3/MinIO/DigitalOcean Spaces), `cache` (PSR-6 decorator)
- **Twig filters**: `image_filter`, `fit`, `fill`, `optimize`
- **Twig macros**: responsive `<picture>` elements with AVIF/WebP/fallback srcsets and CSS background helpers
- **Retina/HiDPI** — built-in pixel density multiplier for 2x and 3x output
- **Async processing** — offload image processing to Symfony Messenger workers (requires `symfony/messenger`)
- **Concurrency control** — limit parallel processing workers via distributed locks (requires `symfony/lock`)
- **Content-addressed caching** — URL changes when the image or options change; safe for `Cache-Control: immutable`
- **Auto cache invalidation** via event subscriber (integrates with `chamber-orchestra/file-bundle`)
- **Imagick and GD** drivers — configurable via short aliases (`gd`, `imagick`) or FQCN
- **Configurable binary paths** — set paths for `pngquant`, `cjpeg`, `cwebp`, `avifenc` in bundle config
- **SSRF protection** — `StreamLoader` validates URI schemes (both `scheme://` and compact `scheme:` forms) against an allowlist (default: `file`, `data`)
- **DoS protection** — pixel budget (25 MP), density cap (4x), and post-processor timeout cap (300s) prevent resource exhaustion
- **S3 hardening** — `Cache-Control` headers, optional ACL, dangerous extension blocking on upload
- **Cache optimisation** — `resolveIfStored()` combines existence check + URL resolution in a single pass
- **Serializer attribute** — repeatable `#[ImageFilter]` generates keyed image URLs in API responses with configurable formats, densities, and cached metadata (requires `symfony/serializer`)
- **Client SDKs** — TypeScript, React, Next.js, Vue, Swift, and Kotlin signing implementations included

---

## Requirements

| Dependency | Version |
|---|---|
| PHP | `^8.5` |
| Symfony | `8.2.*` |
| chamber-orchestra/file-bundle | `^8.2.1` |
| imagine/imagine | `^1.5` |
| psr/cache | `^3.0` |
| ext-dom, ext-libxml | `*` (SVG source validation) |
| ext-exif | `*` |
| ext-imagick *(recommended)* | any |

### Source formats

The source format is decided from the file **content** (never the extension or a client MIME type), before anything is decoded. A refused source raises `UnsupportedSourceFormatException`; a source over a limit or whose size cannot be read raises `SourceLimitExceededException` (both are HTTP 422 in the bundle controllers). Output formats are unaffected.

| `source_formats` value | Detected by | Checked before decoding |
|---|---|---|
| `png`, `webp`, `jpeg` (`jpg`, `jpe`) | file signature | bytes, pixels (APNG and animated WebP count frames), frames |
| `svg` | root element, see below | own byte limit, no external references or active content, pixels from width/height/viewBox |
| `avif` | ISO-BMFF `ftyp` brands | bytes, pixels from the `ispe` box, image sequences refused |
| `heic` (`heif`) | ISO-BMFF `ftyp` brands | same as AVIF |
| `gif` (opt-in) | file signature | bytes, pixels, frames |

The default is `[png, webp, jpeg, avif, heic]`. `svg` and `gif` are OPTIONS: they are accepted only when you add them to the list (`source_formats: [png, webp, jpeg, avif, heic, svg]`). SVG is opt-in on purpose: ImageMagick rasterises it itself and the bundle cannot bound the memory of that renderer in general (see the SVG section: enable it only with memory isolation on the host). Anything else (TIFF, PDF, BMP, ICO, PSD, ...) is refused.

**AVIF and HEIC** are ISO-BMFF containers. The file must start with an `ftyp` box (32-bit size, 16 to 256 bytes). Brand rule, over the major plus compatible brands: AVIF-specific brands are `avif`, `avis`; HEIC-specific brands are `heic`, `heix`, `hevc`, `hevx`, `heim`, `heis`; the generic HEIF brands `mif1` and `msf1` do not name a codec. A file with specific brands of both formats, with only generic brands, or whose major brand is not a brand of its format (`isom`, `mp42`, `qt  `, ...) is refused. The sequence brands `avis` and `msf1`, and any top-level `moov` box, are **refused** (the frame count of a sequence is not read, so `source_frames` could not be honoured; a still image has one frame). The boxes are then walked along the fixed path `meta > iprp > ipco > ispe` with header reads only (32-bit, 64-bit and size-0 box sizes, no overflow, no recursion, at most 1024 boxes, one `meta`); the largest `ispe` is the size and must fit `limits.source_pixels`. A truncated or overflowing box, a missing `ispe` or a zero dimension is refused. For AVIF PHP's `getimagesize` is used as a cross-check where it can read the file (it can only raise the figure, never lower it); HEIC has no PHP reader, so the `ispe` parse alone protects it. The structure is validated even when the limits are set to 0. Not checked: that the declared `ispe` matches what the decoder finally produces, and the codec payload itself (that is libheif / ImageMagick).

**SVG** is accepted only when it is self-contained and passive. The XML is parsed by libxml (`DOMDocument`, `LIBXML_NONET`, no entity substitution, no DTD loading) instead of a hand tokenizer, because a hand tokenizer disagrees with the real parser on comments, CDATA and processing instructions and every disagreement is a bypass. Rules:

- the root element must be `svg` in the `http://www.w3.org/2000/svg` namespace (after an optional UTF-8 BOM, whitespace, XML declaration, comments and processing instructions); an `<svg` inside a comment, CDATA or an `<html>` document is not an SVG; trailing bytes after the root (a PDF, a second root) fail to parse and are refused;
- any `<!DOCTYPE` (even without an internal subset) or `<!ENTITY` is refused before parsing (XXE, billion laughs), as are NUL bytes, UTF-16/32 and a declared encoding other than UTF-8 / US-ASCII;
- `<script>`, `<foreignObject>`, `<iframe>`, `<embed>`, `<object>`, `<audio>`, `<video>`, `on*` attributes, `javascript:` / `vbscript:` values, `@import`, `image-set(`, CSS escapes in styles, and `animate`/`set` of an `href` attribute are refused: an unsafe SVG is refused, not sanitised;
- names are compared lower-cased and **without their prefix, declared or not** (`<xlink:image>`, `<IMAGE>`, `<Script>`, `<s:foreignObject>`, `XLINK:HREF`, `x:onload`): with an undeclared prefix libxml keeps `xlink:href` as the local name while ImageMagick still follows it;
- every attribute whose name contains `href` (`href`, `xlink:href`, `a:href`, `HREF`, ...) and every CSS `url(...)` in any attribute or `<style>` (`fill`, `stroke`, `filter`, `mask`, `clip-path`, `marker-*`, `style`) must be a `#fragment` or a `data:image/png|jpeg|gif|webp;base64,` URI; `file:`, `http(s):`, `ftp:`, `php:`, absolute and relative paths and `data:image/svg+xml` are refused;
- an embedded `data:` image is decoded and validated like a source of its own: its bytes must really be a PNG, JPEG, WebP (`RIFF....WEBP`) or GIF whose header parses, its format must be in `source_formats` (a GIF is refused unless `gif` is enabled), its pixels (x frames) are added to those of the SVG raster and the sum must fit `limits.source_pixels`; at most 16 embedded images per SVG (the decoded bytes are bounded by `limits.svg_source_bytes`);
- the number of elements is bounded by `limits.svg_elements` (default 10000; every element costs rendering time, 200000 empty `<g/>` take about a minute of CPU);
- the byte size is bounded by `limits.svg_source_bytes` (default 1 MiB; 0 = use `limits.source_bytes`, or 50 MiB if that is 0 too), because the document is parsed in memory;
- the size comes from `width` / `height` / `viewBox` (`px`, `pt`, `pc`, `mm`, `cm`, `in` at 96 dpi, `em` = 16, `ex` = 8, unitless = px, `%` or a missing value = from the viewBox, rounded up). When only one side is given, the spec derives the other from the viewBox ratio while ImageMagick takes the viewBox side as it is: the **larger** of the two is measured. The raster pixels must fit `limits.source_pixels` before the decoder is called, and a size that cannot be determined is refused. The safety rules above are enforced even when the limits are 0.
- the sizing attributes of the root are matched like ImageMagick matches them: case-insensitively and without a prefix (`WIDTH`, `Height`, `x:width`, `viewbox`), and ImageMagick keeps the **last** one. A root with two attributes of the same lower-cased name among `width`, `height`, `viewBox`, `preserveAspectRatio` is refused, and so is a nested `<svg>` that carries any of them (it would rescale everything below it);
- geometry numbers are bounded by `limits.svg_max_number` (default 10000 pixels, see below): exceeding it is a limit breach (422), a value that is not a plain number is refused;
- the rendering time is bounded by `limits.time` (default 30 seconds, see below): a small document can still be expensive to rasterise (five `<circle r="10000" stroke-width="9999"/>`, 508 bytes, passed every other limit and tied up a worker for about 80 s).

The measured size is **written explicitly** onto the re-serialised root: every sizing attribute is removed and only a lowercase `width` and `height` in px (and, when the original had a valid one, a canonical `viewBox` with its own numbers; `preserveAspectRatio` is dropped) are written back, so ImageMagick rasterises exactly the size that was checked, whatever the viewBox or the case of the names says.

**Geometry bound (`limits.svg_max_number`).** The pixel budget does not cover memory that ImageMagick's SVG renderer spends on geometry. Measured on ImageMagick 7.1.1-43 (Docker, PHP 8.5.13): a stroke costs about 46 bytes of resident memory per pixel of its scaled width (`stroke-width="1e7"` or `transform="scale(1e7)"` with the default stroke: 0.5 GB, `5e7`: 2.3 GB, `1e8`: 4.6 GB, `1e9` was OOM-killed in review), and a circle, ellipse or rounded-rect radius grows to +45 MB at `1e4`, 0.47 GB at `1e5` and 2.3 GB at `1e6`. Tested constructs that stayed cheap at 1e6 on this build: path coordinates, dash arrays and offsets, miter limit, marker sizes, pattern sizes, gradient radii, `stdDeviation`, letter spacing, a nested svg's size. So `stroke-width`, `font-size` (and the `font` shorthand), `r`, `rx`, `ry` and every `transform`/`gradientTransform`/`patternTransform` factor (matrix, scale, translate, rotate and skew arguments; a skew counts as its tangent) in an attribute, a `style` attribute or a `<style>` block must be a plain number (units and exponent allowed, `%` and `em` converted like the size) up to `svg_max_number`, and the product of the largest cumulative scale (viewBox scale times the transform factors of the ancestors, at least 1) and the largest stroke-width or font-size must stay under it too, whatever inherits what. `transform` inside a `<style>` block is refused (its elements are unknown). Hex floats, `inf`, `nan`, `calc()` and a CSS comment inside such a value are refused because ImageMagick reads them with `strtod`. 10000 was chosen because it leaves a stroke or a radius at a few tens of MB in the measurements above, while icons, logos and illustrations use values far below it (a 24-unit viewBox shown at 512 px, scale 21, with a stroke of 2 is a product of 43). Raise it only together with host memory limits.

**Time limit (`limits.time`).** The size, element and number limits do not bound how long ImageMagick draws what is left: measured here (ImageMagick 7.1.1-43, Docker, PHP 8.5.13) one `<circle r="10000" stroke-width="9999"/>` takes about 15 s and the five-circle document above about 80 s, 9000 of them under the 1 MiB cap never finish. `limits.time` (default 30, 0 = no limit, discouraged) sets `Imagick::RESOURCETYPE_TIME` before every source is opened, for **every** format (a hostile AVIF, HEIC or PNG can be slow too), not only SVG. What it measures: the elapsed time of one decode (one read), not the age of the process and not a running total. Verified: with a limit of 2 s the five-circle document is aborted after about 2.6 s with a load error; a 4 s sleep before a read and eight consecutive 1.1 s reads under a 3 s limit in one process all still succeed, and a small document read right after an aborted one works. The check runs between drawing steps, so the abort can overshoot the limit (a limit of 5 s aborted at about 5.9 s in review) and a single primitive that never returns is not interrupted. The bundle treats the abort like any other decoder refusal: `UnsupportedSourceFormatException`, answered **422** by the controllers, because the source is what cannot be processed, not the server; the ImageMagick error stays in the exception chain. Guaranteed: the decode of one source is bounded to roughly `limits.time`; not covered: the later processing steps (resize, filters) and encoding, which work on a bounded raster. It is not a replacement for a host limit: keep a cgroup CPU quota or `ulimit -t` (CPU seconds) on the workers that process uploads as well.

A raw source that the application returns itself (the async path of the bundle controllers) is served with `X-Content-Type-Options: nosniff` and `Content-Security-Policy: sandbox; default-src 'none'; style-src 'unsafe-inline'`: an SVG shown in an `<img>` still renders, a directly opened one cannot run script or load anything. Processed results are always rasters: an SVG or HEIC source without `output.format` is written as PNG (the cache path ends in `.png` too), an explicit `svg` or `heic` output format is refused with an `InvalidArgumentException`, and a source that passed the checks but that ImageMagick then cannot decode is answered like any other unprocessable source (422, the decoder error stays in the exception chain; this includes resource and policy refusals of the decoder). A refused source answers 422 with a fixed message: neither the requested path nor the limit figures are sent to the client (they stay in the exception chain for the logs).

The backend is not handed the original file: the validated root element is re-serialised (no prolog; comments, processing instructions and CDATA sections are removed from the whole tree, CDATA becoming escaped text) and decoded from memory, so what is rasterised is exactly what was checked and no path or coder prefix is involved. Other file sources are checked and opened through the same `realpath()` (it starts with `/`, so it can never select a coder or an option), and the loader refuses a path whose real location leaves the configured roots (a symlink out of the storage root is not loadable); the remaining window, a file replaced between the header check and the open, is that of any path based reader (not closed: that would need a stream through every header check), so keep the source storage writable only by the application. The Imagine Imagick driver offers no hook to set per-read ImageMagick options, so the bundle cannot switch coders off itself; the host `policy.xml` must. Verified on ImageMagick 7.1.1-43: this policy still rasterises a safe SVG and blocks `msl:`:

```xml
<policymap>
  <policy domain="coder" rights="none" pattern="*"/>
  <policy domain="coder" rights="read|write" pattern="{PNG,JPEG,JPG,WEBP,GIF,AVIF,HEIC,HEIF,SVG,MSVG,MVG}"/>
  <policy domain="path" rights="none" pattern="@*"/>
</policymap>
```

This leaves `URL`, `HTTP`, `HTTPS`, `FTP`, `MSL`, `EPHEMERAL`, `TEXT`, `LABEL`, `CAPTION`, `PANGO`, `INLINE`, `PS`, `PDF` and `@file` reads off. `MVG` has to stay allowed: ImageMagick's built-in SVG renderer converts SVG to MVG internally (with `MVG` denied, plain SVGs fail to render). Do not set `delegate ... pattern="*" rights="none"` unless the host has no `inkscape` delegate configured, otherwise SVG reading fails. Not proven here: behaviour of other ImageMagick versions or of an `rsvg` / `inkscape` delegate (check `convert -list delegate`), so keep the policy and the ImageMagick version patched; the bundle's validation is the first line, the policy the second.

**Enable SVG only with host memory and CPU isolation (`svg` is off by default).** The bundle validates the document and bounds what it measured (bytes, elements, pixels, geometry numbers); it cannot bound the memory of ImageMagick's SVG renderer in general, and it does not claim to. Tested here, `limits.imagick` / `policy.xml` resource limits did **not** stop the stroke allocation above: with `memory=256MiB` in effect (`Imagick::getResourceLimit` confirmed it) a `stroke-width="5e7"` still reached 2.3 GB of resident memory, apparently because the rasteriser allocates outside ImageMagick's resource manager. What did stop it was an address-space limit of the process (`ulimit -v`, `RLIMIT_AS`, or a cgroup memory limit): the allocation failed and the read returned without an exception and without the memory instead of killing the host (the failure is silent: the stroke is simply not drawn). So run the workers that process uploads under an OS memory limit (container or systemd `MemoryMax=`, `ulimit -v`, a separate low-memory worker for the async messages) and keep the ImageMagick limits as a second layer. A copyable `policy.xml` (verified to load and to rasterise a safe SVG on 7.1.1-43; the resource lines are the secondary layer, tune them to your host):

```xml
<policymap>
  <policy domain="resource" name="memory" value="256MiB"/>
  <policy domain="resource" name="map" value="512MiB"/>
  <policy domain="resource" name="area" value="128MP"/>
  <policy domain="resource" name="disk" value="1GiB"/>
  <policy domain="resource" name="time" value="30"/>
  <policy domain="resource" name="width" value="16KP"/>
  <policy domain="resource" name="height" value="16KP"/>
  <policy domain="resource" name="list-length" value="16"/>
  <policy domain="coder" rights="none" pattern="*"/>
  <policy domain="coder" rights="read|write" pattern="{PNG,JPEG,JPG,WEBP,GIF,AVIF,HEIC,HEIF,SVG,MSVG,MVG}"/>
  <policy domain="path" rights="none" pattern="@*"/>
</policymap>
```

If you cannot isolate the workers, remove `svg` from `source_formats`.

**Optional CLI binaries:** `avifenc`, `cwebp`, `cjpeg` (MozJPEG), `pngquant`
**Optional package:** `aws/aws-sdk-php` (for S3 loader/resolver)
**Optional extension:** `ext-curl` (required for an S3 resolver with the `http` block)

---

## Installation

```bash
composer require chamber-orchestra/image-bundle
```

### Register the bundle

```php
// config/bundles.php
return [
    // ...
    ChamberOrchestra\ImageBundle\ChamberOrchestraImageBundle::class => ['all' => true],
];
```

### Import routes

```yaml
# config/routes/chamber_orchestra_image.yaml
_chamber_orchestra_image:
    resource: '@ChamberOrchestraImageBundle/Resources/config/routing.php'
```

---

## Configuration

### Full reference (all defaults)

```yaml
# config/packages/chamber_orchestra_image.yaml
chamber_orchestra_image:

    # Imagine driver — short alias or FQCN
    # Aliases: gd | imagick
    # FQCN:   Imagine\Imagick\Imagine | Imagine\Gd\Imagine
    driver: imagick                   # default (resolves to Imagine\Imagick\Imagine)

    # Default resolver name (must match a key under "resolvers")
    resolver: default                 # default

    # Default loader name (must match a key under "loaders")
    loader: default                   # default

    # Fallback image path when the source image cannot be loaded (null = 404)
    default_image: ~                  # default: null

    # Filesystem path where the client endpoint writes cached images
    cache_path: '%kernel.project_dir%/public/media'   # default

    # URL prefix for client endpoint cache paths
    cache_prefix: /media              # default

    # Async image processing via Symfony Messenger
    # true = always async, false = always sync, 'auto' = async when symfony/messenger is installed
    async: auto                       # default

    # Max concurrent image processing workers (0 = unlimited, requires symfony/lock)
    concurrency: 0                    # default

    # Allowed SOURCE image formats, decided by the file content (signature, ISO-BMFF brands, SVG root element)
    # before anything is decoded; the extension and any client MIME type are ignored. jpg and jpe mean jpeg,
    # heif means heic. Add gif to accept GIF sources (animated GIFs are still bounded by limits.source_frames).
    # Any other source (tiff, pdf, bmp, psd, ico, ...) fails with UnsupportedSourceFormatException (HTTP 422 in
    # the bundle controllers). See "Source formats" for the AVIF, HEIC and SVG rules.
    source_formats: [png, webp, jpeg, avif, heic] # default — allowed values: png, webp, jpeg (jpg, jpe), avif, heic (heif); OPTIONS (explicit only): svg, gif

    # Source image limits, checked from the file headers BEFORE the image is decoded (0 = no limit).
    # A source over a limit fails with SourceLimitExceededException (HTTP 422 in the bundle controllers);
    # a source whose dimensions cannot be read from its header is rejected too.
    limits:
        source_bytes: 52428800        # default — 50 MiB
        svg_source_bytes: 1048576     # default — 1 MiB, SVG is parsed in memory (0 = use source_bytes)
        svg_elements: 10000           # default — most elements an SVG may have (min 1)
        svg_max_number: 10000         # default — largest stroke-width, font-size, r, rx, ry or transform factor in an SVG, in pixels (min 1)
        time: 30                      # default — seconds ImageMagick may spend decoding/rasterising one source, any format; abort = 422; 0 = no limit (discouraged)
        source_pixels: 100000000      # default — width x height x frames (GIF, animated WebP, APNG are counted; SVG: its rendered size plus its embedded data: images; AVIF/HEIC: ispe)
        source_frames: 100            # default
        imagick:                      # optional ImageMagick resource limits, null = keep policy.xml
            memory: ~                 # bytes
            map: ~                    # bytes
            area: ~                   # pixels
            disk: ~                   # bytes

    # Serializer normalizer settings (requires symfony/serializer)
    serializer:
        formats: [avif, webp]         # default — output formats generated by #[ImageFilter]
        # Valid values: any of png, jpg, jpeg, webp, gif, tiff, bmp, avif

    # Paths to external CLI binaries used by post-processors
    binaries:
        pngquant: /usr/bin/pngquant           # default
        mozjpeg: /opt/mozjpeg/bin/cjpeg       # default
        cwebp: /usr/local/bin/cwebp           # default
        cwebp_lib: /usr/local/lib             # default — LD_LIBRARY_PATH for cwebp
        avifenc: /usr/local/bin/avifenc       # default

    # PSR-6 cache layer for resolver lookups (wraps resolvers with CacheResolver)
    cache:
        enabled: ~                    # default: null (auto: true in prod, false in debug)
        service: cache.app            # default — any PSR-6 CacheItemPoolInterface service
        lifetime: 3600                # default — cache TTL in seconds

    # Named loaders — retrieve source image binaries
    # When omitted, a "default" filesystem loader is registered automatically
    loaders:
        default:
            type: filesystem          # filesystem | stream | s3

            # --- filesystem loader options ---
            data_root:                # list of directories to search for source images
                - '%kernel.project_dir%/public'   # default
            locator: ChamberOrchestra\ImageBundle\Binary\Locator\FileSystemLocator   # default
            # Alternative: ChamberOrchestra\ImageBundle\Binary\Locator\FileSystemInsecureLocator

            # --- stream loader options ---
            # wrapper_prefix: ''      # prepended to path before file_get_contents()
            # context: ~              # optional PHP stream context service
            # allowed_schemes:        # SSRF protection — URI schemes the loader may access
            #     - file              # default
            #     - data              # default
            #     - https             # add explicitly to allow remote fetching

            # --- s3 loader options (requires chamber-orchestra/file-bundle) ---
            # storage: default        # name of the file-bundle storage

    # Named resolvers — store cached images and resolve browser-accessible URLs
    # When omitted, a "default" web_path resolver is registered automatically
    resolvers:
        default:
            type: web_path            # web_path | s3 | custom

            # --- web_path resolver options ---
            web_root: '%kernel.project_dir%/public'   # default
            cache_prefix: media       # default — subdirectory under web_root

            # --- s3 resolver options (requires aws/aws-sdk-php) ---
            # bucket: my-bucket       # required
            # region: us-east-1       # default
            # endpoint: ~             # optional: https://minio.example.com
            # uri_prefix: ~           # optional: https://cdn.example.com
            # cache_prefix: media     # default — S3 key prefix
            # cache_control: 'public, max-age=31536000'  # default — Cache-Control header on uploaded objects
            # acl: ~                  # optional: S3 canned ACL; one of private, public-read,
            #                          # public-read-write, authenticated-read, aws-exec-read,
            #                          # bucket-owner-read, bucket-owner-full-control
            # http:                   # optional: S3 client timeouts; if set, both keys are required
            #     connect_timeout: 5  # seconds, finite, >= 0.001
            #     timeout: 10         # seconds, finite, >= 0.001 — the whole transfer
            # retries:                # optional: S3 client retry policy; if set, both keys are required
            #     mode: standard      # legacy | standard | adaptive
            #     max_attempts: 2     # >= 1, the first attempt included

            # --- custom resolver options ---
            # service: App\MyResolver # service ID implementing ResolverInterface

    # Named filter pipelines
    filters:

        # The "default" filter is used by Twig convenience filters: fit(), fill(), optimize()
        # It must be defined if you use those filters
        default:
            output:
                quality: 80
                optimize: false
                flatten: true
            processors:
                interlace:
                    mode: partition   # best progressive rendering
                strip: {}             # remove EXIF, ICC profiles
            post_processors:
                mozjpeg:
                    quality: 80       # good JPEG compression with minimal visual loss
                pngquant:
                    quality: '65-80'  # aggressive but clean PNG quantisation
                cwebp:
                    quality: 78       # WebP sweet spot: ~30-40% smaller than JPEG at similar quality
                avifenc:
                    quality: 60       # AVIF is efficient — lower values still look great

        score_thumbnail:              # filter name (used in Twig: image_filter('score_thumbnail'))

            # Override resolver/loader for this filter (null = use global default)
            resolver: ~               # default: null (inherits from global "resolver")
            loader: ~                 # default: null (inherits from global "loader")

            # Per-filter HMAC secret (null = use kernel.secret / APP_SECRET)
            secret: ~                 # default: null

            # Pipeline version, part of the cache key and of the HMAC. null = a fingerprint of the
            # filter's loader, processors, post_processors and output is used. Bump it to invalidate
            # the cache when something outside that config changes (driver, binaries, quality tuning).
            # Required for exposed filters (clients sign it).
            version: ~                # default: null

            # Expose this filter to external clients via the /media/ endpoint
            # Requires an explicit "secret" different from APP_SECRET and an explicit "version"
            exposed: false            # default

            # Override global async setting for this filter (null = use global "async")
            async: ~                  # default: null

            # Fallback image when source is missing (null = use global "default_image")
            default_image: ~          # default: null

            # Output options — control format, quality, and encoding
            output:
                quality: 75           # default — quality for all formats (1-100)
                jpeg_quality: ~       # default: null — override quality for JPEG
                png_compression_level: ~   # default: null
                png_compression_filter: ~  # default: null
                webp_quality: ~       # default: null — override quality for WebP
                avif_quality: ~       # default: null — override quality for AVIF
                format: ~             # default: null — force output format (png|jpg|webp|avif|gif|tiff|bmp)
                optimize: false       # default — enable optimisation
                flatten: true         # default — flatten alpha to background colour
                animated: false       # default — preserve animation frames

            # Processor pipeline — applied in order to the Imagine image
            processors:
                fit:                  # resize to bounding box (preserves aspect ratio, no crop)
                    width: 400
                    height: 300
                    # density: 1.0    # pixel density multiplier (2.0 = retina)
                    # filter: lanczos # resampling filter (auto "undefined" for GD)
                    # background: '#fff'
                    # alpha: 0        # background alpha (0 = opaque)

                # fill:              # resize + centre-crop to exact dimensions
                #     width: 400
                #     height: 400
                #     density: 1.0
                #     filter: lanczos
                #     background: '#fff'
                #     alpha: 0

                # optimize:          # fit without upscaling (preserves original if smaller)
                #     width: 1200
                #     height: 0
                #     density: 2

                # strip: {}          # remove EXIF, ICC profiles, metadata

                # interlace:         # progressive JPEG / interlaced PNG
                #     mode: line     # none | line | plane | partition

                # output:           # override output format/quality per-processor
                #     format: webp
                #     quality: 85

            # Post-processor pipeline — shell out to CLI binaries on encoded bytes
            post_processors:
                cwebp: {}
                # cwebp:
                #     quality: 90    # default — 0-100
                #     timeout: 30    # default — process timeout in seconds

                # avifenc:
                #     quality: 63    # default — 0-100
                #     speed: 6       # default — 0=slowest/best, 10=fastest
                #     timeout: 60    # default

                # mozjpeg:
                #     quality: 75    # default — 0-100
                #     timeout: 60    # default

                # pngquant:
                #     quality: '80-100'   # default — min-max quality range
                #     timeout: 30         # default
```

### Quick start (minimal)

Most defaults are sensible out of the box. A minimal configuration only needs a `default` filter and optionally named filters:

```yaml
# config/packages/chamber_orchestra_image.yaml
chamber_orchestra_image:
    filters:
        # Required for Twig fit(), fill(), optimize() filters.
        # Includes a balanced set of post-processors for good compression and quality.
        default:
            output:
                quality: 80
            processors:
                interlace: { mode: partition }
                strip: {}
            post_processors:
                mozjpeg: { quality: 80 }
                pngquant: { quality: '65-80' }
                cwebp: { quality: 78 }
                avifenc: { quality: 60 }

        # Exposed filter for external clients (TypeScript, Swift, Kotlin, etc.)
        # Secret must differ from APP_SECRET — share it with trusted clients out-of-band
        client:
            exposed: true
            secret: '%env(CLIENT_IMAGE_SECRET)%'
            output:
                quality: 80
            processors:
                interlace: { mode: partition }
                strip: {}
            post_processors:
                mozjpeg: { quality: 80 }
                pngquant: { quality: '65-80' }
                cwebp: { quality: 78 }
                avifenc: { quality: 60 }
```

This registers a filesystem loader from `%kernel.project_dir%/public`, a `web_path` resolver writing to `public/media`, Imagick as the driver, and auto-detects Symfony Messenger for async processing — all automatically. The `client` filter exposes the `/media/{pathHash}/{optionsHash}/{name}.{format}` endpoint for use from any HTTP client.

---

## Usage

### Twig filters

```twig
{# Apply a named filter #}
<img src="{{ '/scores/moonlight_sonata.jpg' | image_filter('score_thumbnail') }}">

{# Fit within a bounding box (aspect-ratio preserved, no crop) #}
<img src="{{ '/scores/moonlight_sonata.jpg' | fit(800, 600) }}">

{# Fill a fixed box (resize + centre-crop) #}
<img src="{{ '/recordings/violin_concerto.jpg' | fill(400, 400) }}">

{# Optimise — scales to width 1200 at 2x density, never upscales #}
<img src="{{ '/scores/symphony_no_5.jpg' | optimize }}">
<img src="{{ '/scores/symphony_no_5.jpg' | optimize(800) }}">

{# Runtime filter — options merged at request time (HMAC-signed URL) #}
<img src="{{ '/scores/moonlight_sonata.jpg' | image_filter('default', {'fit': {'width': 600, 'height': 400}}) }}">

{# Use a specific named filter instead of 'default' #}
<img src="{{ '/scores/moonlight_sonata.jpg' | fit(800, 600, {}, 'score_thumbnail') }}">
```

> `fit`, `fill`, and `optimize` dispatch through the runtime filter mechanism — no named filter configuration needed. Each accepts an optional `filter` argument (default: `'default'`) to target a specific named filter.

### Twig macros

> Twig 4 does not accept a macro call that omits an argument without a default, nor a variable the macro does not receive. The optional arguments of the macros below have defaults
> (`attr = {}`, `picture_attr = {}`, `translation_domain = null`) and the suite is run on Twig 3 and on Twig 4.0.0-beta1.

The bundle ships responsive `<picture>` macros that generate AVIF, WebP, and fallback `<source>` elements with 1x/2x/3x srcset variants. Import and use them in any template:

```twig
{% import '@ChamberOrchestraImage/macro/image.html.twig' as image %}

{# Responsive <picture> with fit (preserves aspect ratio) #}
{{ image.fit('/scores/symphony_no_5.jpg', 800, 600, {class: 'hero-img', alt: 'Symphony No. 5'}) }}

{# Responsive <picture> with fill (crops to exact dimensions) #}
{{ image.fill('/recordings/conductor_portrait.jpg', 200, 200, {class: 'avatar', alt: 'Conductor'}) }}

{# Pass <picture> element attributes as the 5th argument #}
{{ image.fit('/scores/moonlight_sonata.jpg', 1200, 800, {alt: 'Moonlight Sonata'}, {class: 'picture-wrapper'}) }}
```

Each macro generates three `<source>` groups (AVIF, WebP, fallback) at 1x/2x/3x densities. The `fit` macro calls look like this under the hood:

```twig
{# What the fit macro generates internally: #}
<picture>
  <source srcset="{{ src|fit(800, 600, {fit: {density: 3}, output: {format: 'avif'}}) }} 3x,
                   {{ src|fit(800, 600, {fit: {density: 2}, output: {format: 'avif'}}) }} 2x,
                   {{ src|fit(800, 600, {output: {format: 'avif'}}) }} 1x"
          type="image/avif"/>
  <source srcset="{{ src|fit(800, 600, {fit: {density: 3}, output: {format: 'webp'}}) }} 3x,
                   {{ src|fit(800, 600, {fit: {density: 2}, output: {format: 'webp'}}) }} 2x,
                   {{ src|fit(800, 600, {output: {format: 'webp'}}) }} 1x"
          type="image/webp"/>
  <source srcset="{{ src|fit(800, 600, {fit: {density: 3}}) }} 3x,
                   {{ src|fit(800, 600, {fit: {density: 2}}) }} 2x,
                   {{ src|fit(800, 600) }} 1x"/>
  <img src="{{ src|fit(800, 600) }}" width="800" height="600"
       loading="lazy" decoding="async" class="hero-img" alt="Symphony No. 5"/>
</picture>
```

The `fill` macro works identically but uses the `fill` filter (resize + centre-crop) instead of `fit`:

```twig
{# fill: same structure, different filter #}
<source srcset="{{ src|fill(200, 200, {fill: {density: 3}, output: {format: 'avif'}}) }} 3x,
                 {{ src|fill(200, 200, {fill: {density: 2}, output: {format: 'avif'}}) }} 2x,
                 {{ src|fill(200, 200, {output: {format: 'avif'}}) }} 1x"
        type="image/avif"/>
{# ...webp and fallback sources follow the same pattern #}
```

#### CSS background macros

CSS background macros output inline `style` attributes with custom properties for use with CSS `background-image`. This is useful for hero sections, banners, and other elements where CSS backgrounds are preferred:

```twig
{# Outputs style="--bg-url: url(...); --bg-url-avif: url(...); --bg-url-webp: url(...); ..." #}
<div {{ image.css_fit('/scores/la_traviata.jpg', 1200, 600) }}></div>
<div {{ image.css_fill('/scores/four_seasons.jpg', 1200, 400) }}></div>

{# Disable 2x/3x variants (1x only) #}
<div {{ image.css_fit('/scores/la_traviata.jpg', 1200, 600, false) }}></div>
```

Custom properties generated: `--bg-url`, `--bg-url-avif`, `--bg-url-webp`, `--bg-url-2x`, `--bg-url-avif-2x`, `--bg-url-webp-2x`, `--bg-url-3x`, `--bg-url-avif-3x`, `--bg-url-webp-3x`, `--bg-width`, `--bg-height`.

Pair with CSS to select the best format:

```css
.hero {
  background-image: var(--bg-url);
  background-size: var(--bg-width) var(--bg-height);
}
@supports (background-image: url("test.avif")) {
  .hero { background-image: var(--bg-url-avif); }
}
@media (min-resolution: 2dppx) {
  .hero { background-image: var(--bg-url-2x); }
  @supports (background-image: url("test.avif")) {
    .hero { background-image: var(--bg-url-avif-2x); }
  }
}
```

### PHP

```php
use ChamberOrchestra\ImageBundle\Imagine\Cache\CacheManager;
use ChamberOrchestra\ImageBundle\Service\FilterService;

// Generate a URL (no processing — image processed on first browser hit)
$url = $cacheManager->getBrowserPath('/scores/moonlight_sonata.jpg', 'default', [
    'processors' => ['fit' => ['width' => 800, 'height' => 600]],
]);

// Process, cache, and return the resolved URL
$url = $filterService->getProcessedImageUrl('/scores/moonlight_sonata.jpg', 'default', [
    'processors' => ['fit' => ['width' => 800, 'height' => 600]],
]);

// Remove all cached variants for a source image
$cacheManager->remove('/scores/moonlight_sonata.jpg');
```

### Serializer attribute

The `#[ImageFilter]` attribute generates HMAC-signed image URLs during Symfony serialization — the API counterpart to the Twig macros. Requires `symfony/serializer`.

```php
use ChamberOrchestra\FileBundle\Model\File;
use ChamberOrchestra\ImageBundle\Serializer\Attribute\ImageFilter;

class ConcertView
{
    public string $title = 'Moonlight Sonata';

    #[ImageFilter(filter: 'fill', width: 300, height: 300)]
    public ?File $coverArt = null;
}
```

Serializes to:

```json
{
  "title": "Moonlight Sonata",
  "coverArt": {
    "default": {
      "avif": { "1x": "...", "2x": "...", "3x": "...", "4x": "..." },
      "webp": { "1x": "...", "2x": "...", "3x": "...", "4x": "..." }
    }
  }
}
```

#### Multiple attributes (repeatable)

Use multiple attributes with distinct `key` values for different image variants:

```php
#[ImageFilter(key: 'thumbnail', filter: 'fill', width: 100, height: 100)]
#[ImageFilter(key: 'hero', filter: 'fit', width: 800, height: 400)]
public ?File $poster = null;
```

Produces `"poster": { "thumbnail": { ... }, "hero": { ... } }`.

#### Parameters

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `key` | `string` | `'default'` | Key in the serialized output |
| `filter` | `string` | `'fill'` | Processor type: `fill`, `fit`, or `optimize` |
| `width` | `int` | `0` | Logical width in CSS pixels |
| `height` | `int` | `0` | Logical height in CSS pixels (0 = auto) |
| `densities` | `int[]` | `[1, 2, 3, 4]` | Pixel densities to generate |
| `preset` | `string` | `'default'` | Named filter from `chamber_orchestra_image.filters.*` |

The normalizer is registered automatically when `symfony/serializer` is installed. Null or non-image `File` properties serialize to `null`.

#### Configuration

Output formats are configurable globally — no need to specify them per attribute:

```yaml
chamber_orchestra_image:
    serializer:
        formats: [avif, webp]         # default
        # formats: [webp]             # webp only
        # formats: [avif, webp, png]  # include png fallback
```

Values are validated against `ImageFormat` at container build time.

#### Serializer context

The normalizer respects standard Symfony serializer context:

- `IGNORED_ATTRIBUTES` — excluded properties are skipped
- `ATTRIBUTES` — only listed properties are processed (supports both flat `['coverArt']` and nested `['coverArt' => ['default' => ['avif' => ['1x']]]]` forms; nested filters prune the output tree)

#### Metadata caching

Attribute metadata is resolved via `ImageFilterMetadataFactory` with three layers:

1. **In-memory** — avoids repeated lookups within the same request
2. **PSR-6 cache** (`cache.app`) — cross-request reuse (86400s TTL in prod, 60s in dev)
3. **Reflection** — cold-start fallback

In dev mode, cache keys include a fingerprint derived from file mtimes of the class, its parents, and all traits (recursively), so attribute changes auto-invalidate.

## Processors

All processors are configured as key-value maps under `filters.<name>.processors`.

### `fit` — Resize to bounding box

Scales the image to fit within the given dimensions while preserving aspect ratio. Never crops.

```yaml
processors:
    fit:
        width: 800       # 0 = derive from height + aspect ratio
        height: 600      # 0 = derive from width + aspect ratio
        density: 1.0     # pixel density multiplier (1.0–4.0, default: 1.0)
        filter: lanczos  # resampling filter
```

### `fill` — Resize and centre-crop

Scales and crops to fill the exact requested dimensions. The crop is centred.

```yaml
processors:
    fill:
        width: 400
        height: 400
        density: 1.0
```

### `optimize` — Fit without upscaling

Behaves like `fit` but never upscales the image. If the target dimensions are larger than the source, the original size is preserved.

```yaml
processors:
    optimize:
        width: 1200
        height: 0        # 0 = derive from aspect ratio
        density: 2       # retina output
```

### `strip` — Remove metadata

Strips EXIF, ICC profiles, and other embedded metadata from the image.

```yaml
processors:
    strip: {}
```

### `interlace` — Progressive encoding

Sets the interlacing mode for progressive JPEG or interlaced PNG output.

```yaml
processors:
    interlace:
        mode: line    # none | line | plane | partition
```

### `output` — Output format and quality

Controls the output format and quality.

```yaml
processors:
    output:
        format: webp    # png | jpg | jpeg | webp | gif | tiff | bmp | avif
        quality: 85     # 1-100
```

### Shared processor options

`fit`, `fill`, and `optimize` share these options from `AbstractResizeProcessor`:

| Option | Default | Description |
|---|---|---|
| `width` | `0` | Target width (px). `0` = compute from aspect ratio. |
| `height` | `0` | Target height (px). `0` = compute from aspect ratio. |
| `density` | `1.0` | Pixel density multiplier. Output = `size * density`. |
| `filter` | `lanczos` | Resampling filter (auto `undefined` for GD). |
| `background` | `#fff` | Canvas background colour for letterboxing. |
| `alpha` | `0` | Background alpha (0 = opaque). |

---

## Post-processors

Post-processors shell out to external CLI binaries and operate on the encoded image bytes. Configure them under `filters.<name>.post_processors`.

### `avifenc` — Convert to AVIF

Converts JPEG, PNG, GIF, and TIFF images to AVIF format using the `avifenc` binary.

```yaml
post_processors:
    avifenc:
        quality: 63     # 0-100 (default: 63)
        speed: 6        # 0=slowest/best, 10=fastest (default: 6)
        timeout: 60     # process timeout in seconds (capped at 300)
```

Requires the `avifenc` binary.

### `cwebp` — Convert to WebP

Converts JPEG, PNG, GIF, and TIFF images to WebP format.

```yaml
post_processors:
    cwebp:
        quality: 90     # 0-100 (default: 90)
        timeout: 30     # process timeout in seconds (capped at 300)
```

Requires the `cwebp` binary (e.g. `apt install webp`).

### `mozjpeg` — Optimise JPEG

Re-encodes JPEG images through MozJPEG for smaller file sizes.

```yaml
post_processors:
    mozjpeg:
        quality: 75     # 0-100 (default: 75)
        timeout: 60     # process timeout in seconds (capped at 300)
```

Requires the `cjpeg` binary from MozJPEG.

### `pngquant` — Compress PNG

Compresses PNG images using lossy palette quantisation.

```yaml
post_processors:
    pngquant:
        quality: '80-100'   # min-max quality range
        timeout: 30
```

Requires the `pngquant` binary (e.g. `apt install pngquant`).

---

## Loaders

Loaders retrieve the source image binary. The `default` loader is always `filesystem`.

### `filesystem`

Loads images from one or more root directories on the local filesystem. Performs path traversal protection via `realpath()`.

```yaml
loaders:
    default:
        type: filesystem
        data_root:
            - '%kernel.project_dir%/public/uploads'
            - '%kernel.project_dir%/public/images'
```

Named roots allow `@name:path` placeholder syntax:

```yaml
loaders:
    default:
        type: filesystem
        data_root:
            uploads: '%kernel.project_dir%/public/uploads'
```

```twig
{{ '@uploads:conductors/karajan.jpg' | image_filter('conductor_portrait') }}
```

#### Locator security

The filesystem loader uses a **locator** to resolve and validate image paths. Two locators are available:

- **`FileSystemLocator`** (default) — resolves paths with `realpath()` and verifies the resolved path falls within a configured root directory. Symlinks that resolve outside the root are rejected. This is the recommended locator.

- **`FileSystemInsecureLocator`** — more permissive with symlinked directory structures. Still rejects `..` traversal and verifies the resolved path is under the root, but accommodates setups where the `data_root` itself or files within it are symlinks that resolve outside the configured root. Useful for monorepo setups, Vagrant/Docker shared mounts, or when bundle assets are symlinked into the web root via `assets:install --symlink`.

```yaml
loaders:
    default:
        type: filesystem
        locator: ChamberOrchestra\ImageBundle\Binary\Locator\FileSystemInsecureLocator
        data_root:
            - '%kernel.project_dir%/public'
```

### `stream`

Loads images from any PHP stream wrapper (HTTP, FTP, custom wrappers, etc.). The `wrapper_prefix` is prepended to the image path before calling `file_get_contents()`. An optional stream context can be provided for authentication or SSL options.

**SSRF protection:** The stream loader validates URI schemes against a strict allowlist. Both standard (`https://`) and compact (`data:`) scheme formats are detected. Bare paths (absolute or relative) are treated as implicit `file` scheme. By default only `file` and `data` are allowed. To allow remote fetching, add the desired schemes explicitly:

```yaml
loaders:
    remote:
        type: stream
        wrapper_prefix: 'https://cdn.example.com/uploads/'
        allowed_schemes: [file, data, https]    # default: [file, data]
```

```php
$url = $filterService->getUrlOfFilteredImage('scores/violin_concerto.jpg', 'score_thumbnail');
// internally calls file_get_contents('https://cdn.example.com/uploads/scores/violin_concerto.jpg')
```

Use it in a filter pipeline:

```yaml
filters:
    score_thumbnail:
        loader: remote
        processors:
            fit: { width: 400, height: 300 }
```

### `s3` — S3-compatible storage

Loads images from S3-compatible storage (AWS S3, MinIO, DigitalOcean Spaces). Requires `chamber-orchestra/file-bundle`.

```yaml
loaders:
    default:
        type: s3
        storage: default    # name of the file-bundle storage
```

### Custom loaders

Implement `LoaderInterface` and register a factory:

```php
use ChamberOrchestra\ImageBundle\Binary\Loader\LoaderInterface;

class MyLoader implements LoaderInterface
{
    public function find(string $path): BinaryInterface|string { /* ... */ }
    public function getName(): string { return 'my_loader'; }
}
```

```php
// In your bundle's build() method:
$extension->addLoaderFactory(new MyLoaderFactory());
```

---

## Resolvers

Resolvers store cached images and resolve them to browser-accessible URLs.

### `web_path`

Writes cached files to a directory under the web root and returns a root-relative URL.

```yaml
resolvers:
    default:
        type: web_path
        web_root: '%kernel.project_dir%/public'
        cache_prefix: media/cache
```

### `s3` — S3-compatible storage

Stores cached images in an S3-compatible bucket and resolves URLs via a CDN prefix or presigned URLs. Requires `aws/aws-sdk-php`.

```yaml
resolvers:
    default:
        type: s3
        bucket: my-bucket
        region: eu-west-1
        endpoint: ~                          # optional: https://minio.example.com
        uri_prefix: https://cdn.example.com  # optional: CDN URL prefix
        cache_prefix: media                  # S3 key prefix (default: media)
```

#### S3 timeouts and retries

Without them, a hung S3 endpoint blocks the resolver for as long as the connection stays open. Two optional blocks set
the HTTP timeouts and the retry policy of the resolver's `S3Client`, with the same keys and rules as the `http` and
`retries` blocks of a `chamber-orchestra/file-bundle` (>= 8.2.1) S3 storage:

```yaml
resolvers:
    default:
        type: s3
        bucket: my-bucket
        http:
            connect_timeout: 5   # seconds, finite, >= 0.001: the connection phase only
            timeout: 10          # seconds, finite, >= 0.001: the whole transfer, connection included
        retries:
            mode: standard       # legacy, standard or adaptive
            max_attempts: 2      # >= 1, the first attempt included
```

- If a block is set, every key of that block is required. A missing, unknown or invalid key fails configuration
  processing with an `InvalidConfigurationException` that names the key path, e.g.
  `chamber_orchestra_image.resolvers.default.http.timeout`. Write the values as literals: Symfony validates an
  `%env(float:…)%` or `%env(int:…)%` placeholder with a dummy `0`, which fails the minimum.
- A block that is not set is not passed to the client, so without both blocks the client is built exactly as before
  and the SDK defaults apply. Other resolver types accept and ignore both blocks.
- With `http` set, the client does not follow redirects and never reuses a connection (`CURLOPT_FORBID_REUSE`, so
  `ext-curl` is required), and file-bundle's `S3RedirectGuard` turns a 3xx answer into an error that is not retried.
- What the timeouts do not bound (credential resolution without static `credentials`, the PHP stream handler, DNS
  resolution) and how each 3xx surfaces are described in the file-bundle README, section "S3 timeouts and retries".

### `cache` (PSR-6 decorator)

Wraps any resolver with a PSR-6 cache layer to avoid filesystem `is_file()` checks on repeated requests.

```php
use ChamberOrchestra\ImageBundle\Imagine\Cache\Resolver\CacheResolver;
use Symfony\Component\Cache\Adapter\RedisAdapter;

$resolver = new CacheResolver(
    new RedisAdapter($redis),
    $innerWebPathResolver,
    ['lifetime' => 3600]
);
```

### Custom resolvers

Implement `ResolverInterface` and register a factory, or inject your resolver as a service:

```yaml
resolvers:
    my_resolver:
        type: custom
        service: App\ImageResolver\MyResolver
```

---

## Runtime filters

Runtime filters allow processor options to be passed at request time without pre-configuring a named filter. The URL is HMAC-signed to prevent parameter tampering.

```php
// Generates: /_media/cache/resolve/default/rc/<prefix>/<hash>/symphony_no_5.jpg
$url = $cacheManager->getBrowserPath('/scores/symphony_no_5.jpg', 'default', [
    'fit' => ['width' => 800, 'height' => 0],
    'output' => ['format' => 'webp'],
]);
```

The HMAC secret defaults to the `APP_SECRET` kernel parameter (standard Symfony). You can override it per filter with the `secret` option — useful when different filters are consumed by different clients that each hold their own signing key:

```yaml
filters:
    soloist_portrait:
        secret: '%env(MOBILE_IMAGE_SECRET)%'
        processors:
            fill: { width: 200, height: 200 }
            strip: {}

    programme_cover:
        secret: '%env(ADMIN_IMAGE_SECRET)%'
        processors:
            fit: { width: 1920, height: 0 }
```

When `secret` is set on a filter, all signing and verification for that filter (URL generation, controller hash check, cache path derivation, cache invalidation) uses the per-filter secret instead of `APP_SECRET`. Filters without a `secret` continue to use the global secret.

### Signing protocol (v2)

The cache key and the HMAC are one protocol. The hash in a runtime URL and in a cache path is `pathHash/optionsHash` (16 base64url characters each, HMAC-SHA256 with the filter secret):

```
pathHash    = H( enc("chamber-image-v2") enc("path")    enc(path) enc(filter) )
optionsHash = H( enc("chamber-image-v2") enc("options") enc(path) enc(filter) enc(resolver) enc(version) node(config) )
```

- `path` has leading `/` removed. `filter` is the filter name, `resolver` the resolver name that stores the result (the request's `resolver` or the filter's), `version` the filter's pipeline version (the `version` option or an automatic fingerprint of its loader, processors, post-processors and output).
- `enc(s)` is `<UTF-8 byte length>:<s>`. `node(map)` is `m<count>:` followed by `enc(key) node(value)` for each key sorted bytewise; `node(scalar)` is `s` + `enc(string)` (`true` is `1`, `false`/`null` are empty).
- Only string and integer values are portable: PHP `(string)` casting and the client examples agree for them. Floats (`1.0E-5` in PHP, `0.00001` in JavaScript) and other types can produce different or colliding canonical forms, so keep floats out of processor/output config (use integers or strings) when a non-PHP client signs the URL. `Signer` still accepts bool/null (`true` is `1`, `false`/`null` are empty) because existing configs such as `output: {format: null}` use them, so it does not reject them.
- `config` is always `{processors: {...}, output: {...}}`.
- `optionsHash` binds the path, filter, resolver, version and the full config, so the halves of different signatures cannot be combined and one signature cannot be reused for another filter, resolver or pipeline. `pathHash` depends only on path and filter and stays a stable directory prefix: `CacheManager::remove($path)` removes every variant of that source for every filter, in every registered resolver (including variants generated through an explicit signed `?resolver=`), and nothing else.
- Test vector (`path` `/scores/moonlight_sonata.jpg`, secret `client-secret`, filter `client`, resolver `default`, version `1`, config `{processors: {fit: {width: 800, height: 600, density: 2}}, output: {quality: 85, format: "webp"}}`): `6LlT6NfdwpMvhO76/6Y7BuxFd2Z-X-c7M`. It is asserted in `SignerTest`; the TypeScript, Swift and Kotlin examples below produce it (TypeScript and Swift were executed against it).

Replacing a source file keeps its path, hence its cache key: call `CacheManager::remove($path)` (done automatically by `FileRemoveSubscriber` when file-bundle removes the file) or store the new file under a new path.

#### Upgrading from protocol v1

Protocol v2 changes every hash, so all previously issued signed URLs and cache paths become invalid by design and v1 hashes are not accepted (no fallback). On upgrade:

1. Clients using the `exposed` endpoint must switch to the new signer examples and know the filter's `resolver` and `version`; exposed filters must now define `version`.
2. Custom `SignerInterface` implementations get an extra `array $context = []` argument on `sign()`, `check()` and `getSignedPrefix()`.
3. Delete the old cache directory/prefix (for example `public/media` or the S3 `media/` prefix) once; stale v1 files are never referenced again and a web server serving them directly would still hand out the old, possibly mixed-up variants.

#### Upgrading: source formats are restricted

Sources are now accepted only in the formats listed in `source_formats` (default `png`, `webp`, `jpeg`, `avif`, `heic`; `svg` and `gif` must be enabled explicitly), decided from the file content. **Breaking:** sources of any other format (TIFF, BMP, PDF, PSD, ICO, ...) are refused with `UnsupportedSourceFormatException` (HTTP 422 from the bundle controllers) even when their extension says `.jpg`; SVG, AVIF and HEIC are standard source formats again (the first version of this allowlist, 8.2.1, refused them outright), but only when they pass the structural checks (see [Source formats](#source-formats)): an SVG with a DOCTYPE or entities, external references, scripts or event handlers, an AVIF/HEIC sequence or a file whose brands or `ispe` size cannot be read safely is refused, where versions before the allowlist handed every such file to ImageMagick as-is. The output formats (`output.format`, post-processors, serializer formats) are unchanged. Convert refused sources to PNG, WebP or JPEG before they reach the loader; to keep GIF sources add `source_formats: [png, webp, jpeg, svg, avif, heic, gif]`. `ext-dom` and `ext-libxml` are now required. Review the host ImageMagick `policy.xml` as described under Source formats. The TIFF page counter is removed because TIFF is no longer accepted.

### Per-image generation lock

With `symfony/lock` installed (a `LockFactory` service), each cache key (resolver + cache path) is generated by one process at a time: the lock covers generation and publication, the cache is checked again after the lock is acquired, and the lock is released on error. Other keys are not blocked.

The lock is only as strong as its store. It must be shared by every PHP process/host that serves requests or runs workers: use `flock` (one host, shared local filesystem), `redis`, `pdo`/`doctrine` table store or `semaphore`; `in-memory` and per-request stores give no guarantee. PostgreSQL advisory-lock stores (`postgresql://`) hold the lock on the DB connection, so the connection must stay open for the whole generation (no `reset` of the connection or PgBouncer transaction pooling in between). Without a `LockFactory` concurrent requests may generate the same variant more than once (the result is still correct, only the work is duplicated).

### Client image URLs (TypeScript / mobile clients)

For front-end apps, mobile clients (Swift, Kotlin), or any HTTP client, the bundle exposes an nginx-cacheable endpoint that generates processed images on demand:

```
GET /media/{pathHash}/{optionsHash}/{name}@{density}x.{format}?path=...&filter=...&type=...&width=...&height=...&quality=...
```

The filter must be marked `exposed: true` with a dedicated `secret` (must differ from `APP_SECRET`) and an explicit `version` (clients sign it; bump it whenever the filter pipeline changes):

```yaml
filters:
    client:
        exposed: true
        secret: '%env(CLIENT_IMAGE_SECRET)%'
        version: '1'
        processors:
            fit: { width: 1200, height: 0 }
        post_processors:
            cwebp: {}
```

Share the `secret`, the filter name, its resolver name and its `version` with trusted clients out-of-band. The URL is HMAC-validated — clients compute the hashes using the same algorithm as the PHP `Signer` (see [Signing protocol](#signing-protocol-v2)).

On a cache hit the controller returns a `302` redirect to the static file; on a miss it processes the image, caches it, and redirects. Because the URL is a deterministic GET, nginx `try_files` can serve cached images directly without hitting PHP.

Supported formats: `jpg`, `jpeg`, `png`, `webp`, `avif`.

#### TypeScript signing implementation

```typescript
const DOMAIN = "chamber-image-v2";

const utf8 = new TextEncoder();

// enc(s) = "<UTF-8 byte length>:<s>"
const enc = (value: string): string => `${utf8.encode(value).length}:${value}`;

// Canonical config node: maps are "m<count>:" + sorted (enc(key) + node(value)); scalars are "s" + enc(string).
function node(value: unknown): string {
  if (value !== null && typeof value === "object") {
    const entries = Object.entries(value as Record<string, unknown>).sort(([a], [b]) =>
      a < b ? -1 : a > b ? 1 : 0,
    );
    return `m${entries.length}:` + entries.map(([k, v]) => enc(k) + node(v)).join("");
  }
  const text = value === true ? "1" : value === false || value == null ? "" : String(value);
  return `s${enc(text)}`;
}

async function hash(payload: string, secret: string): Promise<string> {
  const key = await crypto.subtle.importKey(
    "raw",
    utf8.encode(secret),
    { name: "HMAC", hash: "SHA-256" },
    false,
    ["sign"],
  );
  const signature = await crypto.subtle.sign("HMAC", key, utf8.encode(payload));

  // base64url encoding (RFC 4648 §5), first 16 characters
  return btoa(String.fromCharCode(...new Uint8Array(signature)))
    .replace(/\+/g, "-")
    .replace(/\//g, "_")
    .replace(/=+$/, "")
    .slice(0, 16);
}

interface SigningContext {
  filter: string; // filter name
  resolver: string; // resolver name configured for the filter, e.g. "default"
  version: string; // the filter's `version` option
}

/**
 * config = { processors: { fit: { width, height, density } }, output: { quality, format } }
 */
async function sign(
  path: string,
  secret: string,
  config: { processors: Record<string, unknown>; output: Record<string, unknown> },
  { filter, resolver, version }: SigningContext,
): Promise<string> {
  const source = path.replace(/^\/+/, ""); // ltrim '/' to match PHP
  const head = enc(DOMAIN);

  const pathHash = await hash(head + enc("path") + enc(source) + enc(filter), secret);
  const optionsHash = await hash(
    head + enc("options") + enc(source) + enc(filter) + enc(resolver) + enc(version) + node(config),
    secret,
  );

  return `${pathHash}/${optionsHash}`;
}
```

#### Building the URL

Configure `filter`, `secret`, and `baseUrl` once at module level:

```typescript
// lib/image-config.ts — single source of truth
const IMAGE_FILTER = "client";
const IMAGE_RESOLVER = "default"; // resolver configured for the filter
const IMAGE_VERSION = "1"; // the filter's `version` option
const IMAGE_SECRET = process.env.NEXT_PUBLIC_IMAGE_SECRET!; // or import.meta.env.VITE_IMAGE_SECRET
const IMAGE_BASE_URL = "/media";

interface ImageUrlOptions {
  path: string; // source image path, e.g. "scores/moonlight_sonata.jpg"
  type: "fit" | "fill" | "optimize";
  width: number;
  height: number;
  density?: number; // default: 1
  quality?: number; // default: 0 (use filter default)
  format?: string; // default: source extension
}

async function buildImageUrl(options: ImageUrlOptions): Promise<string> {
  const { path, type, width, height, density = 1, quality = 0 } = options;

  const ext = path.split(".").pop() ?? "jpg";
  const format = options.format ?? ext;
  const name = path.split("/").pop()?.replace(/\.[^.]+$/, "") ?? "image";

  // Config must match the PHP controller's buildConfig() structure
  const config = {
    processors: { [type]: { width, height, density } },
    output: { quality, format: format.toLowerCase() },
  };

  const signed = await sign(path, IMAGE_SECRET, config, {
    filter: IMAGE_FILTER,
    resolver: IMAGE_RESOLVER,
    version: IMAGE_VERSION,
  });
  const [pathHash, optionsHash] = signed.split("/");
  const params = new URLSearchParams({
    path,
    filter: IMAGE_FILTER,
    type,
    width: String(width),
    height: String(height),
    quality: String(quality),
  });

  return `${IMAGE_BASE_URL}/${pathHash}/${optionsHash}/${name}@${density}x.${format}?${params}`;
}
```

#### Usage

```typescript
const url = await buildImageUrl({
  path: "scores/moonlight_sonata.jpg",
  type: "fit",
  width: 800,
  height: 600,
  density: 2,
  quality: 85,
  format: "webp",
});
// => /media/Ab3xK9_zRt4mNp2q/Qm7pLw2dXk9Yj6Fs/moonlight_sonata@2x.webp?path=scores/moonlight_sonata.jpg&filter=client&type=fit&width=800&height=600&quality=85
```

#### Responsive `<picture>` element (React example)

This mirrors the Twig `fit` / `fill` macros — AVIF, WebP, and fallback srcsets at 1x/2x/3x densities:

```tsx
type PictureType = "fit" | "fill";

async function buildSrcSet(
  src: string, type: PictureType,
  width: number, height: number, quality: number,
  format?: string,
): Promise<string> {
  const densities = [3, 2, 1];
  const parts = await Promise.all(
    densities.map(async (density) => {
      const url = await buildImageUrl({
        path: src, type, width, height, density, quality, format,
      });
      return `${url} ${density}x`;
    }),
  );
  return parts.join(", ");
}

async function buildPictureSources(
  src: string, type: PictureType,
  width: number, height: number, quality: number,
) {
  const [avifSrcSet, webpSrcSet, fallbackSrcSet, fallbackSrc] =
    await Promise.all([
      buildSrcSet(src, type, width, height, quality, "avif"),
      buildSrcSet(src, type, width, height, quality, "webp"),
      buildSrcSet(src, type, width, height, quality),
      buildImageUrl({ path: src, type, width, height, quality }),
    ]);

  return { avifSrcSet, webpSrcSet, fallbackSrcSet, fallbackSrc };
}
```

##### React component

```tsx
// components/ResponsiveImage.tsx
import { useEffect, useState } from "react";

interface ResponsiveImageProps {
  src: string;
  type?: "fit" | "fill" | "optimize";
  width: number;
  height: number;
  quality?: number;
  alt?: string;
  className?: string;
}

interface PictureSources {
  avifSrcSet: string;
  webpSrcSet: string;
  fallbackSrcSet: string;
  fallbackSrc: string;
}

function useImageSources(
  src: string, type: "fit" | "fill" | "optimize",
  width: number, height: number, quality: number,
): PictureSources | null {
  const [sources, setSources] = useState<PictureSources | null>(null);

  useEffect(() => {
    buildPictureSources(src, type, width, height, quality).then(setSources);
  }, [src, type, width, height, quality]);

  return sources;
}

export function ResponsiveImage({
  src, type = "fit", width, height, quality = 85, alt = "", className,
}: ResponsiveImageProps) {
  const sources = useImageSources(src, type, width, height, quality);
  if (!sources) return null;

  return (
    <picture>
      <source srcSet={sources.avifSrcSet} type="image/avif" />
      <source srcSet={sources.webpSrcSet} type="image/webp" />
      <source srcSet={sources.fallbackSrcSet} />
      <img
        src={sources.fallbackSrc}
        width={width} height={height}
        loading="lazy" decoding="async"
        alt={alt} className={className}
        style={{ height: "auto" }}
      />
    </picture>
  );
}
```

```tsx
<ResponsiveImage src="scores/symphony_no_5.jpg" type="fit" width={800} height={600} alt="Symphony No. 5" />
<ResponsiveImage src="recordings/conductor_portrait.jpg" type="fill" width={200} height={200} alt="Conductor" className="rounded-full" />
```

##### Next.js server component

In Next.js server components the secret stays on the server — configure it in `lib/image-config.ts` and the component just calls `buildPictureSources` directly:

```tsx
// components/ResponsiveImage.tsx

interface ResponsiveImageProps {
  src: string;
  type?: "fit" | "fill" | "optimize";
  width: number;
  height: number;
  quality?: number;
  alt?: string;
  className?: string;
}

export async function ResponsiveImage({
  src, type = "fit", width, height, quality = 85, alt = "", className,
}: ResponsiveImageProps) {
  const { avifSrcSet, webpSrcSet, fallbackSrcSet, fallbackSrc } =
    await buildPictureSources(src, type, width, height, quality);

  return (
    <picture>
      <source srcSet={avifSrcSet} type="image/avif" />
      <source srcSet={webpSrcSet} type="image/webp" />
      <source srcSet={fallbackSrcSet} />
      <img
        src={fallbackSrc}
        width={width} height={height}
        loading="lazy" decoding="async"
        alt={alt} className={className}
        style={{ height: "auto" }}
      />
    </picture>
  );
}
```

```tsx
<ResponsiveImage src="scores/symphony_no_5.jpg" type="fit" width={800} height={600} alt="Symphony No. 5" />
<ResponsiveImage src="recordings/conductor_portrait.jpg" type="fill" width={200} height={200} alt="Conductor" className="rounded-full" />
```

##### Vue component

```vue
<!-- components/ResponsiveImage.vue -->
<script setup lang="ts">
import { ref, watchEffect } from "vue";

const props = withDefaults(defineProps<{
  src: string;
  type?: "fit" | "fill" | "optimize";
  width: number;
  height: number;
  quality?: number;
  alt?: string;
}>(), {
  type: "fit",
  quality: 85,
  alt: "",
});

const avifSrcSet = ref("");
const webpSrcSet = ref("");
const fallbackSrcSet = ref("");
const fallbackSrc = ref("");

watchEffect(async () => {
  const sources = await buildPictureSources(
    props.src, props.type, props.width, props.height, props.quality,
  );
  avifSrcSet.value = sources.avifSrcSet;
  webpSrcSet.value = sources.webpSrcSet;
  fallbackSrcSet.value = sources.fallbackSrcSet;
  fallbackSrc.value = sources.fallbackSrc;
});
</script>

<template>
  <picture v-if="fallbackSrc">
    <source :srcset="avifSrcSet" type="image/avif" />
    <source :srcset="webpSrcSet" type="image/webp" />
    <source :srcset="fallbackSrcSet" />
    <img
      :src="fallbackSrc"
      :width="width" :height="height"
      loading="lazy" decoding="async"
      :alt="alt"
      style="height: auto"
    />
  </picture>
</template>
```

```vue
<ResponsiveImage src="scores/symphony_no_5.jpg" type="fit" :width="800" :height="600" alt="Symphony No. 5" />
<ResponsiveImage src="recordings/conductor_portrait.jpg" type="fill" :width="200" :height="200" alt="Conductor" />
```

##### Rendered HTML (all frameworks)

```html
<picture>
  <source srcset="/media/.../symphony_no_5@3x.avif?... 3x, .../symphony_no_5@2x.avif?... 2x, .../symphony_no_5@1x.avif?... 1x" type="image/avif"/>
  <source srcset="/media/.../symphony_no_5@3x.webp?... 3x, .../symphony_no_5@2x.webp?... 2x, .../symphony_no_5@1x.webp?... 1x" type="image/webp"/>
  <source srcset="/media/.../symphony_no_5@3x.jpg?... 3x, .../symphony_no_5@2x.jpg?... 2x, .../symphony_no_5@1x.jpg?... 1x"/>
  <img src="/media/.../symphony_no_5@1x.jpg?..." width="800" height="600" loading="lazy" decoding="async" alt="Symphony No. 5" style="height: auto"/>
</picture>
```

#### Swift signing implementation

```swift
import CryptoKit
import Foundation

/// HMAC-SHA256 image URL signer — mirrors the PHP Signer class (protocol v2).
enum ImageSigner {
    private static let domain = "chamber-image-v2"

    /// enc(s) = "<UTF-8 byte length>:<s>"
    private static func enc(_ value: String) -> String {
        "\(value.utf8.count):\(value)"
    }

    /// Maps are "m<count>:" + sorted (enc(key) + node(value)); scalars are "s" + enc(string).
    private static func node(_ value: Any) -> String {
        if let map = value as? [String: Any] {
            let entries = map.keys.sorted { Array($0.utf8).lexicographicallyPrecedes(Array($1.utf8)) }
            return "m\(entries.count):" + entries.map { enc($0) + node(map[$0]!) }.joined()
        }
        if let flag = value as? Bool {
            return "s" + enc(flag ? "1" : "")
        }
        return "s" + enc("\(value)")
    }

    private static func hash(_ payload: String, secret: String) -> String {
        let signature = HMAC<SHA256>.authenticationCode(
            for: Data(payload.utf8), using: SymmetricKey(data: Data(secret.utf8))
        )
        // base64url encoding (RFC 4648 §5), first 16 characters
        let base64 = Data(signature).base64EncodedString()
            .replacingOccurrences(of: "+", with: "-")
            .replacingOccurrences(of: "/", with: "_")
            .trimmingCharacters(in: CharacterSet(charactersIn: "="))
        return String(base64.prefix(16))
    }

    /// config = ["processors": ["fit": [...]], "output": ["quality": ..., "format": ...]]
    static func sign(
        path: String, secret: String, config: [String: Any],
        filter: String, resolver: String, version: String
    ) -> String {
        let source = String(path.drop(while: { $0 == "/" })) // ltrim '/' to match PHP
        let head = enc(domain)

        let pathHash = hash(head + enc("path") + enc(source) + enc(filter), secret: secret)
        let optionsHash = hash(
            head + enc("options") + enc(source) + enc(filter) + enc(resolver) + enc(version) + node(config),
            secret: secret
        )
        return "\(pathHash)/\(optionsHash)"
    }
}
```

##### Building the URL

Configure `filter`, `secret`, and `baseUrl` once at app level:

```swift
// ImageConfig.swift — single source of truth
enum ImageConfig {
    static let filter = "client"
    static let resolver = "default" // resolver configured for the filter
    static let version = "1"        // the filter's `version` option
    static let secret = Bundle.main.infoDictionary?["IMAGE_SECRET"] as! String
    static let baseUrl = "/media"
}

struct ImageUrlOptions {
    let path: String        // e.g. "scores/moonlight_sonata.jpg"
    let type: String        // "fit", "fill", or "optimize"
    let width: Int
    let height: Int
    var density: Int = 1
    var quality: Int = 0
    var format: String?     // nil = use source extension
}

func buildImageUrl(_ options: ImageUrlOptions) -> String {
    let ext = (options.path as NSString).pathExtension
    let format = options.format ?? ext
    let name = ((options.path as NSString).lastPathComponent as NSString)
        .deletingPathExtension

    let config: [String: Any] = [
        "processors": [
            options.type: [
                "width": options.width,
                "height": options.height,
                "density": options.density,
            ],
        ],
        "output": [
            "quality": options.quality,
            "format": format.lowercased(),
        ],
    ]

    let signed = ImageSigner.sign(
        path: options.path, secret: ImageConfig.secret, config: config,
        filter: ImageConfig.filter, resolver: ImageConfig.resolver, version: ImageConfig.version
    )
    let parts = signed.split(separator: "/")
    let pathHash = parts[0], optionsHash = parts[1]

    var components = URLComponents()
    components.queryItems = [
        URLQueryItem(name: "path", value: options.path),
        URLQueryItem(name: "filter", value: ImageConfig.filter),
        URLQueryItem(name: "type", value: options.type),
        URLQueryItem(name: "width", value: "\(options.width)"),
        URLQueryItem(name: "height", value: "\(options.height)"),
        URLQueryItem(name: "quality", value: "\(options.quality)"),
    ]

    return "\(ImageConfig.baseUrl)/\(pathHash)/\(optionsHash)/\(name)@\(options.density)x.\(format)\(components.string ?? "")"
}
```

##### Usage

```swift
let url = buildImageUrl(ImageUrlOptions(
    path: "scores/moonlight_sonata.jpg",
    type: "fit",
    width: 800,
    height: 600,
    density: 2,
    quality: 85,
    format: "webp"
))
```

##### Responsive image loading (SwiftUI)

Generate URLs at multiple densities for the device screen scale:

```swift
func buildResponsiveUrls(
    path: String, type: String, width: Int, height: Int,
    quality: Int = 85, format: String = "webp"
) -> [Int: String] {
    var urls: [Int: String] = [:]
    for density in 1...3 {
        var opts = ImageUrlOptions(
            path: path, type: type, width: width, height: height
        )
        opts.density = density
        opts.quality = quality
        opts.format = format
        urls[density] = buildImageUrl(opts)
    }
    return urls
}

// Usage — pick the URL matching the device scale
let urls = buildResponsiveUrls(
    path: "scores/symphony_no_5.jpg", type: "fit", width: 800, height: 600
)
let scale = Int(UIScreen.main.scale) // 1, 2, or 3
let url = urls[scale] ?? urls[1]!
```

#### Kotlin signing implementation

```kotlin
import java.net.URLEncoder
import javax.crypto.Mac
import javax.crypto.spec.SecretKeySpec

/**
 * HMAC-SHA256 image URL signer — mirrors the PHP Signer class (protocol v2).
 */
object ImageSigner {
    private const val DOMAIN = "chamber-image-v2"

    // enc(s) = "<UTF-8 byte length>:<s>"
    private fun enc(value: String): String = "${value.toByteArray(Charsets.UTF_8).size}:$value"

    // Maps are "m<count>:" + sorted (enc(key) + node(value)); scalars are "s" + enc(string).
    private fun node(value: Any?): String {
        if (value is Map<*, *>) {
            val entries = value.entries
                .map { (k, v) -> k.toString() to v }
                .sortedWith { a, b -> compareUtf8(a.first, b.first) }
            return "m${entries.size}:" + entries.joinToString("") { (k, v) -> enc(k) + node(v) }
        }
        val text = when (value) {
            null, false -> ""
            true -> "1"
            else -> value.toString()
        }
        return "s" + enc(text)
    }

    // PHP ksort(SORT_STRING) compares bytes
    private fun compareUtf8(a: String, b: String): Int {
        val x = a.toByteArray(Charsets.UTF_8)
        val y = b.toByteArray(Charsets.UTF_8)
        for (i in 0 until minOf(x.size, y.size)) {
            val d = (x[i].toInt() and 0xff) - (y[i].toInt() and 0xff)
            if (d != 0) return d
        }
        return x.size - y.size
    }

    private fun hash(payload: String, secret: String): String {
        val mac = Mac.getInstance("HmacSHA256").apply {
            init(SecretKeySpec(secret.toByteArray(Charsets.UTF_8), "HmacSHA256"))
        }
        val signature = mac.doFinal(payload.toByteArray(Charsets.UTF_8))
        // base64url encoding (RFC 4648 §5), first 16 characters
        val base64 = java.util.Base64.getEncoder().encodeToString(signature)
            .replace('+', '-')
            .replace('/', '_')
            .trimEnd('=')
        return base64.take(16)
    }

    /** config = mapOf("processors" to mapOf("fit" to mapOf(...)), "output" to mapOf("quality" to ..., "format" to ...)) */
    fun sign(
        path: String,
        secret: String,
        config: Map<String, Any>,
        filter: String,
        resolver: String,
        version: String,
    ): String {
        val source = path.trimStart('/') // ltrim '/' to match PHP
        val head = enc(DOMAIN)

        val pathHash = hash(head + enc("path") + enc(source) + enc(filter), secret)
        val optionsHash = hash(
            head + enc("options") + enc(source) + enc(filter) + enc(resolver) + enc(version) + node(config),
            secret,
        )
        return "$pathHash/$optionsHash"
    }
}
```

##### Building the URL

Configure `filter`, `secret`, and `baseUrl` once at app level:

```kotlin
// ImageConfig.kt — single source of truth
object ImageConfig {
    val filter = "client"
    val resolver = "default" // resolver configured for the filter
    val version = "1"        // the filter's `version` option
    val secret = BuildConfig.IMAGE_SECRET
    val baseUrl = "/media"
}

data class ImageUrlOptions(
    val path: String,           // e.g. "scores/moonlight_sonata.jpg"
    val type: String,           // "fit", "fill", or "optimize"
    val width: Int,
    val height: Int,
    val density: Int = 1,
    val quality: Int = 0,
    val format: String? = null, // null = use source extension
)

fun buildImageUrl(options: ImageUrlOptions): String {
    val ext = options.path.substringAfterLast('.', "jpg")
    val format = options.format ?: ext
    val name = options.path.substringAfterLast('/').substringBeforeLast('.')

    val config = mapOf(
        "processors" to mapOf(
            options.type to mapOf(
                "width" to options.width,
                "height" to options.height,
                "density" to options.density,
            ),
        ),
        "output" to mapOf(
            "quality" to options.quality,
            "format" to format.lowercase(),
        ),
    )

    val signed = ImageSigner.sign(
        options.path, ImageConfig.secret, config,
        filter = ImageConfig.filter, resolver = ImageConfig.resolver, version = ImageConfig.version,
    )
    val (pathHash, optionsHash) = signed.split("/")

    val query = listOf(
        "path" to options.path,
        "filter" to ImageConfig.filter,
        "type" to options.type,
        "width" to options.width.toString(),
        "height" to options.height.toString(),
        "quality" to options.quality.toString(),
    ).joinToString("&") { (k, v) ->
        "$k=${URLEncoder.encode(v, "UTF-8")}"
    }

    return "${ImageConfig.baseUrl}/$pathHash/$optionsHash/$name@${options.density}x.$format?$query"
}
```

##### Usage

```kotlin
val url = buildImageUrl(ImageUrlOptions(
    path = "scores/moonlight_sonata.jpg",
    type = "fit",
    width = 800,
    height = 600,
    density = 2,
    quality = 85,
    format = "webp",
))
```

##### Responsive image loading (Compose / Android)

```kotlin
fun buildResponsiveUrls(
    path: String, type: String, width: Int, height: Int,
    quality: Int = 85, format: String = "webp",
): Map<Int, String> = (1..3).associateWith { density ->
    buildImageUrl(ImageUrlOptions(
        path = path, type = type, width = width, height = height,
        density = density, quality = quality, format = format,
    ))
}

// Usage — pick URL matching device density
val urls = buildResponsiveUrls(
    path = "scores/symphony_no_5.jpg", type = "fit", width = 800, height = 600,
)
val density = resources.displayMetrics.densityDpi / 160 // 1, 2, or 3
val url = urls[density.coerceIn(1, 3)]!!
```

---

## Cache invalidation

When using `chamber-orchestra/file-bundle`, cached variants are automatically removed when a source file leaves its storage (removed or archived) via `FileRemoveSubscriber`, which listens to the file-bundle's `FileInvalidationEvent`. The event is carried by the durable outbox row, needs no ORM entity and is repeated until every variant is purged, so a retry from another process or from `chamber:file:outbox:process` purges as well and a failing purge keeps the cleanup task pending. Requires file-bundle `^8.2.1`, the first release that ships `FileInvalidationEvent` and `VersionAwareStorageInterface` (8.2.0 lacks them); file-bundle must be released first, then image-bundle.

To remove all cached variants for a path manually:

```php
$cacheManager->remove('/scores/moonlight_sonata.jpg');
```

---

## Web server configuration

For best performance, configure your web server to serve cached images directly from disk without hitting PHP. The bundle writes processed images to the filesystem at deterministic paths — the web server checks if the file exists and serves it immediately. Only on a cache miss does the request fall through to the Symfony controller.

### nginx

```nginx
server {
    listen 80;
    server_name example.com;
    root /var/www/public;

    # Serve cached images directly — bypass PHP entirely on cache hit
    location /media/ {
        # Try the static file first, fall through to Symfony on miss
        try_files $uri /index.php$is_args$args;

        # Immutable caching — the URL changes when the image changes (content-addressed)
        expires max;
        add_header Cache-Control "public, immutable";

        # Disable access log for static image hits (optional, reduces I/O)
        access_log off;
    }

    # Symfony front controller
    location ~ ^/index\.php(/|$) {
        fastcgi_pass unix:/run/php/php-fpm.sock;
        fastcgi_split_path_info ^(.+\.php)(/.*)$;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT $realpath_root;
        internal;
    }

    location / {
        try_files $uri /index.php$is_args$args;
    }
}
```

### Apache

```apache
<VirtualHost *:80>
    ServerName example.com
    DocumentRoot /var/www/public

    # Enable rewrite engine
    RewriteEngine On

    # Serve cached images directly — bypass PHP on cache hit
    # If the file exists on disk, serve it with immutable caching
    <Directory /var/www/public/media>
        <IfModule mod_headers.c>
            Header set Cache-Control "public, max-age=31536000, immutable"
        </IfModule>

        <IfModule mod_expires.c>
            ExpiresActive On
            ExpiresDefault "access plus 1 year"
        </IfModule>
    </Directory>

    # Fall through to Symfony when the cached file doesn't exist yet
    <Directory /var/www/public>
        RewriteCond %{REQUEST_FILENAME} !-f
        RewriteRule ^(.*)$ /index.php [QSA,L]
    </Directory>

    <FilesMatch \.php$>
        SetHandler "proxy:unix:/run/php/php-fpm.sock|fcgi://localhost"
    </FilesMatch>
</VirtualHost>
```

### Caddy

```caddyfile
example.com {
    root * /var/www/public

    # Serve cached images directly with immutable caching
    @media path /media/*
    handle @media {
        header Cache-Control "public, max-age=31536000, immutable"
        try_files {path} /index.php?{query}
        file_server
    }

    # Symfony front controller
    php_fastcgi unix//run/php/php-fpm.sock {
        resolve_root_symlink
    }

    file_server
}
```

### How it works

1. **First request** (cache miss): the file doesn't exist on disk, so `try_files` falls through to `index.php`. The Symfony controller processes the image, stores it at `{cache_path}/{pathHash}/{optionsHash}/{name}@{density}x.{format}`, and returns a `301` redirect to the static URL.
2. **Subsequent requests** (cache hit): the web server finds the file on disk and serves it directly — PHP is never invoked. The `Cache-Control: public, immutable` header tells browsers and CDNs to cache the response indefinitely.
3. **Cache invalidation**: when the source image is deleted, `CacheManager::remove()` deletes the entire `{pathHash}/` directory, so the next request will be a cache miss and the image will be re-processed.

Because image URLs are content-addressed (the hash changes when the source or options change), you can safely use `immutable` caching — stale URLs are never reused.

---

## Extension points

- **Custom processors**: implement `ProcessorInterface`, auto-tagged `chamber_orchestra_image.filter.processor`, and add `#[AsTaggedItem(index: 'my_filter')]` to set the key used in `filters.<name>.processors`
- **Custom post-processors**: implement `PostProcessorInterface`, auto-tagged `chamber_orchestra_image.filter.post_processor`, and add `#[AsTaggedItem(index: 'my_post_filter')]` to set the key used in `filters.<name>.post_processors`
- **Custom loaders**: implement `LoaderFactoryInterface`, register in your bundle's `build()` method
- **Custom resolvers**: implement `ResolverFactoryInterface`, register in your bundle's `build()` method, or use `type: custom` with a service ID
- **Enums**: `ImageFormat` (png, jpg, webp, avif, ...) and `ImagineDriver` (Gd, Imagick) are available for type-safe configuration

---

## Testing

```bash
composer install
composer test                                  # PHPUnit full suite
./vendor/bin/phpunit --filter ClassName         # single class
./vendor/bin/phpunit --filter testMethod        # single method
composer analyse                               # PHPStan (level max)
composer cs-check                              # code style check (dry-run)
composer cs-fix                                # apply code style fixes
```

---

## License

MIT. See [LICENSE](LICENSE) for details.
