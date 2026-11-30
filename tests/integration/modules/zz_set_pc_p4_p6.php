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
