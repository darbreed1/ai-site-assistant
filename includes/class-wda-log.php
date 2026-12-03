<?php
/**
 * Conversation and refusal log.
 *
 * Kept in its own table rather than postmeta because the useful view is
 * "what did people ask this month and what did we refuse", which is a query,
 * not a browse. Retention is capped so the table cannot grow without limit.
 *
 * @package WDA_Assistant
 */

defined( 'ABSPATH' ) || exit;

class WDA_Log {

	const DB_VERSION   = '2';
	const RETAIN_DAYS  = 180;

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'wda_assistant_log';
	}

	public static function install() {
		global $wpdb;

		$table   = self::table();
		$collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			created_at DATETIME NOT NULL,
			session_id VARCHAR(64) NOT NULL DEFAULT '',
			question TEXT NULL,
			answer TEXT NULL,
			refused_rule VARCHAR(40) NOT NULL DEFAULT '',
			refused_stage VARCHAR(10) NOT NULL DEFAULT '',
			page_url VARCHAR(255) NOT NULL DEFAULT '',
			rating TINYINT NOT NULL DEFAULT 0,
			unanswered TINYINT NOT NULL DEFAULT 0,
			product_ids VARCHAR(190) NOT NULL DEFAULT '',
			PRIMARY KEY (id),
			KEY created_at (created_at),
			KEY refused_rule (refused_rule),
			KEY session_id (session_id),
			KEY unanswered (unanswered)
		) {$collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		update_option( 'wda_assistant_db_version', self::DB_VERSION );
	}

	/**
	 * An answer that did not actually answer. Worth surfacing to the client
	 * separately from a refusal: a refusal is the system working, an
	 * unanswered question is a gap in their content.
	 */
	public static function looks_unanswered( $answer ) {
		$patterns = apply_filters(
			'wda_assistant_unanswered_patterns',
			array(
				'/\b(i (do not|don\'t) have (that|this|any)|i am not sure|i cannot find|i could not find)\b/i',
				'/\b(that is not something i (have|know)|no information (on|about) that)\b/i',
				'/\b(pass (this|you|that) to the team|hand (this|you) (over )?to)\b/i',
			)
		);

		foreach ( $patterns as $pattern ) {
			if ( preg_match( $pattern, (string) $answer ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array $row question, answer, refusal (array|null), page_url, session_id, products
	 */
	public static function record( $row ) {
		if ( ! WDA_Config::enabled( 'analytics' ) ) {
			return 0;
		}

		global $wpdb;

		$refusal = isset( $row['refusal'] ) && is_array( $row['refusal'] ) ? $row['refusal'] : array();
		$answer  = isset( $row['answer'] ) ? (string) $row['answer'] : '';

		$product_ids = isset( $row['products'] ) && is_array( $row['products'] )
			? implode( ',', array_slice( array_map( 'intval', $row['products'] ), 0, 20 ) )
			: '';

		$wpdb->insert(
			self::table(),
			array(
				'created_at'    => current_time( 'mysql' ),
				'session_id'    => isset( $row['session_id'] ) ? substr( (string) $row['session_id'], 0, 64 ) : '',
				'question'      => isset( $row['question'] ) ? mb_substr( (string) $row['question'], 0, 2000 ) : '',
				'answer'        => mb_substr( $answer, 0, 4000 ),
				'refused_rule'  => isset( $refusal['rule'] ) ? substr( $refusal['rule'], 0, 40 ) : '',
				'refused_stage' => isset( $refusal['stage'] ) ? substr( $refusal['stage'], 0, 10 ) : '',
				'page_url'      => isset( $row['page_url'] ) ? substr( esc_url_raw( $row['page_url'] ), 0, 255 ) : '',
				'unanswered'    => ( ! $refusal && self::looks_unanswered( $answer ) ) ? 1 : 0,
				'product_ids'   => substr( $product_ids, 0, 190 ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s' )
		);

		return (int) $wpdb->insert_id;
	}

	public static function rate( $log_id, $rating ) {
		global $wpdb;

		$rating = (int) $rating > 0 ? 1 : -1;

		return (bool) $wpdb->update(
			self::table(),
			array( 'rating' => $rating ),
			array( 'id' => (int) $log_id ),
			array( '%d' ),
			array( '%d' )
		);
	}

	/**
	 * Headline numbers for the admin dashboard.
	 */
	public static function summary( $days = 30 ) {
		global $wpdb;

		$table = self::table();
		$since = gmdate( 'Y-m-d H:i:s', strtotime( "-{$days} days", current_time( 'timestamp' ) ) );

		$totals = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS conversations,
				        SUM(CASE WHEN refused_rule <> '' THEN 1 ELSE 0 END) AS refusals,
				        SUM(CASE WHEN rating = 1 THEN 1 ELSE 0 END) AS helpful,
				        SUM(CASE WHEN rating = -1 THEN 1 ELSE 0 END) AS unhelpful
				 FROM {$table} WHERE created_at >= %s",
				$since
			),
			ARRAY_A
		);

		$by_rule = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT refused_rule, COUNT(*) AS hits
				 FROM {$table}
				 WHERE created_at >= %s AND refused_rule <> ''
				 GROUP BY refused_rule
				 ORDER BY hits DESC",
				$since
			),
			ARRAY_A
		);

		return array(
			'totals'   => $totals ? $totals : array(),
			'refusals' => $by_rule ? $by_rule : array(),
		);
	}

	/**
	 * What the client actually wants to know: what gets asked repeatedly,
	 * which products draw interest, and what the assistant could not answer.
	 */
	public static function insights( $days = 30 ) {
		global $wpdb;

		$table = self::table();
		$since = gmdate( 'Y-m-d H:i:s', strtotime( "-{$days} days", current_time( 'timestamp' ) ) );

		// Group near-identical questions by a normalised form, so "do you
		// deliver?" and "Do you deliver" count as the same question.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT question FROM {$table}
				 WHERE created_at >= %s AND question <> ''",
				$since
			),
			ARRAY_A
		);

		$buckets = array();
		foreach ( (array) $rows as $row ) {
			$key = preg_replace( '/[^a-z0-9 ]/', '', strtolower( $row['question'] ) );
			$key = trim( preg_replace( '/\s+/', ' ', $key ) );
			if ( '' === $key ) {
				continue;
			}
			if ( ! isset( $buckets[ $key ] ) ) {
				$buckets[ $key ] = array( 'question' => $row['question'], 'hits' => 0 );
			}
			$buckets[ $key ]['hits']++;
		}

		uasort(
			$buckets,
			function ( $a, $b ) {
				return $b['hits'] - $a['hits'];
			}
		);

		$top_questions = array_slice( array_values( $buckets ), 0, 15 );

		// Products the assistant surfaced, counted across conversations.
		$product_rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT product_ids FROM {$table}
				 WHERE created_at >= %s AND product_ids <> ''",
				$since
			)
		);

		$product_hits = array();
		foreach ( (array) $product_rows as $csv ) {
			foreach ( explode( ',', $csv ) as $id ) {
				$id = (int) $id;
				if ( $id <= 0 ) {
					continue;
				}
				$product_hits[ $id ] = isset( $product_hits[ $id ] ) ? $product_hits[ $id ] + 1 : 1;
			}
		}

		arsort( $product_hits );

		$popular = array();
		foreach ( array_slice( $product_hits, 0, 10, true ) as $id => $hits ) {
			$title = get_the_title( $id );
			$popular[] = array(
				'id'    => $id,
				'name'  => $title ? $title : '#' . $id,
				'hits'  => $hits,
			);
		}

		$unanswered = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT question, created_at FROM {$table}
				 WHERE created_at >= %s AND unanswered = 1 AND question <> ''
				 ORDER BY id DESC LIMIT 25",
				$since
			),
			ARRAY_A
		);

		return array(
			'top_questions' => $top_questions,
			'popular'       => $popular,
			'unanswered'    => $unanswered ? $unanswered : array(),
		);
	}

	public static function recent( $limit = 50, $refusals_only = false ) {
		global $wpdb;

		$table  = self::table();
		$where  = $refusals_only ? "WHERE refused_rule <> ''" : '';
		$limit  = max( 1, min( 200, (int) $limit ) );

		return $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} {$where} ORDER BY id DESC LIMIT %d", $limit ),
			ARRAY_A
		);
	}

	/**
	 * Daily cleanup, hooked to a cron event by the bootstrap.
	 */
	public static function prune() {
		global $wpdb;

		$table  = self::table();
		$cutoff = gmdate( 'Y-m-d H:i:s', strtotime( '-' . self::RETAIN_DAYS . ' days', current_time( 'timestamp' ) ) );

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $cutoff ) );
	}
}
