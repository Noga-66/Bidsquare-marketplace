# BidSquare demo illustrations

Eight original code-drawn product illustrations are listed in `manifest.json`. Six additional original SVG illustrations (`crossbody-bag.svg`, `satchel-bag.svg`, `duffel-bag.svg`, `shopper-bag.svg`, `bucket-bag.svg`, and `clutch-bag.svg`) support the local bag-catalog demo. The artwork contains no real brands and is not copied from marketplace listings or product photographs.

Public demo assets are separate from private seller uploads and do not enable or bypass upload permissions. Manifest EGP prices and bag-catalog prices are synthetic demo values only. The new bag SVGs are labelled as demo illustrations and use original generic bag designs; no Catawiki listing text or imagery is included.

On the explicitly configured local `*_test` catalog, `php bin/refresh-demo-bags.php` adds six distinct bag listings, archives two duplicate demo fixtures only when they have no order, reservation, or auction history, and records the image mappings. The command refuses other environments/databases and is idempotent after completion.

`bin/generate-demo-images.ps1` contains the optional drawing source for the manifest PNG/SVG set. This machine currently blocks unsigned PowerShell script-file execution; running it later requires an appropriately trusted execution environment. It does not generate or overwrite the additional bag SVGs.
