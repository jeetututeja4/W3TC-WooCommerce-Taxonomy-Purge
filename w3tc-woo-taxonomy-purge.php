<?php
/**
 * Plugin Name: W3TC Woo Taxonomy Purge
 * Plugin URI: https://www.discountdeal.in/w3tc-woocommerce-taxonomy-purge/
 * Description: Forces W3 Total Cache to purge WooCommerce taxonomy pages (product_cat, product_tag, and custom taxonomies) when products are created, updated, or modified. Fixes the issue where W3TC's built-in "Post terms pages" purge policy only works for standard WordPress taxonomies.
 * Version: 2.0.3
 * Author: Jeetu / Discount Deal
 * Author URI: https://www.discountdeal.in/
 * Requires at least: 5.0
 * Tested up to: 6.9
 * Requires PHP: 7.4
 * WC requires at least: 5.0
 * Text Domain: w3tc-woo-taxonomy-purge
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Class W3TC_Woo_Taxonomy_Purge
 *
 * Hooks into multiple WooCommerce and WordPress lifecycle events to ensure
 * WooCommerce taxonomy archive pages (product_cat, product_tag, etc.) are
 * purged from W3 Total Cache when products change.
 *
 * Strategy:
 * 1. Primary: Hook into W3TC's own `w3tc_flush_post` action to inject
 *    WooCommerce term URLs into the purge queue — this works regardless
 *    of the cache engine (disk, memcached, redis, etc.).
 * 2. Fallback: Also call `w3tc_flush_url()` directly as a safety net.
 * 3. Additional hooks for WooCommerce-specific events that bypass
 *    the standard `save_post` flow (bulk edits, stock changes,
 *    CRUD operations, direct taxonomy edits).
 */
class W3TC_Woo_Taxonomy_Purge {

    /**
     * Track which term IDs have already been purged in this request
     * to avoid redundant flush operations.
     *
     * @var array
     */
    private static $purged_terms = array();

    /**
     * WooCommerce taxonomies to purge.
     *
     * @var array
     */
    private static $woo_taxonomies = array(
        'product_cat',
        'product_tag',
        'product_shipping_class',
    );

    /**
     * Initialize hooks.
     */
    public static function init() {
        // Bail early if W3TC is not active.
        if ( ! self::is_w3tc_active() ) {
            return;
        }

        // Allow other plugins/themes to add custom WooCommerce taxonomies.
        add_action( 'init', array( __CLASS__, 'register_custom_taxonomies' ), 999 );

        // ─── PRIMARY: Hook into W3TC's internal flush pipeline ───
        // When W3TC flushes a post, we inject WooCommerce term URLs.
        add_action( 'w3tc_flush_post', array( __CLASS__, 'on_w3tc_flush_post' ), 500, 1 );

        // ─── SECONDARY: WooCommerce product save (covers standard edits) ───
        add_action( 'save_post_product', array( __CLASS__, 'on_product_save' ), 20, 1 );
        add_action( 'save_post_product_variation', array( __CLASS__, 'on_product_save' ), 20, 1 );

        // ─── WooCommerce CRUD hooks (covers REST API, bulk actions, imports) ───
        add_action( 'woocommerce_update_product', array( __CLASS__, 'on_product_save' ), 20, 1 );
        add_action( 'woocommerce_new_product', array( __CLASS__, 'on_product_save' ), 20, 1 );

        // ─── Stock changes (doesn't always trigger save_post) ───
        add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'on_stock_change' ), 20, 1 );
        add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'on_stock_change' ), 20, 1 );

        // ─── Direct taxonomy term edits (adding/removing/editing categories) ───
        foreach ( self::$woo_taxonomies as $taxonomy ) {
            add_action( "edited_{$taxonomy}", array( __CLASS__, 'on_term_edit' ), 20, 2 );
            add_action( "created_{$taxonomy}", array( __CLASS__, 'on_term_edit' ), 20, 2 );
            add_action( "delete_{$taxonomy}", array( __CLASS__, 'on_term_delete' ), 20, 2 );
        }

        // ─── Product trash/untrash (changes category counts) ───
        add_action( 'trashed_post', array( __CLASS__, 'on_product_save' ), 20, 1 );
        add_action( 'untrashed_post', array( __CLASS__, 'on_product_save' ), 20, 1 );

        // ─── WooCommerce product set terms (covers bulk category assignment) ───
        add_action( 'set_object_terms', array( __CLASS__, 'on_set_object_terms' ), 20, 6 );

        // Reset purged terms tracker at end of request.
        add_action( 'shutdown', array( __CLASS__, 'reset_purged_terms' ), 99999 );
    }

    /**
     * Check if W3 Total Cache is active and its API is available.
     *
     * @return bool
     */
    private static function is_w3tc_active() {
        // Check for W3TC's API functions or class.
        if ( function_exists( 'w3tc_flush_url' ) ) {
            return true;
        }
        // W3TC may not have loaded its API yet at this point,
        // so also check if the plugin file exists.
        if ( defined( 'W3TC' ) || defined( 'W3TC_VERSION' ) ) {
            return true;
        }
        // Check if plugin is active via options (for early loading).
        $active_plugins = (array) get_option( 'active_plugins', array() );
        foreach ( $active_plugins as $plugin ) {
            if ( false !== strpos( $plugin, 'w3-total-cache' ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Allow adding custom product taxonomies via filter.
     * Called on `init` at priority 999 so all CPTs/taxonomies are registered.
     */
    public static function register_custom_taxonomies() {
        // Get all taxonomies associated with the 'product' post type.
        $product_taxonomies = get_object_taxonomies( 'product', 'names' );
        if ( is_array( $product_taxonomies ) ) {
            foreach ( $product_taxonomies as $tax ) {
                if ( ! in_array( $tax, self::$woo_taxonomies, true ) ) {
                    // Add any custom product taxonomy (e.g., product_brand, pa_color, etc.).
                    self::$woo_taxonomies[] = $tax;
                }
            }
        }

        /**
         * Filter the list of WooCommerce taxonomies to purge.
         *
         * @param array $taxonomies Array of taxonomy slugs.
         */
        self::$woo_taxonomies = apply_filters( 'w3tc_woo_purge_taxonomies', self::$woo_taxonomies );

        // Sanitize: ensure all values are valid non-empty strings (taxonomy slugs).
        self::$woo_taxonomies = array_values( array_unique( array_filter(
            array_map( 'sanitize_key', (array) self::$woo_taxonomies )
        ) ) );
    }

    /**
     * PRIMARY HOOK: When W3TC is flushing a post, also flush its WooCommerce term URLs.
     *
     * This hooks into W3TC's internal flush pipeline, meaning the URLs will be
     * purged using whatever cache engine is configured (disk, redis, memcached, etc.)
     *
     * @param int $post_id Post ID being flushed by W3TC.
     */
    public static function on_w3tc_flush_post( $post_id ) {
        $post_id = absint( $post_id );
        if ( empty( $post_id ) ) {
            return;
        }

        $post_type = get_post_type( $post_id );
        if ( ! in_array( $post_type, array( 'product', 'product_variation' ), true ) ) {
            return;
        }

        // For variations, use the parent product ID.
        if ( 'product_variation' === $post_type ) {
            $post_id = wp_get_post_parent_id( $post_id );
            if ( empty( $post_id ) ) {
                return;
            }
        }

        self::purge_product_terms( $post_id );
    }

    /**
     * Handle product save events.
     *
     * @param int $post_id Product ID.
     */
    public static function on_product_save( $post_id ) {
        $post_id = absint( $post_id );
        // Avoid autosaves.
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
            return;
        }

        $post_type = get_post_type( $post_id );
        if ( ! in_array( $post_type, array( 'product', 'product_variation' ), true ) ) {
            return;
        }

        // For variations, get parent.
        if ( 'product_variation' === $post_type ) {
            $post_id = wp_get_post_parent_id( $post_id );
            if ( empty( $post_id ) ) {
                return;
            }
        }

        self::purge_product_terms( $post_id );
    }

    /**
     * Handle WooCommerce stock changes.
     *
     * @param \WC_Product $product WooCommerce product object.
     */
    public static function on_stock_change( $product ) {
        if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
            return;
        }

        $product_id = $product->get_id();

        // For variations, also purge parent product's terms.
        if ( $product->is_type( 'variation' ) ) {
            $parent_id = $product->get_parent_id();
            if ( $parent_id ) {
                self::purge_product_terms( $parent_id );
            }
        }

        self::purge_product_terms( $product_id );
    }

    /**
     * Handle term edits (category/tag renamed, description changed, etc.).
     *
     * @param int $term_id  Term ID.
     * @param int $tt_id    Term taxonomy ID.
     */
    public static function on_term_edit( $term_id, $tt_id ) {
        self::purge_single_term( $term_id );
    }

    /**
     * Handle term deletion — purge parent term page since counts change.
     *
     * @param int $term_id  Term ID.
     * @param int $tt_id    Term taxonomy ID.
     */
    public static function on_term_delete( $term_id, $tt_id ) {
        // Get term info before it's deleted.
        $term = get_term( $term_id );
        if ( $term && ! is_wp_error( $term ) && $term->parent ) {
            self::purge_single_term( $term->parent );
        }
    }

    /**
     * Handle `set_object_terms` — fires when terms are assigned to a product.
     * Covers bulk category assignment, quick edit, etc.
     *
     * @param int    $object_id  Object ID (product ID).
     * @param array  $terms      An array of object terms.
     * @param array  $tt_ids     An array of term taxonomy IDs.
     * @param string $taxonomy   Taxonomy slug.
     * @param bool   $append     Whether to append new terms to the old terms.
     * @param array  $old_tt_ids Old array of term taxonomy IDs.
     */
    public static function on_set_object_terms( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ) {
        // Only handle WooCommerce taxonomies.
        if ( ! in_array( $taxonomy, self::$woo_taxonomies, true ) ) {
            return;
        }

        // Only handle products.
        $post_type = get_post_type( $object_id );
        if ( ! in_array( $post_type, array( 'product', 'product_variation' ), true ) ) {
            return;
        }

        // Purge all affected terms (both old and new).
        $all_tt_ids = array_unique( array_merge( (array) $tt_ids, (array) $old_tt_ids ) );
        foreach ( $all_tt_ids as $tt_id ) {
            $term = get_term_by( 'term_taxonomy_id', $tt_id, $taxonomy );
            if ( $term && ! is_wp_error( $term ) ) {
                self::purge_single_term( $term->term_id );
            }
        }
    }

    /**
     * Core: Purge all WooCommerce taxonomy term pages for a given product.
     *
     * @param int $product_id Product ID.
     */
    private static function purge_product_terms( $product_id ) {
        foreach ( self::$woo_taxonomies as $taxonomy ) {
            $terms = get_the_terms( $product_id, $taxonomy );
            if ( ! $terms || is_wp_error( $terms ) ) {
                continue;
            }

            foreach ( $terms as $term ) {
                self::purge_single_term( $term->term_id );
            }
        }
    }

    /**
     * Purge a single term's archive page and all its ancestors.
     * Uses `w3tc_flush_url()` with the full term URL and also
     * handles pagination by flushing paginated URLs.
     *
     * @param int $term_id Term ID to purge.
     * @param int $depth   Current recursion depth (internal use only).
     */
    private static function purge_single_term( $term_id, $depth = 0 ) {
        // Hard cap on recursion depth to prevent stack overflow from
        // corrupted circular parent references in the database.
        if ( $depth > 10 ) {
            return;
        }

        $term_id = absint( $term_id );

        // Skip if already purged in this request.
        if ( isset( self::$purged_terms[ $term_id ] ) ) {
            return;
        }
        self::$purged_terms[ $term_id ] = true;

        $term = get_term( $term_id );
        if ( ! $term || is_wp_error( $term ) ) {
            return;
        }

        $term_link = get_term_link( $term );
        if ( is_wp_error( $term_link ) ) {
            return;
        }

        // Flush the main term archive URL.
        self::flush_url( $term_link );

        // Flush paginated pages (page/2/, page/3/, etc.).
        self::flush_term_pagination( $term, $term_link );

        // Flush the term's feed URL if feed purging is configured.
        self::flush_term_feed( $term_link );

        // Recursively purge parent terms (their product counts change too).
        if ( $term->parent ) {
            self::purge_single_term( $term->parent, $depth + 1 );
        }
    }

    /**
     * Flush a URL from W3TC page cache.
     * Uses the official API function which triggers the `w3tc_flush_url` action
     * handled by whatever cache engine is active.
     *
     * @param string $url Full URL to flush.
     */
    private static function flush_url( $url ) {
        if ( function_exists( 'w3tc_flush_url' ) ) {
            w3tc_flush_url( $url );
        }
    }

    /**
     * Flush paginated versions of a term archive.
     *
     * WooCommerce category pages with many products have /page/2/, /page/3/ etc.
     * We calculate how many pages exist and flush each one.
     *
     * @param \WP_Term $term      Term object.
     * @param string   $term_link Term archive URL.
     */
    private static function flush_term_pagination( $term, $term_link ) {
        // Get WooCommerce products per page setting.
        $per_page = absint( get_option( 'woocommerce_catalog_columns', 4 ) * get_option( 'woocommerce_catalog_rows', 4 ) );
        if ( $per_page < 1 ) {
            $per_page = absint( get_option( 'posts_per_page', 12 ) );
        }
        if ( $per_page < 1 ) {
            $per_page = 12;
        }

        // Count products in this term (including children).
        $count = $term->count;
        if ( $count < 1 ) {
            return;
        }

        $total_pages = ceil( $count / $per_page );

        // Cap at 5 pages to avoid excessive server load.
        $total_pages = min( $total_pages, 5 );

        // Ensure the term link has a trailing slash.
        $base_url = trailingslashit( $term_link );

        for ( $page = 2; $page <= $total_pages; $page++ ) {
            self::flush_url( $base_url . 'page/' . $page . '/' );
        }
    }

    /**
     * Flush the RSS/Atom feed URL for a term archive.
     *
     * @param string $term_link Term archive URL.
     */
    private static function flush_term_feed( $term_link ) {
        $base_url = trailingslashit( $term_link );
        self::flush_url( $base_url . 'feed/' );
        self::flush_url( $base_url . 'feed/atom/' );
    }

    /**
     * Reset the purged terms tracker.
     * Called on shutdown to prepare for the next request.
     */
    public static function reset_purged_terms() {
        self::$purged_terms = array();
    }
}

// Initialize the plugin.
add_action( 'plugins_loaded', array( 'W3TC_Woo_Taxonomy_Purge', 'init' ), 20 );
