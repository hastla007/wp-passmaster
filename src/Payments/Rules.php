<?php
/**
 * Payment method rules (SET-PC-40): limit a payment method by event, order amount, currency and billing country.
 *
 * Setting payment_rules, one rule per line:
 *   <provider> | events=12,15 | min=10,00 | max=500 | currency=EUR,CHF | countries=DE,AT
 * Every condition is optional; a method without a rule is allowed everywhere. Several lines for the same
 * method are alternatives (one matching line allows it). Amounts are in the order currency (major units,
 * read with that currency's decimals, e.g. 0 for JPY, 3 for KWD); `currency` limits the rule to orders in
 * these currencies (empty = any).
 * The event card hides methods that cannot apply to its event; the checkout checks the finished order
 * (amount, currency, events, billing country) and refuses a method whose rules do not match.
 * Fail closed: a rule with `countries` never matches an order without a known billing country (no
 * collected billing address), a rule with `currency` never matches an order without currency.
 *
 * @package PassCaptain
 */

namespace PassCaptain\Payments;

use PassCaptain\Settings;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class Rules {
	/** ISO 3166-1 alpha-2 country codes (officially assigned, plus XK for Kosovo as used by payment providers). */
	const COUNTRY_CODES = 'AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS XK YE YT ZA ZM ZW';

	/**
	 * Parses the setting text.
	 *
	 * SET-PC-P2-03: a country that is no ISO 3166 alpha-2 code, an event entry that is no number and a
	 * minimum above the maximum make the text invalid (strict, when saving). Read at runtime ($strict = false),
	 * such a line never matches, so a mistyped restriction never widens the rule to "all".
	 *
	 * @param string $text   Setting value.
	 * @param bool   $strict Report invalid entries (true) or keep the line as never matching (false).
	 * @return array<string, array[]>|\WP_Error provider => list of rules {events[], min, max, currencies[], countries[]}.
	 */
	public static function parse( $text, $strict = true ) {
		$rules = array();
		$iso = array_flip( explode( ' ', self::COUNTRY_CODES ) );
		foreach ( preg_split( '/\R/', (string) $text ) as $n => $line ) {
			$line = trim( $line );
			if ( '' === $line || 0 === strpos( $line, '#' ) ) { continue; }
			$parts = array_map( 'trim', explode( '|', $line ) );
			$provider = sanitize_key( array_shift( $parts ) );
			if ( '' === $provider ) { return self::error( $n ); }
			$rule = array( 'events' => array(), 'min' => null, 'max' => null, 'currencies' => array(), 'countries' => array() );
			$problem = '';
			foreach ( $parts as $part ) {
				if ( '' === $part ) { continue; }
				if ( ! preg_match( '/^(events|min|max|currency|countries)\s*=\s*(.+)$/i', $part, $m ) ) { return self::error( $n ); }
				$key = strtolower( $m[1] );
				$value = trim( $m[2] );
				$items = array_values( array_filter( array_map( 'trim', (array) preg_split( '/[\s,;]+/', $value ) ), static fn( $item ) => '' !== $item ) );
				if ( 'events' === $key ) {
					foreach ( $items as $item ) {
						/* translators: %s: invalid event entry */
						if ( ! ctype_digit( $item ) || 0 === (int) $item ) { $problem = '' !== $problem ? $problem : sprintf( __( '„%s“ ist keine Event-ID (nur Zahlen).', 'pass-captain' ), $item ); }
					}
					$rule['events'] = array_values( array_filter( array_map( 'absint', $items ) ) );
				} elseif ( 'currency' === $key ) {
					// ISO 4217 codes; an invalid code makes the line unreadable (no silent widening).
					$codes = array_values( array_unique( array_map( 'strtoupper', $items ) ) );
					foreach ( $codes as $code ) {
						if ( ! preg_match( '/^[A-Z]{3}$/', $code ) ) { return self::error( $n ); }
					}
					$rule['currencies'] = $codes;
				} elseif ( 'countries' === $key ) {
					$codes = array_values( array_unique( array_map( 'strtoupper', $items ) ) );
					foreach ( $codes as $code ) {
						/* translators: %s: invalid country code */
						if ( ! isset( $iso[ $code ] ) ) { $problem = '' !== $problem ? $problem : sprintf( __( '„%s“ ist kein Ländercode nach ISO 3166 (zwei Buchstaben, z. B. DE).', 'pass-captain' ), $code ); }
					}
					$rule['countries'] = array_values( array_filter( $codes, static function ( $code ) use ( $iso ) { return isset( $iso[ $code ] ); } ) );
				} else {
					// Syntax check only; the amount is read in the order currency (decimals) when the rule is applied.
					if ( null === \PassCaptain\Admin\Forms::parse_money( $value, 3 ) ) { return self::error( $n ); }
					$rule[ $key ] = $value;
				}
			}
			if ( null !== $rule['min'] && null !== $rule['max'] && \PassCaptain\Admin\Forms::parse_money( $rule['min'], 3 ) > \PassCaptain\Admin\Forms::parse_money( $rule['max'], 3 ) ) {
				$problem = '' !== $problem ? $problem : __( 'Der Mindestbetrag (min) ist größer als der Höchstbetrag (max); die Zahlungsart wäre nie verfügbar.', 'pass-captain' );
			}
			if ( '' !== $problem ) {
				if ( $strict ) { return self::error( $n, $problem ); }
				$rule['never'] = true;
			}
			$rules[ $provider ][] = $rule;
		}
		return $rules;
	}

	private static function error( $line_index, $problem = '' ) {
		if ( '' !== $problem ) {
			/* translators: 1: line number, 2: what is wrong */
			return new \WP_Error( 'wpcap_payment_rules', sprintf( __( 'Zahlungsart-Regeln, Zeile %1$d: %2$s', 'pass-captain' ), (int) $line_index + 1, $problem ) );
		}
		/* translators: %d: line number */
		return new \WP_Error( 'wpcap_payment_rules', sprintf( __( 'Zahlungsart-Regeln: Zeile %d ist nicht lesbar. Format: Zahlungsart | events=1,2 | min=10,00 | max=500 | currency=EUR,CHF | countries=DE,AT', 'pass-captain' ), (int) $line_index + 1 ) );
	}

	/**
	 * Settings screen, import and WP-CLI (sanitize callback): an unreadable or invalid line and an unknown payment
	 * method are reported, the stored rules stay (SET-PC-P2-03).
	 */
	public static function sanitize_setting( $value ) {
		$parsed = self::parse( (string) $value );
		if ( is_wp_error( $parsed ) ) { return $parsed; }
		$known = array_keys( Registry::all() );
		$unknown = array_diff( array_keys( $parsed ), $known );
		if ( $unknown ) {
			/* translators: 1: unknown payment method ids, 2: known payment method ids */
			return new \WP_Error( 'wpcap_payment_rules_provider', sprintf( __( 'Zahlungsart-Regeln: Unbekannte Zahlungsart „%1$s“. Bekannt sind: %2$s.', 'pass-captain' ), implode( '“, „', $unknown ), implode( ', ', $known ) ) );
		}
		return (string) $value;
	}

	/** Parsed rules of the setting (invalid text = no rules). */
	public static function all() {
		$rules = self::parse( (string) Settings::get( 'payment_rules', '' ), false );
		$rules = is_wp_error( $rules ) ? array() : $rules;
		/**
		 * Payment method rules (SET-PC-40).
		 *
		 * @param array $rules provider => list of {events, min, max, currencies, countries}.
		 */
		return (array) apply_filters( 'wp_pass_captain_payment_rules_v1', $rules );
	}

	/**
	 * Whether a payment method may be used.
	 *
	 * @param string $provider Payment method id.
	 * @param array  $context  event_ids (int[]), total_minor (int|null), currency (string), country (string). Keys that
	 *                         are missing (event card before the order exists) are not checked; a present but empty
	 *                         country or currency does not match a rule with that condition (fail closed).
	 */
	public static function allows( $provider, array $context ) {
		$rules = self::all();
		if ( empty( $rules[ $provider ] ) ) { return true; }
		$events = array_map( 'intval', (array) ( $context['event_ids'] ?? array() ) );
		$total = isset( $context['total_minor'] ) ? (int) $context['total_minor'] : null;
		$country = array_key_exists( 'country', $context ) ? strtoupper( trim( (string) $context['country'] ) ) : null;
		$currency = array_key_exists( 'currency', $context ) ? strtoupper( trim( (string) $context['currency'] ) ) : null;
		$decimals = \PassCaptain\Admin\Forms::currency_decimals( (string) ( $context['currency'] ?? '' ) );
		$amount = static function ( $value ) use ( $decimals ) {
			if ( null === $value ) { return null; }
			if ( is_int( $value ) ) { return $value; } // Filtered rules may already carry minor units.
			$minor = \PassCaptain\Admin\Forms::parse_money( (string) $value, $decimals );
			return null === $minor ? null : (int) $minor;
		};
		foreach ( $rules[ $provider ] as $rule ) {
			if ( ! empty( $rule['never'] ) ) { continue; } // Invalid restriction stored before SET-PC-P2-03: fail closed.
			$min = $amount( $rule['min'] );
			$max = $amount( $rule['max'] );
			// A limit that cannot be read in the order currency (e.g. max=99.99 for JPY) never widens the rule.
			if ( ( null !== $rule['min'] && null === $min ) || ( null !== $rule['max'] && null === $max ) ) { continue; }
			$rule['min'] = $min;
			$rule['max'] = $max;
			if ( $rule['events'] && $events && array_diff( $events, $rule['events'] ) ) { continue; }
			if ( null !== $total && null !== $rule['min'] && $total < $rule['min'] ) { continue; }
			if ( null !== $total && null !== $rule['max'] && $total > $rule['max'] ) { continue; }
			if ( ! empty( $rule['currencies'] ) && null !== $currency && ! in_array( $currency, (array) $rule['currencies'], true ) ) { continue; }
			// Unknown billing country (no billing address collected): a country rule does not match.
			if ( $rule['countries'] && null !== $country && ! in_array( $country, $rule['countries'], true ) ) { continue; }
			return true;
		}
		return false;
	}

	/** Filters a list of gateways (id => gateway) by the rules. */
	public static function filter( array $gateways, array $context ) {
		foreach ( array_keys( $gateways ) as $id ) {
			if ( ! self::allows( (string) $id, $context ) ) { unset( $gateways[ $id ] ); }
		}
		return $gateways;
	}

	/** Context of a stored order: events of its lines, total and billing country. */
	public static function order_context( $order_id ) {
		global $wpdb;
		$order = \PassCaptain\Orders::get( (int) $order_id );
		if ( ! $order ) { return array(); }
		$events = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT o.event_id FROM {$wpdb->prefix}wpcap_order_items i JOIN {$wpdb->prefix}wpcap_ticket_types t ON t.ticket_type_id=i.ticket_type_id JOIN {$wpdb->prefix}wpcap_occurrences o ON o.occurrence_id=t.occurrence_id WHERE i.order_id=%d", (int) $order_id ) ) );
		$billing = \PassCaptain\Billing::for_order( $order );
		return array( 'event_ids' => $events, 'total_minor' => (int) $order->total_minor, 'currency' => (string) $order->currency, 'country' => (string) ( $billing['country'] ?? '' ) );
	}
}
