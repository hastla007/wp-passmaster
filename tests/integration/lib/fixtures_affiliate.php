<?php
/**
 * Shared fixtures of tests/integration/affiliate.php: the stubbed WP Affiliate Captain contract functions
 * (wpac_contract_version(), wpac_record_sale(), …) and their globals. Loaded by run.php at the position
 * of affiliate.php, also when WPCAP_TEST_ONLY skips that file, so modules that use them (e.g.
 * zzzz_w6_contracts) run on their own (Z1). The test file itself only holds its checks.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

$GLOBALS['wpac_test_version'] = $GLOBALS['wpac_test_version'] ?? '1.1.0';
$GLOBALS['wpac_test_sales']   = $GLOBALS['wpac_test_sales'] ?? array();
$GLOBALS['wpac_test_refunds'] = $GLOBALS['wpac_test_refunds'] ?? array();
$GLOBALS['wpac_test_touch']   = $GLOBALS['wpac_test_touch'] ?? null;
if ( ! function_exists( 'wpac_contract_version' ) ) {
	function wpac_contract_version() { if ( $GLOBALS['wpac_test_version'] instanceof Throwable ) { throw $GLOBALS['wpac_test_version']; } return $GLOBALS['wpac_test_version']; }
	function wpac_record_sale( array $payload ) {
		// Failure modes for the retry tests: 'throw' (exception), 'error' (WP_Error).
		$fail = $GLOBALS['wpac_test_fail'] ?? '';
		if ( 'throw' === $fail ) { throw new RuntimeException( 'Affiliate Captain database gone' ); }
		if ( 'error' === $fail ) { return new WP_Error( 'wpac_storage', 'Affiliate Captain could not store the sale' ); }
		// A203: faults (exception / WP_Error such as a timeout) and alternative answers of Affiliate Captain.
		$fault = $GLOBALS['wpac_test_sale_fault'] ?? null;
		if ( $fault instanceof Throwable ) { throw $fault; }
		if ( is_wp_error( $fault ) ) { return $fault; }
		$GLOBALS['wpac_test_sales'][] = $payload;
		return $GLOBALS['wpac_test_sale_response'] ?? array( 'status' => 'created' );
	}
	function wpac_record_refund( array $payload ) { $GLOBALS['wpac_test_refunds'][] = $payload; return array( 'status' => 'adjusted' ); }
	function wpac_resolve_partner_code( $code, array $context = array() ) { return 'NORD-1' === strtoupper( $code ) ? array( 'affiliate_id' => 7, 'code_id' => 3, 'code' => 'NORD-1' ) : null; }
	function wpac_current_touch() { return $GLOBALS['wpac_test_touch']; }
}
if ( ! function_exists( 'wp_salt' ) ) { function wp_salt( $scheme = 'auth' ) { return 'salt-' . $scheme; } }
// The adapter's hooks, registered once (modules such as zz_phase1_privacy rely on them, too).
if ( empty( $GLOBALS['wpac_test_adapter_registered'] ) ) {
	$GLOBALS['wpac_test_adapter_registered'] = true;
	PassCaptain\Integrations\AffiliateCaptain\Adapter::register();
}
