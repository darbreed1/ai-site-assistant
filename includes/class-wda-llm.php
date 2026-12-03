<?php
/**
 * Provider layer. One interface, two backends, plus a mock backend so the
 * widget can be demonstrated to a client before anyone pays for an API key.
 *
 * The API key never reaches the browser: every call originates here, server
 * side, and the widget only ever talks to this site's own REST routes.
 *
 * @package WDA_Assistant
 */

defined( 'ABSPATH' ) || exit;

class WDA_LLM {

	/**
	 * @param string $message  The visitor's message.
	 * @param array  $history  Prior turns: [ ['role'=>'user'|'assistant','content'=>'...'], ... ]
	 * @param string $context  The CONTEXT block from WDA_Catalog.
	 * @return array|WP_Error  [ 'text' => string, 'usage' => array ]
	 */
	public static function ask( $message, $history, $context ) {
		if ( WDA_Config::get( 'mock_mode' ) ) {
			return self::mock_reply( $message, $context );
		}

		$key = WDA_Config::get( 'api_key' );
		if ( ! $key ) {
			return new WP_Error( 'no_key', 'The assistant is not configured yet.' );
		}

		$system   = self::system_prompt( $context );
		$messages = self::trim_history( $history );
		$messages[] = array( 'role' => 'user', 'content' => $message );

		$provider = WDA_Config::get( 'provider', 'anthropic' );

		return 'openai' === $provider
			? self::call_openai( $system, $messages, $key )
			: self::call_anthropic( $system, $messages, $key );
	}

	/**
	 * Assembles persona, hard rules and context. Order matters: the rules sit
	 * after the persona so a chatty persona cannot soften them, and the
	 * context sits last so the model reads it as the authority on facts.
	 */
	public static function system_prompt( $context ) {
		$business = WDA_Config::get( 'business_name' );
		$name     = WDA_Config::get( 'assistant_name' );
		$persona  = WDA_Config::get( 'persona' );

		$prompt = "You are {$name}, the website assistant for {$business}.\n\n";
		$prompt .= "VOICE: {$persona} Keep answers to two or three short sentences unless the visitor asks for detail. "
			. "Never claim to be a human. If asked, say plainly that you are an automated assistant.\n\n";

		$audience = trim( (string) WDA_Config::get( 'audience_note' ) );
		if ( $audience ) {
			$prompt .= 'WHO YOU SERVE: ' . $audience . " Anyone who falls outside that, hand to a person rather than answering.\n\n";
		}

		$prompt .= WDA_Guardrails::prompt_rules() . "\n";

		if ( WDA_Config::enabled( 'approved_content' ) ) {
			$prompt .= "APPROVED COPY: where the context carries approved product information, that wording is the only "
				. "thing you may say about that product. Do not expand on it, infer from it, or describe a product the "
				. "context marks as having no approved copy — for those, give price, stock and the link only.\n";
		}

		if ( WDA_Config::enabled( 'handover' ) ) {
			$prompt .= "HANDOVER: when you cannot answer, or the visitor wants a person, offer to pass the question to the team "
				. "and ask for a name and a contact number or email.\n";
		}

		if ( WDA_Config::enabled( 'cross_sell' ) ) {
			$prompt .= "COMPANIONS: when a product clearly needs a companion item that appears in the context, mention it once. "
				. "Do not push it twice and do not invent one that is not listed.\n";

			// Working out which two products suit each other is a health
			// judgement wearing a merchandising hat, so the model is not
			// allowed to make it: only the approved pairings may be offered.
			if ( WDA_Config::enabled( 'approved_content' ) ) {
				$prompt .= "PAIRINGS: suggest a product alongside another ONLY where the context lists it under approved "
					. "pairings for that product. Never work out a pairing yourself, never explain a pairing in terms of "
					. "what it does for the body, and never pair anything on a goal the visitor has described.\n";
			}
		}

		if ( WDA_Config::enabled( 'multilingual' ) ) {
			$prompt .= "LANGUAGE: reply in the language the visitor wrote in.\n";
		} else {
			$prompt .= "LANGUAGE: reply in English.\n";
		}

		$prompt .= "\nCONTEXT — this is the only information you have about this business. "
			. "Anything not in it, you do not know:\n\n"
			. ( $context ? $context : '(No matching information was found for this question.)' );

		return apply_filters( 'wda_assistant_system_prompt', $prompt, $context );
	}

	private static function trim_history( $history ) {
		$max  = max( 2, (int) WDA_Config::get( 'history_turns', 8 ) );
		$out  = array();

		if ( ! is_array( $history ) ) {
			return $out;
		}

		foreach ( array_slice( $history, -$max ) as $turn ) {
			if ( empty( $turn['role'] ) || ! isset( $turn['content'] ) ) {
				continue;
			}
			$out[] = array(
				'role'    => 'assistant' === $turn['role'] ? 'assistant' : 'user',
				'content' => mb_substr( (string) $turn['content'], 0, 4000 ),
			);
		}

		// The API requires the first turn to be from the user.
		while ( $out && 'assistant' === $out[0]['role'] ) {
			array_shift( $out );
		}

		return $out;
	}

	/**
	 * The model name is stored once, but it only means anything to one
	 * provider. Switching provider in the settings without also editing the
	 * model would otherwise post a Claude name to OpenAI (or the reverse) and
	 * fail on every message, so a name that plainly belongs to the other
	 * provider is replaced with this one's default. Anything unrecognised is
	 * passed through untouched: fine-tunes, Azure deployments and models newer
	 * than this code are the admin's call, not ours.
	 */
	private static function model_for( $provider ) {
		$defaults = array(
			'anthropic' => 'claude-sonnet-4-5',
			'openai'    => 'gpt-4o-mini',
		);

		$model = trim( (string) WDA_Config::get( 'model', '' ) );

		if ( '' === $model ) {
			return $defaults[ $provider ];
		}

		$looks_anthropic = 0 === stripos( $model, 'claude' );
		$looks_openai    = (bool) preg_match( '/^(gpt-|o[0-9]-|chatgpt-|ft:)/i', $model );

		if ( 'openai' === $provider && $looks_anthropic ) {
			return $defaults['openai'];
		}

		if ( 'anthropic' === $provider && $looks_openai ) {
			return $defaults['anthropic'];
		}

		return $model;
	}

	private static function call_anthropic( $system, $messages, $key ) {
		$response = wp_remote_post(
			'https://api.anthropic.com/v1/messages',
			array(
				'timeout' => 30,
				'headers' => array(
					'content-type'      => 'application/json',
					'x-api-key'         => $key,
					'anthropic-version' => '2023-06-01',
				),
				'body'    => wp_json_encode(
					array(
						'model'      => self::model_for( 'anthropic' ),
						'max_tokens' => (int) WDA_Config::get( 'max_tokens', 600 ),
						'system'     => $system,
						'messages'   => $messages,
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $code ) {
			$detail = isset( $body['error']['message'] ) ? $body['error']['message'] : 'HTTP ' . $code;
			return new WP_Error( 'provider_error', $detail );
		}

		$text = '';
		if ( ! empty( $body['content'] ) && is_array( $body['content'] ) ) {
			foreach ( $body['content'] as $part ) {
				if ( isset( $part['type'], $part['text'] ) && 'text' === $part['type'] ) {
					$text .= $part['text'];
				}
			}
		}

		if ( '' === trim( $text ) ) {
			return new WP_Error( 'empty_reply', 'No answer came back.' );
		}

		return array(
			'text'  => trim( $text ),
			'usage' => isset( $body['usage'] ) ? $body['usage'] : array(),
		);
	}

	private static function call_openai( $system, $messages, $key ) {
		array_unshift( $messages, array( 'role' => 'system', 'content' => $system ) );

		$response = wp_remote_post(
			'https://api.openai.com/v1/chat/completions',
			array(
				'timeout' => 30,
				'headers' => array(
					'content-type'  => 'application/json',
					'authorization' => 'Bearer ' . $key,
				),
				'body'    => wp_json_encode(
					array(
						'model'                 => self::model_for( 'openai' ),
						'max_completion_tokens' => (int) WDA_Config::get( 'max_tokens', 600 ),
						'messages'              => $messages,
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $code ) {
			$detail = isset( $body['error']['message'] ) ? $body['error']['message'] : 'HTTP ' . $code;
			return new WP_Error( 'provider_error', $detail );
		}

		$text = isset( $body['choices'][0]['message']['content'] ) ? $body['choices'][0]['message']['content'] : '';

		if ( '' === trim( $text ) ) {
			return new WP_Error( 'empty_reply', 'No answer came back.' );
		}

		return array(
			'text'  => trim( $text ),
			'usage' => isset( $body['usage'] ) ? $body['usage'] : array(),
		);
	}

	/**
	 * Demo backend. Pattern-matches the question against the context so a
	 * walkthrough feels real without an API key. Never used when mock_mode
	 * is off, and the settings screen warns when it is on.
	 */
	private static function mock_reply( $message, $context ) {
		$lower = strtolower( $message );

		// Search on the meaningful words only. Passing the whole sentence to
		// WordPress search means "Tell me about BPC-157" finds nothing,
		// because it is matching the question as well as the subject.
		$terms    = self::search_terms( $message );
		$products = $terms ? self::find_product( $terms ) : array();

		// A question that NAMES a product is about that product, whatever
		// else it shares with the FAQ. "How much is BPC-157?" was answered
		// with the delivery rates: the FAQ ran first, and "much" was rare
		// enough across a dozen entries to carry "How much is delivery?" over
		// the threshold on its own. No FAQ entry mentions BPC-157, so the one
		// word that actually identified the question counted for nothing.
		if ( $products && self::question_names_product( $message, $products[0] ) ) {
			return self::product_reply( $products[0] );
		}

		// The client's own FAQ comes first. A demo that answers in the
		// client's words is the point of demo mode; falling straight to
		// generic copy makes their own content look absent.
		$faq = WDA_Config::get( 'faq', array() );
		if ( WDA_Config::enabled( 'faq' ) && is_array( $faq ) && $faq ) {
			$asked = self::stems( $message );

			// Count how many entries each word appears in. Plain overlap
			// counted every shared word the same, so "Do you deliver on
			// Fridays?" scored a single point for "friday" -- the one word
			// that identifies the answer -- and fell below the threshold,
			// while an unrelated entry scored the same for "delivery".
			$docs = array();
			$df   = array();

			foreach ( $faq as $entry ) {
				if ( empty( $entry['q'] ) || empty( $entry['a'] ) ) {
					continue;
				}

				$doc = array(
					'q'      => self::stems( $entry['q'] ),
					'a'      => self::stems( $entry['a'] ),
					'answer' => $entry['a'],
				);
				$docs[] = $doc;

				foreach ( array_unique( array_merge( $doc['q'], $doc['a'] ) ) as $word ) {
					$df[ $word ] = isset( $df[ $word ] ) ? $df[ $word ] + 1 : 1;
				}
			}

			$total = max( 1, count( $docs ) );
			$best  = null;
			$score = 0.0;

			foreach ( $docs as $doc ) {
				$sum = 0.0;

				foreach ( $asked as $word ) {
					if ( ! isset( $df[ $word ] ) ) {
						continue;
					}

					$weight = log( 1 + $total / $df[ $word ] );

					// A word in the question states what the entry is about.
					// The same word in an answer is much weaker evidence, and
					// at equal weight two glancing mentions beat one entry
					// genuinely on the subject: "my parcel came damaged" went
					// to the Friday dispatch policy, whose answer happens to
					// say "parcels" and "damaged" in passing, over the entry
					// whose question is about a damaged parcel. Half weight
					// keeps answers useful for recall without letting them
					// outvote the question.
					if ( in_array( $word, $doc['q'], true ) ) {
						$sum += $weight * 2;
					} elseif ( in_array( $word, $doc['a'], true ) ) {
						$sum += $weight * 0.5;
					}
				}

				if ( $sum > $score ) {
					$score = $sum;
					$best  = $doc['answer'];
				}
			}

			// One word unique to a single entry clears this on its own; one
			// word common to most of them does not.
			if ( $best && $score >= 2.0 ) {
				return array( 'text' => $best, 'usage' => array( 'mock' => true, 'source' => 'faq' ) );
			}
		}

		// A real product on the site, quoted from its own page. This is what
		// makes a demo convincing: the client recognises their own words.
		// Reached when the search matched something without the question
		// naming it outright, so it sits below the FAQ rather than above it.
		if ( $products ) {
			return self::product_reply( $products[0] );
		}

		// A category the shop already groups things under. "Anything for
		// energy" is not a product name and will not match a page, but it is
		// exactly a category name, and there are fourteen of them.
		$category = self::describes_a_complaint( $message ) ? null : self::mock_category_match( $message );
		if ( $category ) {
			return array(
				'text'  => sprintf(
					'We group those under %s. There %s %d %s in it: %s',
					self::plain( $category['name'] ),
					1 === (int) $category['count'] ? 'is' : 'are',
					(int) $category['count'],
					1 === (int) $category['count'] ? 'product' : 'products',
					$category['url']
				),
				'usage' => array( 'mock' => true, 'source' => 'category' ),
			);
		}

		// A published page: the returns policy, delivery, about, anything.
		$page = $terms ? self::mock_page_match( $terms ) : null;
		if ( $page ) {
			return array(
				'text'  => $page['excerpt'] . "\n\nThat is from our " . $page['title'] . ' page: ' . $page['url'],
				'usage' => array( 'mock' => true, 'source' => 'page' ),
			);
		}

		// Browsing rather than asking about something specific. This is a last
		// resort before the generic reply: an earlier, looser trigger caught
		// any question beginning "what" and answered returns questions with a
		// category list.
		$cats = WDA_Catalog::category_summary();
		if ( $cats && preg_match( '/\b(sell|stock|browse|range|products|offer|carry|catalogue|catalog)\b/i', $message ) ) {
			$names = array_map(
				function ( $cat ) {
					return self::plain( $cat['name'] );
				},
				array_slice( $cats, 0, 5 )
			);

			return array(
				'text'  => 'The shop is grouped into ' . count( $cats ) . ' areas, including ' .
					implode( ', ', $names ) .
					'. Which of those is closest to what you are after?',
				'usage' => array( 'mock' => true, 'source' => 'categories' ),
			);
		}

		if ( preg_match( '/\b(human|person|someone|speak|talk|call|contact)\b/i', $message ) ) {
			return array(
				'text'  => 'Of course — I can pass this to the team. What name and contact number should I give them?',
				'usage' => array( 'mock' => true, 'source' => 'handover' ),
			);
		}

		if ( WDA_Config::enabled( 'business_hours' ) && preg_match( '/\b(hours|open|closed|when are you)\b/i', $message ) ) {
			return array(
				'text'  => 'The team is available ' . WDA_Config::get( 'hours' ) . '. Outside that I can still take a message.',
				'usage' => array( 'mock' => true, 'source' => 'hours' ),
			);
		}

		return array(
			'text'  => 'I can help you find a product, answer questions about ordering and delivery, or pass you to the team. Which would be most useful?',
			'usage' => array( 'mock' => true, 'source' => 'fallback' ),
		);
	}

	/**
	 * Decode entities and collapse whitespace.
	 *
	 * Category and product names come out of the database HTML-encoded, so
	 * "SKIN, HAIR &amp; BEAUTY" reaches the chat window with the entity still
	 * in it unless it is decoded here.
	 */
	private static function plain( $text ) {
		return trim( preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' ) ) );
	}

	/**
	 * Reduce a question to the words worth searching for.
	 *
	 * Returns an empty string when nothing meaningful is left, which tells
	 * the caller not to search at all rather than to search for noise.
	 */
	private static function search_terms( $message ) {
		$stop = array(
			'what', 'whats', 'which', 'who', 'where', 'when', 'why', 'how', 'can', 'could', 'would', 'should',
			'does', 'did', 'do', 'is', 'are', 'was', 'were', 'the', 'a', 'an', 'and', 'or', 'but', 'for', 'with',
			'about', 'from', 'into', 'your', 'you', 'yours', 'my', 'me', 'i', 'we', 'our', 'us', 'it', 'its',
			'this', 'that', 'these', 'those', 'tell', 'show', 'give', 'know', 'want', 'need', 'looking', 'look',
			'please', 'help', 'any', 'some', 'have', 'has', 'got', 'get', 'there', 'their', 'more', 'info',
			'information', 'hi', 'hello', 'thanks', 'thank', 'of', 'on', 'in', 'to', 'at', 'by', 'be',
			// "How much is BPC-157?" reduced to "much BPC-157", and WordPress
			// search requires every term to appear, so the one question a shop
			// is asked more than any other matched no product at all.
			'much', 'many', 'lot', 'cheap', 'expensive',
		);

		$words = preg_split( '/[^A-Za-z0-9\-]+/', (string) $message, -1, PREG_SPLIT_NO_EMPTY );
		$keep  = array();

		foreach ( $words as $word ) {
			if ( in_array( strtolower( $word ), $stop, true ) ) {
				continue;
			}
			if ( strlen( $word ) < 3 && ! preg_match( '/\d/', $word ) ) {
				continue;
			}
			$keep[] = $word;
		}

		return implode( ' ', array_slice( $keep, 0, 6 ) );
	}

	/**
	 * Find a published page or post that answers the question, and pull the
	 * most relevant passage out of it.
	 *
	 * Demo mode has no model to summarise with, so it quotes the site
	 * directly. Searching pages regardless of the site_search flag is
	 * deliberate: without it a demo cannot answer a returns question at all,
	 * and the policy pages are exactly what a client wants to see it handle.
	 */
	/**
	 * The words in a phrase that carry meaning, cut to four letters so that
	 * "ship" and "shipping", or "friday" and "fridays", land together.
	 *
	 * Four rather than five because truncating "shipping" to five leaves
	 * "shipp", which then fails to match a policy that says "ship". The
	 * occasional collision at four letters costs little once rare words are
	 * weighted above common ones.
	 */
	private static function stems( $text ) {
		$stop = array(
			'the', 'and', 'you', 'your', 'our', 'for', 'are', 'can', 'any', 'some', 'what', 'whats',
			'whic', 'who', 'whom', 'does', 'did', 'how', 'with', 'from', 'that', 'this', 'they',
			'them', 'ther', 'here', 'have', 'has', 'had', 'will', 'woul', 'shou', 'abou', 'into',
			'just', 'like', 'want', 'need', 'get', 'got', 'tell', 'show', 'give', 'plea', 'than',
			'hell', 'but', 'not', 'use', 'when', 'why', 'was', 'were', 'been', 'bein', 'its', 'also',
			// Function words have to go in here, not just be left to IDF.
			// Rarity and meaning are not the same thing: "out" appeared in
			// exactly one answer ("check out as a guest"), so IDF handed it
			// the highest weight of any word in the set, and "do you send
			// orders out on a Friday?" was answered with the guest-checkout
			// policy on the strength of it.
			'out', 'off', 'onto', 'upon', 'down', 'away', 'back', 'only', 'even',
			'such', 'very', 'more', 'most', 'both', 'each',
			'else', 'ever', 'once', 'over', 'same', 'soon', 'sure', 'well',
			// "much" and "many" stay OUT of this list, though they are in the
			// product-search one. Here they carry the question: "how much is
			// delivery" and "where do you deliver" reduce to the same single
			// stem without them, and the price question starts answering with
			// the delivery area. Two stop lists, two jobs.
		);

		$out = array();

		foreach ( preg_split( '/[^a-z0-9]+/', strtolower( (string) $text ) ) as $word ) {
			if ( strlen( $word ) < 3 ) {
				continue;
			}

			$stem = substr( $word, 0, 4 );

			if ( in_array( $stem, $stop, true ) || in_array( $word, $stop, true ) ) {
				continue;
			}

			$out[] = $stem;
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * Is the visitor describing a complaint of their own, rather than asking
	 * what the shop sells?
	 *
	 * "Do you have anything for energy?" asks about the range. "I struggle to
	 * sleep" is somebody describing a symptom, and answering that with a
	 * category reads as a suggestion for the symptom. The rule pack forbids
	 * recommending on a goal the visitor has described, and a category is
	 * still a recommendation when it is offered as the answer to a complaint.
	 */
	/**
	 * Search the catalogue, giving up filler words before giving up.
	 *
	 * WordPress search requires EVERY term to appear, so a single stray word
	 * sinks the whole query: "how much is BPC-157" became "much BPC-157" and
	 * matched nothing, because no product mentions "much". Stop words cover
	 * the ones we can name, and this covers the rest.
	 *
	 * Filler sits at either end depending on the question -- "how much is
	 * BPC-157" puts it first, "is Survodutide in stock" puts it last -- so
	 * trimming from one end is not enough. Try the whole phrase, then fall
	 * back to single words, most distinctive first. Length is a crude proxy
	 * for that, with a nudge for the digits and hyphens that product codes
	 * carry and ordinary words do not.
	 */
	private static function find_product( $terms ) {
		$words = array_values( array_filter( explode( ' ', $terms ) ) );

		if ( ! $words ) {
			return array();
		}

		$hits = WDA_Catalog::search_products( implode( ' ', $words ), 1 );
		if ( $hits ) {
			return $hits;
		}

		usort(
			$words,
			function ( $a, $b ) {
				$rank = function ( $w ) {
					return strlen( $w ) + ( preg_match( '/[\d\-]/', $w ) ? 4 : 0 );
				};
				return $rank( $b ) - $rank( $a );
			}
		);

		foreach ( $words as $word ) {
			$hits = WDA_Catalog::search_products( $word, 1 );
			if ( $hits ) {
				return $hits;
			}
		}

		return array();
	}

	/**
	 * Does the question actually name this product?
	 *
	 * WordPress search is loose enough to return something for almost any
	 * term, so a hit on its own does not mean the visitor asked about that
	 * product. Requiring a word from the product's own name to appear in the
	 * question is what separates "how much is BPC-157" from "how much is
	 * delivery", which must still reach the FAQ.
	 *
	 * Short tokens are kept here, unlike elsewhere: a shop whose catalogue
	 * runs to P21, VIP, MGF and SM1 cannot afford a three-letter minimum.
	 */
	private static function question_names_product( $message, $product ) {
		if ( empty( $product['name'] ) ) {
			return false;
		}

		$asked = array_flip( self::stems( $message ) );
		if ( ! $asked ) {
			return false;
		}

		foreach ( self::stems( $product['name'] ) as $word ) {
			// A bare strength is not a name: "10mg" appears in most of this
			// catalogue, so matching on it would make every question about
			// whichever product the search happened to rank first.
			if ( preg_match( '/^\d+(mg|ml|mcg|iu|tabs)?$/', $word ) ) {
				continue;
			}

			if ( isset( $asked[ $word ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The demo reply for one product.
	 */
	private static function product_reply( $p ) {
		$copy  = self::plain( trim( (string) ( $p['short'] ? $p['short'] : $p['description'] ) ) );
		$lines = array();

		if ( $copy ) {
			$lines[] = $copy;
		}

		$lines[] = sprintf(
			'%s is %s and listed at %s.',
			self::plain( $p['name'] ),
			$p['in_stock'] ? 'in stock' : 'currently out of stock',
			self::plain( $p['price_html'] )
		);

		// Facts the owner has signed off, where the sheet carries them. These
		// are the questions a shop gets asked most and the ones a page of
		// marketing copy answers worst.
		foreach ( array( 'strength' => 'Strength', 'pack' => 'Pack size' ) as $field => $label ) {
			if ( ! empty( $p[ $field ] ) ) {
				$lines[] = $label . ': ' . self::plain( $p[ $field ] );
			}
		}

		$lines[] = $p['url'];

		if ( ! $copy ) {
			$lines[] = 'I do not have approved wording for that one, so I can only give you the listing.';
		}

		return array(
			'text'  => implode( "\n\n", $lines ),
			'usage' => array( 'mock' => true, 'source' => 'product' ),
		);
	}

	private static function describes_a_complaint( $message ) {
		return (bool) preg_match(
			// The stems below carry \w* deliberately. Written as bare \b
			// anchored words they matched "suffer" but not "suffering", and
			// "struggl" matched nothing at all, because no English word ends
			// there — so "I struggle to sleep" was read as browsing the range
			// and answered with a category link.
			'/\b(i|im|ive|my)\b[^.?!]{0,60}\b(struggl\w*|suffer\w*|cannot|cant|trouble\w*|problem\w*|issue\w*|pain\w*|sore|tired|exhaust\w*|anxious|anxiety|depress\w*|insomnia|injur\w*|lose weight|losing weight|low energy|no energy)\b/i',
			str_replace( "'", '', (string) $message )
		);
	}

	/**
	 * The product category a question is really about.
	 *
	 * Sits between the product and page fallbacks: somebody asking for
	 * "anything for energy" names no product and matches no page, but the
	 * shop already groups its range under exactly that word.
	 */
	private static function mock_category_match( $message ) {
		$cats  = WDA_Catalog::category_summary();
		$asked = self::stems( $message );

		if ( ! $cats || ! $asked ) {
			return null;
		}

		$df = array();
		foreach ( $cats as $cat ) {
			foreach ( self::stems( $cat['name'] ) as $word ) {
				$df[ $word ] = isset( $df[ $word ] ) ? $df[ $word ] + 1 : 1;
			}
		}

		$total = max( 1, count( $cats ) );
		$best  = null;
		$score = 0.0;

		foreach ( $cats as $cat ) {
			$sum = 0.0;

			foreach ( array_intersect( $asked, self::stems( $cat['name'] ) ) as $word ) {
				$sum += log( 1 + $total / max( 1, $df[ $word ] ) );
			}

			if ( $sum > $score ) {
				$score = $sum;
				$best  = $cat;
			}
		}

		// "Wellness" is in most of these names and means nothing on its own.
		return ( $best && $score >= 1.6 ) ? $best : null;
	}

	/**
	 * Pages that exist to do a job rather than to say anything.
	 *
	 * Cart, checkout and my-account are built from blocks or shortcodes, so
	 * what is left after flattening them is button labels and empty-state
	 * text. Quoting that at a visitor is never an answer.
	 */
	private static function excluded_pages() {
		$ids = array();

		if ( function_exists( 'wc_get_page_id' ) ) {
			foreach ( array( 'cart', 'checkout', 'myaccount' ) as $page ) {
				$id = (int) wc_get_page_id( $page );
				if ( $id > 0 ) {
					$ids[] = $id;
				}
			}
		}

		// A published FAQ page holds the same answers as the FAQ above, which
		// is consulted first and keeps each question with its own answer.
		// Quoting the page instead returns whatever paragraph happens to
		// overlap, which reads as one question glued to another's answer.
		if ( WDA_Config::enabled( 'faq' ) && WDA_Config::get( 'faq', array() ) ) {
			foreach ( array( 'faq', 'faqs' ) as $slug ) {
				$page = get_page_by_path( $slug );
				if ( $page ) {
					$ids[] = (int) $page->ID;
				}
			}
		}

		/**
		 * Filter the pages the assistant will not quote from.
		 */
		return apply_filters( 'wda_assistant_excluded_pages', $ids );
	}

	private static function mock_page_match( $message ) {
		// WordPress search requires every term to appear, so handing it a whole
		// question almost never matches a page. Narrow to the words that carry
		// meaning, then drop them from the end until something comes back:
		// "delivery options shipping" then "delivery options" then "delivery".
		$words = array_filter( explode( ' ', self::search_terms( $message ) ) );
		$posts = array();

		while ( $words && ! $posts ) {
			$posts = get_posts(
				array(
					'post_type'      => array( 'page', 'post' ),
					'post_status'    => 'publish',
					// A password-protected page is published, so it would
					// otherwise be quoted to anyone who never entered the
					// password.
					'has_password'   => false,
					'post__not_in'   => self::excluded_pages(),
					'posts_per_page' => 1,
					's'              => implode( ' ', $words ),
				)
			);
			array_pop( $words );
		}

		if ( ! $posts ) {
			return null;
		}

		$post = $posts[0];
		$text = self::plain( strip_shortcodes( $post->post_content ) );

		if ( '' === $text ) {
			return null;
		}

		// Quote the paragraph that best matches the question rather than the
		// opening of the page, which is usually a heading or a preamble.
		$asked = array_filter(
			preg_split( '/[^a-z0-9]+/', strtolower( $message ) ),
			function ( $word ) {
				return strlen( $word ) > 3;
			}
		);

		$best  = '';
		$score = -1;

		foreach ( preg_split( '/(?<=[.!?])\s+/', $text ) as $chunk ) {
			$chunk = trim( $chunk );
			if ( strlen( $chunk ) < 40 ) {
				continue;
			}
			$hits = 0;
			$low  = strtolower( $chunk );
			foreach ( $asked as $word ) {
				if ( false !== strpos( $low, $word ) ) {
					$hits++;
				}
			}
			if ( $hits > $score ) {
				$score = $hits;
				$best  = $chunk;
			}
		}

		if ( '' === $best || $score < 1 ) {
			return null;
		}

		return array(
			'title'   => get_the_title( $post ),
			'url'     => get_permalink( $post ),
			'excerpt' => wp_trim_words( $best, 55 ),
		);
	}
}
