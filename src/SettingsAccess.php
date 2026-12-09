<?php
/**
 * Who may change which setting (SET-PC-27, owner decision E6 of 30.11.2026).
 *
 * The Pass Captain settings screens (core settings, tools tab, module settings pages) need the capability
 * wpcap_manage_settings; administrators (manage_options) always may. Single values with the register
 * attribute 'capability' => 'manage_options' (SettingsSchema::capability_of(): secrets, retention periods,
 * uninstall choice, module switches, local fiscal service, proxy trust, access-protection policy) stay
 * administrator-only: the forms show them read-only, and saving, import, reset and presets refuse them
 * server-side even when a value is posted. On a multisite network a value locked in the network defaults
 * (NetworkDefaults, SET-PC-30) cannot be changed on a site at all (also not by WP-CLI).
 *
 * @package PassCaptain
 */

namespace PassCaptain;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class SettingsAccess {
	/** Capability of the settings screens. */
	const CAP = Capabilities::MANAGE_SETTINGS;

	/** Capability of administrator-only values. */
	const ADMIN_CAP = 'manage_options';

	/** Hooks: administrators always hold wpcap_manage_settings (also before the one-time role grant ran). */
	public static function register() {
		add_filter( 'user_has_cap', array( __CLASS__, 'imply_for_administrators' ), 10, 1 );
	}

	/**
	 * user_has_cap: whoever holds manage_options also holds wpcap_manage_settings, so the menu entry and the
	 * pages of the settings show for administrators even when their role was never upgraded.
	 *
	 * @param array $allcaps Capabilities of the user.
	 * @return array
	 */
	public static function imply_for_administrators( $allcaps ) {
		$allcaps = is_array( $allcaps ) ? $allcaps : array();
		if ( ! empty( $allcaps[ self::ADMIN_CAP ] ) ) { $allcaps[ self::CAP ] = true; }
		return $allcaps;
	}

	/** Whether the current person may open the settings screens (wpcap_manage_settings or administrator). */
	public static function can_manage() {
		return current_user_can( self::CAP ) || current_user_can( self::ADMIN_CAP );
	}

	/** Whether the current person holds a capability; wpcap_manage_settings is implied by manage_options. */
	public static function user_can( $capability ) {
		$capability = (string) $capability;
		if ( self::CAP === $capability ) { return self::can_manage(); }
		return current_user_can( $capability );
	}

	/**
	 * Why a setting cannot be changed here: 'network_locked', 'admin_only' or '' (changeable).
	 *
	 * @param string $key               Setting key.
	 * @param bool   $check_capability  false for WP-CLI and code (only the network lock applies).
	 */
	public static function refusal( $key, $check_capability = true ) {
		$key = (string) $key;
		if ( NetworkDefaults::is_locked( $key ) ) { return 'network_locked'; }
		if ( ! $check_capability ) { return ''; }
		$entry = SettingsSchema::get( $key );
		$capability = null !== $entry ? (string) $entry['capability'] : self::CAP;
		return self::user_can( $capability ) ? '' : 'admin_only';
	}

	/** Whether the current person may change the setting. */
	public static function can_edit( $key, $check_capability = true ) {
		return '' === self::refusal( $key, $check_capability );
	}

	/**
	 * Group fields that decide where an administrator-only secret is sent: setting => [field => secret].
	 * SET-PC-P4 review: the generic SMS gateway sends sms_http_secret as auth header to sms.http_endpoint, so
	 * whoever moves the endpoint receives the secret – that change needs the secret's capability.
	 */
	const SECRET_DESTINATIONS = array(
		'sms' => array( 'http_endpoint' => 'sms_http_secret' ),
	);

	/**
	 * 'secret_destination' when $value would send a stored administrator-only secret to a new destination and
	 * the current person is no administrator, else ''. Clearing the destination is allowed (nothing is sent).
	 *
	 * @param string $key              Setting key.
	 * @param mixed  $value            Value about to be stored.
	 * @param bool   $check_capability false for WP-CLI and code.
	 */
	public static function destination_refusal( $key, $value, $check_capability = true ) {
		$key = (string) $key;
		if ( ! $check_capability || ! isset( self::SECRET_DESTINATIONS[ $key ] ) || current_user_can( self::ADMIN_CAP ) ) { return ''; }
		$current = Settings::get( $key );
		foreach ( self::SECRET_DESTINATIONS[ $key ] as $field => $secret ) {
			$new = is_array( $value ) && is_scalar( $value[ $field ] ?? null ) ? trim( (string) $value[ $field ] ) : '';
			$old = is_array( $current ) && is_scalar( $current[ $field ] ?? null ) ? trim( (string) $current[ $field ] ) : '';
			if ( '' === $new || $new === $old ) { continue; }
			if ( '' !== (string) Secrets::get( $secret ) ) { return 'secret_destination'; }
		}
		return '';
	}

	/** Message for a refusal reason. */
	public static function message( $key, $reason ) {
		$entry = SettingsSchema::get( $key );
		$label = null !== $entry && '' !== $entry['label'] ? $entry['label'] : (string) $key;
		if ( 'network_locked' === $reason ) {
			/* translators: %s: setting label */
			return sprintf( __( '„%s“ ist in den Netzwerk-Vorgaben gesperrt und kann auf dieser Website nicht geändert werden.', 'pass-captain' ), $label );
		}
		if ( 'secret_destination' === $reason ) {
			/* translators: %s: setting label */
			return sprintf( __( '„%s“: Wohin die hinterlegten Zugangsdaten gesendet werden (Endpunkt), dürfen nur Administrator:innen ändern.', 'pass-captain' ), $label );
		}
		/* translators: %s: setting label */
		return sprintf( __( '„%s“ dürfen nur Administrator:innen ändern.', 'pass-captain' ), $label );
	}

	/** Short note next to a read-only field. */
	public static function note( $reason ) {
		return 'network_locked' === $reason
			? __( 'Netzwerkweit festgelegt: Diesen Wert legt die Netzwerk-Verwaltung fest.', 'pass-captain' )
			: __( 'Nur Administrator:innen können diesen Wert ändern.', 'pass-captain' );
	}

	/**
	 * Checks values about to be saved: every key the current person may not change and whose value differs
	 * from the current one is an error. Unchanged values pass (forms post read-only values unchanged).
	 *
	 * @param array $values           key => value to store.
	 * @param bool  $check_capability false for WP-CLI and code.
	 * @return true|\WP_Error
	 */
	public static function check( array $values, $check_capability = true ) {
		$current = Settings::all();
		$messages = array();
		foreach ( $values as $key => $value ) {
			$reason = self::refusal( (string) $key, $check_capability );
			if ( '' === $reason ) { $reason = self::destination_refusal( (string) $key, $value, $check_capability ); }
			if ( '' === $reason ) { continue; }
			if ( ! Settings::is_secret( (string) $key ) && self::same( $current[ $key ] ?? null, $value ) ) { continue; }
			$messages[] = self::message( (string) $key, $reason );
		}
		if ( ! $messages ) { return true; }
		return new \WP_Error( 'wpcap_setting_forbidden', implode( ' ', $messages ), array( 'status' => 403, 'messages' => $messages ) );
	}

	/** Loose comparison (1/'1'/true alike, lists structurally). */
	public static function same( $a, $b ) {
		if ( is_array( $a ) || is_array( $b ) ) { return wp_json_encode( $a ) === wp_json_encode( $b ); }
		return (string) ( is_bool( $a ) ? (int) $a : $a ) === (string) ( is_bool( $b ) ? (int) $b : $b );
	}

	/**
	 * WordPress roles of this site for role fields (SET-PC-27: selection instead of free text): slug => name.
	 * Without the WordPress role registry (early calls) the plugin's role packages and the administrator.
	 *
	 * @return array<string,string>
	 */
	public static function role_options() {
		$roles = array();
		if ( function_exists( 'wp_roles' ) ) {
			$registry = wp_roles();
			$names = $registry instanceof \WP_Roles ? (array) $registry->get_names() : array();
			foreach ( $names as $slug => $name ) {
				$roles[ (string) $slug ] = function_exists( 'translate_user_role' ) ? translate_user_role( (string) $name ) : (string) $name;
			}
		}
		if ( ! $roles ) {
			$roles['administrator'] = __( 'Administrator', 'pass-captain' );
			foreach ( Installer::role_definitions() as $slug => $definition ) { $roles[ $slug ] = Installer::role_label( $slug ); }
		}
		return $roles;
	}
}
