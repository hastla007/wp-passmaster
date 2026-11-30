<?php
/**
 * Review findings SET-PC-P4-01 and SET-PC-P4-06 of 30.11.2026: every field of type secret is stored
 * encrypted (also an add-on field without wpcap_secret_settings), plaintext values from before are migrated,
 * and secrets are kept byte for byte on save (settings screen, SMS page, WP-CLI) or rejected with an error.
 */
// phpcs:ignoreFile
use PassCaptain\Admin\SettingsPage;
use PassCaptain\Ops\SettingsCli;
use PassCaptain\Security\Vault;
use PassCaptain\Settings;
use PassCaptain\SettingsManager;
use PassCaptain\SettingsSchema;

echo "SET-PC-P4-01/06: secret fields of add-ons, byte-exact secrets\n";
global $wpdb;
$p = $wpdb->prefix;
$p4s_option = get_option( Settings::OPTION, array() );
$p4s_vault_version = get_option( Vault::MIGRATED_OPTION, false );
$p4s_audit_start = (int) $wpdb->get_var( "SELECT COALESCE(MAX(audit_id),0) FROM {$p}wpcap_audit_logs" );
$p4s_secret = 'tok_SuperSecret%41bc<x>1234'; // Reproduction of the report.

// An add-on registers a field of type secret, but not the key through wpcap_secret_settings.
$p4s_defaults = static function ( $defaults ) { return $defaults + array( 'acme_api_token' => '', 'acme_endpoint' => '' ); };
$p4s_sections = static function ( $sections ) {
	$sections['acme'] = array(
		'title' => 'Acme',
		'tab' => 'advanced',
		'fields' => array(
			'acme_api_token' => array( 'type' => 'secret', 'label' => 'Acme API-Token', 'storage' => 'external' ),
			'acme_endpoint' => array( 'type' => 'text', 'label' => 'Acme Endpunkt' ),
		),
	);
	return $sections;
};
add_filter( 'wp_pass_captain_settings_defaults_v1', $p4s_defaults );
add_filter( 'wp_pass_captain_settings_sections_v1', $p4s_sections );
Settings::flush();

check( 'P4-01: a field of type secret counts as secret without wpcap_secret_settings', Settings::is_secret( 'acme_api_token' ) && ! in_array( 'acme_api_token', Settings::declared_secret_keys(), true ) && true === SettingsSchema::get( 'acme_api_token' )['secret'] && ! Settings::is_secret( 'acme_endpoint' ) );
check( 'P4-01: a secret field still cannot be stored externally', ! isset( SettingsPage::external_fields()['acme_api_token'] ) );

/* ---- P4-01: stored encrypted, read decrypted ---- */
$p4s_save = SettingsPage::save( array( 'wpcap_tab' => 'advanced', 'acme_api_token' => $p4s_secret, 'acme_endpoint' => 'https://acme.example' ) );
$p4s_raw = get_option( Settings::OPTION, array() );
check( 'P4-01: saved without error', empty( $p4s_save['errors'] ) && in_array( 'acme_api_token', $p4s_save['saved']['secrets_updated'] ?? array(), true ) );
check( 'P4-01: wpcap_settings holds ciphertext only (no plaintext)', Vault::is_encrypted( $p4s_raw['acme_api_token'] ?? '' ) && false === strpos( (string) wp_json_encode( $p4s_raw ), 'SuperSecret' ) );
check( 'P4-01/06: Settings::get() and Settings::secret() return the value byte for byte', $p4s_secret === Settings::get( 'acme_api_token' ) && $p4s_secret === Settings::secret( 'acme_api_token' ) );
check( 'P4-01: Settings::all() keeps the ciphertext', Vault::is_encrypted( Settings::all()['acme_api_token'] ?? '' ) );
$p4s_status = Settings::secret_status( 'acme_api_token' );
check( 'P4-01: status "stored" with the last four characters only', 'stored' === $p4s_status['state'] && '••••1234' === $p4s_status['hint'] );
ob_start();
SettingsPage::render( 'advanced' );
$p4s_html = (string) ob_get_clean();
check( 'P4-01: the form shows the masked state, never the value or the ciphertext', false !== strpos( $p4s_html, 'gespeichert ••••1234' ) && false === strpos( $p4s_html, 'SuperSecret' ) && false === strpos( $p4s_html, 'pcv1:' ) );
check( 'P4-01: not exported (export contains no value)', ! in_array( 'acme_api_token', SettingsManager::exportable_keys(), true ) && false === strpos( (string) wp_json_encode( SettingsManager::export() ), 'SuperSecret' ) && ! array_key_exists( 'acme_api_token', SettingsManager::export()['settings'] ) );
$p4s_log = (string) $wpdb->get_var( "SELECT details FROM {$p}wpcap_audit_logs WHERE action='settings_changed' AND audit_id>$p4s_audit_start ORDER BY audit_id DESC LIMIT 1" );
check( 'P4-01: the change log says "changed" without a value', false !== strpos( $p4s_log, '"key":"acme_api_token","secret":true,"new":"changed"' ) && false === strpos( $p4s_log, 'SuperSecret' ) && false === strpos( $p4s_log, 'pcv1:' ) );
$p4s_preview = SettingsManager::preview( array( 'format' => SettingsManager::FORMAT, 'format_version' => SettingsManager::FORMAT_VERSION, 'settings' => array( 'acme_api_token' => 'tok_import_attempt_99' ) ) );
check( 'P4-01: an import cannot set the secret (skipped as protected)', is_array( $p4s_preview ) && 'protected' === ( $p4s_preview['skipped']['acme_api_token'] ?? '' ) && array() === $p4s_preview['rows'] );
check( 'P4-01: reset leaves the secret alone', ! in_array( 'acme_api_token', SettingsManager::resettable_keys(), true ) );
$p4s_save = SettingsPage::save( array( 'wpcap_tab' => 'advanced', 'acme_api_token__clear' => '1' ) );
$p4s_log = (string) $wpdb->get_var( "SELECT details FROM {$p}wpcap_audit_logs WHERE action='settings_changed' AND audit_id>$p4s_audit_start ORDER BY audit_id DESC LIMIT 1" );
check( 'P4-01: removing it is logged as "removed"', '' === Settings::get( 'acme_api_token' ) && false !== strpos( $p4s_log, '"key":"acme_api_token","secret":true,"new":"removed"' ) );

/* ---- P4-01: migration of a plaintext value stored before ---- */
$p4s_legacy = 'legacy_PlainAcmeValue_5678';
$p4s_raw = get_option( Settings::OPTION, array() );
$p4s_raw['acme_api_token'] = $p4s_legacy;
update_option( Settings::OPTION, $p4s_raw, true );
update_option( Vault::MIGRATED_OPTION, Vault::VERSION, false ); // Already migrated before: the plaintext alone triggers the run.
Settings::flush();
Vault::maybe_migrate();
$p4s_raw = get_option( Settings::OPTION, array() );
check( 'P4-01: a plaintext value is encrypted on the next admin request (Vault::maybe_migrate)', Vault::is_encrypted( $p4s_raw['acme_api_token'] ?? '' ) && false === strpos( (string) wp_json_encode( $p4s_raw ), 'PlainAcmeValue' ) && $p4s_legacy === Settings::secret( 'acme_api_token' ) );
$p4s_audit = (string) $wpdb->get_var( "SELECT details FROM {$p}wpcap_audit_logs WHERE action='settings_secrets_encrypted' AND audit_id>$p4s_audit_start ORDER BY audit_id DESC LIMIT 1" );
check( 'P4-01: the migration is audited by name, without the value', false !== strpos( $p4s_audit, 'acme_api_token' ) && false === strpos( $p4s_audit, 'PlainAcmeValue' ) );
$p4s_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_audit_logs WHERE action='settings_secrets_encrypted' AND audit_id>$p4s_audit_start" );
$p4s_again = Vault::migrate();
check( 'P4-01: the migration is idempotent (nothing re-encrypted, no new audit entry)', 0 === $p4s_again['settings'] && $p4s_raw === get_option( Settings::OPTION, array() ) && $p4s_count === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_audit_logs WHERE action='settings_secrets_encrypted' AND audit_id>$p4s_audit_start" ) );

/* ---- P4-06: dedicated sanitizer ---- */
check( 'P4-06: "ab%41<x>c" is kept exactly', 'ab%41<x>c' === SettingsSchema::check_secret( 'acme_api_token', 'ab%41<x>c' ) );
check( 'P4-06: white space at both ends is trimmed', 'ab%41<x>c' === SettingsSchema::check_secret( 'acme_api_token', "  ab%41<x>c \n" ) );
$p4s_bad = array( "ab\ncd", "ab\rcd", "ab\0cd", "ab\tcd", "ab\x7Fcd" );
$p4s_all_rejected = true;
foreach ( $p4s_bad as $p4s_one ) { $p4s_all_rejected = $p4s_all_rejected && is_wp_error( SettingsSchema::check_secret( 'acme_api_token', $p4s_one ) ); }
check( 'P4-06: CR, LF, NUL, tab and DEL inside a value are errors', $p4s_all_rejected && false !== strpos( SettingsSchema::check_secret( 'acme_api_token', "a\nb" )->get_error_message(), 'Acme API-Token' ) );
check( 'P4-06: at most 4096 bytes', is_string( SettingsSchema::check_secret( 'acme_api_token', str_repeat( 'x', 4096 ) ) ) && is_wp_error( SettingsSchema::check_secret( 'acme_api_token', str_repeat( 'x', 4097 ) ) ) );
check( 'P4-06: non-text values are errors', is_wp_error( SettingsSchema::check_secret( 'acme_api_token', array( 'x' ) ) ) && is_wp_error( SettingsSchema::check_secret( 'acme_api_token', true ) ) );
$p4s_pem = "-----BEGIN CERTIFICATE-----\nMIIB%41<x>\r\n\tabc\n-----END CERTIFICATE-----";
check( 'P4-06: certificate/key files keep their line breaks byte for byte', $p4s_pem === SettingsSchema::check_secret( 'apple_pass_cert', $p4s_pem . "\n" ) && is_wp_error( SettingsSchema::check_secret( 'apple_pass_cert', "a\0b" ) ) );

// Settings screen: byte-exact, or a visible field error and the stored value stays.
$p4s_save = SettingsPage::save( array( 'wpcap_tab' => 'advanced', 'acme_api_token' => 'ab%41<x>c' ) );
check( 'P4-06: settings screen stores "ab%41<x>c" exactly', empty( $p4s_save['errors'] ) && 'ab%41<x>c' === Settings::secret( 'acme_api_token' ) );
$p4s_save = SettingsPage::save( array( 'wpcap_tab' => 'advanced', 'acme_api_token' => "new\r\nvalue" ) );
check( 'P4-06: settings screen rejects CR/LF with a field error and keeps the stored value', ! empty( $p4s_save['field_errors']['acme_api_token'] ) && ! empty( $p4s_save['errors'] ) && 'ab%41<x>c' === Settings::secret( 'acme_api_token' ) && ! in_array( 'acme_api_token', $p4s_save['saved']['secrets_updated'] ?? array(), true ) );

// WP-CLI settings set / get.
$p4s_cli = SettingsCli::set_value( 'acme_api_token', 'cli%41<y>value' );
check( 'P4-06: CLI settings set stores a secret byte for byte and prints only "set"', 'set' === $p4s_cli && 'cli%41<y>value' === Settings::secret( 'acme_api_token' ) && 'set' === SettingsCli::get_value( 'acme_api_token' ) && Vault::is_encrypted( get_option( Settings::OPTION )['acme_api_token'] ?? '' ) );
$p4s_cli = SettingsCli::set_value( 'acme_api_token', "cli\nvalue" );
check( 'P4-06: CLI settings set rejects a line break, nothing stored', is_wp_error( $p4s_cli ) && 'cli%41<y>value' === Settings::secret( 'acme_api_token' ) );

// SMS page (review: sms_http_secret).
$p4s_sms = PassCaptain\Secrets::stored( 'sms_http_secret' );
$p4s_sms_settings = Settings::get( 'sms' );
$p4s_res = PassCaptain\Modules\Sms::save( array( 'sms_http_secret' => 'sms%41<z>secret' ) );
check( 'P4-06: SMS page stores the gateway secret byte for byte', ! is_wp_error( $p4s_res ) && 'sms%41<z>secret' === PassCaptain\Secrets::get( 'sms_http_secret' ) );
$p4s_res = PassCaptain\Modules\Sms::save( array( 'sms_http_secret' => "sms\nsecret" ) );
check( 'P4-06: SMS page rejects a line break with an error, the stored secret stays', is_wp_error( $p4s_res ) && 'sms%41<z>secret' === PassCaptain\Secrets::get( 'sms_http_secret' ) );
PassCaptain\Secrets::set( 'sms_http_secret', false === $p4s_sms ? '' : (string) $p4s_sms );
Settings::update( array( 'sms' => $p4s_sms_settings ) );

// No plaintext anywhere in the audit entries written by this module.
$p4s_details = implode( "\n", (array) $wpdb->get_col( "SELECT details FROM {$p}wpcap_audit_logs WHERE audit_id>$p4s_audit_start" ) );
check( 'P4-01/06: no audit entry of this module contains a secret value', '' !== $p4s_details && false === strpos( $p4s_details, 'SuperSecret' ) && false === strpos( $p4s_details, 'PlainAcmeValue' ) && false === strpos( $p4s_details, 'cli%41' ) && false === strpos( $p4s_details, 'ab%41<x>c' ) );

remove_filter( 'wp_pass_captain_settings_sections_v1', $p4s_sections );
remove_filter( 'wp_pass_captain_settings_defaults_v1', $p4s_defaults );
update_option( Settings::OPTION, $p4s_option, true );
if ( false === $p4s_vault_version ) { delete_option( Vault::MIGRATED_OPTION ); } else { update_option( Vault::MIGRATED_OPTION, $p4s_vault_version, false ); }
Settings::flush();
check( 'P4-01: without the add-on the key is no secret any more', ! Settings::is_secret( 'acme_api_token' ) );
