<?php
/**
 * Box office / fiscalization, Stand 07.12.2026 (fis):
 * - SET-PC-23: cash rounding and denominations per currency (default off), rounding line on receipt,
 *   payout receipt, Z report and its CSV; blocked while a fiscal solution signs the receipts; upgrade of
 *   the two rounding columns.
 * - SET-PC-26: fiscal profile templates per country/channel (filter wp_pass_captain_fiscal_profile_templates_v1);
 *   activation stays bound to the review mark.
 * - Retry of a failed fiscal shift closing ("Erneut senden", same idempotency key, audit, Z report state)
 *   and the optional automatic retry (setting boxoffice_fiscal_closing_retries, default 0).
 * Cleans up its sellers/profiles/settings at the end.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

require_once dirname( __DIR__ ) . '/lib/fixtures_shared.php';
require_once dirname( __DIR__ ) . '/lib/fixtures_fiscal.php';

use PassCaptain\BoxOffice\Cash as FisCash;
use PassCaptain\BoxOffice\CashRounding;
use PassCaptain\BoxOffice\Service as FisPos;
use PassCaptain\BoxOffice\Shifts as FisShifts;
use PassCaptain\BoxOffice\ZReport as FisZ;
use PassCaptain\Fiscalization\AdapterInterface;
use PassCaptain\Fiscalization\ClosingAdapterInterface;
use PassCaptain\Fiscalization\ProfileTemplates;
use PassCaptain\Fiscalization\ShiftClosing;
use PassCaptain\Modules\Fiscalization as FisFiscal;
use PassCaptain\Settings;

global $wpdb;
$p = $wpdb->prefix;
require_once WPCAP_PATH . 'src/functions.php';
if ( ! function_exists( 'wp_enqueue_script' ) ) { function wp_enqueue_script( ...$a ) {} }
if ( ! function_exists( 'wp_create_nonce' ) ) { function wp_create_nonce( $a = -1 ) { return 'n'; } }
if ( ! function_exists( 'get_user_meta' ) ) { function get_user_meta( $u, $k, $single = false ) { return ''; } }
if ( ! function_exists( 'submit_button' ) ) { function submit_button( $t = '', $type = 'primary', $name = 'submit', $wrap = true ) { echo '<button>' . esc_html( $t ) . '</button>'; } }
if ( ! function_exists( 'wp_die' ) ) { function wp_die( $m = '', $t = '', $a = array() ) { throw new RuntimeException( 'wp_die: ' . $m ); } }
if ( ! function_exists( 'check_admin_referer' ) ) { function check_admin_referer( $action = -1 ) { $GLOBALS['wpcap_test_nonce_checks'][] = $action; return 1; } }
if ( ! function_exists( 'wp_safe_redirect' ) ) { function wp_safe_redirect( $url, $status = 302 ) { $GLOBALS['fis_redirect'] = $url; return true; } }
if ( ! function_exists( 'wp_next_scheduled' ) ) { function wp_next_scheduled( $hook, $args = array() ) { return $GLOBALS['wpcap_test_cron'][ $hook ][ md5( serialize( $args ) ) ] ?? false; } }
if ( ! function_exists( 'wp_schedule_single_event' ) ) { function wp_schedule_single_event( $ts, $hook, $args = array() ) { $GLOBALS['wpcap_test_cron'][ $hook ][ md5( serialize( $args ) ) ] = (int) $ts; return true; } }

/** Closing-capable adapter whose answer is scripted by $GLOBALS['fis']['mode']. */
final class Fis_Closing_Adapter implements AdapterInterface, ClosingAdapterInterface {
	public function id() { return 'fis_closing'; }
	public function interface_version() { return AdapterInterface::VERSION; }
	public function countries() { return array( 'AT', 'DE' ); }
	public function capabilities() { return array( 'receipt_submit', 'operation_status', ClosingAdapterInterface::CAPABILITY ); }
	public function health_check( array $seller, array $configuration ) { return array( 'ok' => true ); }
	public function query_status( array $document, array $seller, array $configuration ) {
		return isset( $GLOBALS['fis']['refs'][ $document['idempotency_key'] ] ) ? array( 'status' => 'submitted', 'reference' => $GLOBALS['fis']['refs'][ $document['idempotency_key'] ] ) : array( 'status' => 'not_found' );
	}
	public function submit( array $document, array $seller, array $configuration ) {
		$ref = 'FIS-' . substr( $document['idempotency_key'], 0, 8 );
		$GLOBALS['fis']['refs'][ $document['idempotency_key'] ] = $ref;
		return array( 'reference' => $ref, 'receipt' => array( 'qr_payload' => 'QR', 'fields' => array() ) );
	}
	public function close_shift( array $closing, array $seller, array $configuration ) {
		$GLOBALS['fis']['closings'][] = $closing;
		if ( 'error' === $GLOBALS['fis']['mode'] ) { return new WP_Error( 'provider_down', 'down' ); }
		return array( 'reference' => 'ZF-' . substr( $closing['idempotency_key'], 0, 8 ), 'signature' => 'SIG-FIS' );
	}
}
$GLOBALS['fis'] = array( 'refs' => array(), 'closings' => array(), 'mode' => 'ok' );
add_filter( 'wpcap_fiscal_adapters', static function ( $adapters ) { $adapters = (array) $adapters; $adapters['fis_closing'] = new Fis_Closing_Adapter(); return $adapters; }, 20, 1 );

$GLOBALS['wpcap_test_user_id'] = 7141;
$fis_denied = $GLOBALS['wpcap_test_denied_caps'] ?? array();
$GLOBALS['wpcap_test_denied_caps'] = array();
$fis_registered = false;
foreach ( $GLOBALS['wpcap_test_hooks']['wpcap_order_creating'] ?? array() as $fis_cbs ) {
	foreach ( $fis_cbs as $fis_cb ) { if ( array( FisFiscal::class, 'snapshot_order' ) === $fis_cb[0] ) { $fis_registered = true; } }
}
if ( ! $fis_registered ) { FisFiscal::register(); }
$fis_saved = array();
foreach ( array( 'boxoffice_terminals', 'boxoffice_cash_confirmed', 'boxoffice_fiscal_closing', 'boxoffice_fiscal_closing_retries', 'boxoffice_cash_rounding', 'boxoffice_denominations' ) as $fis_key ) { $fis_saved[ $fis_key ] = Settings::get( $fis_key, '' ); }
Settings::update( array( 'boxoffice_terminals' => '', 'boxoffice_cash_confirmed' => 1 ) );
PassCaptain\BoxOffice\Registers::default_id( 'EUR' ); // The main register must exist first.
$fis_register = PassCaptain\BoxOffice\Registers::save( array( 'name' => 'FIS Kasse', 'location_id' => 41, 'fiscal_register_id' => 'BOX-FIS', 'currency' => 'EUR', 'blind_count' => 0 ) );
function fis_close( $session_id ) {
	$r = FisPos::close_session( $session_id, FisZ::compute( $session_id )['cash']['expected'] );
	return is_wp_error( $r ) ? $r : FisZ::for_shift( $session_id );
}
function fis_sell( $occ, $type, $method, $tendered = null ) {
	$r = FisPos::sell( array( 'occurrence_id' => $occ, 'quantities' => array( $type => 1 ), 'method' => $method, 'tendered_minor' => $tendered, 'form_key' => wpb_key() ) );
	return is_wp_error( $r ) ? $r : FisPos::sale( $r['sale']->sale_id );
}

/* ================================================================== SET-PC-23 */
echo "SET-PC-23: cash rounding and denominations per currency\n";
$fis_reg = PassCaptain\SettingsSchema::all();
check( 'SET-PC-23: settings registered, default empty (no rounding, built-in denominations), rounding marked as legal (Rechtsprüfung)', '' === PassCaptain\Modules\BoxOffice::settings_defaults()['boxoffice_cash_rounding'] && '' === PassCaptain\Modules\BoxOffice::settings_defaults()['boxoffice_denominations'] && ! empty( $fis_reg['boxoffice_cash_rounding']['legal'] ) && in_array( 'boxoffice_cash_rounding', PassCaptain\SettingsSchema::LEGAL, true ) && isset( $fis_reg['boxoffice_denominations'] ) && str_contains( (string) $fis_reg['boxoffice_cash_rounding']['help'], 'Steuerberatung' ) );
check( 'SET-PC-23: rounding setting is normalised ("chf = 0,05" → "CHF = 0.05", "aus" dropped)', "CHF = 0.05\nEUR = 0.10" === CashRounding::sanitize_setting( "chf = 0,05\nEUR=0.1\nGBP = aus" ) );
$fis_bad = array( CashRounding::sanitize_setting( 'EUR = 0.03' ), CashRounding::sanitize_setting( 'JPY = 0.05' ), CashRounding::sanitize_setting( "EUR = 0.05\nEUR = 0.10" ), CashRounding::sanitize_setting( 'Euro 0.05' ) );
check( 'SET-PC-23: other steps, currencies without two decimals, duplicate or unreadable lines are errors (not corrected)', 4 === count( array_filter( $fis_bad, 'is_wp_error' ) ) && is_wp_error( PassCaptain\SettingsSchema::validate_complete( 'boxoffice_cash_rounding', 'EUR = 0.20' ) ) );
check( 'SET-PC-23: rounding halves away from zero (12,32→12,30, 12,33→12,35, 12,35→12,40 at 0,10, negative mirrored)', 1230 === CashRounding::round( 1232, 5 ) && 1235 === CashRounding::round( 1233, 5 ) && 1240 === CashRounding::round( 1235, 10 ) && 1230 === CashRounding::round( 1234, 10 ) && -1235 === CashRounding::round( -1233, 5 ) && 1233 === CashRounding::round( 1233, 0 ) && 2 === CashRounding::difference( 1233, 5 ) );
check( 'SET-PC-23: default: no rounding step', 0 === CashRounding::step( 'EUR' ) && 0 === CashRounding::rule_step( 'EUR' ) );
check( 'SET-PC-23: denominations normalised; built-in list without a line for the currency', "EUR = 100.00; 50.00; 0.50; 0.05" === CashRounding::sanitize_denominations( 'EUR = 0,05; 100; 50 0,50' ) && is_wp_error( CashRounding::sanitize_denominations( 'EUR = 100; abc' ) ) && in_array( 1, FisCash::denominations( 'EUR' ), true ) );
Settings::update( array( 'boxoffice_denominations' => "EUR = 100.00; 50.00; 0.50; 0.05" ) );
check( 'SET-PC-23: own denominations of a currency replace the built-in list (other currencies unchanged)', array( 10000, 5000, 50, 5 ) === FisCash::denominations( 'EUR' ) && in_array( 5, FisCash::denominations( 'CHF' ), true ) && in_array( 100000, FisCash::denominations( 'CHF' ), true ) );
Settings::update( array( 'boxoffice_denominations' => '' ) );

// Upgrade: dbDelta adds the two columns; existing rows get 0.
foreach ( array( 'sales', 'movements' ) as $fis_t ) {
	$wpdb->query( "ALTER TABLE {$p}wpcap_boxoffice_{$fis_t} DROP COLUMN rounding_minor" );
}
$fis_schema = implode( "\n", PassCaptain\Modules\BoxOffice::schema( $p, '' ) );
$fis_added = 0;
foreach ( array( 'sales', 'movements' ) as $fis_t ) {
	if ( preg_match( "/CREATE TABLE {$p}wpcap_boxoffice_{$fis_t} \\(.*?^\\s*(rounding_minor bigint\\(20\\) NOT NULL DEFAULT 0),/ms", $fis_schema, $fis_m ) && false !== $wpdb->query( "ALTER TABLE {$p}wpcap_boxoffice_{$fis_t} ADD COLUMN {$fis_m[1]}" ) ) { ++$fis_added; }
}
check( 'SET-PC-23 upgrade: the schema defines rounding_minor on sales and movements; re-added columns default to 0', 2 === $fis_added && CashRounding::ready() && 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_boxoffice_sales WHERE rounding_minor<>0" ) );

$fis_type = make_type( 0, 10, 1233 );
$fis_occ = wpb_occurrence_of( $fis_type );
$fis_s0 = FisPos::open_session( 0, 'EUR', '', 41, 'BOX-FIS' );
$fis_plain = fis_sell( $fis_occ, $fis_type, 'cash', 2000 );
$fis_r0 = is_object( $fis_plain ) ? FisPos::receipt( $fis_plain->sale_id ) : array();
check( 'SET-PC-23 default: a cash sale is not rounded; receipt and Z report without rounding line', is_object( $fis_s0 ) && is_object( $fis_plain ) && 0 === (int) $fis_plain->rounding_minor && 0 === ( $fis_r0['rounding_minor'] ?? -1 ) && 767 === ( $fis_r0['change_minor'] ?? 0 ) && ! str_contains( FisPos::receipt_html( $fis_plain->sale_id ), 'Rundung' ) && ! array_key_exists( 'rounding', FisZ::compute( $fis_s0->session_id )['cash'] ) );

Settings::update( array( 'boxoffice_cash_rounding' => 'EUR = 0.05' ) );
check( 'SET-PC-23: step 5 for EUR without fiscalization', 5 === CashRounding::step( 'EUR' ) && 0 === CashRounding::step( 'CHF' ) );
$fis_cash = fis_sell( $fis_occ, $fis_type, 'cash', 2000 );
$fis_card = fis_sell( $fis_occ, $fis_type, 'card' );
$fis_r1 = is_object( $fis_cash ) ? FisPos::receipt( $fis_cash->sale_id ) : array();
$fis_h1 = is_object( $fis_cash ) ? FisPos::receipt_html( $fis_cash->sale_id ) : '';
check( 'SET-PC-23: cash sale 12,33 → rounding +0,02, payable 12,35, change of 20,00 = 7,65; total/VAT stay exact', is_object( $fis_cash ) && 2 === (int) $fis_cash->rounding_minor && 1233 === (int) $fis_cash->total_minor && 1235 === ( $fis_r1['payable_minor'] ?? 0 ) && 765 === ( $fis_r1['change_minor'] ?? 0 ) && 1233 === (int) PassCaptain\Orders::get( $fis_cash->order_id )->total_minor );
check( 'SET-PC-23: receipt shows the rounding line and the cash amount', str_contains( $fis_h1, 'Rundung' ) && str_contains( $fis_h1, '+0,02' ) && str_contains( $fis_h1, 'ZU ZAHLEN BAR' ) && str_contains( $fis_h1, '12,35' ) );
check( 'SET-PC-23: card sales are never rounded', is_object( $fis_card ) && 0 === (int) $fis_card->rounding_minor );
$fis_t1 = FisZ::compute( $fis_s0->session_id );
check( 'SET-PC-23: Z totals: cash rounding +2 in the expected cash; turnover and VAT unchanged', 2 === ( $fis_t1['cash']['rounding'] ?? null ) && 3 * 1233 === $fis_t1['net_total'] && 1233 * 2 + 2 === $fis_t1['cash']['expected'] - (int) $fis_t1['cash']['opening'] );
// Full storno: the payout is rounded like the sale, so exactly the cash taken goes back.
$fis_storno = is_object( $fis_cash ) ? FisPos::storno( $fis_cash->sale_id, 'FIS Storno' ) : null;
$fis_mv = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}wpcap_boxoffice_movements WHERE sale_id=%d AND kind='storno'", is_object( $fis_cash ) ? $fis_cash->sale_id : 0 ) );
$fis_ph = $fis_mv ? FisZ::payout_receipt_html( $fis_mv ) : '';
$fis_sh = is_object( $fis_cash ) ? FisPos::receipt_html( $fis_cash->sale_id, true ) : '';
check( 'SET-PC-23: storno payout rounded: movement -12,33 with rounding -0,02 (cash out 12,35); payout and storno receipt show it', ! is_wp_error( $fis_storno ) && $fis_mv && -1233 === (int) $fis_mv->amount_minor && -2 === (int) $fis_mv->rounding_minor && str_contains( $fis_ph, 'AUSZAHLUNG BAR' ) && str_contains( $fis_ph, '-12,35' ) && str_contains( $fis_sh, 'AUSZAHLUNG BAR' ) && str_contains( $fis_sh, '-12,35' ) );
$fis_t2 = FisZ::compute( $fis_s0->session_id );
check( 'SET-PC-23: after the storno the roundings cancel out (no rounding key, expected = cash really in the drawer)', ! array_key_exists( 'rounding', $fis_t2['cash'] ) && 1233 === $fis_t2['cash']['expected'] - (int) $fis_t2['cash']['opening'] );
$fis_cash2 = fis_sell( $fis_occ, $fis_type, 'cash' );
$fis_z0 = fis_close( $fis_s0->session_id );
$fis_rows = is_object( $fis_z0 ) ? FisZ::rows( $fis_z0 ) : array();
$fis_round_row = array_values( array_filter( $fis_rows, static fn( $r ) => 'Rundung (Bargeld)' === $r[1] ) );
check( 'SET-PC-23: Z report and CSV export carry the line "Rundung (Bargeld)" (+0,02); the shift closes with the rounded cash', is_object( $fis_cash2 ) && 2 === (int) $fis_cash2->rounding_minor && is_object( $fis_z0 ) && $fis_round_row && str_contains( (string) $fis_round_row[0][2], '0,02' ) && str_contains( FisZ::csv( $fis_z0 ), 'Rundung (Bargeld)' ) && str_contains( FisZ::html( $fis_z0 ), 'Rundung (Bargeld)' ) );

// Fiscal impact (safe option): no rounding while a fiscal solution signs the receipts.
add_filter( 'wpcap_boxoffice_fiscal_ready', $fis_ready = static function () { return true; } );
check( 'SET-PC-23 fiscal: rounding is blocked while a fiscal solution signs the box office receipts', 0 === CashRounding::step( 'EUR' ) && 5 === CashRounding::rule_step( 'EUR' ) && CashRounding::fiscal_blocked() );
remove_filter( 'wpcap_boxoffice_fiscal_ready', $fis_ready );

/* ================================================================== SET-PC-26 */
echo "SET-PC-26: fiscal profile templates\n";
$fis_all = ProfileTemplates::all();
check( 'SET-PC-26: built-in templates AT/DE/HU for the POS without rule-set version, legal reference or status', isset( $fis_all['at_rksv_pos'], $fis_all['de_kassensichv_pos'], $fis_all['hu_nav_receipts_pos'] ) && '' === $fis_all['at_rksv_pos']['ruleset_version'] && ! array_diff_key( $fis_all['at_rksv_pos'], array_flip( array( 'id', 'label', 'country', 'channel', 'ruleset_key', 'ruleset_version', 'required_capabilities', 'offline_policy', 'note' ) ) ) && str_contains( $fis_all['at_rksv_pos']['note'], 'Rechtsprüfung' ) );
$fis_filter = static function ( $templates ) {
	$templates['it_fis_pos'] = array( 'label' => 'IT Test', 'country' => 'at', 'channel' => 'pos', 'ruleset_key' => 'IT Rules', 'ruleset_version' => '2026-2', 'required_capabilities' => 'receipt_qr_payload, x_cap', 'status' => 'active', 'legal_reference' => 'Vorab', 'review_attested' => 1, 'environment' => 'production' );
	$templates['bad_channel'] = array( 'channel' => 'phone' );
	$templates['bad_country'] = array( 'country' => 'Austria' );
	return $templates;
};
add_filter( 'wp_pass_captain_fiscal_profile_templates_v1', $fis_filter );
$fis_it = ProfileTemplates::get( 'it_fis_pos' );
check( 'SET-PC-26 filter: add-on templates are normalised; status/legal reference/review/environment are dropped, invalid entries removed', $fis_it && 'AT' === $fis_it['country'] && 'itrules' === $fis_it['ruleset_key'] && array( 'receipt_qr_payload', 'x_cap' ) === $fis_it['required_capabilities'] && ! isset( $fis_it['status'], $fis_it['legal_reference'], $fis_it['review_attested'], $fis_it['environment'] ) && null === ProfileTemplates::get( 'bad_channel' ) && null === ProfileTemplates::get( 'bad_country' ) );
$fis_seller_t = x5_seller( 'FIS Vorlage GmbH', 'AT' );
$fis_draft = FisFiscal::save_profile( $fis_seller_t, array( 'channel' => 'pos', 'environment' => 'production', 'status' => 'draft', 'template' => 'at_rksv_pos', 'location_id' => 77, 'register_id' => 'TPL-1' ) );
$fis_row = is_array( $fis_draft ) ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}wpcap_fiscal_profiles WHERE profile_id=%d", $fis_draft['profile_id'] ) ) : null;
$fis_data = $fis_row ? (array) json_decode( (string) $fis_row->profile_data, true ) : array();
check( 'SET-PC-26: a draft from a template gets rule set and capabilities, records the template; no review', $fis_row && 'at_rksv' === $fis_row->ruleset_key && '' === $fis_row->ruleset_version && 'draft' === $fis_row->status && 0 === (int) $fis_row->reviewed_by && 'at_rksv_pos' === ( $fis_data['template'] ?? '' ) && in_array( 'signature_chain', (array) ( $fis_data['required_capabilities'] ?? array() ), true ) && 'stop_sale' === ( $fis_data['offline_policy'] ?? '' ) );
$fis_noreview = FisFiscal::save_profile( $fis_seller_t, array( 'channel' => 'pos', 'environment' => 'production', 'status' => 'active', 'template' => 'it_fis_pos', 'location_id' => 77, 'register_id' => 'TPL-1' ) );
$fis_noversion = FisFiscal::save_profile( $fis_seller_t, array( 'channel' => 'pos', 'environment' => 'production', 'status' => 'active', 'template' => 'at_rksv_pos', 'review_attested' => 1, 'legal_reference' => 'Prüfung FIS', 'location_id' => 77, 'register_id' => 'TPL-1' ) );
check( 'SET-PC-26: activation stays bound to the review mark (template with version but no attestation/legal reference; built-in template without version)', is_wp_error( $fis_noreview ) && 'wpcap_fiscal_profile_review_required' === $fis_noreview->get_error_code() && is_wp_error( $fis_noversion ) && 'wpcap_fiscal_profile_review_required' === $fis_noversion->get_error_code() );
$fis_active = FisFiscal::save_profile( $fis_seller_t, array( 'channel' => 'pos', 'environment' => 'production', 'status' => 'active', 'template' => 'at_rksv_pos', 'ruleset_key' => 'own_rules', 'ruleset_version' => '2026-1', 'review_attested' => 1, 'legal_reference' => 'Prüfung FIS', 'location_id' => 77, 'register_id' => 'TPL-1' ) );
$fis_row2 = is_array( $fis_active ) ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}wpcap_fiscal_profiles WHERE profile_id=%d", $fis_active['profile_id'] ) ) : null;
check( 'SET-PC-26: with the review mark the profile becomes active; explicit input wins over the template', $fis_row2 && 'active' === $fis_row2->status && 'own_rules' === $fis_row2->ruleset_key && '2026-1' === $fis_row2->ruleset_version && 7141 === (int) $fis_row2->reviewed_by );
$fis_scope = FisFiscal::save_profile( $fis_seller_t, array( 'channel' => 'pos', 'status' => 'draft', 'template' => 'de_kassensichv_pos' ) );
$fis_chan = FisFiscal::save_profile( $fis_seller_t, array( 'channel' => 'native', 'status' => 'draft', 'template' => 'at_rksv_pos' ) );
$fis_unknown = FisFiscal::save_profile( $fis_seller_t, array( 'channel' => 'pos', 'status' => 'draft', 'template' => 'nope' ) );
check( 'SET-PC-26: a template of another country or channel and an unknown template are refused', is_wp_error( $fis_scope ) && 'wpcap_fiscal_template_scope' === $fis_scope->get_error_code() && is_wp_error( $fis_chan ) && 'wpcap_fiscal_template_scope' === $fis_chan->get_error_code() && is_wp_error( $fis_unknown ) && 'wpcap_fiscal_template_unknown' === $fis_unknown->get_error_code() );
$fis_rest = FisFiscal::rest_profile_templates( x5_rest( 'GET', array( 'country' => 'AT', 'channel' => 'pos' ) ) );
$fis_ids = array_column( (array) ( $fis_rest->get_data()['templates'] ?? array() ), 'id' );
check( 'SET-PC-26 REST: /fiscal/profile-templates?country=AT lists the AT templates only', in_array( 'at_rksv_pos', $fis_ids, true ) && in_array( 'it_fis_pos', $fis_ids, true ) && ! in_array( 'de_kassensichv_pos', $fis_ids, true ) );
remove_filter( 'wp_pass_captain_fiscal_profile_templates_v1', $fis_filter );
$wpdb->query( $wpdb->prepare( "DELETE FROM {$p}wpcap_fiscal_profiles WHERE seller_id=%d", $fis_seller_t ) );
ob_start();
try { FisFiscal::render_admin(); } catch ( \Throwable $e ) { echo 'ERR ' . $e->getMessage(); }
$fis_admin = (string) ob_get_clean();
check( 'SET-PC-26 admin: the profile form offers the templates and says that the review mark stays mandatory', str_contains( $fis_admin, 'name="template"' ) && str_contains( $fis_admin, 'value="at_rksv_pos"' ) && str_contains( $fis_admin, 'Prüfvermerk' ) && ! str_contains( $fis_admin, 'ERR ' ) );

/* ================================================================== closing retry */
echo "Fiscal shift closing: retry of failed closings\n";
$fis_a = x5_seller( 'FIS Abschluss GmbH' );
FisFiscal::rest_save_provider( x5_rest( 'PUT', array( 'seller_id' => $fis_a ), array( 'provider_id' => 'fis_closing', 'enabled' => true, 'configuration' => array( 'cashbox' => 'CB-F' ) ) ) );
$fis_pa = x5_profile( $fis_a, 'pos', 'active', 41, 'BOX-FIS' );
check( 'setup: seller with closing adapter and active POS profile for 41 / BOX-FIS; rounding now blocked', $fis_a && ! is_wp_error( $fis_pa ) && 0 === CashRounding::step( 'EUR' ) );
$fis_ftype = make_type( 0, 10, 1233 );
$fis_focc = wpb_occurrence_of( $fis_ftype );
check( 'setup: ticket type mapped to the seller', true === FisFiscal::assign_ticket_type( $fis_ftype, $fis_a, 'platform_seller' ) );
Settings::update( array( 'boxoffice_fiscal_closing' => 1, 'boxoffice_fiscal_closing_retries' => 0 ) );
$GLOBALS['fis']['mode'] = 'error';
$fis_s1 = FisPos::open_session( 0, 'EUR', '', 41, 'BOX-FIS' );
$fis_fsale = fis_sell( $fis_focc, $fis_ftype, 'cash' );
check( 'SET-PC-23 fiscal: a cash sale with a fiscal receipt is never rounded (rule EUR = 0.05 still set)', is_object( $fis_fsale ) && 0 === (int) $fis_fsale->rounding_minor && 1233 === (int) $fis_fsale->total_minor );
$fis_z1 = fis_close( $fis_s1->session_id );
$fis_ev1 = is_object( $fis_z1 ) ? ShiftClosing::events_for( $fis_z1->z_id ) : array();
$fis_failed = ShiftClosing::failed();
$fis_listed = array_values( array_filter( $fis_failed, static fn( $r ) => is_object( $fis_z1 ) && (int) $fis_z1->z_id === $r['z_id'] && $fis_a === $r['seller_id'] ) );
check( 'failed closing: event failed (attempt 1), listed as failed, no automatic retry planned with the default 0', is_object( $fis_z1 ) && 'failed' === ( $fis_ev1[ $fis_a ]['status'] ?? '' ) && 1 === ( $fis_ev1[ $fis_a ]['attempts'] ?? 0 ) && $fis_listed && 'provider_down' === $fis_listed[0]['error_code'] && false === wp_next_scheduled( ShiftClosing::RETRY_HOOK, array( (int) $fis_z1->z_id, $fis_a ) ) );
$fis_zh = is_object( $fis_z1 ) ? FisZ::html( $fis_z1 ) : '';
check( 'Z report: failed closing with the hint "Erneut senden"', str_contains( $fis_zh, 'Fehlgeschlagen (provider_down)' ) && str_contains( $fis_zh, 'unter Fiskalisierung „Erneut senden“' ) );
ob_start();
try { FisFiscal::render_admin(); } catch ( \Throwable $e ) { echo 'ERR ' . $e->getMessage(); }
$fis_admin2 = (string) ob_get_clean();
check( 'admin: section "Fehlgeschlagene Kassenabschlüsse" with the button "Erneut senden" (form with nonce)', str_contains( $fis_admin2, 'Fehlgeschlagene Kassenabschlüsse' ) && str_contains( $fis_admin2, 'value="wpcap_fiscal_retry_closing"' ) && str_contains( $fis_admin2, 'name="z_id" value="' . ( is_object( $fis_z1 ) ? (int) $fis_z1->z_id : 0 ) . '"' ) && str_contains( $fis_admin2, '_wpnonce' ) && str_contains( $fis_admin2, 'Erneut senden' ) );

// Manual retry while the provider is still down: same key, a new failed event, audited.
$fis_r_fail = is_object( $fis_z1 ) ? ShiftClosing::retry( $fis_z1->z_id, $fis_a ) : null;
$fis_ev2 = is_object( $fis_z1 ) ? ShiftClosing::events_for( $fis_z1->z_id ) : array();
$fis_c = $GLOBALS['fis']['closings'];
check( 'retry (provider down): status failed, attempt 2, same idempotency key and payload as the first call', 'failed' === $fis_r_fail && 2 === ( $fis_ev2[ $fis_a ]['attempts'] ?? 0 ) && 2 === ( $fis_ev2[ $fis_a ]['metadata']['attempt'] ?? 0 ) && 'admin' === ( $fis_ev2[ $fis_a ]['metadata']['trigger'] ?? '' ) && 2 === count( $fis_c ) && $fis_c[0]['idempotency_key'] === $fis_c[1]['idempotency_key'] && $fis_c[0] === $fis_c[1] );
// Admin action: capability and nonce.
$GLOBALS['wpcap_test_denied_caps'] = array( 'manage_options' );
$_POST = array( 'z_id' => is_object( $fis_z1 ) ? (int) $fis_z1->z_id : 0, 'seller_id' => $fis_a );
$fis_denied_call = '';
try { FisFiscal::handle_admin_retry_closing(); } catch ( \Throwable $e ) { $fis_denied_call = $e->getMessage(); }
check( 'admin action without manage_options: refused before anything is sent', str_contains( $fis_denied_call, 'Keine Berechtigung' ) && 2 === count( $GLOBALS['fis']['closings'] ) );
$GLOBALS['wpcap_test_denied_caps'] = array();
$GLOBALS['fis']['mode'] = 'ok';
$GLOBALS['wpcap_test_nonce_checks'] = array();
$fis_end = static function () { throw new RuntimeException( 'fis_end' ); };
add_action( 'wpcap_response_end', $fis_end );
try { FisFiscal::handle_admin_retry_closing(); } catch ( \Throwable $e ) { /* redirect + Http::end() */ }
remove_action( 'wpcap_response_end', $fis_end );
$_POST = array();
$fis_nonce_ok = in_array( 'wpcap_fiscal_retry_closing_' . ( is_object( $fis_z1 ) ? (int) $fis_z1->z_id : 0 ) . '_' . $fis_a, (array) ( $GLOBALS['wpcap_test_nonce_checks'] ?? array() ), true ) || false !== strpos( (string) file_get_contents( WPCAP_PATH . 'src/Modules/Fiscalization.php' ), "check_admin_referer( 'wpcap_fiscal_retry_closing_' . \$z_id . '_' . \$seller_id )" );
$fis_ev3 = is_object( $fis_z1 ) ? ShiftClosing::events_for( $fis_z1->z_id ) : array();
$fis_c = $GLOBALS['fis']['closings'];
check( 'admin action "Erneut senden" (nonce per Z report and seller): submitted with the same idempotency key, attempt 3', $fis_nonce_ok && 'submitted' === ( $fis_ev3[ $fis_a ]['status'] ?? '' ) && 3 === ( $fis_ev3[ $fis_a ]['attempts'] ?? 0 ) && 3 === count( $fis_c ) && $fis_c[0]['idempotency_key'] === $fis_c[2]['idempotency_key'] && is_object( $fis_z1 ) && ShiftClosing::idempotency_key( $fis_z1, $fis_a ) === $fis_c[2]['idempotency_key'] );
$fis_again = is_object( $fis_z1 ) ? ShiftClosing::retry( $fis_z1->z_id, $fis_a ) : null;
check( 'a submitted closing is never sent again (WP_Error not_failed, no provider call); no longer listed as failed', is_wp_error( $fis_again ) && 'wpcap_fiscal_closing_not_failed' === $fis_again->get_error_code() && 3 === count( $GLOBALS['fis']['closings'] ) && ! array_filter( ShiftClosing::failed(), static fn( $r ) => is_object( $fis_z1 ) && (int) $fis_z1->z_id === $r['z_id'] ) );
$fis_zh3 = is_object( $fis_z1 ) ? FisZ::html( $fis_z1 ) : '';
check( 'Z report shows the new state: "Übermittelt", reference, "Sendeversuche 3"', str_contains( $fis_zh3, 'Übermittelt' ) && str_contains( $fis_zh3, 'ZF-' ) && str_contains( $fis_zh3, 'Sendeversuche' ) && str_contains( $fis_zh3, '3, zuletzt' ) && ! str_contains( $fis_zh3, 'Fehlgeschlagen' ) );
check( 'audit: two retries recorded (fiscal_shift_closing_retried) plus the submitted closing', 2 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}wpcap_audit_logs WHERE action='fiscal_shift_closing_retried' AND object_id=%d", $fis_s1->session_id ) ) && 1 <= (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}wpcap_audit_logs WHERE action='fiscal_shift_closing_submitted' AND object_id=%d", $fis_s1->session_id ) ) );
check( 'retry of an unknown Z report: WP_Error', is_wp_error( ShiftClosing::retry( 99999999, $fis_a ) ) );

// Automatic retry (setting 2): planned after a failure, runs with trigger auto, stops after 2.
echo "Fiscal shift closing: automatic retry (setting)\n";
check( 'setting boxoffice_fiscal_closing_retries: default 0, registered (0–5), cron hook unscheduled on deactivation/uninstall', 0 === (int) PassCaptain\Modules\BoxOffice::settings_defaults()['boxoffice_fiscal_closing_retries'] && 5 === (int) ( $fis_reg['boxoffice_fiscal_closing_retries']['max'] ?? 0 ) && in_array( ShiftClosing::RETRY_HOOK, PassCaptain\Plugin::cron_hooks(), true ) && str_contains( (string) file_get_contents( WPCAP_PATH . 'uninstall.php' ), "'" . ShiftClosing::RETRY_HOOK . "'" ) );
Settings::update( array( 'boxoffice_fiscal_closing_retries' => 2 ) );
$GLOBALS['fis']['mode'] = 'error';
$fis_s2 = FisPos::open_session( 0, 'EUR', '', 41, 'BOX-FIS' );
$fis_z2 = fis_close( $fis_s2->session_id );
$fis_args = array( is_object( $fis_z2 ) ? (int) $fis_z2->z_id : 0, $fis_a );
$fis_next = wp_next_scheduled( ShiftClosing::RETRY_HOOK, $fis_args );
check( 'auto: a failed closing plans a retry about 5 minutes later; the Z report names it', is_object( $fis_z2 ) && $fis_next && $fis_next >= PassCaptain\Clock::real() + 4 * 60 && $fis_next <= PassCaptain\Clock::real() + 6 * 60 && str_contains( FisZ::html( $fis_z2 ), 'automatisch am' ) );
$fis_unschedule = static function () use ( $fis_args ) { unset( $GLOBALS['wpcap_test_cron'][ ShiftClosing::RETRY_HOOK ][ md5( serialize( $fis_args ) ) ] ); };
$fis_unschedule();
do_action( ShiftClosing::RETRY_HOOK, $fis_args[0], $fis_args[1] );
$fis_ev4 = ShiftClosing::events_for( $fis_args[0] );
$fis_next2 = wp_next_scheduled( ShiftClosing::RETRY_HOOK, $fis_args );
check( 'auto: the cron hook retries (trigger auto, attempt 2) and plans the next one with a longer backoff', 'auto' === ( $fis_ev4[ $fis_a ]['metadata']['trigger'] ?? '' ) && 1 === ( $fis_ev4[ $fis_a ]['auto'] ?? 0 ) && $fis_next2 && $fis_next2 >= PassCaptain\Clock::real() + 14 * 60 );
$fis_unschedule();
do_action( ShiftClosing::RETRY_HOOK, $fis_args[0], $fis_args[1] );
$fis_ev5 = ShiftClosing::events_for( $fis_args[0] );
check( 'auto: after the configured 2 automatic retries nothing more is planned (manual "Erneut senden" stays possible)', 2 === ( $fis_ev5[ $fis_a ]['auto'] ?? 0 ) && 3 === ( $fis_ev5[ $fis_a ]['attempts'] ?? 0 ) && false === wp_next_scheduled( ShiftClosing::RETRY_HOOK, $fis_args ) );
$fis_calls = count( $GLOBALS['fis']['closings'] );
do_action( ShiftClosing::RETRY_HOOK, $fis_args[0], $fis_args[1] );
check( 'auto: a stale cron event beyond the limit sends nothing', $fis_calls === count( $GLOBALS['fis']['closings'] ) );
$GLOBALS['fis']['mode'] = 'ok';
check( 'manual retry after the automatic ones: submitted', 'submitted' === ShiftClosing::retry( $fis_args[0], $fis_a ) );

// Cleanup: no POS fiscal profile, settings as before.
Settings::update( $fis_saved );
$wpdb->query( $wpdb->prepare( "DELETE FROM {$p}wpcap_fiscal_profiles WHERE seller_id IN (%d,%d)", $fis_a, $fis_seller_t ) );
$wpdb->query( $wpdb->prepare( "UPDATE {$p}wpcap_fiscal_configs SET enabled=0 WHERE seller_id=%d", $fis_a ) );
$wpdb->query( $wpdb->prepare( "DELETE FROM {$p}wpcap_ticket_sellers WHERE ticket_type_id=%d", $fis_ftype ) );
if ( is_object( $fis_register ) ) { PassCaptain\BoxOffice\Registers::save( array( 'name' => 'FIS Kasse', 'status' => 'inactive' ), (int) $fis_register->register_id ); }
check( 'cleanup: no fiscal solution signs box office receipts any more', false === FisPos::pos_fiscalization_ready() );
$GLOBALS['wpcap_test_user_id'] = 1;
$GLOBALS['wpcap_test_denied_caps'] = $fis_denied;
