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
	if ( empty( $lang ) || empty( $options['force_lang'] ) || ! pll_is_translated_post_type( $post_type ) ) {
		return $slug;
	}

	// " INNER JOIN $wpdb->term_relationships AS pll_tr ON pll_tr.object_id = ID".
	$join_clause  = polylang_slug_model_post_join_clause();
	// " AND pll_tr.term_taxonomy_id IN (" . implode(',', $languages) . ")".
	$where_clause = polylang_slug_model_post_where_clause( $lang );

	if ( empty( $join_clause ) || empty( $where_clause ) ) {
		return $slug;
	}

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
 * Modify the sql query to include checks for the current language.
 *
 * @since 0.1.0
 *
 * @global wpdb   $wpdb  WordPress database abstraction object.
 *
 * @param  string $query Database query.
 *
 * @return string        The modified query.
 */
function polylang_slug_filter_queries( $query ) {
	global $wpdb;

	$standardized_query = polylang_slug_standardize_query( $query );

	// Query for posts page, pages, attachments and hierarchical CPT. This is the only possible place to make the change. The SQL query is set in get_page_by_path().
	$posts_table  = preg_quote( $wpdb->posts, '#' );
	$is_pages_sql = preg_match(
		"#^SELECT ID, post_name, post_parent, post_type FROM `?$posts_table`? #",
		$standardized_query
	);

	if ( ! $is_pages_sql ) {
		return $query;
	}

	// Avoid double-joining if Polylang or another filter already added the language join.
	if ( false !== strpos( $standardized_query, 'pll_tr' ) ) {
		return $query;
	}

	// Check if should continue. Don't add $query to polylang_slug_should_run() as $query is a SQL query.
	if ( ! polylang_slug_should_run() ) {
		return $query;
	}

	// Do not filter queries for untranslated hierarchical post types.
	if ( function_exists( 'pll_is_translated_post_type' ) && preg_match( '#AND post_type IN \(([^)]+)\)#i', $standardized_query, $pt_match ) ) {
		if ( preg_match_all( "#'([^']+)'#", $pt_match[1], $pt_values ) && ! empty( $pt_values[1] ) ) {
			$queried_post_types   = $pt_values[1];
			$non_attachment_types = array_values( array_diff( $queried_post_types, array( 'attachment' ) ) );
			$types_to_check       = ! empty( $non_attachment_types ) ? $non_attachment_types : $queried_post_types;

			if ( ! pll_is_translated_post_type( $types_to_check ) ) {
				return $query;
			}
		}
	}

	$lang = pll_current_language();
	// " INNER JOIN $wpdb->term_relationships AS pll_tr ON pll_tr.object_id = $wpdb->posts.ID".
	$join_clause  = polylang_slug_model_post_join_clause();
	// " AND pll_tr.term_taxonomy_id IN ( ... )".
	$where_clause = polylang_slug_model_post_where_clause( $lang );

	if ( empty( $join_clause ) || empty( $where_clause ) ) {
		return $query;
	}

	// Split into SELECT, FROM (including any existing JOINs), WHERE, and optional trailing clause (such as ORDER BY added in WordPress 7.2).
	if ( ! preg_match(
		'#^(SELECT .*? )(FROM .*?)\s+(WHERE .*?)(\s+(?:ORDER\s+BY|GROUP\s+BY|HAVING|LIMIT)\b.*)?$#i',
		$standardized_query,
		$parts
	) ) {
		return $query;
	}

	$matches = array(
		$parts[0],
		$parts[1],
		$parts[2],
		$parts[3],
		isset( $parts[4] ) ? $parts[4] : '',
	);

	// SELECT, FROM, INNER JOIN, WHERE, WHERE CLAUSE (additional), ORDER BY (if included).
	$sql_query = $matches[1] . $matches[2] . ' ' . ltrim( $join_clause ) . ' ' . $matches[3] . ' ' . ltrim( $where_clause ) . $matches[4];

	/**
	 * Disable front end query modification.
	 *
	 * Allows disabling front end query modification if not needed.
	 *
	 * @since 0.2.0
	 *
	 * @param string $sql_query    Database query.
	 * @param array  $matches {
	 *     @type string $matches[1] SELECT SQL Query.
	 *     @type string $matches[2] FROM SQL Query.
	 *     @type string $matches[3] WHERE SQL Query.
	 *     @type string $matches[4] End of SQL Query (Possibly ORDER BY).
	 * }
	 * @param string $join_clause  INNER JOIN Polylang clause.
	 * @param string $where_clause Additional Polylang WHERE clause.
	 */
	return apply_filters( 'polylang_slug_sql_query', $sql_query, $matches, $join_clause, $where_clause );
}
add_filter( 'query', 'polylang_slug_filter_queries' );

/**
 * Resolve page queries when get_page_by_path() returns a cross-language object cache entry.
 *
 * WordPress caches get_page_by_path() by path and post type without language context
 * (in the 'post-queries' group since WP 6.9, 'posts' prior). On sites with a persistent
 * object cache, a cached hit from another language or a cached miss (0) skips SQL
 * execution and causes WP_Query to return 404.
 *
 * @since 0.2.4
 *
 * @param WP_Query $query The WP_Query instance (passed by reference).
 */
function polylang_slug_parse_query( $query ) {
	if ( ! polylang_slug_should_run( $query ) ) {
		return;
	}

	$lang = polylang_slug_get_query_lang( $query );
	if ( empty( $lang ) || ! is_string( $lang ) || false !== strpos( $lang, ',' ) ) {
		return;
	}

	$has_ext_cache = function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache();

	// Handle hierarchical CPTs under persistent object cache before WP_Query::get_posts() calls get_page_by_path().
	if ( empty( $query->query_vars['pagename'] ) ) {
		if ( ! $has_ext_cache || empty( $query->query_vars['post_type'] ) || 'any' === $query->query_vars['post_type'] ) {
			return;
		}

		foreach ( (array) $query->query_vars['post_type'] as $_post_type ) {
			$ptype_obj = function_exists( 'get_post_type_object' ) ? get_post_type_object( $_post_type ) : null;
			if ( ! $ptype_obj || empty( $ptype_obj->hierarchical ) || empty( $ptype_obj->query_var ) || empty( $query->query_vars[ $ptype_obj->query_var ] ) ) {
				continue;
			}
			if ( ! pll_is_translated_post_type( $_post_type ) ) {
				continue;
			}

			$cpt_post = polylang_slug_get_page_by_path_in_language( $query->query_vars[ $ptype_obj->query_var ], $lang, $_post_type );
			if ( ! empty( $cpt_post ) ) {
				$query->queried_object    = $cpt_post;
				$query->queried_object_id = (int) $cpt_post->ID;
			} else {
				unset( $query->queried_object );
				$query->queried_object_id = 0;
			}
			break;
		}
		return;
	}

	if ( ! empty( $query->query_vars['post_type'] ) && 'page' !== $query->query_vars['post_type'] ) {
		return;
	}

	$needs_resolve = false;
	if ( ! empty( $query->queried_object ) && isset( $query->queried_object->ID ) && function_exists( 'pll_get_post_language' ) ) {
		$post_lang = pll_get_post_language( $query->queried_object->ID );
		if ( ! empty( $post_lang ) && $post_lang !== $lang ) {
			$needs_resolve = true;
		}
	} elseif ( empty( $query->queried_object ) && $has_ext_cache ) {
		$needs_resolve = true;
	}

	if ( ! $needs_resolve ) {
		return;
	}

	$page = polylang_slug_get_page_by_path_in_language( $query->query_vars['pagename'], $lang, 'page' );

	$query->is_page           = true;
	$query->is_single         = false;
	$query->is_home           = false;
	$query->is_posts_page     = false;
	$query->is_privacy_policy = false;

	if ( $page && 'attachment' === $page->post_type ) {
		if ( preg_match( '/^[^%]*%(?:postname)%/', (string) get_option( 'permalink_structure' ) ) ) {
			$post = polylang_slug_get_page_by_path_in_language( $query->query_vars['pagename'], $lang, 'post' );
			if ( $post ) {
				$page             = $post;
				$query->is_page   = false;
				$query->is_single = true;
			}
		}
	}

	if ( ! empty( $page ) ) {
		$query->queried_object    = $page;
		$query->queried_object_id = (int) $page->ID;

		if ( 'page' === get_option( 'show_on_front' ) && get_option( 'page_for_posts' ) == $query->queried_object_id ) {
			$query->is_page       = false;
			$query->is_home       = true;
			$query->is_posts_page = true;
		}

		if ( get_option( 'wp_page_for_privacy_policy' ) == $query->queried_object_id ) {
			$query->is_privacy_policy = true;
		}
	} else {
		unset( $query->queried_object );
		// Explicitly set 0 so WP_Query::get_posts() does not re-fetch the stale cached ID from get_page_by_path().
		$query->queried_object_id = 0;
	}
}
add_action( 'parse_query', 'polylang_slug_parse_query', 1 );

/**
 * Retrieve a page given its path within a specific language, bypassing the language-blind object cache.
 *
 * @since 0.2.4
 *
 * @global wpdb $wpdb WordPress database abstraction object.
 *
 * @param  string       $page_path Page path.
 * @param  string       $lang      Language slug.
 * @param  string|array $post_type Post type or array of post types. Default 'page'.
 *
 * @return WP_Post|null WP_Post on success, or null on failure.
 */
function polylang_slug_get_page_by_path_in_language( $page_path, $lang, $post_type = 'page' ) {
	global $wpdb;

	$join_clause  = polylang_slug_model_post_join_clause();
	$where_clause = polylang_slug_model_post_where_clause( $lang );

	if ( empty( $join_clause ) || empty( $where_clause ) ) {
		return null;
	}

	$page_path     = rawurlencode( urldecode( $page_path ) );
	$page_path     = str_replace( '%2F', '/', $page_path );
	$page_path     = str_replace( '%20', ' ', $page_path );
	$parts         = explode( '/', trim( $page_path, '/' ) );
	$parts         = array_map( 'sanitize_title_for_query', $parts );
	$escaped_parts = esc_sql( $parts );

	$in_string = "'" . implode( "','", $escaped_parts ) . "'";

	if ( is_array( $post_type ) ) {
		$post_types = $post_type;
	} else {
		$post_types = array( $post_type, 'attachment' );
	}

	$post_types          = esc_sql( $post_types );
	$post_type_in_string = "'" . implode( "','", $post_types ) . "'";

	$sql = "
		SELECT ID, post_name, post_parent, post_type
		FROM {$wpdb->posts}
		{$join_clause}
		WHERE post_name IN ({$in_string})
		AND post_type IN ({$post_type_in_string})
		{$where_clause}
		ORDER BY
			post_status = 'publish' DESC,
			post_status IN ('draft', 'pending', 'auto-draft') ASC, ID ASC
	";

	$pages = $wpdb->get_results( $sql, OBJECT_K );

	$revparts = array_reverse( $parts );
	$found_id = 0;

	foreach ( (array) $pages as $page ) {
		if ( $page->post_name === $revparts[0] ) {
			$count = 0;
			$p     = $page;

			while ( 0 !== (int) $p->post_parent && isset( $pages[ $p->post_parent ] ) ) {
				++$count;
				$parent = $pages[ $p->post_parent ];
				if ( ! isset( $revparts[ $count ] ) || $parent->post_name !== $revparts[ $count ] ) {
					break;
				}
				$p = $parent;
			}

			if ( 0 === (int) $p->post_parent
				&& count( $revparts ) === $count + 1
				&& $p->post_name === $revparts[ $count ]
			) {
				$found_id = (int) $page->ID;

				if ( is_array( $post_type ) || $page->post_type === $post_type ) {
					break;
				}
			}
		}
	}

	if ( $found_id ) {
		return get_post( $found_id );
	}

	return null;
}

/**
 * Extend the WHERE clause of the query.
 *
 * This allows the query to return only the posts of the current language
 *
 * @since 0.1.0
 *
 * @param  string   $where The WHERE clause of the query.
 * @param  WP_Query $query The WP_Query instance (passed by reference).
 *
 * @return string          The WHERE clause of the query.
 */
function polylang_slug_posts_where_filter( $where, $query ) {
	// Check if should continue.
	if ( ! polylang_slug_should_run( $query ) ) {
		return $where;
	}

	if ( false !== strpos( $where, 'pll_tr.term_taxonomy_id' ) ) {
		return $where;
	}

	$lang = polylang_slug_get_query_lang( $query );

	// " AND pll_tr.term_taxonomy_id IN ( ... )".
	$where .= polylang_slug_model_post_where_clause( $lang );

	return $where;
}
add_filter( 'posts_where', 'polylang_slug_posts_where_filter', 10, 2 );

/**
 * Extend the JOIN clause of the query.
 *
 * This allows the query to return only the posts of the current language
 *
 * @since 0.1.0
 *
 * @param  string   $join  The JOIN clause of the query.
 * @param  WP_Query $query The WP_Query instance (passed by reference).
 *
 * @return string          The JOIN clause of the query.
 */
function polylang_slug_posts_join_filter( $join, $query ) {
	// Check if should continue.
	if ( ! polylang_slug_should_run( $query ) ) {
		return $join;
	}

	// Avoid duplicate alias if pll_tr is already joined.
	if ( false !== strpos( $join, 'pll_tr' ) ) {
		return $join;
	}

	$lang = polylang_slug_get_query_lang( $query );
	if ( '' === polylang_slug_model_post_where_clause( $lang ) ) {
		return $join;
	}

	// " INNER JOIN $wpdb->term_relationships AS pll_tr ON pll_tr.object_id = $wpdb->posts.ID".
	$join .= polylang_slug_model_post_join_clause();

	return $join;
}
add_filter( 'posts_join', 'polylang_slug_posts_join_filter', 10, 2 );

/**
 * Determine the language to use for a query.
 *
 * Returns an empty string if the query explicitly requests all languages ('lang' => '' or 'all').
 *
 * @since 0.2.4
 *
 * @param  WP_Query|string $query Optional WP_Query instance.
 *
 * @return string|false           Language slug(s), empty string, or false.
 */
function polylang_slug_get_query_lang( $query = '' ) {
	if ( is_object( $query ) ) {
		if ( isset( $query->query['lang'] ) ) {
			if ( '' === $query->query['lang'] || 'all' === $query->query['lang'] ) {
				return '';
			}
			return $query->query['lang'];
		}
		if ( isset( $query->query_vars['lang'] ) && '' !== $query->query_vars['lang'] ) {
			if ( 'all' === $query->query_vars['lang'] ) {
				return '';
			}
			return $query->query_vars['lang'];
		}
	}

	return function_exists( 'pll_current_language' ) ? pll_current_language() : '';
}

/**
 * Check if the query needs to be adapted.
 *
 * @since 0.2.0
 *
 * @param  WP_Query|string $query The WP_Query instance (passed by reference), or empty string.
 *
 * @return bool
 */
function polylang_slug_should_run( $query = '' ) {

	/**
	 * Disable front end query modification.
	 *
	 * Allows disabling front end query modification if not needed.
	 *
	 * @since 0.2.0
	 *
	 * @param bool            false  Not disabling run.
	 * @param WP_Query|string $query The WP_Query instance (passed by reference).
	 */

	// Do not run in admin or if Polylang is disabled.
	$disable = apply_filters( 'polylang_slug_disable', false, $query );
	if ( is_admin() || is_feed() || ! function_exists( 'pll_current_language' ) || $disable ) {
		return false;
	}

	// The lang query should be defined if the URL contains the language.
	$lang = polylang_slug_get_query_lang( $query );

	// Checks if the post type is translated when doing a custom query with the post type defined.
	$post_type = '';
	if ( is_object( $query ) ) {
		if ( ! empty( $query->query_vars['post_type'] ) ) {
			$post_type = $query->query_vars['post_type'];
		} elseif ( ! empty( $query->query['post_type'] ) ) {
			$post_type = $query->query['post_type'];
		}
	}
	$is_untranslated = ! empty( $post_type ) && ! pll_is_translated_post_type( $post_type );

	return ! ( empty( $lang ) || $is_untranslated );
}

/**
 * Standardize the query.
 *
 * This makes the query standardized and simpler to run regex on.
 *
 * @since 0.2.0
 *
 * @param  string $query Database query.
 *
 * @return string        The standardized query.
 */
function polylang_slug_standardize_query( $query ) {
	// Collapse tabs, newlines, carriage returns and multiple spaces into single spaces.
	$standardized = preg_replace( '/\s+/', ' ', $query );
	return trim( is_string( $standardized ) ? $standardized : $query );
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
