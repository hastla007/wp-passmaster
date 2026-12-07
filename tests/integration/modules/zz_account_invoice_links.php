<?php
/**
 * Owner decision 07.12.2026: add-on invoice links (wp_pass_captain_invoice_links_v1) in "Mein Konto → Tickets"
 * (location account_tickets, no access token, user_id) and Api\Invoices::for_account_user() for the add-on's
 * download check. Included from run.php.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

use PassCaptain\AccountTickets;
use PassCaptain\Api\Invoices as ApiInvoices;
use PassCaptain\Invoices;
use PassCaptain\Orders;

global $wpdb;
$p = $wpdb->prefix;
echo "Account tickets: add-on invoice links (owner decision 07.12.2026)\n";

$ail_user = 700000 + random_int( 1, 99999 );
$ail_other = $ail_user + 1;
$ail_type = make_type( 0, 10, 1500 );
wpcap_test_reset_transients();
$ail_order = Orders::create( array( 'email' => 'ail@example.com', 'items' => array( array( 'ticket_type_id' => $ail_type, 'quantity' => 1 ) ), 'idempotency_key' => 'ail-' . uniqid( '', true ) ) );
$ail_ok = is_array( $ail_order );
if ( $ail_ok ) {
	$wpdb->update( "{$p}wpcap_orders", array( 'customer_user_id' => $ail_user ), array( 'order_id' => (int) $ail_order['order_id'] ) );
	if ( 'pending' === $ail_order['payment_status'] ) { Orders::confirm_manual_payment( (int) $ail_order['order_id'] ); }
	$ail_invoice = (int) $wpdb->get_var( $wpdb->prepare( "SELECT invoice_id FROM {$p}wpcap_invoices WHERE order_id=%d", (int) $ail_order['order_id'] ) );
	if ( ! $ail_invoice ) { $ail_made = Invoices::issue_for_order( (int) $ail_order['order_id'] ); $ail_invoice = (int) $wpdb->get_var( $wpdb->prepare( "SELECT invoice_id FROM {$p}wpcap_invoices WHERE order_id=%d", (int) $ail_order['order_id'] ) ); }
}
$ail_public = $ail_ok ? (string) $wpdb->get_var( $wpdb->prepare( "SELECT public_id FROM {$p}wpcap_orders WHERE order_id=%d", (int) $ail_order['order_id'] ) ) : '';
check( 'AIL fixture: order of the account with an invoice', $ail_ok && ! empty( $ail_invoice ) );

$ail_seen = array();
$ail_filter = static function ( $links, $id, $type, $context ) use ( &$ail_seen ) {
	$ail_seen[] = array( $id, $type, $context );
	$links[] = array( 'label' => 'E-Rechnung (XML)', 'url' => '/?ail_xml=' . $id, 'download' => true );
	return $links;
};
add_filter( 'wp_pass_captain_invoice_links_v1', $ail_filter, 10, 4 );
$ail_html = AccountTickets::html( $ail_user, true );
remove_filter( 'wp_pass_captain_invoice_links_v1', $ail_filter, 10 );
$ail_ctx = $ail_seen[0][2] ?? array();
check( 'AIL: the account list shows the add-on link of the order invoice', false !== strpos( $ail_html, 'E-Rechnung (XML)' ) && false !== strpos( $ail_html, 'wpcap-account-invoice-links' ) );
check( 'AIL: context account_tickets, audience customer, user_id, no access token', ! empty( $ail_invoice ) && $ail_invoice === ( $ail_seen[0][0] ?? 0 ) && 'invoice' === ( $ail_seen[0][1] ?? '' ) && 'account_tickets' === ( $ail_ctx['location'] ?? '' ) && 'customer' === ( $ail_ctx['audience'] ?? '' ) && $ail_user === ( $ail_ctx['user_id'] ?? 0 ) && '' === ( $ail_ctx['access_token'] ?? null ) && $ail_public === ( $ail_ctx['order_public_id'] ?? '' ) );
check( 'AIL: without add-on links nothing extra is shown', false === strpos( AccountTickets::html( $ail_user, true ), 'wpcap-account-invoice-links' ) );

$ail_prev = $GLOBALS['wpcap_test_user_id'] ?? 1;
$GLOBALS['wpcap_test_user_id'] = $ail_user;
check( 'AIL: for_account_user() names the invoice for the logged-in owner', ! empty( $ail_invoice ) && $ail_invoice === ApiInvoices::for_account_user( $ail_public, $ail_user ) );
check( 'AIL: for_account_user() refuses another user id than the logged-in one', 0 === ApiInvoices::for_account_user( $ail_public, $ail_other ) );
$GLOBALS['wpcap_test_user_id'] = $ail_other;
check( 'AIL: for_account_user() refuses an order of another account', 0 === ApiInvoices::for_account_user( $ail_public, $ail_other ) );
$GLOBALS['wpcap_test_user_id'] = 0;
check( 'AIL: for_account_user() refuses guests and unknown orders', 0 === ApiInvoices::for_account_user( $ail_public, 0 ) && 0 === ApiInvoices::for_account_user( 'nope', $ail_user ) );
$GLOBALS['wpcap_test_user_id'] = $ail_prev;
