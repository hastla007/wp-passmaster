<?php
/**
 * Review findings SET-PC-P4 (security and privacy) and SET-PC-P6 (operations) of 30.11.2026: regression
 * tests with the reproductions of the review report.
 */
// phpcs:ignoreFile
use PassCaptain\Settings;
use PassCaptain\Ops\SettingsCli;

echo "SET-PC-P4/P6: review findings\n";
global $wpdb;
$p = $wpdb->prefix;

/* ---- P4-08: lower-case confirmation word on the CLI ---- */
check( 'P4-08: CLI accepts "löschen" (mb_strtoupper), "Delete" and "loeschen", refuses other words', SettingsCli::confirmed( 'löschen' ) && SettingsCli::confirmed( ' Delete ' ) && SettingsCli::confirmed( 'loeschen' ) && SettingsCli::confirmed( 'LÖSCHEN' ) && ! SettingsCli::confirmed( 'ja' ) && ! SettingsCli::confirmed( '' ) );
$p4_08 = SettingsCli::set_value( 'delete_data_on_uninstall', '1', 'löschen' );
check( 'P4-08: settings set delete_data_on_uninstall 1 --confirm=löschen switches the deletion on', ! is_wp_error( $p4_08 ) && Settings::deletes_data_on_uninstall() );
SettingsCli::set_value( 'delete_data_on_uninstall', '0' );
check( 'P4-08: switching off needs no word', ! Settings::deletes_data_on_uninstall() );

/* ---- P4-07: order retention by calendar year of the site time zone ---- */
$p4_07_tz = $GLOBALS['wpcap_test_options']['timezone_string'] ?? null;
$GLOBALS['wpcap_test_options']['timezone_string'] = 'Europe/Vienna';
check( 'P4-07: order cutoff is 1 January 00:00 Vienna time (23:00 UTC the day before)', '2025-12-31 23:00:00' === PassCaptain\Privacy\Retention::order_cutoff( strtotime( '2036-06-01 12:00:00 UTC' ), 10 ) );
// Order of 1 January 2026, 00:30 Vienna (= 31 December 2025, 23:30 UTC): still inside its period on 1 January 2036 local.
check( 'P4-07: an order of 1 January 00:30 Vienna is not past its period in 2036 (created_at 23:30 UTC is after the cutoff)', '2025-12-31 23:30:00' >= PassCaptain\Privacy\Retention::order_cutoff( strtotime( '2036-01-01 08:00:00 UTC' ), 10 ) );
check( 'P4-07: on 1 January 00:30 local (still 31 December UTC) the new local year already counts', '2026-12-31 23:00:00' === PassCaptain\Privacy\Retention::order_cutoff( strtotime( '2036-12-31 23:30:00 UTC' ), 10 ) );
$GLOBALS['wpcap_test_options']['timezone_string'] = 'America/New_York';
check( 'P4-07: west of UTC the old local year still counts (cutoff 05:00 UTC)', '2025-01-01 05:00:00' === PassCaptain\Privacy\Retention::order_cutoff( strtotime( '2036-01-01 03:00:00 UTC' ), 10 ) );
if ( null === $p4_07_tz ) { unset( $GLOBALS['wpcap_test_options']['timezone_string'] ); } else { $GLOBALS['wpcap_test_options']['timezone_string'] = $p4_07_tz; }
check( 'P4-07: UTC site unchanged (1 January 00:00 UTC)', '2026-01-01 00:00:00' === PassCaptain\Privacy\Retention::order_cutoff( strtotime( '2036-06-01 12:00:00 UTC' ), 10 ) || 'UTC' !== PassCaptain\Frontend\Format::site_timezone()->getName() );

/* ---- P4-04: retention deletes the lines of a correction with it ---- */
$p4_now = gmmktime( 12, 0, 0, 11, 30, 2026 );
$p4_type = ex_type( ex_occ( ex_event( 'P4 Belege' ) ), 'Beleg', 2000 );
$p4_doc = static function ( $email, $issued ) use ( $wpdb, $p, $p4_type ) {
	list( $order_id ) = ex_buy( $p4_type, 1, $email );
	PassCaptain\Invoices::issue_for_order( $order_id );
	$wpdb->update( "{$p}wpcap_invoices", array( 'issued_at' => $issued ), array( 'order_id' => $order_id ) );
	$invoice_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT invoice_id FROM {$p}wpcap_invoices WHERE order_id=%d", $order_id ) );
	$wpdb->insert( "{$p}wpcap_credit_notes", array( 'invoice_id' => $invoice_id, 'refund_id' => 800000 + $invoice_id, 'credit_note_number' => 'RK-P4-' . $invoice_id, 'currency' => 'EUR', 'net_minor' => 1681, 'tax_minor' => 319, 'total_minor' => 2000, 'issued_at' => $issued ) );
	$credit_id = (int) $wpdb->insert_id;
	$wpdb->insert( "{$p}wpcap_credit_note_lines", array( 'credit_note_id' => $credit_id, 'tax_rate_bp' => 1900, 'net_minor' => 1681, 'tax_minor' => 319, 'total_minor' => 2000 ) );
	return array( $order_id, $invoice_id, $credit_id );
};
list( , $p4_old_inv, $p4_old_cn ) = $p4_doc( 'p4-alt@example.com', '2014-03-02 10:00:00' );
list( , $p4_new_inv, $p4_new_cn ) = $p4_doc( 'p4-neu@example.com', '2024-03-02 10:00:00' );
$p4_count = static fn( $table, $col, $id ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}{$table} WHERE {$col}=%d", $id ) );
$p4_saved_country = Settings::get( 'seller_country' );
Settings::update( array( 'retention_financial_years' => 10, 'seller_country' => 'DE' ) );
PassCaptain\Privacy\Retention::run( $p4_now );
check( 'P4-04: correction past its period deleted together with its lines (no orphan wpcap_credit_note_lines)', 0 === $p4_count( 'wpcap_credit_notes', 'credit_note_id', $p4_old_cn ) && 0 === $p4_count( 'wpcap_credit_note_lines', 'credit_note_id', $p4_old_cn ) && 0 === $p4_count( 'wpcap_invoices', 'invoice_id', $p4_old_inv ) );
check( 'P4-04: correction inside its period keeps its lines', 1 === $p4_count( 'wpcap_credit_notes', 'credit_note_id', $p4_new_cn ) && 1 === $p4_count( 'wpcap_credit_note_lines', 'credit_note_id', $p4_new_cn ) && 1 === $p4_count( 'wpcap_invoices', 'invoice_id', $p4_new_inv ) );
check( 'P4-04: no line of any correction is left without its correction', 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_credit_note_lines l LEFT JOIN {$p}wpcap_credit_notes c ON c.credit_note_id=l.credit_note_id WHERE c.credit_note_id IS NULL" ) );
Settings::update( array( 'retention_financial_years' => 0, 'seller_country' => $p4_saved_country ) );

/* ---- P6-02: upgrade steps keep wpcap_settings autoloaded ---- */
$p6_02_stored = get_option( Settings::OPTION, array() );
$p6_02_probe = $p6_02_stored;
unset( $p6_02_probe['enabled_providers'], $p6_02_probe['default_entry_window'] );
update_option( Settings::OPTION, $p6_02_probe, true );
unset( $GLOBALS['wpcap_test_option_autoload'][ Settings::OPTION ] );
PassCaptain\Installer::pin_legacy_manual_provider( '3.0.0' );
$p6_02_a = $GLOBALS['wpcap_test_option_autoload'][ Settings::OPTION ] ?? 'unset';
unset( $GLOBALS['wpcap_test_option_autoload'][ Settings::OPTION ] );
PassCaptain\Installer::pin_legacy_entry_window( '3.0.0' );
$p6_02_b = $GLOBALS['wpcap_test_option_autoload'][ Settings::OPTION ] ?? 'unset';
check( 'P6-02: pin_legacy_manual_provider and pin_legacy_entry_window write wpcap_settings with autoload', true === $p6_02_a && true === $p6_02_b );
$p6_02_src = (string) file_get_contents( WPCAP_PATH . 'src/Installer.php' ) . (string) file_get_contents( WPCAP_PATH . 'src/Secrets.php' );
check( 'P6-02: no upgrade step writes wpcap_settings without autoload', ! preg_match( '/update_option\(\s*Settings::OPTION,\s*\$\w+,\s*false\s*\)/', $p6_02_src ) );
update_option( Settings::OPTION, $p6_02_stored, true );
delete_option( PassCaptain\Installer::ENTRY_WINDOW_NOTICE );
Settings::flush();
