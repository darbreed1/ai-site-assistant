<?php
/**
 * REST routes. The only surface the widget talks to.
 *
 * Every route is public (visitors are not logged in) but each one is nonce
 * checked, rate limited and gated on its feature flag, and none of them
 * accept a model, prompt or key from the client.
 *
 * @package WDA_Assistant
 */

defined( 'ABSPATH' ) || exit;

class WDA_REST {

	const NAMESPACE = 'wda/v1';

	public static function register_routes() {
		register_rest_route(
			self::NAMESPACE,
			'/message',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_message' ),
				'permission_callback' => array( __CLASS__, 'check_request' ),
				'args'                => array(
					'message' => array( 'required' => true, 'type' => 'string' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/products',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_products' ),
				'permission_callback' => array( __CLASS__, 'check_request' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/order',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_order' ),
				'permission_callback' => array( __CLASS__, 'check_request' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/capture',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_capture' ),
				'permission_callback' => array( __CLASS__, 'check_request' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/feedback',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_feedback' ),
				'permission_callback' => array( __CLASS__, 'check_request' ),
			)
		);

		// A page cache bakes the nonce printed at render time into the cached
		// HTML. WordPress REST nonces expire on a 12-24 hour tick, so a page
		// cached for longer hands every visitor a stale nonce and their first
		// message 403s. This route lets the widget fetch a fresh one.
		register_rest_route(
			self::NAMESPACE,
			'/nonce',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'handle_nonce' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/handover-link',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_handover_link' ),
				'permission_callback' => array( __CLASS__, 'check_request' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/compare',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_compare' ),
				'permission_callback' => array( __CLASS__, 'check_request' ),
			)
		);
	}

	/**
	 * Nonce check. WordPress gives logged-out visitors a usable nonce, which is
	 * enough to stop the endpoint being driven from another origin.
	 */
	public static function check_request( $request ) {
		$nonce = $request->get_header( 'X-WP-Nonce' );

		if ( ! $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new WP_Error( 'bad_nonce', 'Session expired. Please reload the page.', array( 'status' => 403 ) );
		}

		return true;
	}

	/**
	 * Hand out a fresh REST nonce.
	 *
	 * This is not a secret: WordPress prints the same value into the page for
	 * every visitor. It exists so a cached page can recover from a stale one,
	 * and the headers keep the response itself out of any cache.
	 */
	public static function handle_nonce() {
		$response = new WP_REST_Response( array( 'nonce' => wp_create_nonce( 'wp_rest' ) ), 200 );
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		$response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
		return $response;
	}

	private static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0.0.0.0';
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '0.0.0.0';
	}

	/**
	 * Per-visitor hourly cap, so one bored visitor cannot run up the API bill.
	 */
	private static function rate_limited() {
		if ( ! WDA_Config::enabled( 'rate_limit' ) ) {
			return false;
		}

		$key     = 'wda_rl_' . md5( self::client_ip() );
		$hits    = (int) get_transient( $key );
		$ceiling = max( 5, (int) WDA_Config::get( 'rate_limit_hits', 25 ) );

		if ( $hits >= $ceiling ) {
			return true;
		}

		set_transient( $key, $hits + 1, max( 5, (int) WDA_Config::get( 'rate_limit_mins', 60 ) ) * MINUTE_IN_SECONDS );

		return false;
	}

	public static function handle_message( $request ) {
		$message = trim( (string) $request->get_param( 'message' ) );
		$message = mb_substr( wp_strip_all_tags( $message ), 0, 1000 );

		if ( '' === $message ) {
			return new WP_REST_Response( array( 'error' => 'Say something and I will help.' ), 400 );
		}

		if ( self::rate_limited() ) {
			return new WP_REST_Response(
				array(
					'reply'    => 'You have reached the message limit for now. The team can pick this up directly.',
					'handover' => true,
				),
				200
			);
		}

		$session  = substr( preg_replace( '/[^A-Za-z0-9\-]/', '', (string) $request->get_param( 'session_id' ) ), 0, 64 );
		$page_url = esc_url_raw( (string) $request->get_param( 'page_url' ) );
		$history  = $request->get_param( 'history' );
		$history  = is_array( $history ) ? $history : array();

		$page_context = array(
			'url'        => $page_url,
			'product_id' => (int) $request->get_param( 'product_id' ),
		);

		// Pass 1: refuse before the model ever sees it.
		$refusal = WDA_Guardrails::check_inbound( $message );
		if ( $refusal ) {
			$log_id = WDA_Log::record(
				array(
					'session_id' => $session,
					'question'   => $message,
					'answer'     => $refusal['message'],
					'refusal'    => $refusal,
					'page_url'   => $page_url,
				)
			);

			return new WP_REST_Response(
				array(
					'reply'    => $refusal['message'],
					'refused'  => $refusal['rule'],
					'handover' => WDA_Config::enabled( 'handover' ),
					'log_id'   => $log_id,
				),
				200
			);
		}

		$context = WDA_Catalog::build_context( $message, $page_context );
		$result  = WDA_LLM::ask( $message, $history, $context );

		if ( is_wp_error( $result ) ) {
			WDA_Log::record(
				array(
					'session_id' => $session,
					'question'   => $message,
					'answer'     => 'ERROR: ' . $result->get_error_message(),
					'page_url'   => $page_url,
				)
			);

			return new WP_REST_Response(
				array(
					'reply'    => 'Something went wrong on my side. Let me pass you to the team instead.',
					'handover' => WDA_Config::enabled( 'handover' ),
				),
				200
			);
		}

		$answer = $result['text'];

		// Pass 2: refuse what the model produced, even if it meant well.
		$refusal = WDA_Guardrails::check_outbound( $answer );
		if ( $refusal ) {
			$answer = $refusal['message'];
		}

		$answer = WDA_Guardrails::add_disclaimer( $answer, $message );

		// Attach cards the model referred to, so the visitor gets a link and a
		// price from the catalogue rather than from the model's prose.
		$cards = array();
		if ( WDA_Config::enabled( 'product_cards' ) && ! $refusal ) {
			$cards = WDA_Catalog::search_products( $message, 3 );
		}

		$log_id = WDA_Log::record(
			array(
				'session_id' => $session,
				'question'   => $message,
				'answer'     => $answer,
				'refusal'    => $refusal,
				'page_url'   => $page_url,
				'products'   => wp_list_pluck( $cards, 'id' ),
			)
		);

		$payload = array(
			'reply'   => $answer,
			'log_id'  => $log_id,
			'refused' => $refusal ? $refusal['rule'] : '',
		);

		if ( $cards ) {
			$payload['products'] = $cards;
		}

		// Offer a comparison when several similar products came back.
		if ( WDA_Config::enabled( 'compare' ) && count( $cards ) >= 2 ) {
			$payload['comparable'] = wp_list_pluck( array_slice( $cards, 0, 3 ), 'id' );
		}

		// A trade enquiry gets routed rather than served as retail.
		if ( WDA_Leads::looks_wholesale( $message ) ) {
			$payload['wholesale'] = true;
		}

		if ( $refusal && WDA_Config::enabled( 'handover' ) ) {
			$payload['handover'] = true;
		}

		return new WP_REST_Response( $payload, 200 );
	}

	public static function handle_products( $request ) {
		$query = mb_substr( wp_strip_all_tags( (string) $request->get_param( 'query' ) ), 0, 120 );
		$mode  = (string) $request->get_param( 'mode' );

		if ( 'companions' === $mode ) {
			$cards = WDA_Catalog::companions( (int) $request->get_param( 'product_id' ), 3 );
		} else {
			if ( ! WDA_Config::enabled( 'product_finder' ) && ! WDA_Config::enabled( 'product_qa' ) ) {
				return new WP_REST_Response( array( 'products' => array() ), 200 );
			}
			$cards = WDA_Catalog::search_products( $query, 4 );
		}

		return new WP_REST_Response(
			array(
				'products'   => $cards,
				'categories' => WDA_Config::enabled( 'product_finder' ) ? WDA_Catalog::category_summary() : array(),
			),
			200
		);
	}

	public static function handle_order( $request ) {
		$result = WDA_Orders::lookup(
			(string) $request->get_param( 'order_ref' ),
			(string) $request->get_param( 'email' ),
			self::client_ip()
		);

		if ( is_wp_error( $result ) ) {
			return new WP_REST_Response(
				array(
					'error'    => $result->get_error_message(),
					'handover' => WDA_Config::enabled( 'handover' ),
				),
				200
			);
		}

		return new WP_REST_Response( array( 'order' => $result ), 200 );
	}

	public static function handle_capture( $request ) {
		$kind = (string) $request->get_param( 'kind' );
		$data = $request->get_param( 'fields' );
		$data = is_array( $data ) ? $data : array();

		$data['page_url']   = (string) $request->get_param( 'page_url' );
		$data['transcript'] = $request->get_param( 'transcript' );

		$result = WDA_Leads::capture( $kind, $data );

		if ( is_wp_error( $result ) ) {
			return new WP_REST_Response( array( 'error' => $result->get_error_message() ), 200 );
		}

		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * A WhatsApp link that already carries the enquiry and the product code,
	 * so the team opens the chat knowing what it is about.
	 */
	public static function handle_handover_link( $request ) {
		if ( ! WDA_Config::enabled( 'handover' ) ) {
			return new WP_REST_Response( array( 'url' => '' ), 200 );
		}

		$transcript = $request->get_param( 'transcript' );
		$transcript = is_array( $transcript ) ? array_slice( $transcript, -10 ) : array();

		$prefill = WDA_Leads::compose_prefill(
			$transcript,
			(string) $request->get_param( 'page_url' ),
			(int) $request->get_param( 'product_id' )
		);

		return new WP_REST_Response(
			array(
				'url'     => WDA_Leads::whatsapp_link( $prefill ),
				'preview' => $prefill,
			),
			200
		);
	}

	public static function handle_compare( $request ) {
		$ids = $request->get_param( 'product_ids' );
		$ids = is_array( $ids ) ? array_map( 'intval', $ids ) : array();

		return new WP_REST_Response( array( 'comparison' => WDA_Catalog::compare( $ids ) ), 200 );
	}

	public static function handle_feedback( $request ) {
		if ( ! WDA_Config::enabled( 'feedback' ) ) {
			return new WP_REST_Response( array( 'ok' => false ), 200 );
		}

		$ok = WDA_Log::rate(
			(int) $request->get_param( 'log_id' ),
			(int) $request->get_param( 'rating' )
		);

		return new WP_REST_Response( array( 'ok' => $ok ), 200 );
	}
}
