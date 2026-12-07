<?php
/**
 * SET-PC-26: templates for fiscal profiles per country and sales channel.
 *
 * A template only pre-fills the technical fields of a profile (rule-set key and version, additional
 * adapter capabilities, outage policy) when an administrator saves a profile with it
 * (Modules\Fiscalization::save_profile(), input "template"). It never sets status, environment, legal
 * reference or the review: activating a production profile stays bound to the explicit review mark
 * (review_attested, rule-set version and legal reference entered by the reviewer). Explicit input wins
 * over the template; the template id is stored in profile_data.template.
 *
 * The built-in templates follow the capability vocabulary of docs/fiscalization-scope-at-de-hu.md
 * (examples, not a legal determination; Rechtsprüfung je Land). They carry no rule-set version, so a
 * reviewer has to enter the reviewed version. Add-ons add, change or remove templates with the filter
 * wp_pass_captain_fiscal_profile_templates_v1.
 *
 * @package PassCaptain
 */

namespace PassCaptain\Fiscalization;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release. The filter
 * wp_pass_captain_fiscal_profile_templates_v1 is the public interface.
 */
final class ProfileTemplates {
	/** Channels of a profile (Modules\Fiscalization::save_profile()). */
	const CHANNELS = array( 'pos', 'woocommerce', 'native' );

	/** Built-in templates (see the class comment). */
	private static function builtin() {
		$note = __( 'Vorschlag aus der Fähigkeitsliste der Dokumentation, keine rechtliche Festlegung. Rechtsprüfung je Land: Regelwerksversion, Rechtsreferenz und Prüfvermerk trägt die prüfende Person ein.', 'pass-captain' );
		return array(
			'at_rksv_pos' => array(
				'label' => __( 'Österreich – Registrierkasse (RKSV), Kasse', 'pass-captain' ),
				'country' => 'AT',
				'channel' => 'pos',
				'ruleset_key' => 'at_rksv',
				'ruleset_version' => '',
				'required_capabilities' => array( 'receipt_qr_payload', 'signature_chain', 'journal_export' ),
				'offline_policy' => 'stop_sale',
				'note' => $note,
			),
			'de_kassensichv_pos' => array(
				'label' => __( 'Deutschland – TSE (KassenSichV), Kasse', 'pass-captain' ),
				'country' => 'DE',
				'channel' => 'pos',
				'ruleset_key' => 'de_kassensichv',
				'ruleset_version' => '',
				'required_capabilities' => array( 'transaction_start', 'transaction_finish', 'transaction_cancel', 'receipt_qr_payload', 'tse_export' ),
				'offline_policy' => 'stop_sale',
				'note' => $note,
			),
			'hu_nav_receipts_pos' => array(
				'label' => __( 'Ungarn – Belegdatenmeldung (NAV), Kasse', 'pass-captain' ),
				'country' => 'HU',
				'channel' => 'pos',
				'ruleset_key' => 'hu_nav',
				'ruleset_version' => '',
				'required_capabilities' => array( 'daily_report_submit', 'daily_report_correct', 'report_status', 'receipt_series_range', 'currency_breakdown' ),
				'offline_policy' => 'stop_sale',
				'note' => $note,
			),
		);
	}

	/**
	 * Every template (built-in plus filter), normalised: id => [id, label, country ('' = any), channel
	 * ('' = any), ruleset_key, ruleset_version, required_capabilities, offline_policy ('' = not set), note].
	 * Unknown keys (also status, environment, legal_reference or a review) are dropped.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function all() {
		/**
		 * Templates for fiscal profiles per country and channel (SET-PC-26). Add, change or remove
		 * entries; a template only pre-fills rule-set key/version, additional adapter capabilities and the
		 * outage policy. It cannot activate a profile or set its legal reference or review.
		 *
		 * @param array $templates id => array( label, country, channel, ruleset_key, ruleset_version,
		 *                         required_capabilities, offline_policy, note ).
		 */
		$raw = apply_filters( 'wp_pass_captain_fiscal_profile_templates_v1', self::builtin() );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $id => $template ) {
			$id = sanitize_key( (string) $id );
			if ( '' === $id || ! is_array( $template ) ) { continue; }
			$country = strtoupper( (string) ( $template['country'] ?? '' ) );
			$channel = sanitize_key( (string) ( $template['channel'] ?? '' ) );
			$policy = sanitize_key( (string) ( $template['offline_policy'] ?? '' ) );
			if ( ( '' !== $country && ! preg_match( '/^[A-Z]{2}$/', $country ) ) || ( '' !== $channel && ! in_array( $channel, self::CHANNELS, true ) ) || ( '' !== $policy && ! in_array( $policy, array( 'stop_sale', 'provider_buffered' ), true ) ) ) { continue; }
			$capabilities = is_array( $template['required_capabilities'] ?? null ) ? $template['required_capabilities'] : preg_split( '/[,\s]+/', (string) ( $template['required_capabilities'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY );
			$out[ $id ] = array(
				'id' => $id,
				'label' => '' !== trim( (string) ( $template['label'] ?? '' ) ) ? sanitize_text_field( (string) $template['label'] ) : $id,
				'country' => $country,
				'channel' => $channel,
				'ruleset_key' => sanitize_key( (string) ( $template['ruleset_key'] ?? '' ) ),
				'ruleset_version' => sanitize_text_field( (string) ( $template['ruleset_version'] ?? '' ) ),
				'required_capabilities' => array_values( array_unique( array_filter( array_map( 'sanitize_key', array_map( 'strval', array_filter( (array) $capabilities, 'is_scalar' ) ) ) ) ) ),
				'offline_policy' => $policy,
				'note' => sanitize_text_field( (string) ( $template['note'] ?? '' ) ),
			);
		}
		return $out;
	}

	/** One template or null. */
	public static function get( $id ) {
		return self::all()[ sanitize_key( (string) $id ) ] ?? null;
	}

	/**
	 * Templates usable for a seller country (and a channel; '' = every channel).
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function for_scope( $country, $channel = '' ) {
		$country = strtoupper( (string) $country );
		$channel = sanitize_key( (string) $channel );
		return array_filter( self::all(), static function ( $template ) use ( $country, $channel ) {
			return ( '' === $template['country'] || $template['country'] === $country ) && ( '' === $channel || '' === $template['channel'] || $template['channel'] === $channel );
		} );
	}

	/**
	 * Applies a template to profile input: empty fields are filled, explicit input wins. A template of
	 * another country or channel is refused.
	 *
	 * @param string $id      Template id.
	 * @param array  $input   save_profile() input.
	 * @param string $country Seller country.
	 * @return array|\WP_Error Input with the template applied (profile_data.template set).
	 */
	public static function apply( $id, array $input, $country ) {
		$template = self::get( $id );
		if ( ! $template ) { return new \WP_Error( 'wpcap_fiscal_template_unknown', __( 'Die Profilvorlage ist unbekannt.', 'pass-captain' ), array( 'status' => 400 ) ); }
		$channel = sanitize_key( (string) ( $input['channel'] ?? '' ) );
		if ( '' === $channel ) { $channel = $template['channel']; }
		if ( ( '' !== $template['country'] && strtoupper( (string) $country ) !== $template['country'] ) || ( '' !== $template['channel'] && $channel !== $template['channel'] ) ) {
			return new \WP_Error( 'wpcap_fiscal_template_scope', __( 'Die Profilvorlage passt nicht zu Land oder Kanal des Profils.', 'pass-captain' ), array( 'status' => 400 ) );
		}
		$input['channel'] = $channel;
		foreach ( array( 'ruleset_key', 'ruleset_version' ) as $key ) {
			if ( '' === trim( (string) ( $input[ $key ] ?? '' ) ) ) { $input[ $key ] = $template[ $key ]; }
		}
		$given = $input['required_capabilities'] ?? '';
		if ( ( is_array( $given ) && ! $given ) || ( ! is_array( $given ) && '' === trim( (string) $given ) ) ) { $input['required_capabilities'] = $template['required_capabilities']; }
		if ( '' === trim( (string) ( $input['offline_policy'] ?? '' ) ) ) {
			if ( '' !== $template['offline_policy'] ) { $input['offline_policy'] = $template['offline_policy']; } else { unset( $input['offline_policy'] ); }
		}
		$data = is_array( $input['profile_data'] ?? null ) ? $input['profile_data'] : array();
		$data['template'] = $template['id'];
		$input['profile_data'] = $data;
		return $input;
	}
}
