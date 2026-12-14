# BidSquare – combined changes (phases 1–3 and post-plan features)

Apply database migrations in order on the dedicated BidSquare database, after 001–005 are verified
(see `database/migrations/README.md` for the preflight and recovery procedure):

1. `006_auction_estimates.sql` – optional estimate range on auctions (display only).
2. `007_product_attributes.sql` – style, period, material (controlled lists) and designer (free text).
3. `008_listing_delivery_options.sql` – per-listing delivery option: delivery, pickup, or both.

## Features

- **Visual redesign**: header search, category and feed layouts, responsive product cards, product detail
  with price panel, specification list and assurance notes, footer.
- **Catalog**: 20 demo listings (12 with new illustrations) across six categories, four of them auctions.
- **Feed and categories**: `/feed` tabs (most popular, ending soon, newest, buy now); `/category?slug=…`
  with sub-category chips, category description copy, and saved-search form for buyers and sellers.
- **Sub-categories**: a parent category includes all active descendants in search results.
- **Attributes**: seller form, product detail specifications, and sidebar filters.
- **Sorting and paging**: ending soon, most bids, most watched; 12, 24 or 48 per page.
- **Comparison**: `/compare?ids=1,2,3[&add=4]`, up to four listings.
- **Delivery options**: shown on listings and in comparisons. Checkout does not yet enforce pickup-only.
- **Pickup-only enforcement**: the server refuses online checkout for pickup-only listings (`OrderService` and the checkout page). The product page shows a notice instead of a buy button.
- **Live auction updates**: the auction page polls `/auction/state?id=…` every five seconds and refreshes the current bid, status, and recent bids. Bidding is disabled when the auction closes. This is polling, not WebSockets, so updates can take up to five seconds.
- **Ending-soon alerts**: `bin/maintenance.php` sends `auction_ending_soon` to watchers and bidders
  once per auction, for auctions ending within one hour.

## Operational notes

- The demo seeder refuses to run while `storage/local-runtime/demo-catalog.json` exists. Delete that
  file (and the demo rows in the test database) before reseeding.
- Checkout needs an active Egyptian delivery region (`delivery_regions`). The demo database has none, so checkout returns a validation message until fees are configured, as AGENTS.md requires.
- Fixed a session bug: listing pages (`/products`, `/feed`, `/category`, `/compare`) did not start the session, so signed-in users were treated as guests there.
