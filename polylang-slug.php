<?php
/**
 * The plugin bootstrap file
 *
 * This file is read by WordPress to generate the plugin information in the plugin
 * Dashboard. This file also includes all of the dependencies used by the plugin,
 * registers the activation and deactivation functions, and defines a function
 * that starts the plugin.
 *
 * @link              http://example.com
 * @since             0.1.0
 * @package           Polylang_Slug
 *
 * @wordpress-plugin
 * Plugin Name:       Polylang Slug
 * Plugin URI:        https://github.com/grappler/polylang-slug
 * GitHub Plugin URI: https://github.com/grappler/polylang-slug
 * Description:       Allows same slug for multiple languages in Polylang
 * Version:           0.2.3
 * Requires at least: 4.0
 * Requires PHP:      5.3
 * Author:            Ulrich Pogson
 * Author URI:        http://ulrich.pogson.ch/
 * License:           GPL-2.0+
 * License URI:       http://www.gnu.org/licenses/gpl-2.0.txt
 * Text Domain:       polylang-slug
 * Domain Path:       /languages
 * Update URI:        false
 */

// Built using code from: https://wordpress.org/support/topic/plugin-polylang-identical-page-names-in-different-languages?replies=8#post-2669927

// Check if PLL exists & the minimum version is correct.
if ( ! defined( 'POLYLANG_VERSION' ) || version_compare( POLYLANG_VERSION, '1.7', '<=' ) || version_compare( $GLOBALS[ 'wp_version' ], '4.0', '<=' ) ) {
	add_action( 'admin_notices', 'polylang_slug_admin_notices' );
	return;
}

/**
 * Minimum version admin notice.
 *
 * @since 0.2.0
 */
function polylang_slug_admin_notices() {
	echo '<div class="error"><p>' . __( 'Polylang Slug requires at the minimum Polylang v1.7 and WordPress 4.0', 'polylang-slug') . '</p></div>';
}

/**
 * Checks if the slug is unique within language.
 *
 * @since 0.1.0
 *
 * @global  wpdb  $wpdb        WordPress database abstraction object.
 *
 * @param  string $slug        The desired slug (post_name).
 * @param  int    $post_ID     Post ID.
 * @param  string $post_status No uniqueness checks are made if the post is still draft or pending.
 * @param  string $post_type   Post type.
 * @param  int    $post_parent Post parent ID.
 *
 * @return string              Unique slug for the post within language, based on $post_name (with a -1, -2, etc. suffix).
 */
function polylang_slug_unique_slug_in_language( $slug, $post_ID, $post_status, $post_type, $post_parent, $original_slug ){

	// Return slug if it was not changed.
	if ( $original_slug === $slug ) {
		return $slug;
	}

	global $wpdb;

	// Get language of a post
	$lang = pll_get_post_language( $post_ID );
	$options = get_option( 'polylang' );

	// return the slug if Polylang does not return post language or has incompatable redirect setting or is not translated post type.
	if ( empty( $lang ) || 0 === $options['force_lang'] || ! pll_is_translated_post_type( $post_type ) ) {
		return $slug;
	}

	// " INNER JOIN $wpdb->term_relationships AS pll_tr ON pll_tr.object_id = ID".
	$join_clause  = polylang_slug_model_post_join_clause();
	// " AND pll_tr.term_taxonomy_id IN (" . implode(',', $languages) . ")".
	$where_clause = polylang_slug_model_post_where_clause( $lang );

	// Polylang does not translate attachements - skip if it is one.
	// @TODO Recheck this with the Polylang settings
	if ( 'attachment' == $post_type ) {

		// Attachment slugs must be unique across all types.
		$check_sql = "SELECT post_name FROM $wpdb->posts $join_clause WHERE post_name = %s AND ID != %d $where_clause LIMIT 1";
		$post_name_check = $wpdb->get_var( $wpdb->prepare( $check_sql, $original_slug, $post_ID ) );

	} elseif ( is_post_type_hierarchical( $post_type ) ) {

		// Page slugs must be unique within their own trees. Pages are in a separate
		// namespace than posts so page slugs are allowed to overlap post slugs.
		$check_sql = "SELECT ID FROM $wpdb->posts $join_clause WHERE post_name = %s AND post_type IN ( %s, 'attachment' ) AND ID != %d AND post_parent = %d $where_clause LIMIT 1";
		$post_name_check = $wpdb->get_var( $wpdb->prepare( $check_sql, $original_slug, $post_type, $post_ID, $post_parent ) );

	} else {

		// Post slugs must be unique across all posts.
		$check_sql = "SELECT post_name FROM $wpdb->posts $join_clause WHERE post_name = %s AND post_type = %s AND ID != %d $where_clause LIMIT 1";
		$post_name_check = $wpdb->get_var( $wpdb->prepare( $check_sql, $original_slug, $post_type, $post_ID ) );

	}

	if ( ! $post_name_check ) {
		return $original_slug;
	}

	return $slug;
}
add_filter( 'wp_unique_post_slug', 'polylang_slug_unique_slug_in_language', 10, 6 );

/**
 * Point the main query at the post of the current language.
 *
 * Several languages may share a slug, so the slug alone does not say which post
 * the URL means. WordPress resolves the URL first (any language); here the post
 * with that path in the current language is looked up and the query is switched
 * to its ID. If there is none, the query is left as WordPress resolved it.
 *
 * Replaces the approach of rewriting the SQL of get_page_by_path() with a
 * regular expression, which broke when WordPress 7.2 changed that query.
 *
 * @since 0.2.4
 *
 * @param  array $query_vars Query variables from the request.
 *
 * @return array             Query variables.
 */
function polylang_slug_resolve_request( $query_vars ) {
	if ( is_admin() || ! function_exists( 'pll_current_language' ) || apply_filters( 'polylang_slug_disable', false, null ) ) {
		return $query_vars;
	}

	$lang = empty( $query_vars['lang'] ) ? pll_current_language() : $query_vars['lang'];
	if ( empty( $lang ) || ! is_string( $lang ) || false !== strpos( $lang, ',' ) ) {
		return $query_vars;
	}

	if ( ! empty( $query_vars['pagename'] ) && empty( $query_vars['post_type'] ) ) {
		$post_id = polylang_slug_find_post( $query_vars['pagename'], 'page', $lang );
		if ( $post_id ) {
			unset( $query_vars['pagename'] );
			$query_vars['page_id'] = $post_id;
		}
	} elseif ( ! empty( $query_vars['name'] ) ) {
		$post_type = empty( $query_vars['post_type'] ) ? 'post' : $query_vars['post_type'];
		if ( is_string( $post_type ) && ! is_post_type_hierarchical( $post_type ) ) {
			$post_id = polylang_slug_find_post( $query_vars['name'], $post_type, $lang );
			if ( $post_id ) {
				unset( $query_vars['name'] );
				if ( isset( $query_vars[ $post_type ] ) && 'post' !== $post_type ) {
					unset( $query_vars[ $post_type ] );
				}
				$query_vars['p'] = $post_id;
			}
		}
	}

	return $query_vars;
}
add_filter( 'request', 'polylang_slug_resolve_request', 20 );

/**
 * Find a post by its path within one language.
 *
 * @since 0.2.4
 *
 * @param  string $path      Slug, or "parent/child" path for hierarchical post types.
 * @param  string $post_type Post type.
 * @param  string $lang      Language slug.
 *
 * @return int               Post ID, 0 if not found.
 */
function polylang_slug_find_post( $path, $post_type, $lang ) {
	if ( ! pll_is_translated_post_type( $post_type ) ) {
		return 0;
	}

	// Same normalisation as get_page_by_path().
	$path  = rawurlencode( urldecode( $path ) );
	$path  = str_replace( array( '%2F', '%20' ), array( '/', ' ' ), $path );
	$parts = array_map( 'sanitize_title_for_query', explode( '/', trim( $path, '/' ) ) );
	$path  = implode( '/', $parts );
	$slug  = end( $parts );
	if ( '' === $slug ) {
		return 0;
	}

	global $wpdb;

	// " INNER JOIN $wpdb->term_relationships AS pll_tr ON pll_tr.object_id = $wpdb->posts.ID".
	$join_clause  = polylang_slug_model_post_join_clause();
	// " AND pll_tr.term_taxonomy_id IN (...)".
	$where_clause = polylang_slug_model_post_where_clause( $lang );
	if ( '' === $join_clause || '' === $where_clause ) {
		return 0;
	}

	$sql = "SELECT {$wpdb->posts}.ID FROM {$wpdb->posts} $join_clause
		WHERE {$wpdb->posts}.post_name = %s AND {$wpdb->posts}.post_type = %s
		AND {$wpdb->posts}.post_status IN ( 'publish', 'private', 'future', 'draft', 'pending' ) $where_clause
		ORDER BY {$wpdb->posts}.ID ASC";
	$ids = $wpdb->get_col( $wpdb->prepare( $sql, $slug, $post_type ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Polylang clauses contain only integers.
	$candidates = array_filter( array_map( 'get_post', $ids ) );

	$found = 0;
	foreach ( $candidates as $post ) {
		if ( is_post_type_hierarchical( $post_type ) && get_page_uri( $post ) !== $path ) {
			continue;
		}
		if ( 'publish' === $post->post_status ) {
			return (int) $post->ID;
		}
		if ( ! $found ) {
			$found = (int) $post->ID;
		}
	}
	return $found;
}

/**
 * Fetch the polylang join clause.
 *
 * @since 0.2.0
 *
 * @return string
 */
function polylang_slug_model_post_join_clause() {
	if ( function_exists( 'PLL' ) ) {
		return PLL()->model->post->join_clause();
	} elseif ( array_key_exists( 'polylang', $GLOBALS ) ) {
		global $polylang;
		return $polylang->model->join_clause( 'post' );
	}
	return '';
}

/**
 * Fetch the polylang where clause.
 *
 * @since 0.2.0
 *
 * @param  string $lang The current language slug.
 *
 * @return string
 */
function polylang_slug_model_post_where_clause( $lang = '' ) {
	if ( function_exists( 'PLL' ) ) {
		return PLL()->model->post->where_clause( $lang );
	} elseif ( array_key_exists( 'polylang', $GLOBALS ) ) {
		global $polylang;
		return $polylang->model->where_clause( $lang, 'post' );
	}
	return '';
}
