<?php
/**
 * P6-06b: ordering for add-ons without core internals – wpcap_create_order() and wpcap_cancel_order() (contract
 * actions 1.1.0), wpcap_get_order_items(), wpcap_get_checkout_options() and wpcap_api_request_key() (contract 1.6.0).
 * Orders go through the regular checkout service with its checks; the idempotency key is the order's own key;
 * results and audit entries carry no personal data. Answers match tests/contracts/actions.json. Included from run.php.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

use PassCaptain\Api\Actions;
use PassCaptain\Api\Auth;
use PassCaptain\DeveloperKeys;
use PassCaptain\Orders;

require_once dirname( __DIR__, 2 ) . '/contracts/shape.php';
require_once WPCAP_PATH . 'src/functions.php';

global $wpdb;
$p = $wpdb->prefix;
$GLOBALS['wpcap_test_user_id'] = 1;
$GLOBALS['wpcap_test_denied_caps'] = array();
wpcap_test_reset_transients();
PassCaptain\Settings::update( array( 'require_terms' => 0, 'manual_instructions' => '' ) );
$p6b_hooks_before = $GLOBALS['wpcap_test_hooks'];
$p6b_key = static fn( $s ) => 'p6b-' . $s . '-' . substr( md5( uniqid( '', true ) ), 0, 10 );
$p6b_err = static fn( $r ) => is_wp_error( $r ) ? $r->get_error_code() : 'ok';
$p6b_status = static fn( $r ) => is_wp_error( $r ) ? (int) ( $r->get_error_data()['status'] ?? 0 ) : 200;
$p6b_reason = static fn( $r ) => is_wp_error( $r ) ? (string) ( $r->get_error_data()['reason'] ?? '' ) : '';
$p6b_fx = wpcap_contract_fixture( 'actions' );
$p6b_shape = static fn( $name, $r ) => is_array( $r ) && array() === wpcap_contract_violations( $p6b_fx['endpoints'][ $name ]['response'] ?? array( 'missing' => 'string' ), $r );
$p6b_orders = static fn() => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_orders" );
$p6b_avail = static function ( $type ) { Orders::flush_availability_cache(); return Orders::availability( $type ); };
$p6b_order = static fn( $type, $qty, array $extra = array() ) => $extra + array( 'email' => 'p6b-buyer@example.com', 'buyer_name' => 'P6bBuyerName', 'items' => array( array( 'ticket_type_id' => $type, 'quantity' => $qty ) ) );
$p6b_results = array();

echo "P6-06b: ordering for add-ons (create and cancel an order, order lines, checkout options, API key)\n";
check( 'P6-06b: create_order and cancel_order are actions of contract actions 1.1.0 with wpcap_manage_orders', '1.1.0' === Actions::VERSION && 'wpcap_manage_orders' === ( Actions::ACTIONS['create_order'] ?? '' ) && 'wpcap_manage_orders' === ( Actions::ACTIONS['cancel_order'] ?? '' ) && array( 'manual', 'free' ) === Actions::ORDER_PROVIDERS );
$p6b_fns = array( 'wpcap_create_order', 'wpcap_cancel_order', 'wpcap_get_order_items', 'wpcap_get_checkout_options', 'wpcap_api_request_key' );
check( 'P6-06b: the five functions exist and are public since contract 1.6.0', array() === array_filter( $p6b_fns, static fn( $f ) => ! function_exists( $f ) || '1.6.0' !== ( PassCaptain\PublicApi::FUNCTIONS[ $f ] ?? '' ) ) );

// ---- arguments
$t = make_type( 20, 4, 2000 );
wpcap_test_reset_transients();
$p6b_before = $p6b_orders();
check( 'P6-06b create_order: the idempotency key is required', 'wpcap_action_idempotency_key' === $p6b_err( wpcap_create_order( $p6b_order( $t, 1 ) ) ) && 'wpcap_action_idempotency_key' === $p6b_err( wpcap_create_order( $p6b_order( $t, 1 ), array( 'idempotency_key' => 'short' ) ) ) );
$p6b_unknown = wpcap_create_order( $p6b_order( $t, 1, array( 'unit_prices' => array( $t => 1 ) ) ), array( 'idempotency_key' => $p6b_key( 'x' ) ) );
check( 'P6-06b create_order: unknown order fields (e.g. trusted prices) are refused and named', 'wpcap_action_invalid' === $p6b_err( $p6b_unknown ) && 'unit_prices' === ( $p6b_unknown->get_error_data()['arg'] ?? '' ) );
$p6b_online = wpcap_create_order( $p6b_order( $t, 1, array( 'payment_provider' => 'stripe' ) ), array( 'idempotency_key' => $p6b_key( 'x' ) ) );
check( 'P6-06b create_order: only manual and free are accepted as payment provider (online providers need the browser)', 'wpcap_action_invalid' === $p6b_err( $p6b_online ) && 'payment_provider' === ( $p6b_online->get_error_data()['arg'] ?? '' ) && 'items' === ( wpcap_create_order( array( 'email' => 'p6b-buyer@example.com' ), array( 'idempotency_key' => $p6b_key( 'x' ) ) )->get_error_data()['arg'] ?? '' ) );
$GLOBALS['wpcap_test_denied_caps'] = array( 'wpcap_manage_orders' );
$p6b_forbidden = wpcap_create_order( $p6b_order( $t, 1 ), array( 'idempotency_key' => $p6b_key( 'cap' ) ) );
$GLOBALS['wpcap_test_denied_caps'] = array( 'manage_options' );
$p6b_noaccess = wpcap_create_order( $p6b_order( $t, 1 ), array( 'idempotency_key' => $p6b_key( 'scope' ) ) );
$GLOBALS['wpcap_test_denied_caps'] = array();
check( 'P6-06b create_order: without wpcap_manage_orders or without order rights for the date nothing is created (403)', 'wpcap_action_forbidden' === $p6b_err( $p6b_forbidden ) && 403 === $p6b_status( $p6b_forbidden ) && 'wpcap_action_forbidden' === $p6b_err( $p6b_noaccess ) && $p6b_before === $p6b_orders() );

// ---- manual order
$p6b_avail0 = $p6b_avail( $t );
$p6b_mails = count( $GLOBALS['wpcap_test_mails'] );
$p6b_k1 = $p6b_key( 'manual' );
$m = wpcap_create_order( $p6b_order( $t, 2 ), array( 'idempotency_key' => $p6b_k1 ) );
$p6b_results[] = $m;
$m_row = is_array( $m ) ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}wpcap_orders WHERE public_id=%s", $m['order_id'] ) ) : null;
check( 'P6-06b create_order: a manual order is pending with its totals in minor units, two tickets and the result of the contract', is_array( $m ) && false === $m['replayed'] && 'create_order' === $m['action'] && 'pending' === $m['payment_status'] && 4000 === $m['total_minor'] && 4000 === $m['subtotal_minor'] && 0 === $m['service_fee_minor'] && 'EUR' === $m['currency'] && 2 === $m['ticket_count'] && $p6b_shape( 'create_order', $m ) && 1 === preg_match( '/^[a-f0-9]{32}$/', $m['order_id'] ) && PassCaptain\Frontend\Format::order_reference( $m['order_id'] ) === $m['order_reference'] );
check( 'P6-06b create_order: the tickets are reserved (availability −2, active reservations) until the bank transfer hold ends', is_array( $m ) && $p6b_avail0 - 2 === $p6b_avail( $t ) && 2 === (int) $wpdb->get_var( "SELECT COALESCE(SUM(quantity),0) FROM {$p}wpcap_reservations WHERE status='active' AND order_id=" . (int) $m_row->order_id ) && is_string( $m['hold_expires_at'] ) && strtotime( $m['hold_expires_at'] ) > time() + 3600 );
check( 'P6-06b create_order: the payment instructions of the manual gateway, the regular checkout service (channel api, provider manual)', is_array( $m ) && PassCaptain\Payments\ManualGateway::instructions() === $m['payment_instructions'] && 'manual' === $m_row->payment_provider && 0 === (int) $m_row->customer_user_id && false !== strpos( (string) $wpdb->get_var( "SELECT details FROM {$p}wpcap_audit_logs WHERE action='order_created' AND object_id=" . (int) $m_row->order_id ), '"source":"api"' ) );
check( 'P6-06b create_order: the buyer gets the order mail as after the checkout', count( $GLOBALS['wpcap_test_mails'] ) > $p6b_mails );
$m2 = wpcap_create_order( $p6b_order( $t, 2 ), array( 'idempotency_key' => $p6b_k1 ) );
$p6b_results[] = $m2;
check( 'P6-06b create_order: a replay with the same key and order returns the same order (replayed), nothing is booked twice', is_array( $m2 ) && true === $m2['replayed'] && $m['order_id'] === $m2['order_id'] && $m['total_minor'] === $m2['total_minor'] && $p6b_shape( 'create_order', $m2 ) && $p6b_before + 1 === $p6b_orders() && $p6b_avail0 - 2 === $p6b_avail( $t ) );
$p6b_conflict = wpcap_create_order( $p6b_order( $t, 3 ), array( 'idempotency_key' => $p6b_k1 ) );
$p6b_conflict2 = wpcap_create_order( $p6b_order( $t, 2, array( 'buyer_name' => 'Someone Else' ) ), array( 'idempotency_key' => $p6b_k1 ) );
$p6b_conflict3 = wpcap_create_order( $p6b_order( $t, 2, array( 'locale' => 'en_US' ) ), array( 'idempotency_key' => $p6b_k1 ) );
check( 'P6-06b create_order: the same key with another order (quantity, buyer name, language) is a conflict (409), nothing changes', 'wpcap_action_idempotency_conflict' === $p6b_err( $p6b_conflict ) && 409 === $p6b_status( $p6b_conflict ) && 'wpcap_action_idempotency_conflict' === $p6b_err( $p6b_conflict2 ) && 'wpcap_action_idempotency_conflict' === $p6b_err( $p6b_conflict3 ) && $p6b_before + 1 === $p6b_orders() && $p6b_avail0 - 2 === $p6b_avail( $t ) );
$p6b_items = wpcap_get_order_items( $m['order_id'] );
check( 'P6-06b order items: lines with ticket type, date, event, quantity and amounts, ticket count and hold – no personal data', is_array( $p6b_items ) && $m['order_id'] === $p6b_items['order_id'] && 1 === count( $p6b_items['items'] ) && $t === $p6b_items['items'][0]['ticket_type_id'] && 2 === $p6b_items['items'][0]['quantity'] && 2000 === $p6b_items['items'][0]['unit_price_minor'] && 4000 === $p6b_items['items'][0]['line_total_minor'] && $p6b_items['items'][0]['event_id'] > 0 && $p6b_items['items'][0]['occurrence_id'] > 0 && 2 === $p6b_items['ticket_count'] && $m['hold_expires_at'] === $p6b_items['hold_expires_at'] && $p6b_items === wpcap_get_order_items( (int) $m_row->order_id ) && null === wpcap_get_order_items( str_repeat( 'd', 32 ) ) && null === wpcap_get_order_items( 'nonsense' ) );
$p6b_results[] = $p6b_items;

// ---- validation with stable codes (nothing is booked)
$small = make_type( 1, 10, 2000 );
$p6b_n = $p6b_orders();
$p6b_max = wpcap_create_order( $p6b_order( $t, 5 ), array( 'idempotency_key' => $p6b_key( 'max' ) ) );
$p6b_sold = wpcap_create_order( $p6b_order( $small, 2 ), array( 'idempotency_key' => $p6b_key( 'sold' ) ) );
$closed = make_type( 20, 10, 2000 );
$wpdb->update( "{$p}wpcap_ticket_types", array( 'sales_end' => gmdate( 'Y-m-d H:i:s', time() - 3600 ) ), array( 'ticket_type_id' => $closed ) );
$p6b_closed = wpcap_create_order( $p6b_order( $closed, 1 ), array( 'idempotency_key' => $p6b_key( 'closed' ) ) );
$p6b_item = wpcap_create_order( $p6b_order( $t, 0 ), array( 'idempotency_key' => $p6b_key( 'item' ) ) );
check( 'P6-06b create_order: more than max_per_order is refused (wpcap_action_order_rejected, 409, reason quantity_limit)', 'wpcap_action_order_rejected' === $p6b_err( $p6b_max ) && 409 === $p6b_status( $p6b_max ) && 'quantity_limit' === $p6b_reason( $p6b_max ) );
check( 'P6-06b create_order: sold out is refused (reason sold_out), a closed sales window too (reason sales_closed)', 'wpcap_action_order_rejected' === $p6b_err( $p6b_sold ) && in_array( $p6b_reason( $p6b_sold ), array( 'sold_out', 'occurrence_sold_out' ), true ) && 'wpcap_action_order_rejected' === $p6b_err( $p6b_closed ) && 'sales_closed' === $p6b_reason( $p6b_closed ) );
check( 'P6-06b create_order: an invalid line is wpcap_action_order_invalid (400, reason invalid_item); no refusal books anything', 'wpcap_action_order_invalid' === $p6b_err( $p6b_item ) && 400 === $p6b_status( $p6b_item ) && 'invalid_item' === $p6b_reason( $p6b_item ) && $p6b_n === $p6b_orders() && 1 === $p6b_avail( $small ) );
PassCaptain\Settings::update( array( 'require_terms' => 1 ) );
$p6b_terms = wpcap_create_order( $p6b_order( $t, 1 ), array( 'idempotency_key' => $p6b_key( 'terms' ) ) );
$p6b_terms_ok = wpcap_create_order( $p6b_order( $t, 1, array( 'accept_terms' => true ) ), array( 'idempotency_key' => $p6b_key( 'terms-ok' ) ) );
PassCaptain\Settings::update( array( 'require_terms' => 0 ) );
check( 'P6-06b create_order: with require_terms the buyer\'s consent is required as in the checkout (reason terms_required)', 'wpcap_action_order_invalid' === $p6b_err( $p6b_terms ) && 'terms_required' === $p6b_reason( $p6b_terms ) && is_array( $p6b_terms_ok ) && 'pending' === $p6b_terms_ok['payment_status'] );
$adult = make_type( 20, 10, 2000 );
$wpdb->update( "{$p}wpcap_ticket_types", array( 'min_age' => 18 ), array( 'ticket_type_id' => $adult ) );
PassCaptain\Settings::update( array( 'min_age_checkbox' => 1 ) );
$p6b_age = wpcap_create_order( $p6b_order( $adult, 1 ), array( 'idempotency_key' => $p6b_key( 'age' ) ) );
$p6b_age_ok = wpcap_create_order( $p6b_order( $adult, 1, array( 'confirm_age' => true ) ), array( 'idempotency_key' => $p6b_key( 'age-ok' ) ) );
PassCaptain\Settings::update( array( 'min_age_checkbox' => 0 ) );
check( 'P6-06b create_order: the minimum age confirmation of the checkout is required (reason age_confirmation_required)', 'wpcap_action_order_invalid' === $p6b_err( $p6b_age ) && 'age_confirmation_required' === $p6b_reason( $p6b_age ) && 18 === ( $p6b_age->get_error_data()['min_age'] ?? 0 ) && is_array( $p6b_age_ok ) );
$p6b_sold_key = $p6b_key( 'retry' );
$p6b_first = wpcap_create_order( $p6b_order( $small, 2 ), array( 'idempotency_key' => $p6b_sold_key ) );
$p6b_retry = wpcap_create_order( $p6b_order( $small, 1 ), array( 'idempotency_key' => $p6b_sold_key ) );
check( 'P6-06b create_order: a refused order does not use up the key (the corrected order goes through)', 'wpcap_action_order_rejected' === $p6b_err( $p6b_first ) && is_array( $p6b_retry ) && false === $p6b_retry['replayed'] && 1 === $p6b_retry['ticket_count'] );

// ---- providers
$free = make_type( 10, 10, 0 );
$f = wpcap_create_order( $p6b_order( $free, 2, array( 'payment_provider' => 'free' ) ), array( 'idempotency_key' => $p6b_key( 'free' ) ) );
$p6b_results[] = $f;
$f_id = is_array( $f ) ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT order_id FROM {$p}wpcap_orders WHERE public_id=%s", $f['order_id'] ) ) : 0;
check( 'P6-06b create_order: a free order is complete at once with its tickets issued, without payment instructions or hold', is_array( $f ) && 'paid' === $f['payment_status'] && 0 === $f['total_minor'] && null === $f['payment_instructions'] && null === $f['hold_expires_at'] && 2 === count( tickets( $f_id, 'valid' ) ) && $p6b_shape( 'create_order', $f ) );
$p6b_notfree = wpcap_create_order( $p6b_order( $t, 1, array( 'payment_provider' => 'free' ) ), array( 'idempotency_key' => $p6b_key( 'notfree' ) ) );
check( 'P6-06b create_order: free refuses ticket types with a price (wpcap_action_provider_unavailable, 400, reason not_free)', 'wpcap_action_provider_unavailable' === $p6b_err( $p6b_notfree ) && 400 === $p6b_status( $p6b_notfree ) && 'not_free' === $p6b_reason( $p6b_notfree ) );
PassCaptain\Settings::update( array( 'enabled_providers' => array() ) );
$p6b_nomanual = wpcap_create_order( $p6b_order( $t, 1 ), array( 'idempotency_key' => $p6b_key( 'nomanual' ) ) );
$p6b_opts_off = wpcap_get_checkout_options();
PassCaptain\Settings::update( array( 'enabled_providers' => array( 'manual' ) ) );
check( 'P6-06b create_order: manual needs the enabled and set-up bank transfer (wpcap_action_provider_unavailable, 400)', 'wpcap_action_provider_unavailable' === $p6b_err( $p6b_nomanual ) && 400 === $p6b_status( $p6b_nomanual ) && array( 'free' ) === $p6b_opts_off['order_providers'] && array() === $p6b_opts_off['providers'] );
$soon = make_type( 20, 10, 2000 );
$wpdb->update( "{$p}wpcap_occurrences", array( 'starts_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ) ), array( 'occurrence_id' => (int) $wpdb->get_var( "SELECT occurrence_id FROM {$p}wpcap_ticket_types WHERE ticket_type_id=$soon" ) ) );
PassCaptain\Settings::update( array( 'manual_cutoff_hours' => 24 ) );
$p6b_late = wpcap_create_order( $p6b_order( $soon, 1 ), array( 'idempotency_key' => $p6b_key( 'late' ) ) );
PassCaptain\Settings::update( array( 'manual_cutoff_hours' => 0 ) );
check( 'P6-06b create_order: within manual_cutoff_hours a bank transfer is refused (wpcap_action_manual_too_late, 409)', 'wpcap_action_manual_too_late' === $p6b_err( $p6b_late ) && 409 === $p6b_status( $p6b_late ) );

// ---- checkout options
$p6b_opts = wpcap_get_checkout_options();
check( 'P6-06b checkout options: usable providers (id, title), providers of create_order, holds and terms – no secrets', array( 'currency', 'providers', 'order_providers', 'hold_minutes', 'manual_hold_hours', 'manual_cutoff_hours', 'require_terms', 'terms_version', 'locale' ) === array_keys( $p6b_opts ) && 'EUR' === $p6b_opts['currency'] && array( array( 'id' => 'manual', 'title' => PassCaptain\Payments\Registry::get( 'manual' )->title() ) ) === $p6b_opts['providers'] && array( 'manual', 'free' ) === $p6b_opts['order_providers'] && (int) PassCaptain\Settings::get( 'manual_hold_hours' ) === $p6b_opts['manual_hold_hours'] && false === $p6b_opts['require_terms'] && false === strpos( wp_json_encode( $p6b_opts ), 'AT61' ) && false === strpos( wp_json_encode( $p6b_opts ), 'Testverein' ) );
check( 'P6-06b checkout options: another currency is passed through', 'CHF' === wpcap_get_checkout_options( array( 'currency' => 'chf' ) )['currency'] );

// ---- cancel
$GLOBALS['wpcap_test_denied_caps'] = array( 'wpcap_manage_orders' );
$p6b_cforb = wpcap_cancel_order( $m['order_id'], array( 'reason' => 'Kunde storniert' ) );
$GLOBALS['wpcap_test_denied_caps'] = array();
check( 'P6-06b cancel_order: without wpcap_manage_orders nothing happens (403); the reason is required; unknown order 404', 'wpcap_action_forbidden' === $p6b_err( $p6b_cforb ) && 'pending' === $wpdb->get_var( "SELECT payment_status FROM {$p}wpcap_orders WHERE order_id=" . (int) $m_row->order_id ) && 'reason' === ( wpcap_cancel_order( $m['order_id'] )->get_error_data()['arg'] ?? '' ) && 'wpcap_action_not_found' === $p6b_err( wpcap_cancel_order( str_repeat( 'e', 32 ), array( 'reason' => 'x' ) ) ) );
$p6b_ck = $p6b_key( 'cancel' );
$p6b_avail1 = $p6b_avail( $t );
$c1 = wpcap_cancel_order( $m['order_id'], array( 'reason' => 'Kunde storniert', 'idempotency_key' => $p6b_ck ) );
$c2 = wpcap_cancel_order( (int) $m_row->order_id, array( 'reason' => 'Kunde storniert', 'idempotency_key' => $p6b_ck ) );
$c3 = wpcap_cancel_order( $m['order_id'], array( 'reason' => 'Nochmal' ) );
$p6b_results = array_merge( $p6b_results, array( $c1, $c2, $c3 ) );
check( 'P6-06b cancel_order: a pending order is cancelled through the core cancellation, its tickets go back on sale', is_array( $c1 ) && 'cancelled' === $c1['status'] && 'cancelled' === $c1['payment_status'] && 'pending' === $c1['previous_payment_status'] && $m['order_id'] === $c1['order_id'] && $p6b_shape( 'cancel_order', $c1 ) && $p6b_avail1 + 2 === $p6b_avail( $t ) && 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_reservations WHERE status='active' AND order_id=" . (int) $m_row->order_id ) && 1 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_audit_logs WHERE action='order_cancelled' AND object_id=" . (int) $m_row->order_id ) );
check( 'P6-06b cancel_order: the same key replays; a second cancellation is a success without a second run', is_array( $c2 ) && true === $c2['replayed'] && is_array( $c3 ) && 'cancelled' === $c3['status'] && 'cancelled' === $c3['previous_payment_status'] && 1 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_audit_logs WHERE action='order_cancelled' AND object_id=" . (int) $m_row->order_id ) );
$m3 = wpcap_create_order( $p6b_order( $t, 1 ), array( 'idempotency_key' => $p6b_key( 'paid' ) ) );
$m3_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT order_id FROM {$p}wpcap_orders WHERE public_id=%s", $m3['order_id'] ) );
Orders::confirm_manual_payment( $m3_id );
$p6b_paid = wpcap_cancel_order( $m3['order_id'], array( 'reason' => 'Kunde storniert' ) );
check( 'P6-06b cancel_order: a paid order is refused (wpcap_action_order_paid, 409) – refunds are the way, tickets stay valid', 'wpcap_action_order_paid' === $p6b_err( $p6b_paid ) && 409 === $p6b_status( $p6b_paid ) && 'paid' === ( $p6b_paid->get_error_data()['payment_status'] ?? '' ) && 'paid' === $wpdb->get_var( "SELECT payment_status FROM {$p}wpcap_orders WHERE order_id=$m3_id" ) && 1 === count( tickets( $m3_id, 'valid' ) ) );

// ---- developer API key (api_request): runs as the key owner, only for the key's event
add_filter( 'wp_pass_captain_api_scopes_v1', static function ( array $scopes ) { $scopes['orders.write'] = 'orders.write'; return $scopes; } );
$at = make_type( 20, 10, 2000 );
$other = make_type( 20, 10, 2000 );
$p6b_event = (int) $wpdb->get_var( "SELECT o.event_id FROM {$p}wpcap_ticket_types tt INNER JOIN {$p}wpcap_occurrences o ON o.occurrence_id=tt.occurrence_id WHERE tt.ticket_type_id=$at" );
$p6b_api = DeveloperKeys::issue( $p6b_event, array( 'orders.write', 'events.read' ), 'p6b' );
$p6b_req = static function ( $scope ) use ( $p6b_api, $p6b_event ) {
	$r = new WP_REST_Request( 'POST' );
	$r->set_header( 'X-WPCAP-Key', $p6b_api['key'] );
	$r->set_param( 'event_id', $p6b_event );
	return true === Auth::request_can( $r, $scope ) ? $r : null;
};
wpcap_test_reset_transients();
$p6b_wreq = $p6b_req( 'orders.write' );
$p6b_rreq = $p6b_req( 'events.read' );
$p6b_kinfo = $p6b_wreq ? wpcap_api_request_key( $p6b_wreq ) : null;
check( 'P6-06b api_request_key: the authorised key (id, owner, event, scopes, scope) – never the secret; null for an unchecked request', is_array( $p6b_kinfo ) && $p6b_api['api_key_id'] === $p6b_kinfo['api_key_id'] && $p6b_event === $p6b_kinfo['event_id'] && 'orders.write' === $p6b_kinfo['scope'] && in_array( 'orders.write', $p6b_kinfo['scopes'], true ) && false === strpos( wp_json_encode( $p6b_kinfo ), explode( '.', $p6b_api['key'] )[1] ) && null === wpcap_api_request_key( new WP_REST_Request( 'POST' ) ) );
$GLOBALS['wpcap_test_denied_caps'] = array( 'wpcap_manage_orders' );
$a1 = $p6b_wreq ? wpcap_create_order( $p6b_order( $at, 1 ), array( 'idempotency_key' => $p6b_key( 'api' ), 'api_request' => $p6b_wreq ) ) : null;
$a_other = $p6b_wreq ? wpcap_create_order( $p6b_order( $other, 1 ), array( 'idempotency_key' => $p6b_key( 'api-other' ), 'api_request' => $p6b_wreq ) ) : null;
$a_read = $p6b_rreq ? wpcap_create_order( $p6b_order( $at, 1 ), array( 'idempotency_key' => $p6b_key( 'api-read' ), 'api_request' => $p6b_rreq ) ) : null;
$a_raw = wpcap_create_order( $p6b_order( $at, 1 ), array( 'idempotency_key' => $p6b_key( 'api-raw' ), 'api_request' => new WP_REST_Request( 'POST' ) ) );
$a_both = wpcap_create_order( $p6b_order( $at, 1 ), array( 'idempotency_key' => $p6b_key( 'api-both' ), 'api_request' => $p6b_wreq, 'user_id' => 1 ) );
$a_cancel = is_array( $a1 ) ? wpcap_cancel_order( $a1['order_id'], array( 'reason' => 'API', 'api_request' => $p6b_wreq ) ) : null;
$a_cancel_foreign = wpcap_cancel_order( $m3['order_id'], array( 'reason' => 'API', 'api_request' => $p6b_wreq ) );
$GLOBALS['wpcap_test_denied_caps'] = array();
$p6b_results[] = $a1;
$p6b_results[] = $a_cancel;
check( 'P6-06b api_request: an authorised write key creates an order for its event without wpcap_manage_orders of the current user', is_array( $a1 ) && 'pending' === $a1['payment_status'] && $p6b_shape( 'create_order', $a1 ) && 1 === get_current_user_id() );
check( 'P6-06b api_request: another event, a read scope, an unchecked request are refused (403); with user_id invalid', 'wpcap_action_forbidden' === $p6b_err( $a_other ) && 'wpcap_action_forbidden' === $p6b_err( $a_read ) && 'wpcap_action_forbidden' === $p6b_err( $a_raw ) && 'wpcap_action_invalid' === $p6b_err( $a_both ) && 'user_id' === ( is_wp_error( $a_both ) ? $a_both->get_error_data()['arg'] ?? '' : '' ) );
check( 'P6-06b api_request: the key cancels an order of its event, not of another event', is_array( $a_cancel ) && 'cancelled' === $a_cancel['status'] && 'wpcap_action_forbidden' === $p6b_err( $a_cancel_foreign ) );
check( 'P6-06b api_request: create and cancel are audited with the key id (never the key)', 2 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}wpcap_audit_logs WHERE action='api_action' AND object_id=%d AND details LIKE %s", is_array( $a1 ) ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT order_id FROM {$p}wpcap_orders WHERE public_id=%s", $a1['order_id'] ) ) : -1, '%"developer_key_id":' . (int) $p6b_api['api_key_id'] . '%' ) ) );

// ---- results and audit: no personal data
$p6b_blob = wp_json_encode( $p6b_results );
check( 'P6-06b: results contain no e-mail address, no buyer name and no hash', false === strpos( $p6b_blob, '@' ) && false === strpos( $p6b_blob, 'P6bBuyerName' ) && ! preg_match( '/[a-f0-9]{64}/', $p6b_blob ) );
$p6b_audit = implode( "\n", $wpdb->get_col( "SELECT details FROM {$p}wpcap_audit_logs WHERE action='api_action' AND (details LIKE '%create_order%' OR details LIKE '%cancel_order%') ORDER BY audit_id DESC LIMIT 60" ) );
check( 'P6-06b: create and cancel are audited (api_action) without e-mail, name, idempotency key or API key', false !== strpos( $p6b_audit, '"action":"create_order"' ) && false !== strpos( $p6b_audit, '"action":"cancel_order"' ) && false !== strpos( $p6b_audit, '"result":"replayed"' ) && false === strpos( $p6b_audit, '@' ) && false === strpos( $p6b_audit, 'P6bBuyerName' ) && false === strpos( $p6b_audit, 'p6b-' ) && false === strpos( $p6b_audit, $p6b_api['key'] ) );
check( 'P6-06b: create_order keeps no record in the action table (the order is its own idempotency record)', 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Actions::table() . ' WHERE idempotency_key=%s', $p6b_k1 ) ) );

$GLOBALS['wpcap_test_hooks'] = $p6b_hooks_before;
PassCaptain\Settings::update( array( 'require_terms' => 0 ) );
