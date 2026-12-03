<?php
/**
 * Approved content layer.
 *
 * The client maintains a spreadsheet of approved product copy — descriptions,
 * strengths, pack sizes, benefits, ingredients — and that sheet, not the
 * model, is what the assistant is allowed to say about a product.
 *
 * Division of labour:
 *   - the sheet is the authority on what a product IS and what may be said
 *     about it;
 *   - WooCommerce stays the authority on live price, stock and the URL,
 *     because those change without anyone editing a sheet.
 *
 * Where the two disagree on price, neither is silently preferred: the live
 * figure is used and the disagreement is reported to the client.
 *
 * @package WDA_Assistant
 */

defined( 'ABSPATH' ) || exit;

class WDA_Knowledge {

	const OPTION_ROWS    = 'wda_assistant_sheet_rows';
	const OPTION_META    = 'wda_assistant_sheet_meta';
	const GAP_CACHE_KEY  = 'wda_assistant_gap_report';
	const GAP_CACHE_TTL  = 3600;
	const MAX_ROWS       = 2000;
	const MAX_CELL       = 2000;

	/**
	 * Header aliases, so the client can name their columns the way they
	 * already do instead of matching ours. Compared lowercase with
	 * non-letters stripped.
	 */
	private static function column_map() {
		return array(
			'sku'         => array( 'sku', 'code', 'productcode', 'itemcode', 'ref' ),
			'name'        => array( 'name', 'product', 'productname', 'title', 'item' ),
			'category'    => array( 'category', 'categories', 'group', 'range' ),
			'description' => array( 'description', 'approveddescription', 'about', 'details', 'productinfo', 'summary' ),
			'strength'    => array( 'strength', 'strengths', 'concentration', 'dosageform', 'size' ),
			'pack'        => array( 'pack', 'packsize', 'packsizes', 'volume', 'quantity', 'presentation' ),
			'price'       => array( 'price', 'rrp', 'retailprice', 'sellingprice' ),
			'benefits'    => array( 'benefits', 'keybenefits', 'approvedbenefits', 'uses' ),
			'ingredients' => array( 'ingredients', 'composition', 'contains', 'actives' ),
			'notes'       => array( 'notes', 'educational', 'education', 'background', 'extrainfo' ),
			'pairs_with'  => array( 'pairswith', 'goeswith', 'usewith', 'pairings', 'companions', 'worksaloneside', 'workswith', 'oftenboughtwith' ),
			'status'      => array( 'status', 'approved', 'live', 'publish' ),
		);
	}

	private static function normalise_header( $header ) {
		return preg_replace( '/[^a-z]/', '', strtolower( (string) $header ) );
	}

	/**
	 * Parse a CSV string into normalised rows.
	 *
	 * @return array|WP_Error
	 */
	public static function parse_csv( $csv ) {
		$csv = trim( (string) $csv );
		if ( '' === $csv ) {
			return new WP_Error( 'empty', 'That file had nothing in it.' );
		}

		// Strip a UTF-8 BOM, which Excel adds and str_getcsv does not.
		$csv = preg_replace( '/^\xEF\xBB\xBF/', '', $csv );

		$handle = fopen( 'php://temp', 'r+' );
		fwrite( $handle, $csv );
		rewind( $handle );

		$headers = fgetcsv( $handle );
		if ( ! $headers ) {
			fclose( $handle );
			return new WP_Error( 'no_header', 'I could not read a header row in that file.' );
		}

		// Map each column position to one of our known fields.
		$map     = self::column_map();
		$columns = array();

		foreach ( $headers as $index => $header ) {
			$key = self::normalise_header( $header );
			foreach ( $map as $field => $aliases ) {
				if ( in_array( $key, $aliases, true ) ) {
					$columns[ $index ] = $field;
					break;
				}
			}
		}

		if ( ! in_array( 'name', $columns, true ) && ! in_array( 'sku', $columns, true ) ) {
			fclose( $handle );
			return new WP_Error(
				'no_key',
				'The sheet needs a column for the product name or the SKU so rows can be matched to products. Found: ' . implode( ', ', array_filter( $headers ) )
			);
		}

		$rows    = array();
		$skipped = 0;

		while ( ( $line = fgetcsv( $handle ) ) !== false ) {
			if ( count( $rows ) >= self::MAX_ROWS ) {
				$skipped++;
				continue;
			}

			$row = array();
			foreach ( $columns as $index => $field ) {
				$value = isset( $line[ $index ] ) ? trim( (string) $line[ $index ] ) : '';
				if ( '' === $value ) {
					continue;
				}
				$row[ $field ] = mb_substr( sanitize_textarea_field( $value ), 0, self::MAX_CELL );
			}

			// A row with no name and no SKU cannot be matched to anything.
			if ( empty( $row['name'] ) && empty( $row['sku'] ) ) {
				continue;
			}

			// Respect a status column when the client uses one.
			if ( isset( $row['status'] ) && preg_match( '/^(no|draft|hold|pending|0|false)$/i', $row['status'] ) ) {
				continue;
			}

			$rows[] = $row;
		}

		fclose( $handle );

		if ( ! $rows ) {
			return new WP_Error( 'no_rows', 'That file had a header but no usable rows.' );
		}

		return array(
			'rows'    => $rows,
			'fields'  => array_values( array_unique( $columns ) ),
			'skipped' => $skipped,
		);
	}

	/**
	 * Store a parsed sheet.
	 */
	public static function store( $parsed, $source ) {
		update_option( self::OPTION_ROWS, $parsed['rows'], false );
		update_option(
			self::OPTION_META,
			array(
				'source'    => $source,
				'count'     => count( $parsed['rows'] ),
				'fields'    => $parsed['fields'],
				'skipped'   => isset( $parsed['skipped'] ) ? (int) $parsed['skipped'] : 0,
				'synced_at' => current_time( 'mysql' ),
			),
			false
		);

		// Guarded so this class does not depend on load order.
		if ( class_exists( 'WDA_Catalog' ) ) {
			WDA_Catalog::flush_cache();
		}

		// A new sheet changes what counts as a gap.
		self::flush_gap_cache();
	}

	/**
	 * Pull a published Google Sheet (or any CSV URL) and store it.
	 *
	 * @return array|WP_Error
	 */
	public static function sync_from_url( $url ) {
		$url = esc_url_raw( $url );
		if ( ! $url ) {
			return new WP_Error( 'bad_url', 'That does not look like a web address.' );
		}

		// A Google Sheet "share" link is not a CSV; convert it to the export
		// form rather than making the client find that URL themselves.
		if ( preg_match( '#docs\.google\.com/spreadsheets/d/([a-zA-Z0-9\-_]+)#', $url, $m ) ) {
			$gid = '0';
			if ( preg_match( '/[#&]gid=([0-9]+)/', $url, $g ) ) {
				$gid = $g[1];
			}
			$url = 'https://docs.google.com/spreadsheets/d/' . $m[1] . '/export?format=csv&gid=' . $gid;
		}

		$response = wp_remote_get( $url, array( 'timeout' => 20, 'redirection' => 3 ) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return new WP_Error(
				'fetch_failed',
				200 === $code ? 'Could not read that sheet.' : 'The sheet returned HTTP ' . $code . '. If it is a Google Sheet, set sharing to "Anyone with the link can view".'
			);
		}

		$parsed = self::parse_csv( wp_remote_retrieve_body( $response ) );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		self::store( $parsed, $url );

		return $parsed;
	}

	public static function rows() {
		$rows = get_option( self::OPTION_ROWS, array() );
		return is_array( $rows ) ? $rows : array();
	}

	public static function meta() {
		$meta = get_option( self::OPTION_META, array() );
		return is_array( $meta ) ? $meta : array();
	}

	public static function has_sheet() {
		return (bool) self::rows();
	}

	private static function slug( $value ) {
		return preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $value ) );
	}

	/**
	 * Find the approved row for a product. SKU wins; name is the fallback.
	 *
	 * @param array $product A shaped product from WDA_Catalog.
	 */
	public static function row_for_product( $product ) {
		$rows = self::rows();
		if ( ! $rows ) {
			return null;
		}

		$sku  = self::slug( isset( $product['sku'] ) ? $product['sku'] : '' );
		$name = self::slug( isset( $product['name'] ) ? $product['name'] : '' );

		if ( $sku ) {
			foreach ( $rows as $row ) {
				if ( isset( $row['sku'] ) && self::slug( $row['sku'] ) === $sku ) {
					return $row;
				}
			}
		}

		if ( $name ) {
			foreach ( $rows as $row ) {
				if ( isset( $row['name'] ) && self::slug( $row['name'] ) === $name ) {
					return $row;
				}
			}
		}

		return null;
	}

	/**
	 * Merge approved copy onto a shaped product.
	 *
	 * The sheet supplies what may be SAID; Woo keeps price, stock and URL.
	 */
	public static function enrich( $product ) {
		$row = self::row_for_product( $product );

		if ( ! $row ) {
			$product['approved']  = false;
			return $product;
		}

		// A matching row is not the same thing as approved copy. A sheet may
		// legitimately carry only facts — strength, pack size, availability —
		// while the written description is still waiting for the owner to sign
		// it off. Treating that as "approved" would quietly lift the "give the
		// price, stock and link only" instruction without putting any approved
		// wording in its place, which is the wrong way round: the assistant
		// would be freer to talk precisely where the client has said least.
		// Only prose the owner actually wrote counts.
		$product['approved'] = ! empty( $row['description'] ) || ! empty( $row['benefits'] );

		foreach ( array( 'strength', 'pack', 'benefits', 'ingredients', 'notes', 'pairs_with' ) as $field ) {
			if ( ! empty( $row[ $field ] ) ) {
				$product[ $field ] = $row[ $field ];
			}
		}

		// Approved copy replaces the page description, because the page copy
		// is whatever happens to be published and the sheet is what was signed off.
		if ( ! empty( $row['description'] ) ) {
			$product['description'] = $row['description'];
			$product['short']       = wp_trim_words( $row['description'], 45 );
		}

		return $product;
	}

	/**
	 * Approved rows that match a free-text question, for sites where the
	 * sheet carries products the shop has not listed yet.
	 */
	public static function search( $query, $limit = 4 ) {
		$query = trim( (string) $query );
		if ( strlen( $query ) < 3 ) {
			return array();
		}

		$needle = self::slug( $query );
		$words  = array_filter(
			preg_split( '/\s+/', strtolower( $query ) ),
			function ( $word ) {
				return strlen( $word ) > 3;
			}
		);

		$scored = array();

		foreach ( self::rows() as $row ) {
			$haystack = self::slug( implode( ' ', $row ) );
			$score    = 0;

			if ( $needle && false !== strpos( $haystack, $needle ) ) {
				$score += 5;
			}

			foreach ( $words as $word ) {
				if ( false !== strpos( $haystack, self::slug( $word ) ) ) {
					$score++;
				}
			}

			if ( $score > 0 ) {
				$scored[] = array( 'score' => $score, 'row' => $row );
			}
		}

		usort(
			$scored,
			function ( $a, $b ) {
				return $b['score'] - $a['score'];
			}
		);

		return array_map(
			function ( $entry ) {
				return $entry['row'];
			},
			array_slice( $scored, 0, (int) $limit )
		);
	}

	/**
	 * Render approved rows as a CONTEXT block.
	 */
	public static function context_block( $query ) {
		$rows = self::search( $query, 4 );
		if ( ! $rows ) {
			return '';
		}

		$lines = array();

		foreach ( $rows as $row ) {
			$parts = array( '- ' . ( isset( $row['name'] ) ? $row['name'] : $row['sku'] ) );

			foreach ( array(
				'strength'    => 'Strength',
				'pack'        => 'Pack size',
				'ingredients' => 'Ingredients',
				'benefits'    => 'Approved benefits',
				'description' => 'Approved description',
				'notes'       => 'Background',
				'pairs_with'  => 'Approved pairings (the ONLY pairings you may suggest)',
			) as $field => $label ) {
				if ( ! empty( $row[ $field ] ) ) {
					$parts[] = '  ' . $label . ': ' . $row[ $field ];
				}
			}

			$lines[] = implode( "\n", $parts );
		}

		return "APPROVED PRODUCT INFORMATION (the signed-off wording — prefer this over any page text, "
			. "and do not add to it):\n" . implode( "\n", $lines );
	}

	/**
	 * Where the catalogue is thin or disagrees with the sheet.
	 *
	 * This is what the client sees on the admin screen: the assistant can only
	 * answer from what exists, so the gaps are the backlog.
	 */
	public static function gap_report( $force = false ) {
		// Shaping every product calls wc_get_product once each, so on a shared
		// host a 500-product catalogue makes the Activity screen crawl. The
		// answer changes rarely, so cache it and let a refresh force it.
		if ( ! $force ) {
			$cached = get_transient( self::GAP_CACHE_KEY );
			if ( false !== $cached ) {
				return $cached;
			}
		}

		$report = array(
			'no_image'       => array(),
			'no_description' => array(),
			'uncategorised'  => array(),
			'not_in_sheet'   => array(),
			'not_in_shop'    => array(),
			'price_mismatch' => array(),
		);

		if ( ! WDA_Config::has_woocommerce() ) {
			return $report;
		}

		$products = get_posts(
			array(
				'post_type'              => 'product',
				'post_status'            => 'publish',
				'posts_per_page'         => 500,
				'no_found_rows'          => true,
				'update_post_term_cache' => true,
				'update_post_meta_cache' => true,
			)
		);

		$matched_rows = array();
		$has_sheet    = self::has_sheet();

		foreach ( $products as $post ) {
			$product = WDA_Catalog::shape_product( $post );
			if ( ! $product ) {
				continue;
			}

			$label = $product['name'];

			if ( empty( $product['image'] ) ) {
				$report['no_image'][] = $label;
			}

			if ( '' === trim( (string) $product['short'] ) && '' === trim( (string) $product['description'] ) ) {
				$report['no_description'][] = $label;
			}

			$cats = array_filter(
				(array) $product['categories'],
				function ( $name ) {
					return 'Uncategorized' !== $name && 'Uncategorised' !== $name;
				}
			);

			if ( ! $cats ) {
				$report['uncategorised'][] = $label;
			}

			if ( $has_sheet ) {
				$row = self::row_for_product( $product );

				if ( ! $row ) {
					$report['not_in_sheet'][] = $label;
					continue;
				}

				$matched_rows[] = self::slug( isset( $row['name'] ) ? $row['name'] : $row['sku'] );

				// Compare the sheet price against the live one, digits only, so
				// "R1 400,00" and "1400" are treated as the same figure.
				if ( ! empty( $row['price'] ) ) {
					$sheet_price = preg_replace( '/[^0-9]/', '', $row['price'] );
					$live_price  = preg_replace( '/[^0-9]/', '', $product['price_html'] );

					if ( $sheet_price && $live_price && false === strpos( $live_price, $sheet_price ) ) {
						$report['price_mismatch'][] = sprintf(
							'%s — sheet %s, site %s',
							$label,
							$row['price'],
							$product['price_html']
						);
					}
				}
			}
		}

		if ( $has_sheet ) {
			foreach ( self::rows() as $row ) {
				$key = self::slug( isset( $row['name'] ) ? $row['name'] : $row['sku'] );
				if ( $key && ! in_array( $key, $matched_rows, true ) ) {
					$report['not_in_shop'][] = isset( $row['name'] ) ? $row['name'] : $row['sku'];
				}
			}
		}

		set_transient( self::GAP_CACHE_KEY, $report, self::GAP_CACHE_TTL );

		return $report;
	}

	public static function flush_gap_cache() {
		delete_transient( self::GAP_CACHE_KEY );
	}

	public static function gap_labels() {
		return array(
			'no_image'       => 'Products with no image',
			'no_description' => 'Products with no description',
			'uncategorised'  => 'Products with no category',
			'not_in_sheet'   => 'On the site but not in the approved sheet',
			'not_in_shop'    => 'In the sheet but not on the site',
			'price_mismatch' => 'Price differs between sheet and site',
		);
	}
}
