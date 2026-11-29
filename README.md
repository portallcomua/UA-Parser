# UA Parser 5.0

Universal public-page content collector and importer for WordPress and WooCommerce.

This is an actively developed branch, not a claim of full completion. The source website may use any CMS or no CMS; WordPress is only the destination/runtime. Current work includes CMS-independent HTML/JSON-LD extraction, visual preview and CSS selector selection, a resumable sitemap/page queue, editable results, CSV profile exports, WordPress/WooCommerce publishing, and a GitHub Releases updater. Recent hardening adds validated redirect handling, DNS address checks, safer image imports, explicit empty-selection protection, and source excerpt/date preservation.

## Remaining work before the full specification is complete

- Reliable semantic field selection and repeated product/article card mapping across diverse themes and CMS templates.
- Drag-and-drop gallery ordering, bulk editing and user-configurable import mappings.
- Verification of all marketplace/importer templates against real seller accounts and importer versions.
- Broader extraction of variants from non-standard JavaScript product configurators and validation on real stores.
- Robust category/pagination/sitemap crawling and per-item error reporting.
- Verified OpenCart/VirtueMart/JoomShopping importer-specific templates; current Prom and WooCommerce profiles use documented CSV schemas, while Rozetka export is an external CSV that still requires field mapping and category selection in the seller cabinet.
- Complete translation of all server-side errors, verified importer-specific templates and comprehensive runtime/security testing.

## Current development work (beta.9)

The universal extractor reads HTML and structured data (JSON-LD, Open Graph, microdata), lazy-loaded images, gallery links, native option controls, common swatch attributes, WooCommerce variation JSON and Shopify-style product JSON. The crawl queue follows same-host detail links found in repeated cards and merges detail-page data back into the listing record; robots.txt and sitemap XML are processed asynchronously. It preserves multiple attribute values and variants when the source exposes them. The visual editor supports title, descriptions, price/currency, categories, tags, image URL order, attributes and variations. Results can be filtered by detected source type (product, article, business, ad or listing). The first gallery image becomes the featured image. Destination publishing is handled separately; the source CMS is not assumed to be WordPress.

## Project policy

UA Parser contains no payment processing, Freemius integration, license checks, paid plans or paid feature limits.

Use only public pages you are authorized to collect. Test imports on a staging WordPress site and publish as drafts before production use.
