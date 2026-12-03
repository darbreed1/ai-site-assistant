<?php
/**
 * Catalogue context: what the model is allowed to know about the shop.
 *
 * Nothing here invents anything. Every figure handed to the model comes from
 * WooCommerce or the WordPress content tables, which is what keeps the
 * "only state facts from the context" instruction enforceable.
 *
 * @package WDA_Assistant
 */

defined( 'ABSPATH' ) || exit;

class WDA_Catalog {

	const CACHE_KEY = 'wda_assistant_catalog_summary';
	const CACHE_TTL = 6 * HOUR_IN_SECONDS;

	/**
	 * A compact map of categories, cached. Used for the product finder so the
	 * model can route a goal to a real category instead of guessing one.
	 */
	public static function category_summary() {
		if ( ! WDA_Config::has_woocommerce() ) {
			return array();
		}

		$cached = get_transient( self::CACHE_KEY );
		if ( false !== $cached ) {
			return $cached;
		}

		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => true,
			)
		);

		$summary = array();
		if ( ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) {
				if ( 'uncategorized' === $term->slug ) {
					continue;
				}
				$summary[] = array(
					// Term names come out of the database HTML-encoded, and the
					// widget writes every label with textContent, as it should.
					// So "SKIN, HAIR &amp; BEAUTY WELLNESS" reached the visitor
					// with the entity showing. Decode here rather than loosen
					// the widget: the escaping is the one thing protecting
					// anything the catalogue puts on screen.
					'name'        => self::text( $term->name ),
					'slug'        => $term->slug,
					'count'       => (int) $term->count,
					'url'         => get_term_link( $term ),
					'description' => self::text( $term->description ),
				);
			}
		}

		set_transient( self::CACHE_KEY, $summary, self::CACHE_TTL );

		return $summary;
	}

	/**
	 * Search products and return structured rows the widget can render as cards.
	 */
	public static function search_products( $query, $limit = 4 ) {
		if ( ! WDA_Config::has_woocommerce() ) {
			return array();
		}

		$args = array(
			'post_type'      => 'product',
			'post_status'    => 'publish',
			'posts_per_page' => (int) $limit,
			's'              => $query,
			'orderby'        => 'relevance',
		);

		$found = get_posts( $args );

		// Fall back to a category match when a free-text search returns nothing.
		if ( empty( $found ) ) {
			$term = get_terms(
				array(
					'taxonomy'   => 'product_cat',
					'name__like' => $query,
					'hide_empty' => true,
					'number'     => 1,
				)
			);

			if ( ! is_wp_error( $term ) && ! empty( $term ) ) {
				$found = get_posts(
					array(
						'post_type'      => 'product',
						'post_status'    => 'publish',
						'posts_per_page' => (int) $limit,
						'tax_query'      => array(
							array(
								'taxonomy' => 'product_cat',
								'field'    => 'term_id',
								'terms'    => $term[0]->term_id,
							),
						),
					)
				);
			}
		}

		return array_values( array_filter( array_map( array( __CLASS__, 'shape_product' ), $found ) ) );
	}

	public static function get_product( $product_id ) {
		$post = get_post( (int) $product_id );
		if ( ! $post || 'product' !== $post->post_type ) {
			return null;
		}
		return self::shape_product( $post );
	}

	/**
	 * One product as the widget and the model both see it.
	 */
	/**
	 * WooCommerce markup flattened to something safe to put in a chat bubble:
	 * tags removed, entities decoded, whitespace collapsed.
	 *
	 * Stripping tags alone was not enough. WooCommerce encodes the currency
	 * symbol as &#82; and the range dash as &ndash;, and both reached the
	 * product card literally.
	 */
	private static function text( $html, $words = 0 ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = trim( preg_replace( '/\s+/u', ' ', $text ) );

		return $words ? wp_trim_words( $text, $words ) : $text;
	}

	/**
	 * The price as plain text.
	 *
	 * On a variable product get_price_html() also contains a screen-reader
	 * span repeating the range in words, so flattening the markup produced
	 * "R1 000,00 - R1 400,00Price range: R1 000,00 through R1 400,00".
	 * The span is for assistive technology reading the product page; the
	 * card states the range once already.
	 */
	private static function price_text( $product ) {
		$html = preg_replace(
			'#<span[^>]*class="[^"]*screen-reader-text[^"]*"[^>]*>.*?</span>#is',
			'',
			(string) $product->get_price_html()
		);

		return self::text( $html );
	}

	/**
	 * A product's thumbnail, falling back to the shop's own placeholder.
	 *
	 * Not every catalogue has photography yet. WooCommerce already answers
	 * this for the shop pages, and a shop that has set a branded "image
	 * coming soon" picture expects to see it in the assistant too, so the
	 * card matches the rest of the site rather than showing an empty square.
	 */
	private static function image_for( $product ) {
		$image_id = $product->get_image_id();

		if ( ! $image_id ) {
			// Resolve the placeholder to an attachment so it can be asked for
			// at thumbnail size. wc_placeholder_img_src() hands back the
			// full-size file whatever size you ask it for, which here meant
			// 116KB of 1536px artwork behind a 54px square, on every card.
			// WooCommerce stores an attachment id on some shops and the image
			// URL on others, so accept either.
			$placeholder = get_option( 'woocommerce_placeholder_image', 0 );

			$image_id = is_numeric( $placeholder )
				? (int) $placeholder
				: attachment_url_to_postid( (string) $placeholder );
		}

		if ( $image_id ) {
			$url = wp_get_attachment_image_url( $image_id, 'woocommerce_thumbnail' );
			if ( $url ) {
				return $url;
			}
		}

		return function_exists( 'wc_placeholder_img_src' )
			? wc_placeholder_img_src( 'woocommerce_thumbnail' )
			: '';
	}

	public static function shape_product( $post ) {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return null;
		}

		$product = wc_get_product( $post );
		if ( ! $product || ! $product->is_visible() ) {
			return null;
		}

		$shaped = array(
			'id'          => $product->get_id(),
			'name'        => $product->get_name(),
			'url'         => get_permalink( $product->get_id() ),
			'price_html'  => self::price_text( $product ),
			'in_stock'    => $product->is_in_stock(),
			'sku'         => $product->get_sku(),
			'type'        => $product->get_type(),
			'image'       => self::image_for( $product ),
			'categories'  => wp_get_post_terms( $product->get_id(), 'product_cat', array( 'fields' => 'names' ) ),
			'short'       => self::text( $product->get_short_description(), 45 ),
			'description' => self::text( $product->get_description(), 120 ),
			'purchasable' => $product->is_purchasable() && 'simple' === $product->get_type(),
		);

		// Approved copy overlays the page content where a sheet is in use.
		if ( WDA_Config::enabled( 'approved_content' ) ) {
			$shaped = WDA_Knowledge::enrich( $shaped );
		}

		return $shaped;
	}

	/**
	 * Two or three products side by side, on whichever attributes the
	 * approved sheet actually carries for them.
	 */
	public static function compare( $product_ids ) {
		if ( ! WDA_Config::enabled( 'compare' ) ) {
			return array();
		}

		$products = array();
		foreach ( array_slice( (array) $product_ids, 0, 3 ) as $id ) {
			$product = self::get_product( $id );
			if ( $product ) {
				$products[] = $product;
			}
		}

		if ( count( $products ) < 2 ) {
			return array();
		}

		$candidates = array(
			'price_html'  => 'Price',
			'strength'    => 'Strength',
			'pack'        => 'Pack size',
			'ingredients' => 'Ingredients',
			'stock'       => 'Availability',
		);

		$attributes = array();

		foreach ( $candidates as $field => $label ) {
			$values  = array();
			$present = false;

			foreach ( $products as $product ) {
				if ( 'stock' === $field ) {
					$value = $product['in_stock'] ? 'In stock' : 'Out of stock';
				} else {
					$value = isset( $product[ $field ] ) ? (string) $product[ $field ] : '';
				}

				if ( '' !== $value ) {
					$present = true;
				}

				$values[] = '' === $value ? '—' : $value;
			}

			// A row nobody has a value for is noise, not a comparison.
			if ( $present ) {
				$attributes[] = array( 'label' => $label, 'values' => $values );
			}
		}

		return array(
			'names'      => wp_list_pluck( $products, 'name' ),
			'urls'       => wp_list_pluck( $products, 'url' ),
			'attributes' => $attributes,
		);
	}

	/**
	 * Companion products for cross-sell. Prefers what the client has configured
	 * in WooCommerce; falls back to the accessories category if one exists.
	 */
	public static function companions( $product_id, $limit = 3 ) {
		if ( ! WDA_Config::enabled( 'cross_sell' ) || ! function_exists( 'wc_get_product' ) ) {
			return array();
		}

		$product = wc_get_product( (int) $product_id );
		if ( ! $product ) {
			return array();
		}

		$ids = array_merge( $product->get_cross_sell_ids(), $product->get_upsell_ids() );

		if ( empty( $ids ) ) {
			$accessory_terms = get_terms(
				array(
					'taxonomy'   => 'product_cat',
					'hide_empty' => true,
					'search'     => 'accessor',
					'number'     => 1,
				)
			);

			if ( ! is_wp_error( $accessory_terms ) && ! empty( $accessory_terms ) ) {
				$ids = get_posts(
					array(
						'post_type'      => 'product',
						'post_status'    => 'publish',
						'posts_per_page' => (int) $limit,
						'fields'         => 'ids',
						'post__not_in'   => array( (int) $product_id ),
						'tax_query'      => array(
							array(
								'taxonomy' => 'product_cat',
								'field'    => 'term_id',
								'terms'    => $accessory_terms[0]->term_id,
							),
						),
					)
				);
			}
		}

		$ids   = array_slice( array_unique( array_map( 'intval', $ids ) ), 0, (int) $limit );
		$cards = array();

		foreach ( $ids as $id ) {
			$card = self::get_product( $id );
			if ( $card ) {
				$cards[] = $card;
			}
		}

		return $cards;
	}

	/**
	 * Pages and posts, for sites that are not shops.
	 */
	public static function search_content( $query, $limit = 3 ) {
		if ( ! WDA_Config::enabled( 'site_search' ) ) {
			return array();
		}

		$posts = get_posts(
			array(
				'post_type'      => array( 'page', 'post' ),
				'post_status'    => 'publish',
				'posts_per_page' => (int) $limit,
				's'              => $query,
			)
		);

		$rows = array();
		foreach ( $posts as $post ) {
			$rows[] = array(
				'title'   => get_the_title( $post ),
				'url'     => get_permalink( $post ),
				'excerpt' => self::text( $post->post_content, 90 ),
			);
		}

		return $rows;
	}

	/**
	 * Build the CONTEXT block for the system prompt. This is the only shop
	 * knowledge the model gets, so anything absent here it must decline.
	 */
	public static function build_context( $message, $page_context = array() ) {
		$blocks = array();

		if ( WDA_Config::enabled( 'product_finder' ) ) {
			$cats = self::category_summary();
			if ( $cats ) {
				$lines = array();
				foreach ( $cats as $cat ) {
					$line = '- ' . $cat['name'] . ' (' . $cat['count'] . ' products): ' . $cat['url'];
					if ( $cat['description'] ) {
						$line .= ' — ' . wp_trim_words( $cat['description'], 20 );
					}
					$lines[] = $line;
				}
				$blocks[] = "CATEGORIES ON THIS SITE:\n" . implode( "\n", $lines );
			}
		}

		if ( WDA_Config::enabled( 'product_qa' ) ) {
			$matches = self::search_products( $message, 4 );
			if ( $matches ) {
				$lines = array();
				foreach ( $matches as $p ) {
					$line = sprintf(
						"- %s | %s | %s | %s\n  %s",
						$p['name'],
						$p['price_html'],
						$p['in_stock'] ? 'in stock' : 'out of stock',
						$p['url'],
						$p['short'] ? $p['short'] : $p['description']
					);

					foreach ( array( 'strength' => 'Strength', 'pack' => 'Pack size', 'ingredients' => 'Ingredients' ) as $field => $label ) {
						if ( ! empty( $p[ $field ] ) ) {
							$line .= "\n  " . $label . ': ' . $p[ $field ];
						}
					}

					// Say so when a listing has no signed-off copy behind it,
					// so the model declines instead of filling the gap.
					if ( WDA_Config::enabled( 'approved_content' ) && empty( $p['approved'] ) ) {
						$line .= "\n  (No approved copy for this product — give the price, stock and link only.)";
					}

					$lines[] = $line;
				}
				$blocks[] = "PRODUCTS MATCHING THIS QUESTION:\n" . implode( "\n", $lines );
			}
		}

		if ( WDA_Config::enabled( 'approved_content' ) ) {
			$approved = WDA_Knowledge::context_block( $message );
			if ( $approved ) {
				$blocks[] = $approved;
			}
		}

		if ( WDA_Config::enabled( 'site_search' ) ) {
			$pages = self::search_content( $message, 3 );
			if ( $pages ) {
				$lines = array();
				foreach ( $pages as $row ) {
					$lines[] = '- ' . $row['title'] . ' (' . $row['url'] . "): " . $row['excerpt'];
				}
				$blocks[] = "RELEVANT PAGES:\n" . implode( "\n", $lines );
			}
		}

		if ( WDA_Config::enabled( 'faq' ) ) {
			$faq = WDA_Config::get( 'faq', array() );
			if ( is_array( $faq ) && $faq ) {
				$lines = array();
				foreach ( $faq as $entry ) {
					if ( empty( $entry['q'] ) || empty( $entry['a'] ) ) {
						continue;
					}
					$lines[] = 'Q: ' . $entry['q'] . "\nA: " . $entry['a'];
				}
				if ( $lines ) {
					$blocks[] = "PUBLISHED ANSWERS:\n" . implode( "\n\n", $lines );
				}
			}
		}

		if ( WDA_Config::enabled( 'business_hours' ) ) {
			$blocks[] = 'TRADING HOURS: ' . WDA_Config::get( 'hours' ) . ' (' . WDA_Config::get( 'timezone_note' ) . ')';
		}

		if ( ! empty( $page_context['url'] ) ) {
			$where = 'VISITOR IS ON: ' . esc_url_raw( $page_context['url'] );
			if ( ! empty( $page_context['product_id'] ) ) {
				$current = self::get_product( $page_context['product_id'] );
				if ( $current ) {
					$where .= "\nThat page is the product: " . $current['name'] . ' (' . $current['price_html'] . ')';
				}
			}
			$blocks[] = $where;
		}

		return implode( "\n\n", $blocks );
	}

	public static function flush_cache() {
		delete_transient( self::CACHE_KEY );
	}
}
