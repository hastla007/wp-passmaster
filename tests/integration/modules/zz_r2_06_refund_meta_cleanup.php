<?php
/**
 * R2-06: the uninstall cleanup (MetaCleanup) also removes the reason for refunding checked-in tickets
 * (_wpcap_checkin_override_reason, E11-1) from the WooCommerce refunds of linked orders, and leaves
 * refunds of other orders alone.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

use PassCaptain\Integrations\WooCommerce\MetaCleanup;
use PassCaptain\Integrations\WooCommerce\OrderAdapter;

require_once dirname( __DIR__ ) . '/lib/wc_orders_stub.php';

final class R206_Refund { use Test_Meta; public bool $saved = false; public function __construct( public int $id ) {} public function get_id() { return $this->id; } public function save() { $this->saved = true; return true; } }
final class R206_Order extends WC_Order { public array $refund_list = array(); public function get_refunds() { return $this->refund_list; } }

check( 'R2-06: MetaCleanup uses the adapter key of the refund reason', OrderAdapter::CHECKIN_OVERRIDE_META === MetaCleanup::REFUND_KEY );

$r206_orders_before = $GLOBALS['wpcap_test_orders'] ?? array();
$r206_products_before = $GLOBALS['a284_products'] ?? null;

$r206_linked = new R206_Order( 92061 );
$r206_linked->update_meta_data( '_wpcap_core_order_id', 520601 );
$r206_with_reason = new R206_Refund( 920611 );
$r206_with_reason->update_meta_data( MetaCleanup::REFUND_KEY, 'Gast war krank' );
$r206_with_reason->update_meta_data( '_other_plugin_meta', 'x' );
$r206_plain = new R206_Refund( 920612 );
$r206_linked->refund_list = array( $r206_with_reason, $r206_plain );

$r206_foreign = new R206_Order( 92062 ); // Not linked to Pass Captain: never touched.
$r206_foreign_refund = new R206_Refund( 920621 );
$r206_foreign_refund->update_meta_data( MetaCleanup::REFUND_KEY, 'fremd' );
$r206_foreign->refund_list = array( $r206_foreign_refund );

$GLOBALS['wpcap_test_orders'] = array( 92061 => $r206_linked, 92062 => $r206_foreign );
$GLOBALS['a284_products'] = array();
$r206_done = MetaCleanup::purge( 5 );
$GLOBALS['wpcap_test_orders'] = $r206_orders_before;
if ( null === $r206_products_before ) { unset( $GLOBALS['a284_products'] ); } else { $GLOBALS['a284_products'] = $r206_products_before; }

check( 'R2-06: purge removes the refund reason from the refunds of a linked order and saves them', '' === (string) $r206_with_reason->get_meta( MetaCleanup::REFUND_KEY ) && $r206_with_reason->saved && 1 === $r206_done['orders'] );
check( 'R2-06: other refund meta stays, refunds without a reason are not saved', 'x' === $r206_with_reason->get_meta( '_other_plugin_meta' ) && ! $r206_plain->saved );
check( 'R2-06: refunds of orders without a Pass Captain link keep their meta', 'fremd' === $r206_foreign_refund->get_meta( MetaCleanup::REFUND_KEY ) && ! $r206_foreign_refund->saved );
check( 'R2-06: an order object without get_refunds() is still cleaned (old WooCommerce fakes)', ( static function () {
	$o = new WC_Order( 92063 );
	$o->update_meta_data( '_wpcap_core_order_id', 520603 );
	$before = $GLOBALS['wpcap_test_orders'] ?? array();
	$GLOBALS['wpcap_test_orders'] = array( 92063 => $o );
	$done = MetaCleanup::purge( 5 );
	$GLOBALS['wpcap_test_orders'] = $before;
	return 1 === $done['orders'] && '' === (string) $o->get_meta( '_wpcap_core_order_id' );
} )() );
