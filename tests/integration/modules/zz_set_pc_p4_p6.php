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
