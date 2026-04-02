=== W3TC Woo Taxonomy Purge ===
Contributors: jeetudiscountdeal
Tags: w3 total cache, woocommerce, cache purge, taxonomy, product category
Requires at least: 5.0
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 2.0.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Forces W3 Total Cache to purge WooCommerce taxonomy pages when products are updated — fixing a known W3TC gap.

== Description ==

W3 Total Cache's built-in "Post terms pages" purge policy only works for standard WordPress taxonomies — **not** WooCommerce taxonomies like `product_cat` and `product_tag`.

This plugin fixes that by hooking into W3TC's flush pipeline and purging the correct category, tag, and custom taxonomy archive pages whenever a WooCommerce product is created, updated, or modified.

**Features:**

* Purges product_cat, product_tag, product_shipping_class, and all custom product taxonomies
* Hooks into W3TC's internal flush pipeline (works with disk, Redis, Memcached, and all cache backends)
* Handles bulk edits, stock changes, CRUD operations, and REST API updates
* Purges parent terms recursively (since product counts change up the hierarchy)
* Purges paginated archive pages (page/2/, page/3/, etc.)
* Purges RSS/Atom feed URLs for taxonomy archives
* Fires on WooCommerce-specific events that bypass the standard save_post flow
* Zero configuration — install, activate, and forget

**Who is this for?**

Any WooCommerce store using W3 Total Cache where category/tag pages are showing stale cached content after products are added, edited, or updated.

This plugin was built and is maintained by [Discount Deal](https://www.discountdeal.in/), an online deals and discount coupons platform. We built it to solve this exact problem on our own store.

For more details and updates, visit the [plugin homepage on Discount Deal](https://www.discountdeal.in/w3tc-woocommerce-taxonomy-purge/).

== Installation ==

1. Upload the `w3tc-woo-taxonomy-purge` folder to the `/wp-content/plugins/` directory
2. Activate the plugin through the **Plugins** screen in WordPress
3. That's it — no settings page, no configuration needed

Both W3 Total Cache and WooCommerce must be installed and active.

== Frequently Asked Questions ==

= Does this work with Redis or Memcached? =

Yes. The plugin hooks into W3TC's own `w3tc_flush_post` action and calls `w3tc_flush_url()`, so it works with all cache backends that W3TC supports — disk enhanced, disk basic, Redis, Memcached, and APC.

= Does it work with custom product taxonomies? =

Yes. On `init` (priority 999), the plugin fetches all taxonomies registered to the `product` post type and adds them to the purge list automatically. You can also extend this via the `w3tc_woo_purge_taxonomies` filter.

= Do I need WooCommerce and W3 Total Cache both active? =

Yes, this is an add-on that bridges the two plugins. It will bail gracefully if W3TC is not detected.

= Will it slow down my site? =

No. It only runs on product save/update events, not on front-end requests. A deduplication tracker prevents the same term from being flushed more than once per request.

= Does it purge paginated category pages? =

Yes. It calculates the number of pages based on product count and your catalog settings, and flushes up to 5 paginated pages per term.

== Screenshots ==

1. No settings needed — the plugin works automatically in the background.

== Other Notes ==

This plugin was born out of a real problem we faced running a WooCommerce store. If you find it useful, feel free to check out [Discount Deal](https://www.discountdeal.in/) — we publish deals, discount codes, and money-saving offers for online shoppers in India.

Plugin homepage: [https://www.discountdeal.in/w3tc-woocommerce-taxonomy-purge/](https://www.discountdeal.in/w3tc-woocommerce-taxonomy-purge/)

== Changelog ==

= 2.0.3 =
* Renamed plugin display name from "W3TC WooCommerce Taxonomy Purge" to "W3TC Woo Taxonomy Purge" to comply with WordPress.org trademark guidelines

= 2.0.2 =
* Security: Added recursion depth cap (max 10 levels) in parent term traversal to prevent stack overflow from corrupted term data
* Security: Added `absint()` casting on all incoming post IDs and term IDs from hook callbacks
* Security: Sanitize taxonomy slugs returned by the `w3tc_woo_purge_taxonomies` filter using `sanitize_key()`

= 2.0.1 =
* Added support for `woocommerce_update_product` and `woocommerce_new_product` CRUD hooks (covers REST API and imports)
* Added `set_object_terms` hook to cover bulk category assignment and quick edit
* Added recursive parent term purging
* Added paginated archive page purging
* Added RSS/Atom feed URL purging
* Added deduplication to prevent redundant flush calls in a single request
* Improved variation handling — resolves parent product terms

= 1.0.0 =
* Initial release

== Upgrade Notice ==

= 2.0.1 =
Major improvement: now covers bulk edits, REST API updates, stock changes, paginated pages, and parent term purging. Recommended for all users.
