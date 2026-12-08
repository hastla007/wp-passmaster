<?php
/**
 * Settings register (SET-PC-01): one description per setting as the single source for forms, validation,
 * export/import, reset, WP-CLI and the change log.
 *
 * Every key of Settings::defaults() is described by an entry:
 *   key, type, default, min/max, max_length (text/textarea: longer is an error), options, tab, section, page,
 *   label, help, legal (needs legal review),
 *   secret, country (a built-in country preset proposes a value, SET-PC-02), capability, source (core|module|addon),
 *   internal (no form field, maintained by the plugin), fields (sub-fields of a group setting).
 *
 * Sources, in this order: the core settings screen (Admin\SettingsPage::all_sections(), including the
 * sections of Security\Policy and add-ons), the modules (optional static settings_schema(): key => entry),
 * the internal keys below, then the filter wp_pass_captain_settings_schema_v1. A key without any
 * description gets a generic entry with described = false; the test zz_set_pc_01 keeps that list empty
 * except for the documented backlog.
 *
 * validate() reports instead of correcting silently: a number outside its limits or an unknown choice is
 * a WP_Error with a message naming the field, never clamped to the nearest allowed value.
 *
 * @package PassCaptain
 */

namespace PassCaptain;

if ( ! defined( 'ABSPATH' ) ) { exit; }

final class SettingsSchema {
	/** Entry types the register knows (form field types of Admin\SettingsPage plus group). */
	const TYPES = array( 'int', 'bool', 'choice', 'text', 'textarea', 'html', 'money', 'secret', 'email', 'iban', 'bic', 'currency', 'currencies', 'country', 'countries', 'url', 'prefix', 'roles', 'providers', 'modules', 'list', 'group' );

	/**
	 * SET-PC-27 (owner decision E6, 30.11.2026): values only administrators (manage_options) may change, also
	 * when a person holds wpcap_manage_settings: the uninstall choice, retention periods, module switches,
	 * the local fiscal service, proxy trust and the access-protection policy (audit of read access, MFA,
	 * support access). Secrets are always administrator-only. An entry can name its own 'capability'.
	 */
	const ADMIN_ONLY = array(
		'delete_data_on_uninstall', 'fiscal_allow_local_service', 'disabled_modules', 'hidden_modules',
		'trusted_proxies', 'trusted_proxy_header', 'client_ip_header',
		'attendee_retention_days', 'log_retention_days',
		'audit_read_access', 'audit_read_limit_per_hour', 'support_mask_pii', 'staff_single_session', 'support_access_max_hours',
		'mfa_settings', 'mfa_secrets', 'mfa_exports', 'mfa_roles', 'mfa_bulk', 'mfa_api_keys',
		// SET-PC-05: the box office fiscal lock (countries) and the cash confirmation; the box office page and
		// the per-country confirmation are administrator-only as well.
		'boxoffice_fiscal_required_countries', 'boxoffice_cash_confirmed',
	);

	/**
	 * Settings whose value has legal weight (texts with paragraphs of law, invoice data, retention, tax):
	 * shown with the note "Rechtsprüfung" and never changed silently by a country preset (SET-PC-02/-04).
	 */
	const LEGAL = array(
		'terms_text', 'consumer_info_text', 'legal_texts', 'require_terms', 'withdrawal_notice', 'withdrawal_notice_text',
		'withdrawal_right_text', 'seller_name', 'seller_address', 'seller_vat_id', 'seller_tax_number', 'seller_country',
		'seller_small_business', 'seller_small_business_note', 'invoice_prefix', 'credit_note_prefix',
		'billing_required_threshold_minor', 'billing_required_threshold_by_currency', 'auto_invoice', 'retention_financial_years', 'retention_order_years',
		'service_fee_tax', 'service_fee_tax_class', 'service_fee_tax_rate', 'service_fee_refund', 'voucher_default_purpose',
		'datev_chart', 'datev_contra_account', 'fiscal_allow_local_service', 'reschedule_refund_request',
		'boxoffice_receipt_prefix', 'boxoffice_receipt_footer', 'partners', 'sms',
		// SET-PC-05: countries with a box office fiscal lock (cash register law per country).
		'boxoffice_fiscal_required_countries',
		// SET-PC-42: Swiss QR-bill on invoices.
		'swiss_qr_bill',
		// SET-PC-15/-18/-37/-03: service date fallback, minimum age rule, DATEV accounts, number patterns.
		'invoice_service_date_fallback', 'default_min_age', 'min_age_checkbox', 'min_age_notice_text', 'datev_accounts',
		'invoice_number_pattern', 'invoice_number_digits', 'invoice_number_start', 'invoice_number_yearly',
		'credit_number_pattern', 'credit_number_digits', 'credit_number_start', 'credit_number_yearly',
		'receipt_number_pattern', 'receipt_number_digits', 'receipt_number_start', 'receipt_number_yearly',
		'settlement_number_pattern', 'settlement_number_digits', 'settlement_number_start', 'settlement_number_yearly',
		'self_billing_number_pattern', 'self_billing_number_digits', 'self_billing_number_start', 'self_billing_number_yearly',
		// SET-PC-P3-01: a general deletion period for attendee data (data protection), never pre-selected by a preset.
		'attendee_retention_days',
		// Marketing opt-in at purchase (consent wording, owner decision 30.11.2026).
		'marketing_optin', 'marketing_optin_text',
		// SET-PC-23: cash rounding per currency at the box office (Rechtsprüfung, Steuerberatung).
		'boxoffice_cash_rounding',
		// SET-PC-16 buyer self-cancellation: deadline, cancellation fee and note (owner decision 30.11.2026).
		'portal_self_cancel', 'portal_cancel_hours', 'portal_cancel_fee_type', 'portal_cancel_fee_minor', 'portal_cancel_fee_percent', 'portal_cancel_note',
		// SET-PC-14: invoice layout and mandatory data (footer, payment term, seller identifiers, language per country).
		'invoice_layout',
		// SET-PC-17: additional consent checkboxes in the checkout (wording, required flag).
		'checkout_consents',
	);

	/** @var array|null Per-request cache of all(). */
	private static $cache = null;

	/** @var string[]|null Per-request cache of secret_keys() (built with all()). */
	private static $secret_cache = null;

	/** @var bool True while all() builds the register (secret_keys() then answers without it). */
	private static $building = false;

	/** Drops the per-request cache (settings or locale changed). */
	public static function flush() {
		self::$cache = null;
		self::$secret_cache = null;
	}

	/**
	 * Keys of every entry marked secret (SET-PC-P4-01; Settings::secret_keys() adds them to the declared
	 * secrets). Empty while the register is being built, so a filter that asks for secrets meanwhile gets
	 * the declared ones only instead of recursing.
	 *
	 * @return string[]
	 */
	public static function secret_keys() {
		if ( self::$building ) { return array(); }
		if ( null === self::$cache || null === self::$secret_cache ) {
			$keys = array();
			foreach ( self::all() as $key => $entry ) {
				if ( ! empty( $entry['secret'] ) ) { $keys[] = (string) $key; }
			}
			self::$secret_cache = $keys;
		}
		return self::$secret_cache;
	}

	/**
	 * Every described setting: key => entry (see class comment). Built once per request.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function all() {
		if ( null !== self::$cache ) { return self::$cache; }
		$defaults = Settings::defaults(); // May flush this cache when the defaults phase changed.
		self::$building = true;
		try {
			$entries = self::build( $defaults );
		} finally {
			self::$building = false;
		}
		self::$cache = $entries;
		self::$secret_cache = null;
		return $entries;
	}

	/**
	 * Builds the register (see all()).
	 *
	 * @param array $defaults Settings::defaults().
	 * @return array<string, array<string, mixed>>
	 */
	private static function build( array $defaults ) {
		$entries = array();
		foreach ( Admin\SettingsPage::all_sections() as $section_id => $section ) {
			foreach ( (array) ( $section['fields'] ?? array() ) as $key => $def ) {
				if ( ! array_key_exists( $key, $defaults ) || isset( $entries[ $key ] ) || ! is_array( $def ) ) { continue; }
				$entries[ $key ] = self::normalize(
					$key,
					$def + array(
						'tab' => (string) ( $section['tab'] ?? 'general' ),
						'section' => (string) $section_id,
						'page' => 'settings',
						'source' => empty( $section['addon'] ) ? 'core' : 'addon',
					),
					$defaults[ $key ]
				);
			}
		}
		foreach ( Modules::classes() as $class ) {
			if ( ! Modules::provides( $class, 'settings_schema' ) ) { continue; }
			foreach ( (array) $class::settings_schema() as $key => $def ) {
				if ( ! array_key_exists( $key, $defaults ) || isset( $entries[ $key ] ) || ! is_array( $def ) ) { continue; }
				$entries[ $key ] = self::normalize( $key, $def + array( 'source' => 'module', 'module' => $class ), $defaults[ $key ] );
			}
		}
		foreach ( self::internal() as $key => $def ) {
			if ( array_key_exists( $key, $defaults ) && ! isset( $entries[ $key ] ) ) {
				$entries[ $key ] = self::normalize( $key, $def + array( 'internal' => true, 'source' => 'core' ), $defaults[ $key ] );
			}
		}
		/**
		 * Settings register (SET-PC-01): add entries for add-on settings or add help to existing entries.
		 * Type, default, secret and limits of existing entries cannot be changed; keys outside
		 * Settings::defaults() are ignored (register new keys with wp_pass_captain_settings_defaults_v1).
		 *
		 * @param array $entries key => entry.
		 */
		$filtered = function_exists( 'apply_filters' ) ? apply_filters( 'wp_pass_captain_settings_schema_v1', $entries ) : $entries;
		if ( is_array( $filtered ) ) {
			foreach ( $filtered as $key => $def ) {
				$key = (string) $key;
				if ( ! array_key_exists( $key, $defaults ) || ! is_array( $def ) ) { continue; }
				if ( isset( $entries[ $key ] ) ) {
					// Only texts and flags can be added to an existing entry.
					foreach ( array( 'label', 'help' ) as $text ) {
						if ( '' === $entries[ $key ][ $text ] && isset( $def[ $text ] ) && is_string( $def[ $text ] ) ) { $entries[ $key ][ $text ] = $def[ $text ]; }
					}
					continue;
				}
				$entries[ $key ] = self::normalize( $key, $def + array( 'source' => 'addon' ), $defaults[ $key ] );
			}
		}
		foreach ( $defaults as $key => $fallback ) {
			if ( ! isset( $entries[ $key ] ) ) {
				$entries[ $key ] = self::normalize( (string) $key, array( 'described' => false, 'source' => 'unknown' ), $fallback );
			}
		}
		return $entries;
	}

	/** One entry or null for an unknown key. */
	public static function get( $key ) {
		$all = self::all();
		return $all[ (string) $key ] ?? null;
	}

	/** Keys without a description (label and help); the test keeps this list to the documented backlog. */
	public static function undescribed() {
		return array_keys( array_filter( self::all(), static function ( $entry ) { return empty( $entry['described'] ); } ) );
	}

	/**
	 * Checks one value against its entry. Reports instead of correcting: out-of-range numbers, unknown
	 * choices, malformed amounts and addresses are errors naming the field.
	 *
	 * @param string $key   Setting key.
	 * @param mixed  $value Submitted value (form input, CLI or import).
	 * @return mixed|\WP_Error The value to store or an error.
	 */
	public static function validate( $key, $value ) {
		$entry = self::get( $key );
		if ( null === $entry ) {
			/* translators: %s: setting key */
			return new \WP_Error( 'wpcap_setting_unknown', sprintf( __( 'Unbekannte Einstellung „%s“.', 'pass-captain' ), (string) $key ) );
		}
		return self::check_value( $entry, $value, (string) $key );
	}

	/**
	 * Checks the sub-values of a group setting against the field descriptions of its entry (SET-PC-01:
	 * module pages validate through the register, no form checks on its own). Only submitted fields are
	 * checked; fields without a description pass unchanged, unless the group has a fixed set of sub-keys
	 * (its default) and the field is not one of them: such unknown sub-keys are dropped (SET-PC-P4-05, e.g.
	 * from an import or WP-CLI). The group's own sanitize callback normalises the rest as its form does.
	 *
	 * @param string $key Group setting key (e.g. 'waitlist').
	 * @param array  $raw Submitted sub-values.
	 * @return array|\WP_Error Checked sub-values, or one error listing every invalid field.
	 */
	public static function check_group( $key, array $raw ) {
		$entry = self::get( $key );
		if ( null === $entry ) { return self::validate( $key, $raw ); }
		$out = array();
		$errors = array();
		$known = is_array( $entry['default'] ) && $entry['default'] && array_keys( $entry['default'] ) !== range( 0, count( $entry['default'] ) - 1 ) ? $entry['default'] : null;
		foreach ( $raw as $field => $value ) {
			$def = $entry['fields'][ $field ] ?? null;
			if ( ! is_array( $def ) ) {
				if ( null !== $known && ! array_key_exists( $field, $known ) ) { continue; } // Unknown sub-key (SET-PC-P4-05).
				$out[ $field ] = $value;
				continue;
			}
			$sub = self::normalize( (string) $field, $def, $entry['default'][ $field ] ?? null );
			// An emptied number field means "back to the default", as on the core settings screen.
			if ( 'int' === $sub['type'] && ( null === $value || '' === $value ) ) { $value = $sub['default'] ?? $sub['min']; }
			$checked = self::check_value( $sub, $value, (string) $field );
			if ( is_wp_error( $checked ) ) { $errors[] = $checked->get_error_message(); continue; }
			$out[ $field ] = $checked;
		}
		if ( $errors ) { return new \WP_Error( 'wpcap_setting_invalid', implode( ' ', $errors ), array( 'messages' => $errors ) ); }
		if ( $entry['sanitize'] ) { // A group's own sanitize callback (e.g. legal texts) also applies outside its form.
			$out = call_user_func( $entry['sanitize'], $out, Settings::get( $key ) );
			if ( is_wp_error( $out ) ) { return $out; }
		}
		return self::guard( (string) $key, $out, Settings::get( $key ), array( 'source' => 'other' ) );
	}

	/**
	 * Checks several top-level settings at once (module forms, CLI, import).
	 *
	 * @param array $raw key => submitted value.
	 * @return array|\WP_Error key => value to store, or one error listing every invalid field.
	 */
	public static function check_many( array $raw ) {
		$out = array();
		$errors = array();
		foreach ( $raw as $key => $value ) {
			$entry = self::get( $key );
			$checked = null !== $entry && 'group' === $entry['type'] && is_array( $value ) ? self::check_group( (string) $key, $value ) : self::validate( (string) $key, $value );
			if ( is_wp_error( $checked ) ) { $errors[] = $checked->get_error_message(); continue; }
			$out[ $key ] = $checked;
		}
		return $errors ? new \WP_Error( 'wpcap_setting_invalid', implode( ' ', $errors ), array( 'messages' => $errors ) ) : $out;
	}

	/**
	 * Full check outside the settings screen (import, presets, WP-CLI): validate() plus the field's own
	 * sanitize callback, as the settings screen applies it.
	 *
	 * @return mixed|\WP_Error
	 */
	public static function validate_complete( $key, $value ) {
		$checked = self::validate( $key, $value );
		if ( is_wp_error( $checked ) ) { return $checked; }
		$entry = self::get( $key );
		if ( $entry && $entry['sanitize'] ) {
			$clean = call_user_func( $entry['sanitize'], $checked, Settings::get( $key ) );
			if ( is_wp_error( $clean ) ) { return $clean; }
			$checked = $clean;
		}
		return self::guard( (string) $key, $checked, Settings::get( $key ), array( 'source' => 'other' ) );
	}

	/**
	 * Longest text (characters, HTML included) of a legal/HTML text field and of each language in legal_texts
	 * (SET-PC-P6-01): all of them live in the autoloaded option wpcap_settings, read on every request.
	 */
	const HTML_MAX = 20000;

	/** Words that confirm an irreversible deletion (any letter case, multibyte-safe). */
	const CONFIRM_WORDS = array( 'LÖSCHEN', 'LOESCHEN', 'DELETE' );

	/** Whether $word is one of CONFIRM_WORDS (trimmed, mb_strtoupper; SET-PC-P4-08). */
	public static function confirmed( $word ) {
		return is_scalar( $word ) && in_array( mb_strtoupper( trim( (string) $word ), 'UTF-8' ), self::CONFIRM_WORDS, true );
	}

	/**
	 * Rules that depend on the current value or on who makes the change, applied after validate() on every
	 * way in: settings screen (source 'page'), import, WP-CLI and country presets (validate_complete()).
	 *
	 * - retention_financial_years (SET-PC-P4-02): minimum per seller country; shortening the period only on
	 *   the settings screen with a typed confirmation (Privacy\FinancialRetention).
	 * - HTML texts and legal_texts per language (SET-PC-P6-01): at most HTML_MAX characters.
	 * - fiscal_allow_local_service (SET-PC-P4-09): on a network only super admins switch it on
	 *   (Fiscalization\ProviderHttp::may_enable_local_service()).
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $value   Checked value.
	 * @param mixed  $old     Current value.
	 * @param array  $context source ('page' or other), confirmed (typed confirmation on the settings screen).
	 * @return mixed|\WP_Error The value to store or an error.
	 */
	public static function guard( $key, $value, $old, array $context = array() ) {
		$source = (string) ( $context['source'] ?? '' );
		if ( Privacy\FinancialRetention::KEY === $key ) {
			return Privacy\FinancialRetention::check( $value, $old, ! empty( $context['confirmed'] ), $source );
		}
		$too_long = self::too_long( $key, $value );
		if ( is_wp_error( $too_long ) ) { return $too_long; }
		if ( 'fiscal_allow_local_service' === $key && ! empty( $value ) && empty( $old ) && ! Fiscalization\ProviderHttp::may_enable_local_service() ) {
			return new \WP_Error( 'wpcap_setting_network_only', __( '„Lokalen Fiskaldienst erlauben“ kann in einem Netzwerk nur ein Netzwerk-Admin einschalten (oder die Konstante WPCAP_FISCAL_ALLOW_LOCAL_SERVICE in der wp-config.php).', 'pass-captain' ) );
		}
		return $value;
	}

	/** Error when an HTML text or a language of legal_texts exceeds HTML_MAX characters (SET-PC-P6-01), else null. */
	private static function too_long( $key, $value ) {
		$entry = self::get( $key );
		if ( null === $entry ) { return null; }
		$texts = array();
		if ( 'html' === $entry['type'] && is_scalar( $value ) ) {
			$texts[ $entry['label'] ] = (string) $value;
		} elseif ( 'legal_texts' === $key && is_array( $value ) ) {
			$fields = Admin\SettingsPage::field_definitions();
			foreach ( $value as $locale => $per_locale ) {
				foreach ( is_array( $per_locale ) ? $per_locale : array() as $text_key => $text ) {
					$label = '';
					foreach ( $fields as $section ) {
						if ( isset( $section['fields'][ $text_key ]['label'] ) ) { $label = (string) $section['fields'][ $text_key ]['label']; break; }
					}
					$texts[ ( '' !== $label ? $label : (string) $text_key ) . ' (' . $locale . ')' ] = is_scalar( $text ) ? (string) $text : '';
				}
			}
		}
		foreach ( $texts as $label => $text ) {
			$length = mb_strlen( $text, 'UTF-8' );
			if ( $length > self::HTML_MAX ) {
				/* translators: 1: field label, 2: length of the text, 3: largest allowed length */
				return new \WP_Error( 'wpcap_setting_too_long', sprintf( __( '„%1$s“ ist zu lang (%2$s Zeichen, höchstens %3$s). Längere Texte bitte auf einer eigenen Seite veröffentlichen und hier verlinken.', 'pass-captain' ), $label, number_format_i18n( $length ), number_format_i18n( self::HTML_MAX ) ) );
			}
		}
		return null;
	}

	/** Longest secret (bytes) of a single-line secret (SET-PC-P4-06). */
	const SECRET_MAX = 4096;

	/** Longest secret (bytes) of a multi-line secret (certificates, key files; as the Wallet page). */
	const SECRET_MULTILINE_MAX = 20000;

	/** Secrets that hold a file (PEM, JSON) and may contain line breaks and tabs. */
	const MULTILINE_SECRETS = array( 'apple_pass_cert', 'apple_pass_key', 'apple_wwdr_cert', 'google_wallet_service_account' );

	/**
	 * Checks a secret (SET-PC-P4-06) for the settings screen, the SMS page, WP-CLI and the register. Only
	 * white space at both ends is removed; everything else is kept byte for byte (no sanitize_text_field(),
	 * which drops "%xx" and "<…>" parts). A value with control characters (line break, NUL, …; in a
	 * multi-line secret only line breaks and tabs are allowed) or above the length limit is an error,
	 * never shortened or changed silently.
	 *
	 * @param string $key   Setting key.
	 * @param mixed  $value Submitted value.
	 * @param string $label Field label for the message ('' = from the register, else the key).
	 * @return string|\WP_Error The value to store ('' = remove) or an error.
	 */
	public static function check_secret( $key, $value, $label = '' ) {
		if ( '' === $label ) {
			$entry = self::$building ? null : self::get( $key );
			$label = $entry && '' !== $entry['label'] ? $entry['label'] : (string) $key;
		}
		if ( null === $value ) { return ''; }
		if ( ! is_scalar( $value ) || is_bool( $value ) ) {
			/* translators: %s: field label */
			return new \WP_Error( 'wpcap_setting_secret_type', sprintf( __( '„%s“ muss ein einzelner Text sein.', 'pass-captain' ), $label ) );
		}
		$value = trim( (string) $value );
		$multiline = in_array( (string) $key, self::MULTILINE_SECRETS, true );
		if ( preg_match( $multiline ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/', $value ) ) {
			/* translators: %s: field label */
			return new \WP_Error( 'wpcap_setting_secret_chars', sprintf( __( '„%s“ enthält einen Zeilenumbruch oder ein anderes Steuerzeichen und wurde nicht gespeichert. Bitte den Wert ohne diese Zeichen erneut eingeben.', 'pass-captain' ), $label ) );
		}
		$max = $multiline ? self::SECRET_MULTILINE_MAX : self::SECRET_MAX;
		if ( strlen( $value ) > $max ) {
			/* translators: 1: field label, 2: length of the value, 3: largest allowed length */
			return new \WP_Error( 'wpcap_setting_secret_length', sprintf( __( '„%1$s“ ist zu lang (%2$s Zeichen, höchstens %3$s) und wurde nicht gespeichert.', 'pass-captain' ), $label, number_format_i18n( strlen( $value ) ), number_format_i18n( $max ) ) );
		}
		return $value;
	}

	/** Checks one value against a (sub-)entry; see validate(). */
	private static function check_value( array $entry, $value, $key ) {
		$label = '' !== $entry['label'] ? $entry['label'] : (string) $key;
		switch ( $entry['type'] ) {
			case 'int':
				if ( is_bool( $value ) || ! is_scalar( $value ) || ! preg_match( '/^\s*-?\d+\s*$/', (string) $value ) ) {
					/* translators: %s: field label */
					return new \WP_Error( 'wpcap_setting_int', sprintf( __( '„%s“ muss eine ganze Zahl sein.', 'pass-captain' ), $label ) );
				}
				$int = (int) $value;
				if ( $int < (int) $entry['min'] || $int > (int) $entry['max'] ) {
					/* translators: 1: field label, 2: smallest allowed value, 3: largest allowed value */
					return new \WP_Error( 'wpcap_setting_range', sprintf( __( '„%1$s“ muss zwischen %2$d und %3$d liegen.', 'pass-captain' ), $label, (int) $entry['min'], (int) $entry['max'] ) );
				}
				return $int;
			case 'bool':
				return empty( $value ) ? 0 : 1;
			case 'choice':
				$value = is_scalar( $value ) ? (string) $value : '';
				if ( ! array_key_exists( $value, (array) $entry['options'] ) ) {
					/* translators: %s: field label */
					return new \WP_Error( 'wpcap_setting_choice', sprintf( __( '„%s“: Dieser Wert steht nicht zur Auswahl.', 'pass-captain' ), $label ) );
				}
				return $value;
			case 'money':
				// Values already in minor units (export/import, presets, CLI) come as integers; form input is text.
				if ( is_int( $value ) ) {
					if ( $value < 0 ) {
						/* translators: %s: field label */
						return new \WP_Error( 'wpcap_setting_money', sprintf( __( '„%s“ ist kein gültiger Betrag.', 'pass-captain' ), $label ) );
					}
					return $value;
				}
				$parsed = Admin\Forms::parse_money( is_scalar( $value ) && '' !== trim( (string) $value ) ? $value : '0', self::money_decimals() );
				if ( null === $parsed ) {
					/* translators: %s: field label */
					return new \WP_Error( 'wpcap_setting_money', sprintf( __( '„%s“ ist kein gültiger Betrag.', 'pass-captain' ), $label ) );
				}
				return $parsed;
			case 'email':
				$email = is_scalar( $value ) ? trim( (string) $value ) : '';
				if ( '' !== $email && ! is_email( $email ) ) {
					/* translators: %s: field label */
					return new \WP_Error( 'wpcap_setting_email', sprintf( __( '„%s“ ist keine gültige E-Mail-Adresse.', 'pass-captain' ), $label ) );
				}
				return '' === $email ? '' : sanitize_email( $email );
			case 'iban':
				// SET-PC-28: checksum (ISO 13616, mod 97); stored without spaces, empty clears the field.
				$raw = is_scalar( $value ) ? trim( (string) $value ) : '';
				if ( '' === $raw ) { return ''; }
				$iban = PayoutAccount::normalize_iban( $raw );
				if ( '' === $iban ) {
					/* translators: %s: field label */
					return new \WP_Error( 'wpcap_setting_iban', sprintf( __( '„%s“ ist keine gültige IBAN (Prüfziffer stimmt nicht).', 'pass-captain' ), $label ) );
				}
				return $iban;
			case 'bic':
				$bic = strtoupper( preg_replace( '/\s+/', '', is_scalar( $value ) ? (string) $value : '' ) );
				if ( '' !== $bic && ! preg_match( '/^[A-Z]{4}[A-Z]{2}[A-Z0-9]{2}([A-Z0-9]{3})?$/', $bic ) ) {
					/* translators: %s: field label */
					return new \WP_Error( 'wpcap_setting_bic', sprintf( __( '„%s“ ist kein gültiger BIC (8 oder 11 Zeichen, z. B. GIBAATWWXXX).', 'pass-captain' ), $label ) );
				}
				return $bic;
			case 'url':
				$url = is_scalar( $value ) ? trim( (string) $value ) : '';
				if ( '' === $url ) { return ''; }
				if ( ! preg_match( '#^https?://[^\s]+$#i', $url ) || '' === esc_url_raw( $url ) ) {
					/* translators: %s: field label */
					return new \WP_Error( 'wpcap_setting_url', sprintf( __( '„%s“ muss eine vollständige Adresse mit http:// oder https:// sein.', 'pass-captain' ), $label ) );
				}
				return esc_url_raw( $url );
			case 'country':
				$code = strtoupper( trim( is_scalar( $value ) ? (string) $value : '' ) );
				if ( ! preg_match( '/^[A-Z]{2}$/', $code ) ) {
					/* translators: %s: field label */
					return new \WP_Error( 'wpcap_setting_country', sprintf( __( '„%s“ muss ein Ländercode aus zwei Buchstaben sein (z. B. DE).', 'pass-captain' ), $label ) );
				}
				return $code;
			case 'countries':
				$codes = array_values( array_unique( array_filter( array_map( static function ( $c ) { return strtoupper( trim( $c ) ); }, preg_split( '/[\s,;]+/', is_array( $value ) ? implode( ',', array_filter( $value, 'is_scalar' ) ) : ( is_scalar( $value ) ? (string) $value : '' ) ) ) ) ) );
				foreach ( $codes as $code ) {
					if ( ! preg_match( '/^[A-Z]{2}$/', $code ) ) {
						/* translators: 1: field label, 2: invalid code */
						return new \WP_Error( 'wpcap_setting_countries', sprintf( __( '„%1$s“: „%2$s“ ist kein Ländercode aus zwei Buchstaben.', 'pass-captain' ), $label, $code ) );
					}
				}
				return implode( ',', $codes );
			case 'currency':
				$code = strtoupper( trim( is_scalar( $value ) ? (string) $value : '' ) );
				if ( ! preg_match( '/^[A-Z]{3}$/', $code ) ) {
					/* translators: %s: field label */
					return new \WP_Error( 'wpcap_setting_currency', sprintf( __( '„%s“ muss ein Währungscode aus drei Buchstaben sein (z. B. EUR).', 'pass-captain' ), $label ) );
				}
				return $code;
			case 'currencies':
				$codes = array_values( array_unique( array_filter( array_map( static function ( $c ) { return strtoupper( trim( $c ) ); }, preg_split( '/[\s,;]+/', is_array( $value ) ? implode( ',', array_filter( $value, 'is_scalar' ) ) : ( is_scalar( $value ) ? (string) $value : '' ) ) ) ) ) );
				foreach ( $codes as $code ) {
					if ( ! preg_match( '/^[A-Z]{3}$/', $code ) ) {
						/* translators: 1: field label, 2: invalid code */
						return new \WP_Error( 'wpcap_setting_currencies', sprintf( __( '„%1$s“: „%2$s“ ist kein Währungscode aus drei Buchstaben.', 'pass-captain' ), $label, $code ) );
					}
				}
				return implode( ',', $codes );
			case 'prefix':
				// Same normalisation as the settings screen: A–Z, 0–9 and "-", upper case, at most 10 characters.
				$prefix = strtoupper( preg_replace( '/[^A-Za-z0-9\-]/', '', is_scalar( $value ) ? (string) $value : '' ) );
				return '' !== $prefix ? substr( $prefix, 0, 10 ) : (string) ( $entry['default'] ?? '' );
			case 'roles':
				// SET-PC-27: WordPress role slugs chosen from a list; stored comma-separated (as the former free text).
				$slugs = is_array( $value ) ? array_filter( $value, 'is_scalar' ) : preg_split( '/[\s,;]+/', is_scalar( $value ) ? (string) $value : '' );
				$slugs = array_values( array_unique( array_filter( array_map( static function ( $slug ) { return sanitize_key( trim( (string) $slug ) ); }, (array) $slugs ) ) ) );
				// Roles of this site plus the ones stored now (a role removed later stays keepable).
				$known = SettingsAccess::role_options() + array_flip( array_filter( array_map( 'trim', explode( ',', is_scalar( Settings::get( $key ) ) ? (string) Settings::get( $key ) : '' ) ) ) );
				foreach ( $slugs as $slug ) {
					if ( ! isset( $known[ $slug ] ) ) {
						/* translators: 1: field label, 2: role slug */
						return new \WP_Error( 'wpcap_setting_role', sprintf( __( '„%1$s“: Die Rolle „%2$s“ gibt es auf dieser Website nicht.', 'pass-captain' ), $label, $slug ) );
					}
				}
				return implode( ',', $slugs );
			case 'html':
				return is_scalar( $value ) ? wp_kses_post( (string) $value ) : '';
			case 'textarea':
				return is_scalar( $value ) ? self::check_length( $entry, sanitize_textarea_field( (string) $value ), 5000, $label ) : '';
			case 'secret':
				return self::check_secret( (string) $key, $value, $label ); // SET-PC-P4-06: byte-exact or an error.
			case 'providers':
			case 'modules':
			case 'list':
			case 'group':
				if ( ! is_array( $value ) ) {
					/* translators: %s: field label */
					return new \WP_Error( 'wpcap_setting_list', sprintf( __( '„%s“ erwartet eine Liste von Werten.', 'pass-captain' ), $label ) );
				}
				if ( 'list' === $entry['type'] && $entry['item'] ) {
					if ( $entry['max_items'] > 0 && count( $value ) > $entry['max_items'] ) {
						/* translators: 1: field label, 2: largest number of values */
						return new \WP_Error( 'wpcap_setting_list_size', sprintf( __( '„%1$s“: höchstens %2$d Werte.', 'pass-captain' ), $label, $entry['max_items'] ) );
					}
					$item = self::normalize( $key, $entry['item'] + array( 'label' => $label ), null );
					foreach ( $value as $i => $one ) {
						$checked = self::check_value( $item, $one, $key );
						if ( is_wp_error( $checked ) ) { return $checked; }
						$value[ $i ] = $checked;
					}
				}
				return $value;
			default:
				return is_scalar( $value ) ? self::check_length( $entry, sanitize_text_field( (string) $value ), 'trusted_proxies' === $key ? 1000 : 190, $label ) : '';
		}
	}

	/**
	 * SET-PC-P3-06: currency of the money settings (service fees, thresholds): the default currency. Their
	 * values are minor units; form input and display use this currency's decimals (JPY 0, KWD 3), so
	 * "200" for JPY is stored as 200, not 20000. Stored values are never converted.
	 */
	public static function money_currency() {
		return Localization::default_currency();
	}

	/** Decimals of money_currency() for parsing and showing money settings. */
	public static function money_decimals() {
		return Localization::currency_decimals( self::money_currency() );
	}

	/**
	 * Text of a text/textarea entry: with an explicit max_length (SET-PC-P1-03, e.g. the box office register
	 * list) a longer text is an error instead of being cut; otherwise it is cut to $fallback characters.
	 *
	 * @return string|\WP_Error
	 */
	private static function check_length( array $entry, $text, $fallback, $label ) {
		$max = (int) ( $entry['max_length'] ?? 0 );
		if ( $max > 0 && mb_strlen( $text ) > $max ) {
			/* translators: 1: field label, 2: largest number of characters */
			return new \WP_Error( 'wpcap_setting_length', sprintf( __( '„%1$s“ darf höchstens %2$d Zeichen lang sein.', 'pass-captain' ), $label, $max ) );
		}
		return Text::cut( $text, $max > 0 ? $max : $fallback );
	}

	/** Entry with every field set (types and limits checked, flags from the class lists). */
	private static function normalize( $key, array $def, $fallback ) {
		$type = (string) ( $def['type'] ?? self::type_of( $key, $fallback ) );
		if ( ! in_array( $type, self::TYPES, true ) ) { $type = self::type_of( $key, $fallback ); }
		$label = (string) ( $def['label'] ?? '' );
		$help = (string) ( $def['help'] ?? ( $def['description'] ?? '' ) );
		$entry = array(
			'key' => (string) $key,
			'type' => $type,
			'default' => $fallback,
			'min' => 'int' === $type ? (int) ( $def['min'] ?? 0 ) : null,
			'max' => 'int' === $type ? (int) ( $def['max'] ?? PHP_INT_MAX ) : null,
			'options' => 'choice' === $type && is_array( $def['options'] ?? null ) ? $def['options'] : array(),
			'tab' => (string) ( $def['tab'] ?? '' ),
			'section' => (string) ( $def['section'] ?? '' ),
			'page' => (string) ( $def['page'] ?? '' ),
			'label' => $label,
			'help' => $help,
			'legal' => (bool) ( $def['legal'] ?? in_array( $key, self::LEGAL, true ) ),
			// A field of type secret is always secret (SET-PC-P4-01). Declared list only: Settings::secret_keys()
			// itself is built from these flags.
			'secret' => 'secret' === $type || (bool) ( $def['secret'] ?? in_array( (string) $key, Settings::declared_secret_keys(), true ) ),
			'country' => (bool) ( $def['country'] ?? in_array( $key, self::country_keys(), true ) ),
			'capability' => self::capability_of( $key, $def, $type ),
			'source' => (string) ( $def['source'] ?? 'core' ),
			'module' => (string) ( $def['module'] ?? '' ),
			'internal' => ! empty( $def['internal'] ),
			'fields' => 'group' === $type && is_array( $def['fields'] ?? null ) ? $def['fields'] : array(),
			'sanitize' => isset( $def['sanitize'] ) && is_callable( $def['sanitize'] ) ? $def['sanitize'] : null,
			'item' => 'list' === $type && is_array( $def['item'] ?? null ) ? $def['item'] : array(),
			'max_items' => 'list' === $type ? (int) ( $def['max_items'] ?? 0 ) : 0,
			'max_length' => in_array( $type, array( 'text', 'textarea' ), true ) ? (int) ( $def['max_length'] ?? 0 ) : 0, // SET-PC-P1-03
		);
		// Described: a label, and for anything a person edits also a help text or a self-explaining choice/flag.
		$entry['described'] = ( $def['described'] ?? true ) && '' !== $label && ( '' !== $help || in_array( $type, array( 'bool', 'choice' ), true ) || $entry['internal'] );
		return $entry;
	}

	/**
	 * SET-PC-P3-09: keys a built-in country preset (DE, AT, CH, EU, OTHER) proposes a value for; the flag
	 * "country" of an entry is derived from the presets, so it cannot drift from them. The preset filter is
	 * not applied here (its callbacks may read the register).
	 *
	 * @return string[]
	 */
	private static function country_keys() {
		static $keys = null;
		if ( null === $keys ) {
			$keys = array();
			foreach ( CountryPresets::builtin() as $preset ) { $keys = array_merge( $keys, array_keys( (array) ( $preset['values'] ?? array() ) ) ); }
			$keys = array_values( array_unique( array_map( 'strval', $keys ) ) );
		}
		return $keys;
	}

	/**
	 * Capability needed to change a setting (SET-PC-27): the entry's own 'capability', else manage_options
	 * for secrets, retention periods (keys starting with "retention_"), ADMIN_ONLY and every setting of an
	 * add-on or of unknown origin (source addon/unknown: a core update must not open add-on fields, possibly
	 * secrets of older add-on versions, to non-administrators; contract 1.14.0), else wpcap_manage_settings.
	 */
	private static function capability_of( $key, array $def, $type ) {
		if ( isset( $def['capability'] ) && is_string( $def['capability'] ) && '' !== $def['capability'] ) { return $def['capability']; }
		$key = (string) $key;
		if ( in_array( (string) ( $def['source'] ?? 'core' ), array( 'addon', 'unknown' ), true ) ) { return SettingsAccess::ADMIN_CAP; }
		// Same secret test as the entry's 'secret' flag (declared list only: Settings::is_secret() reads the register).
		if ( 'secret' === $type || ! empty( $def['secret'] ) || in_array( $key, Settings::declared_secret_keys(), true ) || 0 === strpos( $key, 'retention_' ) || in_array( $key, self::ADMIN_ONLY, true ) ) {
			return SettingsAccess::ADMIN_CAP;
		}
		return SettingsAccess::CAP;
	}

	/** Type guessed from the default (only for keys nobody described). */
	private static function type_of( $key, $fallback ) {
		if ( preg_match( '/(secret|password|token|_key$|api_key)/', (string) $key ) ) { return 'secret'; }
		if ( is_array( $fallback ) ) { return 'group'; }
		if ( is_bool( $fallback ) ) { return 'bool'; }
		if ( is_int( $fallback ) ) { return 'int'; }
		return 'text';
	}

	/** Keys the plugin maintains itself (no form field on the settings screen). */
	private static function internal() {
		return array(
			'legal_texts' => array(
				'type' => 'group',
				'label' => __( 'Rechtstexte je Sprache', 'pass-captain' ),
				'help' => __( 'Übersetzungen von AGB und Verbraucherinformationen je Sprache; bearbeitet im Reiter „Rechtliches“.', 'pass-captain' ),
				'sanitize' => static function ( $value ) { return Admin\SettingsPage::sanitize_legal_texts( $value ); }, // Same filtering as the settings screen (import, CLI).
				'tab' => 'legal',
				'page' => 'settings',
			),
			'payment_poll_after_minutes' => array(
				'type' => 'int',
				'min' => 5, // SET-PC-P1-06: Payments\Reconcile never polls earlier; 1–4 are reported, not silently raised.
				'max' => 1440,
				'label' => __( 'Zahlungsstatus nachfragen nach (Minuten)', 'pass-captain' ),
				'help' => __( 'Nach dieser Zeit fragt Pass Captain den Zahlungsanbieter selbst nach dem Status, falls keine Benachrichtigung (Webhook) eingegangen ist.', 'pass-captain' ),
			),
			'client_ip_header' => array(
				'type' => 'text',
				'label' => __( 'Header der Client-Adresse (intern)', 'pass-captain' ),
				'help' => __( 'Wird aus „Header mit der Client-Adresse“ abgeleitet und nicht direkt bearbeitet.', 'pass-captain' ),
			),
		);
	}
}
