<?php
/**
 * Network admin page "Pass Captain – Netzwerk-Vorgaben" (SET-PC-30, owner decision E7 of 30.11.2026).
 *
 * Network administrators (manage_network_options) choose, per setting of the register, a value for new
 * sites ("Vorgabe") and can lock it network-wide ("Sperren"). Storage and effect: PassCaptain\NetworkDefaults.
 * Existing sites are never changed from here; distributing values to them is an add-on feature that hooks
 * into wp_pass_captain_network_settings_saved_v1 and may render its own controls below the form through
 * wp_pass_captain_network_settings_form_v1.
 *
 * The page sits in the network menu of Pass Captain when the plugin is network activated (Ops\Network),
 * otherwise under Network admin → Settings.
 *
 * @package PassCaptain
 */

namespace PassCaptain\Admin;

use PassCaptain\NetworkDefaults;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class NetworkSettingsPage {
	const SLUG = 'wpcap-network-settings';
	const CAP = 'manage_network_options';
	const ACTION = 'wpcap_network_settings';

	public static function register() {
		if ( ! NetworkDefaults::available() ) { return; }
		add_action( 'network_admin_menu', array( __CLASS__, 'add_menu' ), 20 );
		add_action( 'network_admin_edit_' . self::ACTION, array( __CLASS__, 'handle_save' ) );
	}

	public static function add_menu() {
		$parent = \PassCaptain\Ops\Network::network_active() ? \PassCaptain\Ops\Network::SLUG : 'settings.php';
		add_submenu_page( $parent, __( 'Pass Captain – Netzwerk-Vorgaben', 'pass-captain' ), __( 'Netzwerk-Vorgaben', 'pass-captain' ), self::CAP, self::SLUG, array( __CLASS__, 'render' ) );
	}

	/** URL of the page in the network admin. */
	public static function url( array $args = array() ) {
		$parent = \PassCaptain\Ops\Network::network_active() ? 'admin.php' : 'settings.php';
		$base = function_exists( 'network_admin_url' ) ? network_admin_url( $parent ) : admin_url( $parent );
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), $base );
	}

	/** network_admin_edit_ handler: checks capability and nonce, saves, redirects back. */
	public static function handle_save() {
		if ( ! current_user_can( self::CAP ) ) { wp_die( esc_html__( 'Keine Berechtigung.', 'pass-captain' ), 403 ); }
		check_admin_referer( self::ACTION );
		$result = self::save_request( (array) wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every value is checked through the settings register.
		$args = is_wp_error( $result ) ? array( 'wpcap_error' => rawurlencode( $result->get_error_message() ) ) : array( 'updated' => 1 );
		Forms::redirect( self::url( $args ) );
	}

	/**
	 * Saves the posted form (testable without HTTP). Fields: set[key] (preset this value), values[key],
	 * locked[key]; a lock without "set" is ignored.
	 *
	 * @param array $in Form data.
	 * @return array|\WP_Error Stored data.
	 */
	public static function save_request( array $in ) {
		if ( ! current_user_can( self::CAP ) ) { return Forms::forbidden(); }
		$set = is_array( $in['set'] ?? null ) ? $in['set'] : array();
		$raw = is_array( $in['values'] ?? null ) ? $in['values'] : array();
		$lock = is_array( $in['locked'] ?? null ) ? $in['locked'] : array();
		$eligible = NetworkDefaults::eligible();
		$values = array();
		foreach ( $set as $key => $flag ) {
			$key = sanitize_key( (string) $key );
			if ( empty( $flag ) || ! isset( $eligible[ $key ] ) ) { continue; }
			$type = $eligible[ $key ]['type'];
			if ( 'bool' === $type ) {
				$values[ $key ] = empty( $raw[ $key ] ) ? 0 : 1;
			} elseif ( 'roles' === $type ) {
				$values[ $key ] = is_array( $raw[ $key ] ?? null ) ? $raw[ $key ] : array();
			} else {
				$values[ $key ] = $raw[ $key ] ?? '';
			}
		}
		$locked = array();
		foreach ( $lock as $key => $flag ) {
			$key = sanitize_key( (string) $key );
			if ( ! empty( $flag ) && array_key_exists( $key, $values ) ) { $locked[] = $key; }
		}
		return NetworkDefaults::save( $values, $locked );
	}

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) { wp_die( esc_html__( 'Keine Berechtigung.', 'pass-captain' ), 403 ); }
		echo self::render_html( $_GET ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.Security.NonceVerification.Recommended -- escaped in render_html(); read-only status parameters.
	}

	/**
	 * Markup of the page (escaped).
	 *
	 * @param array $query Request parameters (updated, wpcap_error).
	 */
	public static function render_html( array $query = array() ) {
		$data = NetworkDefaults::get();
		$eligible = NetworkDefaults::eligible();
		$tabs = SettingsPage::tabs();
		$html = '<div class="wrap wpcap-admin"><h1>' . esc_html__( 'Pass Captain – Netzwerk-Vorgaben', 'pass-captain' ) . '</h1>';
		if ( ! empty( $query['updated'] ) ) {
			$html .= '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Netzwerk-Vorgaben gespeichert.', 'pass-captain' ) . '</p></div>';
		}
		if ( ! empty( $query['wpcap_error'] ) && is_scalar( $query['wpcap_error'] ) ) {
			$html .= '<div class="notice notice-error"><p>' . esc_html( sanitize_text_field( rawurldecode( (string) $query['wpcap_error'] ) ) ) . '</p></div>';
		}
		$html .= '<p>' . esc_html__( 'Lege hier Werte fest, mit denen Pass Captain auf neuen Websites des Netzwerks startet. Sie werden einmal übernommen, wenn Pass Captain auf einer Website zum ersten Mal eingerichtet wird (auch bei später angelegten Websites). Bestehende Websites behalten ihre Werte.', 'pass-captain' ) . '</p>';
		$html .= '<p>' . esc_html__( '„Sperren“ legt einen Wert netzwerkweit fest: Er gilt sofort auf allen Websites, dort sehen ihn die Administrator:innen nur lesend, und Speichern, Import, Zurücksetzen, Länderprofile und WP-CLI auf der Website ändern ihn nicht. Geheimnisse (Zugangsdaten), Listen und die Wahl „Daten beim Löschen entfernen“ lassen sich hier nicht vorgeben.', 'pass-captain' ) . '</p>';
		$html .= '<p class="description">' . esc_html__( 'Die Vorgaben auf bestehende Websites zu verteilen ist nicht Teil von Pass Captain; eine Erweiterung kann das anbieten.', 'pass-captain' ) . '</p>';
		$action = function_exists( 'network_admin_url' ) ? network_admin_url( 'edit.php?action=' . self::ACTION ) : admin_url( 'edit.php?action=' . self::ACTION );
		$html .= '<form method="post" action="' . esc_url( $action ) . '">' . wp_nonce_field( self::ACTION, '_wpnonce', true, false );
		$by_tab = array();
		foreach ( $eligible as $key => $entry ) { $by_tab[ '' !== $entry['tab'] ? $entry['tab'] : 'general' ][ $key ] = $entry; }
		foreach ( $by_tab as $tab => $entries ) {
			$count = count( array_intersect_key( $data['values'], $entries ) );
			$title = $tabs[ $tab ] ?? $tab;
			/* translators: 1: settings tab, 2: number of preset values */
			$html .= '<details class="wpcap-network-tab"' . ( $count ? ' open' : '' ) . '><summary><strong>' . esc_html( sprintf( __( '%1$s (%2$d vorgegeben)', 'pass-captain' ), $title, $count ) ) . '</strong></summary>';
			$html .= '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Einstellung', 'pass-captain' ) . '</th><th scope="col">' . esc_html__( 'Vorgeben', 'pass-captain' ) . '</th><th scope="col">' . esc_html__( 'Wert für neue Websites', 'pass-captain' ) . '</th><th scope="col">' . esc_html__( 'Sperren', 'pass-captain' ) . '</th></tr></thead><tbody>';
			foreach ( $entries as $key => $entry ) {
				$has = array_key_exists( $key, $data['values'] );
				$value = $has ? $data['values'][ $key ] : $entry['default'];
				$id = 'wpcap-net-' . $key;
				$label = '' !== $entry['label'] ? $entry['label'] : $key;
				$html .= '<tr data-key="' . esc_attr( $key ) . '"><td><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>' . ( $entry['legal'] ? ' <span class="wpcap-badge">' . esc_html__( 'Rechtsprüfung', 'pass-captain' ) . '</span>' : '' ) . '<br><code>' . esc_html( $key ) . '</code></td>';
				/* translators: %s: setting label */
				$html .= '<td><input type="checkbox" name="' . esc_attr( 'set[' . $key . ']' ) . '" value="1"' . checked( $has, true, false ) . ' aria-label="' . esc_attr( sprintf( __( '„%s“ vorgeben', 'pass-captain' ), $label ) ) . '"></td>';
				$html .= '<td>' . self::input( $key, $entry, $value, $id ) . '</td>';
				/* translators: %s: setting label */
				$html .= '<td><input type="checkbox" name="' . esc_attr( 'locked[' . $key . ']' ) . '" value="1"' . checked( in_array( $key, $data['locked'], true ), true, false ) . ' aria-label="' . esc_attr( sprintf( __( '„%s“ netzwerkweit sperren', 'pass-captain' ), $label ) ) . '"></td></tr>';
			}
			$html .= '</tbody></table></details>';
		}
		$html .= '<p><button type="submit" class="button button-primary">' . esc_html__( 'Netzwerk-Vorgaben speichern', 'pass-captain' ) . '</button></p></form>';
		ob_start();
		/**
		 * SET-PC-30: below the network defaults form, e.g. for an add-on's "distribute to existing sites" controls.
		 *
		 * @param array $data Network defaults: values, locked, updated_at, updated_by.
		 */
		do_action( 'wp_pass_captain_network_settings_form_v1', $data );
		$html .= (string) ob_get_clean();
		return $html . '</div>';
	}

	/** Input of one value (name values[key]). */
	private static function input( $key, array $entry, $value, $id ) {
		$name = 'values[' . $key . ']';
		switch ( $entry['type'] ) {
			case 'bool':
				return '<label><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1"' . checked( ! empty( $value ), true, false ) . '> ' . esc_html__( 'Aktiv', 'pass-captain' ) . '</label>';
			case 'int':
				return '<input type="number" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" min="' . esc_attr( (string) $entry['min'] ) . '"' . ( PHP_INT_MAX !== $entry['max'] ? ' max="' . esc_attr( (string) $entry['max'] ) . '"' : '' ) . ' value="' . esc_attr( (string) (int) $value ) . '">';
			case 'choice':
			case 'country':
				$options = 'country' === $entry['type'] ? \PassCaptain\Billing::builtin_countries() : (array) $entry['options'];
				$out = '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">';
				foreach ( $options as $option => $text ) {
					$out .= '<option value="' . esc_attr( (string) $option ) . '"' . selected( (string) $option, is_scalar( $value ) ? (string) $value : '', false ) . '>' . esc_html( (string) $text ) . '</option>';
				}
				return $out . '</select>';
			case 'roles':
				$chosen = array_filter( array_map( 'trim', explode( ',', is_scalar( $value ) ? (string) $value : '' ) ) );
				$out = '<fieldset id="' . esc_attr( $id ) . '">';
				foreach ( \PassCaptain\SettingsAccess::role_options() as $slug => $role ) {
					$out .= '<label style="display:block"><input type="checkbox" name="' . esc_attr( $name . '[]' ) . '" value="' . esc_attr( $slug ) . '"' . checked( in_array( (string) $slug, $chosen, true ), true, false ) . '> ' . esc_html( $role ) . '</label>';
				}
				return $out . '</fieldset>';
			case 'textarea':
			case 'html':
				return '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" class="large-text" rows="3">' . esc_textarea( is_scalar( $value ) ? (string) $value : '' ) . '</textarea>';
			case 'money':
				return '<input type="text" inputmode="decimal" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" size="10" value="' . esc_attr( Forms::money_input( (int) $value, 2 ) ) . '">';
			default:
				return '<input type="text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" class="regular-text" value="' . esc_attr( is_scalar( $value ) ? (string) $value : '' ) . '">';
		}
	}
}
