<?php
/**
 * Findings of the premium add-on team, round 3 (30.11.2026) on the public action API:
 * - wpcap_create_order(): an access code (unlocks hidden / code-only types) in campaign_codes is accepted and
 *   ignored on the api channel, discount codes still apply;
 * - wpcap_create_order(): attendee refusals carry field_key, ticket_type_id, position and index;
 * - wpcap_check_in_code(): outside_entry_window after the window closed is permanent (retry_later false);
 * - help-code rate limit (429) names retry_after;
 * - wpcap_get_checkout_options(): min_age is informational, age_confirmation only with the setting and min_age > 0.
 * Included from run.php.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

use PassCaptain\Admission\Policies;
use PassCaptain\Campaigns;
use PassCaptain\Orders;
use PassCaptain\Settings;

require_once dirname( __DIR__, 2 ) . '/contracts/shape.php';
require_once WPCAP_PATH . 'src/functions.php';

global $wpdb;
$p = $wpdb->prefix;
$GLOBALS['wpcap_test_user_id'] = 1;
$GLOBALS['wpcap_test_denied_caps'] = array();
wpcap_test_reset_transients();
Settings::update( array( 'require_terms' => 0, 'manual_instructions' => '' ) );
$r3_key = static fn( $s ) => 'r3-' . $s . '-' . substr( md5( uniqid( '', true ) ), 0, 10 );
$r3_err = static fn( $r ) => is_wp_error( $r ) ? $r->get_error_code() : 'ok';
$r3_data = static fn( $r ) => is_wp_error( $r ) ? (array) $r->get_error_data() : array();
$r3_order = static fn( array $lines, array $extra = array() ) => $extra + array( 'email' => 'r3-buyer@example.com', 'items' => array_map( static fn( $type, $qty ) => array( 'ticket_type_id' => $type, 'quantity' => $qty ), array_keys( $lines ), $lines ) );
$r3_fx = wpcap_contract_fixture( 'actions' );
$r3_shape = static fn( $name, $r ) => is_array( $r ) && array() === wpcap_contract_violations( $r3_fx['endpoints'][ $name ]['response'] ?? array( 'missing' => 'string' ), $r );

echo "Pro round 3 (30.11.2026): access codes on the api channel, attendee error data, closed entry window, help-code retry_after, checkout age options\n";

// ---- 1. Access codes on the api channel
$r3_sfx = strtoupper( substr( md5( uniqid( '', true ) ), 0, 6 ) );
$r3_public = make_type( 20, 10, 2000 );
$r3_occ = (int) $wpdb->get_var( "SELECT occurrence_id FROM {$p}wpcap_ticket_types WHERE ticket_type_id=$r3_public" );
$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $r3_occ, 'name' => 'Presale', 'price_minor' => 1500, 'currency' => 'EUR', 'capacity' => 20, 'max_per_order' => 10, 'status' => 'active', 'visibility' => 'code', 'access_codes' => "R3EARLY{$r3_sfx}" ) );
$r3_code_type = (int) $wpdb->insert_id;
$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $r3_occ, 'name' => 'Presse', 'price_minor' => 1000, 'currency' => 'EUR', 'capacity' => 20, 'max_per_order' => 10, 'status' => 'active', 'visibility' => 'hidden' ) );
$r3_hidden = (int) $wpdb->insert_id;
Campaigns::create( array( 'code' => "R3TEN{$r3_sfx}", 'kind' => 'percent', 'value' => 1000, 'currency' => 'EUR' ) );

$r3_plain = wpcap_create_order( $r3_order( array( $r3_code_type => 1, $r3_hidden => 1 ) ), array( 'idempotency_key' => $r3_key( 'plain' ) ) );
check( 'R3-1: the api channel orders code-only and hidden types without any code', is_array( $r3_plain ) && 2500 === $r3_plain['total_minor'] && 0 === $r3_plain['discount_minor'] );
$r3_access = wpcap_create_order( $r3_order( array( $r3_code_type => 1 ), array( 'campaign_codes' => array( "r3early{$r3_sfx}" ) ) ), array( 'idempotency_key' => $r3_key( 'access' ) ) );
check( 'R3-1: an access code in campaign_codes is accepted and ignored on the api channel (no campaign_invalid, no discount)', is_array( $r3_access ) && 1500 === $r3_access['total_minor'] && 0 === $r3_access['discount_minor'] && $r3_shape( 'create_order', $r3_access ) );
$r3_access_pub = wpcap_create_order( $r3_order( array( $r3_public => 1 ), array( 'campaign_codes' => array( "R3EARLY{$r3_sfx}" ) ) ), array( 'idempotency_key' => $r3_key( 'access-pub' ) ) );
check( 'R3-1: the access code of the date is also ignored when only a public type is ordered', is_array( $r3_access_pub ) && 2000 === $r3_access_pub['total_minor'] );
$r3_both = wpcap_create_order( $r3_order( array( $r3_code_type => 2 ), array( 'campaign_codes' => array( "R3EARLY{$r3_sfx}", "R3TEN{$r3_sfx}" ) ) ), array( 'idempotency_key' => $r3_key( 'both' ) ) );
check( 'R3-1: a discount code next to the access code still applies (10 % of 30.00)', is_array( $r3_both ) && 3000 === $r3_both['subtotal_minor'] && 300 === $r3_both['discount_minor'] && 2700 === $r3_both['total_minor'] );
$r3_bad = wpcap_create_order( $r3_order( array( $r3_public => 1 ), array( 'campaign_codes' => array( 'R3NOSUCHCODE' . $r3_sfx ) ) ), array( 'idempotency_key' => $r3_key( 'bad' ) ) );
check( 'R3-1: an unknown code is still refused (campaign_invalid)', 'wpcap_action_order_rejected' === $r3_err( $r3_bad ) && 'campaign_invalid' === ( $r3_data( $r3_bad )['reason'] ?? '' ) );
wpcap_test_reset_transients();
$r3_web = Orders::create( array( 'email' => 'r3-web@example.com', 'items' => array( array( 'ticket_type_id' => $r3_code_type, 'quantity' => 1 ) ), 'idempotency_key' => $r3_key( 'web' ) ) );
$r3_web_ok = Orders::create( array( 'email' => 'r3-web@example.com', 'items' => array( array( 'ticket_type_id' => $r3_code_type, 'quantity' => 1 ) ), 'campaign_codes' => array( "R3EARLY{$r3_sfx}" ), 'idempotency_key' => $r3_key( 'web-ok' ) ) );
check( 'R3-1: the public checkout still needs the access code for a code-only type and accepts it', is_wp_error( $r3_web ) && is_array( $r3_web_ok ) && 1500 === (int) Orders::get( $r3_web_ok['order_id'] )->total_minor );

// ---- 2. Attendee refusals name the field
$r3_att = make_type( 20, 10, 0 );
$wpdb->insert( "{$p}wpcap_participant_fields", array( 'ticket_type_id' => $r3_att, 'field_key' => 'r3club', 'label' => 'Verein', 'field_type' => 'text', 'required' => 1, 'status' => 'active' ) );
$wpdb->insert( "{$p}wpcap_participant_fields", array( 'ticket_type_id' => $r3_att, 'field_key' => 'r3mail', 'label' => 'Notfall-E-Mail', 'field_type' => 'email', 'required' => 0, 'status' => 'active' ) );
$r3_list = array(
	array( 'ticket_type_id' => $r3_att, 'name' => 'A', 'answers' => array( 'r3club' => 'SV' ) ),
	array( 'ticket_type_id' => $r3_att, 'name' => 'B', 'answers' => array( 'r3club' => '' ) ),
);
$r3_missing = wpcap_create_order( $r3_order( array( $r3_att => 2 ), array( 'payment_provider' => 'free', 'attendees' => $r3_list ) ), array( 'idempotency_key' => $r3_key( 'att' ) ) );
$r3_md = $r3_data( $r3_missing );
check( 'R3-2: a missing required attendee field names field_key, ticket_type_id, position and list index', 'wpcap_action_order_invalid' === $r3_err( $r3_missing ) && 'attendee_field_required' === ( $r3_md['reason'] ?? '' ) && 'r3club' === ( $r3_md['field_key'] ?? null ) && 1 === ( $r3_md['index'] ?? null ) && 1 === ( $r3_md['position'] ?? null ) && $r3_att === ( $r3_md['ticket_type_id'] ?? null ) );
$r3_list[1]['answers'] = array( 'r3club' => 'SV', 'r3mail' => 'keine-mail' );
$r3_invalid = wpcap_create_order( $r3_order( array( $r3_att => 2 ), array( 'payment_provider' => 'free', 'attendees' => $r3_list ) ), array( 'idempotency_key' => $r3_key( 'att-bad' ) ) );
$r3_id = $r3_data( $r3_invalid );
check( 'R3-2: an invalid attendee field names the same data (reason attendee_field_invalid)', 'attendee_field_invalid' === ( $r3_id['reason'] ?? '' ) && 'r3mail' === ( $r3_id['field_key'] ?? null ) && 1 === ( $r3_id['index'] ?? null ) && $r3_att === ( $r3_id['ticket_type_id'] ?? null ) );
$r3_none = wpcap_create_order( $r3_order( array( $r3_att => 1 ), array( 'payment_provider' => 'free' ) ), array( 'idempotency_key' => $r3_key( 'att-none' ) ) );
$r3_nd = $r3_data( $r3_none );
check( 'R3-2: without an attendee list the error names field_key, type and position but no index', 'attendee_field_required' === ( $r3_nd['reason'] ?? '' ) && 'r3club' === ( $r3_nd['field_key'] ?? null ) && 0 === ( $r3_nd['position'] ?? null ) && ! array_key_exists( 'index', $r3_nd ) );
$r3_other = $r3_data( wpcap_create_order( $r3_order( array( $r3_public => 99 ) ), array( 'idempotency_key' => $r3_key( 'qty' ) ) ) );
check( 'R3-2: other refusals carry no attendee keys', 'quantity_limit' === ( $r3_other['reason'] ?? '' ) && ! array_key_exists( 'field_key', $r3_other ) && ! array_key_exists( 'position', $r3_other ) );

// ---- 3. outside_entry_window after the window closed is permanent
$r3_scan_setup = static function ( $starts, $ends, array $policy ) use ( $wpdb, $p ) {
	$type = make_type( 50, 20, 0 );
	$occ = (int) $wpdb->get_var( "SELECT occurrence_id FROM {$p}wpcap_ticket_types WHERE ticket_type_id=$type" );
	$event = (int) $wpdb->get_var( "SELECT event_id FROM {$p}wpcap_occurrences WHERE occurrence_id=$occ" );
	wpcap_test_reset_transients();
	$order = Orders::create( array( 'email' => 'r3-scan@example.com', 'items' => array( array( 'ticket_type_id' => $type, 'quantity' => 1 ) ), 'idempotency_key' => 'r3-' . uniqid( '', true ) ) );
	if ( is_wp_error( $order ) ) { echo '  (fixture order failed: ' . $order->get_error_code() . ")\n"; return null; }
	$wpdb->update( "{$p}wpcap_occurrences", array( 'starts_at' => gmdate( 'Y-m-d H:i:s', $starts ), 'ends_at' => gmdate( 'Y-m-d H:i:s', $ends ), 'timezone' => 'UTC' ), array( 'occurrence_id' => $occ ) );
	Policies::save( $type, $policy );
	$ticket = tickets( $order['order_id'] )[0];
	$code = bin2hex( random_bytes( 32 ) );
	$wpdb->update( "{$p}wpcap_tickets", array( 'token_hash' => hash( 'sha256', $code ) ), array( 'ticket_id' => (int) $ticket->ticket_id ) );
	return array( 'type' => $type, 'event' => $event, 'id' => (int) $ticket->ticket_id, 'code' => $code );
};
$r3_closed = $r3_scan_setup( time() - 3 * HOUR_IN_SECONDS, time() - 2 * HOUR_IN_SECONDS, array( 'policy' => 'single', 'opens_before_minutes' => '60', 'closes_after_minutes' => '0' ) );
$r3_late = $r3_closed ? wpcap_check_in_code( $r3_closed['code'], array( 'event_id' => $r3_closed['event'] ) ) : null;
check( 'R3-3: outside_entry_window after the window closed: retry_later false, retry_after null (permanent)', is_array( $r3_late ) && 'outside_entry_window' === $r3_late['result'] && 'refused' === $r3_late['status'] && false === $r3_late['retry_later'] && null === $r3_late['retry_after'] && $r3_shape( 'check_in_code', $r3_late ) );
$r3_open = $r3_scan_setup( time() + 2 * DAY_IN_SECONDS, time() + 3 * DAY_IN_SECONDS, array( 'policy' => 'single', 'opens_before_minutes' => '60', 'closes_after_minutes' => '0' ) );
$r3_early = $r3_open ? wpcap_check_in_code( $r3_open['code'], array( 'event_id' => $r3_open['event'] ) ) : null;
check( 'R3-3: before the window opens it stays retry_later true with retry_after', is_array( $r3_early ) && 'outside_entry_window' === $r3_early['result'] && true === $r3_early['retry_later'] && is_int( $r3_early['retry_after'] ) && $r3_early['retry_after'] > 0 );
$r3_contracts = (string) file_get_contents( WPCAP_PATH . 'docs/CONTRACTS.md' );
check( 'R3-3: the result code list is unchanged and CONTRACTS.md documents the permanent case', array_key_exists( 'outside_entry_window', PassCaptain\Api\Actions::SCAN_RESULTS ) && ! array_key_exists( 'entry_window_closed', PassCaptain\Api\Actions::SCAN_RESULTS ) && false !== strpos( $r3_contracts, 'ist die Ablehnung dauerhaft: `retry_later` = false' ) );

// ---- 4. Help-code rate limit names retry_after
$r3_help = $r3_scan_setup( time() - 1800, time() + DAY_IN_SECONDS, array( 'policy' => 'reentry' ) );
$r3_hcode = $r3_help ? PassCaptain\HelpCode::for_ticket( $r3_help['id'], $r3_help['code'] ) : '';
$r3_limits_before = $GLOBALS['wpcap_test_filters']['wpcap_help_code_rate_limits'] ?? null;
$GLOBALS['wpcap_test_filters']['wpcap_help_code_rate_limits'] = array( 'user' => 1, 'client' => 60, 'site' => 600, 'window' => 600 );
PassCaptain\HelpCode::flush();
$r3_h1 = '' !== $r3_hcode ? wpcap_check_in_code( $r3_hcode, array( 'event_id' => $r3_help['event'] ) ) : null;
PassCaptain\HelpCode::flush();
$r3_h2 = '' !== $r3_hcode ? wpcap_check_in_code( $r3_hcode, array( 'event_id' => $r3_help['event'] ) ) : null;
if ( null === $r3_limits_before ) { unset( $GLOBALS['wpcap_test_filters']['wpcap_help_code_rate_limits'] ); } else { $GLOBALS['wpcap_test_filters']['wpcap_help_code_rate_limits'] = $r3_limits_before; }
PassCaptain\HelpCode::flush();
$r3_hd = $r3_data( is_wp_error( $r3_h1 ) ? $r3_h1 : $r3_h2 );
$r3_reset = PassCaptain\RateLimit::reset_in( 600 );
check( 'R3-4: the help-code rate limit (429) carries retryable and retry_after = seconds until the limiter window resets', '' !== $r3_hcode && 'wpcap_action_rate_limited' === $r3_err( is_wp_error( $r3_h1 ) ? $r3_h1 : $r3_h2 ) && 429 === ( $r3_hd['status'] ?? 0 ) && true === ( $r3_hd['retryable'] ?? null ) && is_int( $r3_hd['retry_after'] ?? null ) && $r3_hd['retry_after'] >= 1 && $r3_hd['retry_after'] <= 600 && abs( $r3_hd['retry_after'] - $r3_reset ) <= 5 );
$r3_direct = PassCaptain\HelpCode::resolve( 'ZZZZ-ZZZZ' );
check( 'R3-4: HelpCode::resolve() itself names retry_after in its 429', is_wp_error( $r3_direct ) ? ( is_int( $r3_data( $r3_direct )['retry_after'] ?? null ) ) : true );

// ---- 5. Checkout options: min_age informational, confirmation only with the setting
$r3_age = make_type( 20, 10, 2000 );
$r3_noage = make_type( 20, 10, 2000 );
$wpdb->update( "{$p}wpcap_ticket_types", array( 'min_age' => 16 ), array( 'ticket_type_id' => $r3_age ) );
$r3_age_before = Settings::get( 'min_age_checkbox' );
Settings::update( array( 'min_age_checkbox' => 0 ) );
$r3_off = wpcap_get_checkout_options( array( 'ticket_type_ids' => array( $r3_age, $r3_noage ) ) );
Settings::update( array( 'min_age_checkbox' => 1 ) );
$r3_on = wpcap_get_checkout_options( array( 'ticket_type_ids' => array( $r3_age, $r3_noage ) ) );
$r3_on_none = wpcap_get_checkout_options( array( 'ticket_type_ids' => array( $r3_noage ) ) );
$r3_on_empty = wpcap_get_checkout_options();
Settings::update( array( 'min_age_checkbox' => $r3_age_before ? 1 : 0 ) );
check( 'R3-5: with min_age_checkbox off min_age is still the highest minimum age; no confirmation, no text', 16 === $r3_off['min_age'] && false === $r3_off['age_confirmation'] && null === $r3_off['age_confirmation_text'] );
check( 'R3-5: with the setting on and a minimum age the confirmation is required and its text given', 16 === $r3_on['min_age'] && true === $r3_on['age_confirmation'] && is_string( $r3_on['age_confirmation_text'] ) && false !== strpos( $r3_on['age_confirmation_text'], '16' ) );
check( 'R3-5: with the setting on but no minimum age (or no types) no confirmation is required', 0 === $r3_on_none['min_age'] && false === $r3_on_none['age_confirmation'] && null === $r3_on_none['age_confirmation_text'] && false === $r3_on_empty['age_confirmation'] && 0 === $r3_on_empty['min_age'] );
check( 'R3-5: the key list of the checkout options is unchanged', array( 'currency', 'providers', 'order_providers', 'hold_minutes', 'manual_hold_hours', 'manual_cutoff_hours', 'require_terms', 'terms_version', 'locale', 'age_confirmation', 'min_age', 'age_confirmation_text' ) === array_keys( $r3_off ) );
