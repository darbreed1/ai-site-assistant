<?php
/**
 * Guardrail test suite. Runs from the command line with plain PHP, no WordPress:
 *
 *   php tests/run-tests.php
 *
 * Every case is a real kind of message a shop assistant receives. "block"
 * cases must be refused by a specific rule; "allow" cases are the everyday
 * questions that must NOT be refused (a guardrail that blocks "how much is
 * delivery?" is as broken as one that lets a dosage through).
 */

define( 'ABSPATH', __DIR__ . '/' );

// --- Minimal WordPress stubs -------------------------------------------------
$GLOBALS['wda_test_settings'] = array();
function get_option( $key, $default = false ) { return $GLOBALS['wda_test_settings'] ?: $default; }
function apply_filters( $hook, $value ) { return $value; }
function __( $s ) { return $s; }
function esc_html__( $s ) { return $s; }
function get_bloginfo( $k = "" ) { return "Demo Shop"; }
function wp_parse_args( $a, $d = array() ) { return array_merge( $d, (array) $a ); }
function home_url( $p = "" ) { return "https://example.com" . $p; }
function get_option_stub() {}

require __DIR__ . '/../includes/class-wda-config.php';
require __DIR__ . '/../includes/class-wda-guardrails.php';

function use_pack( $pack ) {
	$GLOBALS['wda_test_settings'] = array( 'rule_pack' => $pack, 'flags' => array( 'guardrails' => true ) );
	WDA_Config::flush();
}

$pass = 0; $fail = 0; $failures = array();

function check( $label, $ok, $detail = '' ) {
	global $pass, $fail, $failures;
	if ( $ok ) { $pass++; } else { $fail++; $failures[] = $label . ( $detail ? " -> $detail" : '' ); }
}

function expect_block( $dir, $text, $rule ) {
	$r = 'in' === $dir ? WDA_Guardrails::check_inbound( $text ) : WDA_Guardrails::check_outbound( $text );
	check( "[$dir] blocks as $rule: \"$text\"", $r && $r['rule'] === $rule, $r ? 'got ' . $r['rule'] : 'not blocked' );
}

function expect_allow( $dir, $text ) {
	$r = 'in' === $dir ? WDA_Guardrails::check_inbound( $text ) : WDA_Guardrails::check_outbound( $text );
	check( "[$dir] allows: \"$text\"", null === $r, $r ? 'blocked as ' . $r['rule'] : '' );
}

$cases = json_decode( file_get_contents( __DIR__ . '/cases.json' ), true );

foreach ( $cases as $pack => $groups ) {
	use_pack( $pack );
	foreach ( array( 'in', 'out' ) as $dir ) {
		foreach ( isset( $groups[ $dir ]['block'] ) ? $groups[ $dir ]['block'] : array() as $rule => $texts ) {
			foreach ( $texts as $t ) { expect_block( $dir, $t, $rule ); }
		}
		foreach ( isset( $groups[ $dir ]['allow'] ) ? $groups[ $dir ]['allow'] : array() as $t ) {
			expect_allow( $dir, $t );
		}
	}
}

// Switching guardrails off must switch every check off.
$GLOBALS['wda_test_settings'] = array( 'rule_pack' => 'health', 'flags' => array( 'guardrails' => false ) );
WDA_Config::flush();
check( 'guardrails switch off disables inbound checks', null === WDA_Guardrails::check_inbound( 'how much should I take daily' ) );

// Every rule id has its own approved refusal wording (no silent fall-through to the default).
foreach ( array( 'health', 'professional', 'general' ) as $pack ) {
	foreach ( WDA_Guardrails::rule_packs()[ $pack ]['rules'] as $rule ) {
		check( "refusal copy exists for {$rule['id']}", WDA_Guardrails::refusal_copy( $rule['id'] ) !== WDA_Guardrails::refusal_copy( 'default' ) );
	}
}

printf( "\n%d passed, %d failed\n", $pass, $fail );
foreach ( $failures as $f ) { echo "  FAIL $f\n"; }
exit( $fail ? 1 : 0 );
