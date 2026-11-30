<?php
/**
 * Review findings SET-PC-P4 (security and privacy) and SET-PC-P6 (operations) of 30.11.2026: regression
 * tests with the reproductions of the review report.
 */
// phpcs:ignoreFile
use PassCaptain\Settings;
use PassCaptain\Ops\SettingsCli;
use PassCaptain\Privacy\FinancialRetention;
use PassCaptain\Privacy\Retention;
use PassCaptain\Admin\SettingsPage;
use PassCaptain\SettingsManager;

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

/* ---- P4-02: minimum per seller country, shortening only on the settings screen with confirmation ---- */
$p4_02_option = get_option( Settings::OPTION, array() );
$p4_02_country = Settings::get( 'seller_country' );
Settings::update( array( 'seller_country' => 'DE', 'retention_financial_years' => 0 ) );
check( 'P4-02: minimum per seller country DE 10, AT 7, CH 10, other 10 (one map)', 10 === FinancialRetention::minimum( 'DE' ) && 7 === FinancialRetention::minimum( 'AT' ) && 10 === FinancialRetention::minimum( 'CH' ) && 10 === FinancialRetention::minimum( 'FR' ) && 10 === FinancialRetention::minimum( '' ) );
$GLOBALS['wpcap_test_filters']['wpcap_financial_retention_minimum'] = 8;
check( 'P4-02: filter wpcap_financial_retention_minimum changes the minimum', 8 === FinancialRetention::minimum( 'DE' ) );
unset( $GLOBALS['wpcap_test_filters']['wpcap_financial_retention_minimum'] );
check( 'P4-02: shortening means a smaller period, 0 = never is the longest', FinancialRetention::shortens( 10, 0 ) && FinancialRetention::shortens( 10, 12 ) && ! FinancialRetention::shortens( 0, 10 ) && ! FinancialRetention::shortens( 12, 10 ) && ! FinancialRetention::shortens( 10, 10 ) );

// Reproduction of the report: "1" over the normal number field, no confirmation.
$p4_save = SettingsPage::save( array( 'wpcap_tab' => 'privacy', 'retention_financial_years' => '1' ) );
check( 'P4-02: settings screen refuses 1 year (below the DE minimum) with a field error, value stays 0', ! empty( $p4_save['field_errors']['retention_financial_years'] ) && 0 === (int) Settings::get( 'retention_financial_years' ) );
$p4_save = SettingsPage::save( array( 'wpcap_tab' => 'privacy', 'retention_financial_years' => '12' ) );
check( 'P4-02: 0 → 12 (shortening from "never") needs the typed confirmation', ! empty( $p4_save['field_errors']['retention_financial_years'] ) && false !== strpos( $p4_save['field_errors']['retention_financial_years'], 'LÖSCHEN' ) && 0 === (int) Settings::get( 'retention_financial_years' ) );
$p4_save = SettingsPage::save( array( 'wpcap_tab' => 'privacy', 'retention_financial_years' => '12', 'retention_financial_years_confirm' => 'falsch' ) );
check( 'P4-02: a wrong word does not confirm', 0 === (int) Settings::get( 'retention_financial_years' ) );
$p4_save = SettingsPage::save( array( 'wpcap_tab' => 'privacy', 'retention_financial_years' => '12', 'retention_financial_years_confirm' => ' löschen ' ) );
check( 'P4-02: with "löschen" (any letter case) the period is shortened to 12', empty( $p4_save['field_errors']['retention_financial_years'] ) && 12 === (int) Settings::get( 'retention_financial_years' ) );
$p4_save = SettingsPage::save( array( 'wpcap_tab' => 'privacy', 'retention_financial_years' => '9', 'retention_financial_years_confirm' => 'DELETE' ) );
check( 'P4-02: never below the minimum, not even with confirmation (DE: 9 refused)', ! empty( $p4_save['field_errors']['retention_financial_years'] ) && 12 === (int) Settings::get( 'retention_financial_years' ) );
$p4_save = SettingsPage::save( array( 'wpcap_tab' => 'privacy', 'retention_financial_years' => '15' ) );
check( 'P4-02: extending (12 → 15) needs no confirmation', empty( $p4_save['field_errors']['retention_financial_years'] ) && 15 === (int) Settings::get( 'retention_financial_years' ) );
$p4_save = SettingsPage::save( array( 'wpcap_tab' => 'privacy', 'retention_financial_years' => '0' ) );
check( 'P4-02: back to 0 (never delete) needs no confirmation', empty( $p4_save['field_errors']['retention_financial_years'] ) && 0 === (int) Settings::get( 'retention_financial_years' ) );
ob_start();
FinancialRetention::render_confirm();
$p4_html = (string) ob_get_clean();
check( 'P4-02: the field shows the minimum and the confirmation input', false !== strpos( $p4_html, 'name="retention_financial_years_confirm"' ) && false !== strpos( $p4_html, '10' ) );

// Import, WP-CLI and country presets may extend, never shorten.
$p4_doc = static fn( $years ) => array( 'format' => SettingsManager::FORMAT, 'format_version' => SettingsManager::FORMAT_VERSION, 'settings' => array( 'retention_financial_years' => $years ) );
$p4_imp = SettingsManager::import( $p4_doc( 1 ) );
check( 'P4-02: import of 1 year is refused (reproduction t/d_imp.php), nothing stored', is_wp_error( $p4_imp ) && 0 === (int) Settings::get( 'retention_financial_years' ) );
$p4_imp = SettingsManager::import( $p4_doc( 12 ) );
check( 'P4-02: import cannot shorten 0 (never) to 12 either', is_wp_error( $p4_imp ) && 0 === (int) Settings::get( 'retention_financial_years' ) );
Settings::update( array( 'retention_financial_years' => 12 ) );
$p4_imp = SettingsManager::import( $p4_doc( 20 ) );
check( 'P4-02: import may extend (12 → 20)', ! is_wp_error( $p4_imp ) && 20 === (int) Settings::get( 'retention_financial_years' ) );
$p4_imp = SettingsManager::import( $p4_doc( 0 ) );
check( 'P4-02: import may set 0 (never delete)', ! is_wp_error( $p4_imp ) && 0 === (int) Settings::get( 'retention_financial_years' ) );
Settings::update( array( 'retention_financial_years' => 20 ) );
check( 'P4-02: WP-CLI cannot shorten (20 → 10), not even with --confirm', is_wp_error( SettingsCli::set_value( 'retention_financial_years', '10' ) ) && is_wp_error( SettingsCli::set_value( 'retention_financial_years', '10', 'LÖSCHEN' ) ) && 20 === (int) Settings::get( 'retention_financial_years' ) );
check( 'P4-02: WP-CLI may extend (20 → 25)', 25 === (int) SettingsCli::set_value( 'retention_financial_years', '25' ) );
Settings::update( array( 'retention_financial_years' => 0 ) );
$p4_preset = array_column( (array) PassCaptain\CountryPresets::diff( 'AT' ), null, 'key' );
$p4_applied = PassCaptain\CountryPresets::apply( 'AT', array( 'retention_financial_years' ) );
check( 'P4-02: country preset AT cannot shorten "never" to 7 years (row error, not applied)', '' !== ( $p4_preset['retention_financial_years']['error'] ?? '' ) && ! in_array( 'retention_financial_years', (array) $p4_applied, true ) && 0 === (int) Settings::get( 'retention_financial_years' ) );
Settings::update( array( 'retention_financial_years' => 10, 'seller_country' => 'AT' ) );
$p4_preset = array_column( (array) PassCaptain\CountryPresets::diff( 'AT' ), null, 'key' );
check( 'P4-02: country preset AT cannot shorten 10 to 7 either', '' !== ( $p4_preset['retention_financial_years']['error'] ?? '' ) );
Settings::update( array( 'seller_country' => 'DE' ) );

// The run enforces the minimum (last line of defence): reproduction t/b_ret.php with a stored "1".
$p4_02_type = ex_type( ex_occ( ex_event( 'P4-02 Belege' ) ), 'Beleg', 2000 );
list( $p4_02_order ) = ex_buy( $p4_02_type, 1, 'p4-02@example.com' );
PassCaptain\Invoices::issue_for_order( $p4_02_order );
$wpdb->update( "{$p}wpcap_invoices", array( 'issued_at' => '2024-03-01 10:00:00' ), array( 'order_id' => $p4_02_order ) );
$p4_02_inv = (int) $wpdb->get_var( $wpdb->prepare( "SELECT invoice_id FROM {$p}wpcap_invoices WHERE order_id=%d", $p4_02_order ) );
$wpdb->insert( "{$p}wpcap_credit_notes", array( 'invoice_id' => $p4_02_inv, 'refund_id' => 700000 + $p4_02_inv, 'credit_note_number' => 'RK-P402-' . $p4_02_inv, 'currency' => 'EUR', 'net_minor' => 0, 'tax_minor' => 0, 'total_minor' => 100, 'issued_at' => '2024-03-02 10:00:00' ) );
$p4_02_cn = (int) $wpdb->insert_id;
Settings::update( array( 'retention_financial_years' => 1 ) ); // Stored by code / an old release, bypassing the screen.
$p4_02_counts = Retention::run( strtotime( '2026-11-30 12:00:00 UTC' ) );
check( 'P4-02: run with a stored 1 year uses the minimum (10): invoice and correction of 2024 stay', 10 === Retention::financial_years() && 0 === (int) ( $p4_02_counts['financial_records'] ?? 0 ) && 1 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_invoices WHERE invoice_id=$p4_02_inv" ) && 1 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_credit_notes WHERE credit_note_id=$p4_02_cn" ) );
$GLOBALS['wpcap_test_filters']['wpcap_financial_retention_years'] = 2;
check( 'P4-02: filter wpcap_financial_retention_years cannot go below the minimum either', 10 === Retention::financial_years() );
unset( $GLOBALS['wpcap_test_filters']['wpcap_financial_retention_years'] );
check( 'P4-02: preview count of documents a shorter period would delete (10 years: none in 2026, the two of 2024 in 2035)', 0 === FinancialRetention::affected( 10, strtotime( '2026-11-30 12:00:00 UTC' ) ) && FinancialRetention::affected( 10, strtotime( '2035-06-01 12:00:00 UTC' ) ) >= 2 );

// Upgrade: stored values below the minimum are raised (no data loss), logged; 0 stays.
Settings::update( array( 'retention_financial_years' => 3, 'seller_country' => 'AT' ) );
$p4_02_raised = FinancialRetention::raise_stored();
check( 'P4-02: upgrade raises 3 years to the AT minimum 7 and records it in the audit log', $p4_02_raised && 7 === (int) Settings::get( 'retention_financial_years' ) && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_audit_logs WHERE action='financial_retention_raised'" ) >= 1 );
check( 'P4-02: the upgrade step is idempotent', false === FinancialRetention::raise_stored() && 7 === (int) Settings::get( 'retention_financial_years' ) );
Settings::update( array( 'retention_financial_years' => 0 ) );
check( 'P4-02: 0 (never) is left alone by the upgrade', false === FinancialRetention::raise_stored() && 0 === (int) Settings::get( 'retention_financial_years' ) );
$wpdb->delete( "{$p}wpcap_credit_notes", array( 'credit_note_id' => $p4_02_cn ) );
update_option( Settings::OPTION, $p4_02_option, true );
Settings::flush();
Settings::update( array( 'seller_country' => $p4_02_country, 'retention_financial_years' => 0 ) );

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

/* ---- P4-09: on a network only super admins switch on local fiscal services ---- */
$p4_09_option = get_option( Settings::OPTION, array() );
$p4_09_multi = $GLOBALS['wpcap_test_multisite'] ?? null;
$p4_09_save = static fn( $on ) => SettingsPage::save( array( 'wpcap_tab' => 'advanced', 'fiscal_allow_local_service' => $on ? '1' : '0' ) );
Settings::update( array( 'fiscal_allow_local_service' => 0 ) );
$GLOBALS['wpcap_test_multisite'] = true;
$GLOBALS['wpcap_test_super_admin'] = false;
$p4_09_r = $p4_09_save( true );
check( 'P4-09: multisite site admin cannot switch on fiscal_allow_local_service (field error, stays off)', ! empty( $p4_09_r['field_errors']['fiscal_allow_local_service'] ) && 0 === (int) Settings::get( 'fiscal_allow_local_service' ) && false === PassCaptain\Fiscalization\ProviderHttp::may_enable_local_service() );
$p4_09_imp = SettingsManager::import( array( 'format' => SettingsManager::FORMAT, 'format_version' => SettingsManager::FORMAT_VERSION, 'settings' => array( 'fiscal_allow_local_service' => 1 ) ) );
check( 'P4-09: … nor through an import', is_wp_error( $p4_09_imp ) && 0 === (int) Settings::get( 'fiscal_allow_local_service' ) );
$GLOBALS['wpcap_test_super_admin'] = true;
$p4_09_r = $p4_09_save( true );
check( 'P4-09: a super admin can switch it on', empty( $p4_09_r['field_errors']['fiscal_allow_local_service'] ) && 1 === (int) Settings::get( 'fiscal_allow_local_service' ) );
$GLOBALS['wpcap_test_super_admin'] = false;
$p4_09_r = $p4_09_save( false );
check( 'P4-09: a site admin may switch it off', empty( $p4_09_r['field_errors']['fiscal_allow_local_service'] ) && 0 === (int) Settings::get( 'fiscal_allow_local_service' ) );
$GLOBALS['wpcap_test_multisite'] = false;
$p4_09_r = $p4_09_save( true );
check( 'P4-09: single site unchanged: an administrator switches it on', empty( $p4_09_r['field_errors']['fiscal_allow_local_service'] ) && 1 === (int) Settings::get( 'fiscal_allow_local_service' ) && PassCaptain\Fiscalization\ProviderHttp::may_enable_local_service() );
if ( null === $p4_09_multi ) { unset( $GLOBALS['wpcap_test_multisite'] ); } else { $GLOBALS['wpcap_test_multisite'] = $p4_09_multi; }
unset( $GLOBALS['wpcap_test_super_admin'] );
update_option( Settings::OPTION, $p4_09_option, true );
Settings::flush();

/* ---- P6-01: legal texts in the autoloaded option have a length limit ---- */
$p6_01_option = get_option( Settings::OPTION, array() );
$p6_01_long = '<p>' . str_repeat( 'ä', PassCaptain\SettingsSchema::HTML_MAX ) . '</p>';
$p6_01_ok = '<p>Neue AGB</p>';
$p6_01_r = SettingsPage::save( array( 'wpcap_tab' => 'legal', 'terms_text' => $p6_01_long, 'consumer_info_text' => $p6_01_ok ) );
check( 'P6-01: settings screen refuses a legal text above 20 000 characters with a visible field error', 20000 === PassCaptain\SettingsSchema::HTML_MAX && ! empty( $p6_01_r['field_errors']['terms_text'] ) && false !== strpos( $p6_01_r['field_errors']['terms_text'], '20.000' ) && mb_strlen( (string) Settings::get( 'terms_text' ) ) <= PassCaptain\SettingsSchema::HTML_MAX && $p6_01_ok === Settings::get( 'consumer_info_text' ) );
$p6_01_r = SettingsPage::save( array( 'wpcap_tab' => 'legal', 'terms_text' => str_repeat( 'a', PassCaptain\SettingsSchema::HTML_MAX ) ) );
check( 'P6-01: exactly 20 000 characters are accepted', empty( $p6_01_r['field_errors']['terms_text'] ) && PassCaptain\SettingsSchema::HTML_MAX === mb_strlen( (string) Settings::get( 'terms_text' ) ) );
$p6_01_r = SettingsPage::save( array( 'wpcap_tab' => 'legal', 'legal_texts' => array( 'en_US' => array( 'terms_text' => $p6_01_long ) ) ) );
check( 'P6-01: … also per language (legal_texts)', ! empty( $p6_01_r['field_errors']['legal_texts'] ) && false !== strpos( $p6_01_r['field_errors']['legal_texts'], 'en_US' ) && empty( Settings::get( 'legal_texts' )['en_US']['terms_text'] ) );
$p6_01_before = Settings::get( 'consumer_info_text' );
$p6_01_imp = SettingsManager::import( array( 'format' => SettingsManager::FORMAT, 'format_version' => SettingsManager::FORMAT_VERSION, 'settings' => array( 'consumer_info_text' => $p6_01_long ) ) );
check( 'P6-01: import refuses a too long text (nothing stored)', is_wp_error( $p6_01_imp ) && $p6_01_before === Settings::get( 'consumer_info_text' ) );
check( 'P6-01: WP-CLI refuses a too long text, also per language', is_wp_error( SettingsCli::set_value( 'withdrawal_right_text', $p6_01_long ) ) && is_wp_error( SettingsCli::set_value( 'legal_texts', array( 'fr_FR' => array( 'consumer_info_text' => $p6_01_long ) ) ) ) );
update_option( Settings::OPTION, $p6_01_option, true );
Settings::flush();

/* ---- P4-05: import and WP-CLI check the sub-values of groups like the module forms ---- */
$p4_05_option = get_option( Settings::OPTION, array() );
$p4_05_doc = static fn( array $settings ) => array( 'format' => SettingsManager::FORMAT, 'format_version' => SettingsManager::FORMAT_VERSION, 'settings' => $settings );
// Reproduction t/d_imp.php.
$p4_05_r = SettingsManager::import( $p4_05_doc( array( 'sms' => array( 'evil_key' => str_repeat( 'A', 50 ), 'http_auth_header' => "X-Bad Header:\r\nInjected", 'allowed_prefixes' => 'garbage;;', 'http_endpoint' => 'https://10.0.0.5/send' ), 'partners' => array( 'settlement_prefix' => '<script>' ) ) ) );
check( 'P4-05: import with an SMS endpoint in a private network is refused as a whole', is_wp_error( $p4_05_r ) && 'https://10.0.0.5/send' !== ( Settings::get( 'sms' )['http_endpoint'] ?? '' ) );
$p4_05_r = SettingsManager::import( $p4_05_doc( array( 'sms' => array( 'evil_key' => str_repeat( 'A', 50 ), 'http_auth_header' => "X-Bad Header:\r\nInjected", 'allowed_prefixes' => 'garbage;; +49, +4x', 'twilio_from' => "Tickets\r\n<b>", 'currency' => 'xx1' ), 'partners' => array( 'settlement_prefix' => '<script>', 'self_billing_prefix' => 'G U!', 'evil' => 1 ) ) ) );
$p4_05_sms = (array) Settings::get( 'sms' );
$p4_05_partners = (array) Settings::get( 'partners' );
check( 'P4-05: import drops unknown sub-keys (sms.evil_key, partners.evil)', ! is_wp_error( $p4_05_r ) && ! array_key_exists( 'evil_key', $p4_05_sms ) && ! array_key_exists( 'evil', $p4_05_partners ) );
check( 'P4-05: import strips CR/LF and other characters from header names, filters prefixes, sender and currency', 'X-BadHeaderInjected' === $p4_05_sms['http_auth_header'] && '+49' === $p4_05_sms['allowed_prefixes'] && false === strpbrk( (string) $p4_05_sms['twilio_from'], "\r\n<>" ) && preg_match( '/^[A-Z]{3}$/', (string) $p4_05_sms['currency'] ) && 'XX1' !== $p4_05_sms['currency'] );
check( 'P4-05: import sanitises the partner number prefixes (<script> → default PA, "G U!" → GU)', 'PA' === $p4_05_partners['settlement_prefix'] && 'GU' === $p4_05_partners['self_billing_prefix'] );
$p4_05_cli = SettingsCli::set_value( 'sms', array( 'http_signature_header' => "X-Sig\r\nX-Evil: 1", 'unknown' => 'x' ) );
check( 'P4-05: WP-CLI applies the same rules (header without CR/LF, unknown sub-key dropped)', is_array( $p4_05_cli ) && 'X-SigX-Evil1' === $p4_05_cli['http_signature_header'] && ! array_key_exists( 'unknown', $p4_05_cli ) );
check( 'P4-05: WP-CLI refuses a non-HTTPS SMS endpoint', is_wp_error( SettingsCli::set_value( 'sms', array( 'http_endpoint' => 'http://sms.example.com/send' ) ) ) );
$p4_05_form = PassCaptain\Modules\Sms::sanitize_settings( PassCaptain\Modules\Sms::sanitize_settings( $p4_05_sms ) );
check( 'P4-05: the SMS sanitizer is idempotent on stored values (form saves are unchanged)', $p4_05_form === PassCaptain\Modules\Sms::sanitize_settings( $p4_05_sms ) );
update_option( Settings::OPTION, $p4_05_option, true );
Settings::flush();

/* ---- P4-03: uninstall removes the private print files (uninstall.php in a child process) ---- */
require_once dirname( __DIR__ ) . '/lib/fixtures_shared.php';
$p4_03_root = sys_get_temp_dir() . '/wpcap-p4-03-' . getmypid();
$p4_03_rm = static function ( $path ) use ( &$p4_03_rm ) {
	if ( is_link( $path ) || is_file( $path ) ) { unlink( $path ); return; }
	if ( ! is_dir( $path ) ) { return; }
	foreach ( array_diff( scandir( $path ), array( '.', '..' ) ) as $name ) { $p4_03_rm( $path . '/' . $name ); }
	rmdir( $path );
};
$p4_03_file = static function ( $path, $age = 0 ) { if ( ! is_dir( dirname( $path ) ) ) { mkdir( dirname( $path ), 0700, true ); } file_put_contents( $path, 'Name;Code' ); touch( $path, time() - $age ); };
$p4_03_setup = static function ( $private ) use ( $p4_03_root, $p4_03_file ) {
	// Private directory with the usual files, a sub-directory and links pointing outside.
	foreach ( array( '.htaccess', 'index.php', 'batch-aaaa.pdf', 'batch-aaaa.codes', 'batch-bbbb.pdf', 'batch-cccc.part', 'sub/x.txt' ) as $name ) { $p4_03_file( $private . '/' . $name ); }
	foreach ( array( 'batch-aaaa.pdf', 'batch-aaaa.codes', 'batch-dddd.pdf' ) as $old ) { $p4_03_file( $private . '/' . $old, 20 * 86400 ); }
	$p4_03_file( $private . '/batch-eeee.pdf' );
	@symlink( $p4_03_root . '/outside/secret.txt', $private . '/link-file' );
	@symlink( $p4_03_root . '/outside', $private . '/link-dir' );
};
$p4_03_reset = static function () use ( $p4_03_root, $p4_03_rm, $p4_03_file ) {
	$p4_03_rm( $p4_03_root );
	$p4_03_file( $p4_03_root . '/outside/secret.txt' );
	$p4_03_file( $p4_03_root . '/uploads/2026/11/bild.jpg' );
};
$p4_03_batches = array( array( 'aaaa', 'ready', 10 * 86400 ), array( 'bbbb', 'ready', 86400 ), array( 'cccc', 'rendering', 10 * 86400 ) );
$p4_03_outside_ok = static fn() => is_file( $p4_03_root . '/outside/secret.txt' ) && is_file( $p4_03_root . '/uploads/2026/11/bild.jpg' );

// Single site, "remove data".
$p4_03_reset();
$p4_03_setup( $p4_03_root . '/uploads/pass-captain-private' );
$p4_03_out = x2_uninstall_run( array( 'uploads' => $p4_03_root . '/uploads', 'sites' => array( 1 => array( 'data' => true, 'delete' => true, 'batches' => $p4_03_batches ) ) ) );
check( 'P4-03: removing data deletes uploads/pass-captain-private recursively (batch PDFs, code files, sub-directories)', array() === ( $p4_03_out['sites'][1]['tables'] ?? array( 'x' ) ) && ! file_exists( $p4_03_root . '/uploads/pass-captain-private' ) );
check( 'P4-03: … without following links: the target outside and other uploads stay', $p4_03_outside_ok() );

// Single site, data kept: only expired batch files go (as the hourly cleanup would).
$p4_03_reset();
$p4_03_setup( $p4_03_root . '/uploads/pass-captain-private' );
$p4_03_out = x2_uninstall_run( array( 'uploads' => $p4_03_root . '/uploads', 'sites' => array( 1 => array( 'data' => true, 'delete' => false, 'keep_days' => 7, 'batches' => $p4_03_batches ) ) ) );
$p4_03_p = $p4_03_root . '/uploads/pass-captain-private/';
check( 'P4-03: data kept: files of the expired batch and old files without a batch are deleted', ! file_exists( $p4_03_p . 'batch-aaaa.pdf' ) && ! file_exists( $p4_03_p . 'batch-aaaa.codes' ) && ! file_exists( $p4_03_p . 'batch-dddd.pdf' ) && array( 'bbbb', 'cccc' ) === ( $p4_03_out['sites'][1]['batches'] ?? array() ) );
check( 'P4-03: data kept: batches still in their period, a batch still rendering, fresh files and the deny rules stay', is_file( $p4_03_p . 'batch-bbbb.pdf' ) && is_file( $p4_03_p . 'batch-cccc.part' ) && is_file( $p4_03_p . 'batch-eeee.pdf' ) && is_file( $p4_03_p . '.htaccess' ) && $p4_03_outside_ok() );

// Multisite: decided per site (uploads/sites/N).
$p4_03_reset();
$p4_03_setup( $p4_03_root . '/uploads/pass-captain-private' );
$p4_03_setup( $p4_03_root . '/uploads/sites/2/pass-captain-private' );
$p4_03_out = x2_uninstall_run( array( 'multisite' => true, 'uploads' => $p4_03_root . '/uploads', 'sites' => array( 1 => array( 'data' => true, 'delete' => false, 'batches' => $p4_03_batches ), 2 => array( 'data' => true, 'delete' => true, 'batches' => $p4_03_batches ) ) ) );
check( 'P4-03: multisite: the site that removes its data loses uploads/sites/2/pass-captain-private, the other keeps its live files', ! file_exists( $p4_03_root . '/uploads/sites/2/pass-captain-private' ) && is_file( $p4_03_p . 'batch-bbbb.pdf' ) && ! file_exists( $p4_03_p . 'batch-aaaa.pdf' ) && $p4_03_outside_ok() );

// A symbolic link in place of the directory is never followed.
$p4_03_reset();
$p4_03_file( $p4_03_root . '/elsewhere/batch-ffff.pdf' );
if ( ! is_dir( $p4_03_root . '/uploads' ) ) { mkdir( $p4_03_root . '/uploads', 0700, true ); }
@symlink( $p4_03_root . '/elsewhere', $p4_03_root . '/uploads/pass-captain-private' );
x2_uninstall_run( array( 'uploads' => $p4_03_root . '/uploads', 'sites' => array( 1 => array( 'data' => true, 'delete' => true ) ) ) );
check( 'P4-03: a link in place of pass-captain-private is not followed (target directory untouched)', is_file( $p4_03_root . '/elsewhere/batch-ffff.pdf' ) );
$p4_03_rm( $p4_03_root );
