# SW3 demonstration guide

This guide maps the SW3 behaviors discussed during the implementation follow-up to the pages and steps used to demonstrate them. It is a practical demo checklist, not a substitute for any separate SW3 acceptance-criteria document.

| Behavior | Where to show it | Demonstration |
| --- | --- | --- |
| Responsive category names and no horizontal page overflow | Home page `/` and catalog `/products` | Resize the browser to 320px wide. Open the category menu and verify labels remain readable and the document does not scroll horizontally. |
| Homepage product variety | Home page `/` | Compare the featured, fixed-price and auction shelves. A listing should not be repeated in another shelf. |
| Search filters follow navigation into a category branch | `/category?slug=demo-electronics` (or choose a root category from the home page) | Enter a keyword, set a price/sort filter, then open a child-category link. The destination keeps those filters and applies the child category rather than the previous category. |
| Corrected catalog validation error clears | Catalog `/products` | Submit an invalid price range, correct it, then apply the filters. The old validation notice should disappear when results load successfully. |
| Saved-search deletion and product archiving update the current page | Saved searches and the administrator product inventory | Delete a saved search or archive an eligible listing. Confirm the page updates without a manual reload; the archived listing is no longer offered for purchase. These actions require the appropriate signed-in role. |
| Product image count and upload controls | Seller listing editor | On an eligible listing with verified upload storage, add images until the five-image limit. The add control should then disappear while image-removal controls remain. Uploads stay disabled where storage has not been approved and verified. |

## Automated UI check

From the project directory, run:

```powershell
& .\tests\browser-ui.ps1
```

The isolated Chrome suite checks responsive widths, category navigation/filter retention, and clearing a recovered catalog error. It uses synthetic browser fixtures; it does not change the database or verify live upload permissions. The role-protected commerce and upload flows require their separately authorized browser/database setup.
