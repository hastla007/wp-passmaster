<?php
/**
 * WP-CLI for the settings register (SET-PC-12):
 *
 *   wp pass-captain settings list [--search=<text>] [--changed] [--format=<table|json|csv>]
 *   wp pass-captain settings get <key> [--format=<plain|json>]
 *   wp pass-captain settings set <key> <value> [--json] [--confirm=<word>]
 *   wp pass-captain settings reset (<key>... | --section=<id> | --page=<slug> | --all) [--yes]
 *   wp pass-captain settings export [--file=<path>]
 *   wp pass-captain settings import <file> [--dry-run] [--no-mail-templates]
 *   wp pass-captain settings preset <DE|AT|CH|EU|OTHER> [--apply] [--include-legal] [--keys=<keys>] [--yes]
 *
 * Every value goes through SettingsSchema (reported, never clamped); changes are logged with source "cli".
 * Secrets can only be set, never read. delete_data_on_uninstall is switched on only with
 * --confirm=LÖSCHEN (also LOESCHEN or DELETE), switched off without a word (suite standard S10).
 *
 * @package PassCaptain
 */

namespace PassCaptain\Ops;

use PassCaptain\Settings;
use PassCaptain\SettingsManager;
use PassCaptain\SettingsSchema;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class SettingsCli {
	/** Words that confirm switching on data deletion at uninstall (same as SettingsSchema::CONFIRM_WORDS). */
	const DELETE_WORDS = SettingsSchema::CONFIRM_WORDS;

	/**
	 * Whether $word confirms a deletion: LÖSCHEN, LOESCHEN or DELETE in any letter case (multibyte-safe,
	 * so "löschen" counts as on the settings screen; SET-PC-P4-08).
	 */
	public static function confirmed( $word ) {
		return SettingsSchema::confirmed( $word );
	}

	public static function register() {
		if ( ! class_exists( '\WP_CLI' ) ) { return; }
		\WP_CLI::add_command( 'pass-captain settings', __CLASS__, array( 'shortdesc' => 'Lists, reads, changes, resets, exports and imports Pass Captain settings.' ) );
	}

	/* ------------------------------------------------------------------ Testable core */

	/**
	 * Rows for "list".
	 *
	 * @return array[] key, label, value, default, source, changed, legal, storage ('external': stored by an add-on)
	 */
	public static function list_rows( $search = '', $only_changed = false ) {
		$rows = array();
		foreach ( \PassCaptain\Admin\SettingsTools::overview_rows( $search ) as $row ) {
			if ( $only_changed && ! $row['changed'] ) { continue; }
			$rows[] = array( 'key' => $row['key'], 'label' => $row['label'], 'value' => $row['value'], 'default' => $row['default'], 'source' => $row['source'], 'changed' => $row['changed'] ? 'yes' : '', 'legal' => $row['legal'] ? 'yes' : '', 'storage' => $row['external'] ? 'external' : '' );
		}
		return $rows;
	}

	/**
	 * Value of one setting (secrets only as status).
	 *
	 * @return mixed|\WP_Error
	 */
	public static function get_value( $key ) {
		$entry = SettingsSchema::get( $key );
		if ( null === $entry ) { return SettingsSchema::validate( $key, null ); }
		if ( $entry['secret'] ) { return '' !== (string) Settings::secret( $key ) ? 'set' : 'not set'; }
		$external = \PassCaptain\Admin\SettingsPage::external_fields();
		// SET-PC-P1-02: a field an add-on stores itself ('storage' => 'external') is read from the add-on.
		if ( isset( $external[ $key ] ) ) { return \PassCaptain\Admin\SettingsPage::external_value( $key, $external[ $key ] ); }
		return Settings::get( $key );
	}

	/**
	 * Sets one setting after checking it through the register.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $value   Raw value (string from the shell or decoded JSON).
	 * @param string $confirm Confirmation word (only for delete_data_on_uninstall).
	 * @return mixed|\WP_Error Stored value.
	 */
	public static function set_value( $key, $value, $confirm = '' ) {
		$entry = SettingsSchema::get( $key );
		if ( null === $entry ) { return SettingsSchema::validate( $key, $value ); }
		if ( \PassCaptain\NetworkDefaults::is_locked( $key ) ) {
			return new \WP_Error( 'wpcap_setting_forbidden', \PassCaptain\SettingsAccess::message( $key, 'network_locked' ) );
		}
		if ( 'client_ip_header' === $key ) {
			return new \WP_Error( 'wpcap_settings_derived', __( 'Dieser Wert wird aus „Header mit der Client-Adresse“ abgeleitet und kann nicht direkt gesetzt werden.', 'pass-captain' ) );
		}
		if ( 'delete_data_on_uninstall' === $key ) {
			$on = ! empty( $value ) && ! in_array( strtolower( (string) $value ), array( 'no', 'off', 'false', '0' ), true );
			if ( $on && ! self::confirmed( $confirm ) ) {
				return new \WP_Error( 'wpcap_settings_confirm', __( 'Zum Einschalten bitte mit --confirm=LÖSCHEN bestätigen: Beim Löschen des Plugins werden dann alle Daten entfernt.', 'pass-captain' ) );
			}
			$value = $on ? 1 : 0;
		}
		if ( 'bool' === $entry['type'] && is_string( $value ) ) {
			$value = in_array( strtolower( $value ), array( '1', 'yes', 'on', 'true', 'ja' ), true ) ? 1 : 0;
		}
		// Money values are read and written in minor units on the CLI (as "get" prints them).
		if ( 'money' === $entry['type'] && is_string( $value ) && preg_match( '/^\d+$/', trim( $value ) ) ) { $value = (int) trim( $value ); }
		$checked = 'group' === $entry['type'] && is_array( $value ) ? SettingsSchema::check_group( $key, $value ) : SettingsSchema::validate_complete( $key, $value );
		if ( is_wp_error( $checked ) ) { return $checked; }
		$external = \PassCaptain\Admin\SettingsPage::external_fields();
		if ( isset( $external[ $key ] ) ) { return self::set_external( $key, $external[ $key ], $checked ); }
		if ( 'group' === $entry['type'] ) {
			$current = Settings::get( $key );
			$checked = array_merge( is_array( $current ) ? $current : array(), $checked );
		}
		SettingsManager::with_source( 'cli', static function () use ( $key, $checked ) { Settings::update( array( $key => $checked ) ); } );
		return $entry['secret'] ? 'set' : Settings::get( $key );
	}

	/**
	 * SET-PC-P1-02: a checked value of a field an add-on stores itself ('storage' => 'external') is handed to
	 * the add-on like a save of its tab (wp_pass_captain_settings_saved_v1), never written to wpcap_settings.
	 * Without a 'value' callback or a handler of the action the change could neither be stored nor verified:
	 * that is reported instead of claiming success.
	 *
	 * @param string $key     Setting key.
	 * @param array  $def     Field definition (with 'tab').
	 * @param mixed  $checked Checked value.
	 * @return mixed|\WP_Error The value the add-on reports after the save.
	 */
	private static function set_external( $key, array $def, $checked ) {
		if ( ! isset( $def['value'] ) || ! is_callable( $def['value'] ) || ! has_action( 'wp_pass_captain_settings_saved_v1' ) ) {
			/* translators: %s: setting key */
			return new \WP_Error( 'wpcap_settings_external', sprintf( __( '„%s“ speichert eine Erweiterung selbst, sie stellt dafür aber keinen Speicherweg bereit (Rückgabe des Werts und Aktion wp_pass_captain_settings_saved_v1). Der Wert wurde nicht geändert.', 'pass-captain' ), $key ) );
		}
		$before = \PassCaptain\Admin\SettingsPage::external_value( $key, $def );
		SettingsManager::with_source( 'cli', static function () use ( $key, $def, $checked, $before ) {
			/** This action is documented in src/Admin/SettingsPage.php (save()). */
			do_action( 'wp_pass_captain_settings_saved_v1', (string) ( $def['tab'] ?? 'general' ), array( $key => $checked ) );
			$after = \PassCaptain\Admin\SettingsPage::external_value( $key, $def );
			SettingsManager::log_update( array( $key => $before ), array( $key => $after ) );
		} );
		$after = \PassCaptain\Admin\SettingsPage::external_value( $key, $def );
		$same = is_scalar( $after ) && is_scalar( $checked ) ? (string) $after === (string) $checked : wp_json_encode( $after ) === wp_json_encode( $checked );
		if ( ! $same ) {
			/* translators: 1: setting key, 2: value the add-on reports */
			return new \WP_Error( 'wpcap_settings_external_unchanged', sprintf( __( 'Die Erweiterung hat „%1$s“ nicht übernommen; ihr aktueller Wert ist %2$s.', 'pass-captain' ), $key, is_scalar( $after ) ? (string) $after : (string) wp_json_encode( $after ) ) );
		}
		return $after;
	}

	/* ------------------------------------------------------------------ Commands */

	/**
	 * Lists all settings with value, default and source.
	 *
	 * ## OPTIONS
	 *
	 * [--search=<text>]
	 * : Only settings whose key, label, help text or value contains the text.
	 *
	 * [--changed]
	 * : Only settings that differ from their default.
	 *
	 * [--format=<format>]
	 * : table, json or csv.
	 * ---
	 * default: table
	 * ---
	 *
	 * @subcommand list
	 */
	public function list_( $args, $assoc ) {
		$rows = self::list_rows( (string) ( $assoc['search'] ?? '' ), ! empty( $assoc['changed'] ) );
		\WP_CLI\Utils\format_items( (string) ( $assoc['format'] ?? 'table' ), $rows, array( 'key', 'value', 'default', 'source', 'changed', 'legal', 'storage' ) );
	}

	/**
	 * Shows one setting.
	 *
	 * ## OPTIONS
	 *
	 * <key>
	 * : Setting key.
	 *
	 * [--format=<format>]
	 * : plain or json.
	 * ---
	 * default: plain
	 * ---
	 */
	public function get( $args, $assoc ) {
		$value = self::get_value( (string) ( $args[0] ?? '' ) );
		if ( is_wp_error( $value ) ) { \WP_CLI::error( $value->get_error_message() ); }
		\WP_CLI::line( 'json' === ( $assoc['format'] ?? '' ) || is_array( $value ) ? (string) wp_json_encode( $value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) : (string) $value );
	}

	/**
	 * Changes one setting (checked like on the settings screen).
	 *
	 * ## OPTIONS
	 *
	 * <key>
	 * : Setting key.
	 *
	 * <value>
	 * : New value.
	 *
	 * [--json]
	 * : Read the value as JSON (lists and grouped settings).
	 *
	 * [--confirm=<word>]
	 * : LÖSCHEN to switch on data deletion at uninstall.
	 */
	public function set( $args, $assoc ) {
		$value = (string) ( $args[1] ?? '' );
		if ( ! empty( $assoc['json'] ) ) {
			$value = json_decode( $value, true );
			if ( null === $value ) { \WP_CLI::error( 'Invalid JSON.' ); }
		}
		$result = self::set_value( (string) ( $args[0] ?? '' ), $value, (string) ( $assoc['confirm'] ?? '' ) );
		if ( is_wp_error( $result ) ) { \WP_CLI::error( $result->get_error_message() ); }
		\WP_CLI::success( is_array( $result ) ? (string) wp_json_encode( $result, JSON_UNESCAPED_UNICODE ) : (string) $result );
	}

	/**
	 * Resets settings to their defaults (secrets and the uninstall choice are never reset).
	 *
	 * ## OPTIONS
	 *
	 * [<key>...]
	 * : Keys to reset.
	 *
	 * [--section=<id>]
	 * : Every setting of a section of the settings screen.
	 *
	 * [--page=<slug>]
	 * : Every setting of a module page.
	 *
	 * [--all]
	 * : Every setting.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 */
	public function reset( $args, $assoc ) {
		$keys = array();
		if ( ! empty( $assoc['all'] ) ) {
			$keys = SettingsManager::scope_keys( 'all' );
		} elseif ( ! empty( $assoc['section'] ) ) {
			$keys = SettingsManager::scope_keys( 'section:' . sanitize_key( (string) $assoc['section'] ) );
		} elseif ( ! empty( $assoc['page'] ) ) {
			$keys = SettingsManager::scope_keys( 'page:' . sanitize_key( (string) $assoc['page'] ) );
		} else {
			foreach ( $args as $key ) { $keys = array_merge( $keys, SettingsManager::scope_keys( 'key:' . (string) $key ) ); }
		}
		if ( ! $keys ) { \WP_CLI::error( 'No setting to reset.' ); }
		\WP_CLI::confirm( sprintf( 'Reset %d setting(s) to their defaults?', count( $keys ) ), $assoc );
		$result = SettingsManager::with_source( 'cli', static function () use ( $keys ) { return SettingsManager::reset( $keys ); } );
		if ( is_wp_error( $result ) ) { \WP_CLI::error( $result->get_error_message() ); }
		\WP_CLI::success( sprintf( '%d setting(s) changed.', count( $result ) ) );
	}

	/**
	 * Exports the settings as JSON (without secrets).
	 *
	 * ## OPTIONS
	 *
	 * [--file=<path>]
	 * : Write to this file instead of the output.
	 */
	public function export( $args, $assoc ) {
		$json = (string) wp_json_encode( SettingsManager::export(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		\PassCaptain\Audit::record( 'settings_exported', 'settings', 0, array( 'source' => 'cli' ) );
		if ( empty( $assoc['file'] ) ) { \WP_CLI::line( $json ); return; }
		if ( false === file_put_contents( (string) $assoc['file'], $json ) ) { \WP_CLI::error( 'Could not write the file.' ); } // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- CLI output file.
		\WP_CLI::success( 'Exported to ' . $assoc['file'] );
	}

	/**
	 * Imports settings from an export file; shows the changes first.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Export file.
	 *
	 * [--dry-run]
	 * : Only show the changes.
	 *
	 * [--no-mail-templates]
	 * : Keep the current mail templates.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 */
	public function import( $args, $assoc ) {
		$content = is_readable( (string) ( $args[0] ?? '' ) ) ? (string) file_get_contents( (string) $args[0] ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local CLI input.
		$preview = SettingsManager::preview( $content );
		if ( is_wp_error( $preview ) ) { \WP_CLI::error( $preview->get_error_message() ); }
		$rows = array();
		foreach ( $preview['rows'] as $row ) {
			if ( ! $row['changed'] && '' === $row['error'] ) { continue; }
			list( $old, $new ) = \PassCaptain\Admin\SettingsTools::value_pair( $row['key'], $row['old'], $row['new'] );
			$rows[] = array( 'key' => $row['key'], 'old' => $old, 'new' => '' !== $row['error'] ? 'ERROR: ' . $row['error'] : $new, 'legal' => $row['legal'] ? 'yes' : '' );
		}
		if ( $rows ) { \WP_CLI\Utils\format_items( 'table', $rows, array( 'key', 'old', 'new', 'legal' ) ); }
		if ( $preview['errors'] ) { \WP_CLI::error( sprintf( '%d invalid value(s); nothing imported.', $preview['errors'] ) ); }
		if ( ! empty( $assoc['dry-run'] ) ) { \WP_CLI::success( sprintf( '%d change(s) would be imported.', $preview['changes'] ) ); return; }
		\WP_CLI::confirm( sprintf( 'Import %d change(s)?', $preview['changes'] ), $assoc );
		$result = SettingsManager::import( $content, empty( $assoc['no-mail-templates'] ) );
		if ( is_wp_error( $result ) ) { \WP_CLI::error( $result->get_error_message() ); }
		\WP_CLI::success( sprintf( '%d setting(s) changed, %d mail template(s) imported.', count( $result['changed'] ), $result['mail_templates'] ) );
	}

	/**
	 * Proposal of a country preset for the CLI (testable without WP-CLI; SET-PC-P3-07): every changing row
	 * with its review flag and error, and which rows --apply would store. Values flagged for legal review
	 * are only applied with $include_legal (as in the admin screen, where they are not pre-selected); rows
	 * with an error are never applied or counted.
	 *
	 * @param string        $country       Preset code.
	 * @param bool          $include_legal Also apply values flagged "Rechtsprüfung".
	 * @param string[]|null $only_keys     Restrict to these keys (--keys); null = all.
	 * @return array|\WP_Error review, note, rows (key, old, new, legal, error, action), apply, skipped_legal, errors
	 */
	public static function preset_plan( $country, $include_legal = false, $only_keys = null ) {
		$country = strtoupper( (string) $country );
		$diff = \PassCaptain\CountryPresets::diff( $country );
		if ( is_wp_error( $diff ) ) { return $diff; }
		$preset = \PassCaptain\CountryPresets::all()[ $country ];
		$currency = \PassCaptain\CountryPresets::currency( $country );
		$plan = array(
			'review' => (string) ( \PassCaptain\CountryPresets::review_labels()[ $preset['review'] ] ?? $preset['review'] ),
			'note' => (string) $preset['note'],
			'rows' => array(),
			'apply' => array(),
			'skipped_legal' => array(),
			'errors' => array(),
		);
		foreach ( $diff as $row ) {
			if ( is_array( $only_keys ) && ! in_array( $row['key'], $only_keys, true ) ) { continue; }
			list( $old, $new ) = \PassCaptain\Admin\SettingsTools::value_pair( $row['key'], $row['old'], $row['new'], $currency );
			if ( '' !== $row['error'] ) {
				$action = 'error';
				$plan['errors'][] = $row['key'];
			} elseif ( $row['legal'] && ! $include_legal ) {
				$action = 'skip (legal review)';
				$plan['skipped_legal'][] = $row['key'];
			} else {
				$action = 'apply';
				$plan['apply'][] = $row['key'];
			}
			$plan['rows'][] = array( 'key' => $row['key'], 'old' => $old, 'new' => '' !== $row['error'] ? '' : $new, 'legal' => $row['legal'] ? 'yes' : '', 'error' => $row['error'], 'action' => $action );
		}
		return $plan;
	}

	/**
	 * Shows (and with --apply applies) a country preset as a proposal with before/after.
	 *
	 * Values flagged "legal" (Rechtsprüfung) are only applied with --include-legal, after they have been
	 * reviewed; the skipped keys are listed.
	 *
	 * ## OPTIONS
	 *
	 * <country>
	 * : DE, AT, CH, EU or OTHER.
	 *
	 * [--apply]
	 * : Store the proposed values (without --include-legal only those without legal flag).
	 *
	 * [--include-legal]
	 * : Also store values flagged for legal review.
	 *
	 * [--keys=<keys>]
	 * : Only these settings (comma-separated keys).
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 */
	public function preset( $args, $assoc ) {
		if ( ! class_exists( \PassCaptain\CountryPresets::class ) ) { \WP_CLI::error( 'Country presets are not available.' ); }
		$country = strtoupper( (string) ( $args[0] ?? '' ) );
		$only = isset( $assoc['keys'] ) ? array_values( array_filter( array_map( 'trim', explode( ',', (string) $assoc['keys'] ) ) ) ) : null;
		$plan = self::preset_plan( $country, ! empty( $assoc['include-legal'] ), $only );
		if ( is_wp_error( $plan ) ) { \WP_CLI::error( $plan->get_error_message() ); }
		\WP_CLI::line( sprintf( 'Preset %s: %s', $country, $plan['review'] ) );
		if ( '' !== $plan['note'] ) { \WP_CLI::line( $plan['note'] ); }
		if ( ! $plan['rows'] ) { \WP_CLI::success( 'Nothing to change.' ); return; }
		\WP_CLI\Utils\format_items( 'table', $plan['rows'], array( 'key', 'old', 'new', 'legal', 'error', 'action' ) );
		if ( $plan['skipped_legal'] ) {
			\WP_CLI::warning( sprintf( 'Not applied without --include-legal (legal review needed): %s', implode( ', ', $plan['skipped_legal'] ) ) );
		}
		if ( $plan['errors'] ) { \WP_CLI::warning( sprintf( 'Invalid, never applied: %s', implode( ', ', $plan['errors'] ) ) ); }
		if ( empty( $assoc['apply'] ) ) { \WP_CLI::line( 'Proposal only; run again with --apply to store it.' ); return; }
		if ( ! $plan['apply'] ) { \WP_CLI::success( 'Nothing to apply.' ); return; }
		\WP_CLI::confirm( sprintf( 'Apply %d value(s) of preset %s (%s)?', count( $plan['apply'] ), $country, implode( ', ', $plan['apply'] ) ), $assoc );
		$keys = $plan['apply'];
		$result = SettingsManager::with_source( 'cli', static function () use ( $country, $keys ) { return \PassCaptain\CountryPresets::apply( $country, $keys ); } );
		if ( is_wp_error( $result ) ) { \WP_CLI::error( $result->get_error_message() ); }
		\WP_CLI::success( sprintf( '%d value(s) applied.', count( $result ) ) . ( $plan['skipped_legal'] ? ' Skipped (legal review): ' . implode( ', ', $plan['skipped_legal'] ) . '.' : '' ) );
	}
}
