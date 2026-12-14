# Listing thumbnails

Listing cards now use compact previews of the original photos at the user's request. These previously generated 4:5 derivatives are retained but are not selected by the card templates.

These 640 by 800 WebP files are derivatives of the existing public demo product photographs. Originals remain in their original directories and are used by the detail galleries and banners. Names are SHA-256 hashes of the source bytes. The encoder uses quality 82, matches the photograph's corner background, and fits the complete photo when a cover crop would discard more than 2%.

`bin/build-product-thumbnails.php` generates missing derivatives for raster images referenced by the existing local demo map. It requires local/test configuration and GD with WebP support. It does not use SQL, access private uploads, change configuration, or replace existing files. SVGs and unavailable conversions keep their original display fallback.

The local build on 2026-12-13 created 75 files and skipped 33 entries. GD was enabled only for that CLI invocation; the machine's PHP configuration was unchanged. Uploaded images never belong in this public source-asset directory.
