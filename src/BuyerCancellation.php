<?php
/**
 * Buyer self-cancellation in the order portal (SET-PC-16, owner decision E5 of 30.11.2026:
 * "Frist + ein Wert frei, Staffeln Pro").
 *
 * - Setting portal_self_cancel (default off = previous behaviour): buyers cancel valid, unused tickets of
 *   paid orders themselves until portal_cancel_hours before the start of their date (0 = until the start).
 *   Never for comps, WooCommerce orders or transferred tickets.
 * - ONE cancellation fee: a fixed amount per ticket (portal_cancel_fee_minor, minor units of the default
 *   currency) or a percentage of the paid ticket price without service fee (portal_cancel_fee_percent).
 *   Deadline and fee can be overridden per event (EventOverrides area "cancellation", event screen).
 *   Orders in another currency than the default cannot be self-cancelled while a fixed fee applies (no
 *   conversion); their buyers can still ask for a cancellation (PortalSelfService).
 * - The fee is kept revenue: it is deducted from the refund (Refunds deduct_minor → deducted_minor), the
 *   correction document covers the refunded amount only. A service fee follows the existing rule for
 *   refunds on the buyer's wish (setting service_fee_refund, A425) on top of it.
 * - The portal shows the fee and the resulting refund before the buyer confirms (quote()); the request
 *   carries the confirmed amount and is refused if it changed meanwhile (Refunds option expect_minor).
 * - The refund runs through the refund engine: idempotent per form key (double click returns the same
 *   refund), approval threshold and four-eyes rules apply (a buyer never approves), tickets are revoked
 *   and the capacity released when it is paid out.
 * - Time-tiered fees are a Pro feature: filter wpcap_cancellation_fee (int $fee, array $context,
 *   float $hours_before_start) lets an add-on compute the fee per event group.
 *
 * Fees, deadline and texts need legal review (settings register: Rechtsprüfung).
 *
 * @package PassCaptain
 */

namespace PassCaptain;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class BuyerCancellation {
	/** Refund source of a self-cancellation (wpcap_refunds.source). */
	const SOURCE = 'portal_cancel';
	/** EventOverrides area of the per-event deadline and fee. */
	const AREA = 'cancellation';
	const NONCE = 'wpcap_storno_rules';
	const CAP = 'wpcap_manage_events';

	public static function register() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'wpcap_admin_event_sections', array( __CLASS__, 'render_event_section' ), 40, 2 );
	}

	/** admin-post handlers (Admin\Menu). */
	public static function handlers() {
		return array( 'wpcap_storno_rules' => array( __CLASS__, 'handle_event' ) );
	}

	public static function register_routes() {
		register_rest_route( 'pass-captain/v1', '/orders/(?P<public_id>[a-f0-9]{32})/cancel-quote', array(
			'methods' => 'POST',
			'callback' => array( __CLASS__, 'rest_quote' ),
			'permission_callback' => '__return_true', // Capability link: access token and form proof are checked in the callback.
		) );
		register_rest_route( 'pass-captain/v1', '/orders/(?P<public_id>[a-f0-9]{32})/cancel', array(
			'methods' => 'POST',
			'callback' => array( __CLASS__, 'rest_cancel' ),
			'permission_callback' => '__return_true', // Capability link: access token and form proof are checked in the callback.
		) );
	}

	/* ------------------------------------------------------------------ Configuration */

	/** Whether buyers may cancel tickets themselves (setting portal_self_cancel). */
	public static function enabled() {
		return (bool) Settings::get( 'portal_self_cancel' );
	}

	/** Settings sanitizer of portal_cancel_fee_percent: '' or a percent 0–100; invalid input is refused. */
	public static function sanitize_percent( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) { return ''; }
		$bp = Admin\Forms::parse_percent_bp( $value );
		if ( null === $bp ) {
			return new \WP_Error( 'wpcap_cancel_fee_percent', __( '„Stornogebühr in Prozent“ ist ungültig. Beispiel: 10 oder 7,5 (0 bis 100).', 'pass-captain' ) );
		}
		return Admin\Forms::percent_input( $bp );
	}

	/**
	 * Deadline and fee for an event: the settings, overridden by the event's own values (EventOverrides
	 * area "cancellation": hours, fee_type, fee_minor, fee_bp; a missing key = the setting).
	 *
	 * @return array{hours:int, fee_type:string, fee_minor:int, fee_bp:int, own:bool}
	 */
	public static function config( $event_id = 0 ) {
		$type = 'percent' === (string) Settings::get( 'portal_cancel_fee_type' ) ? 'percent' : 'fixed';
		$config = array(
			'hours' => max( 0, (int) Settings::get( 'portal_cancel_hours' ) ),
			'fee_type' => $type,
			'fee_minor' => 'fixed' === $type ? max( 0, (int) Settings::get( 'portal_cancel_fee_minor' ) ) : 0,
			'fee_bp' => 'percent' === $type ? max( 0, (int) Admin\Forms::parse_percent_bp( (string) Settings::get( 'portal_cancel_fee_percent' ) ) ) : 0,
			'own' => false,
		);
		$own = $event_id ? EventOverrides::get( (int) $event_id, self::AREA ) : array();
		if ( isset( $own['hours'] ) && '' !== $own['hours'] ) {
			$config['hours'] = max( 0, (int) $own['hours'] );
			$config['own'] = true;
		}
		if ( in_array( (string) ( $own['fee_type'] ?? '' ), array( 'fixed', 'percent' ), true ) ) {
			$config['fee_type'] = (string) $own['fee_type'];
			$config['fee_minor'] = 'fixed' === $config['fee_type'] ? max( 0, (int) ( $own['fee_minor'] ?? 0 ) ) : 0;
			$config['fee_bp'] = 'percent' === $config['fee_type'] ? min( 10000, max( 0, (int) ( $own['fee_bp'] ?? 0 ) ) ) : 0;
			$config['own'] = true;
		}
		return $config;
	}

	/** Buyer-facing description of a fee configuration ("5,00 € je Ticket", "10 % vom Ticketpreis", "keine"). */
	public static function fee_label( array $config ) {
		if ( 'percent' === $config['fee_type'] && $config['fee_bp'] > 0 ) {
			/* translators: %s: percentage */
			return sprintf( __( '%s %% vom Ticketpreis', 'pass-captain' ), Admin\Forms::percent_input( $config['fee_bp'] ) );
		}
		if ( 'fixed' === $config['fee_type'] && $config['fee_minor'] > 0 ) {
			/* translators: %s: fee amount */
			return sprintf( __( '%s je Ticket', 'pass-captain' ), Frontend\Format::money( $config['fee_minor'], Localization::default_currency() ) );
		}
		return __( 'keine', 'pass-captain' );
	}

	/** Last moment (UTC timestamp) a ticket starting at $starts_at (UTC) can be cancelled with $hours. */
	public static function deadline_ts( $starts_at, $hours ) {
		return (int) strtotime( (string) $starts_at . ' UTC' ) - max( 0, (int) $hours ) * HOUR_IN_SECONDS;
	}

	/** Hours from now until a start (UTC), two decimals; negative after the start. */
	public static function hours_before( $starts_at ) {
		return round( ( (int) strtotime( (string) $starts_at . ' UTC' ) - Clock::now() ) / HOUR_IN_SECONDS, 2 );
	}

	/* ------------------------------------------------------------------ Eligibility */

	/** Why the order cannot be self-cancelled ('' = it can): disabled, unpaid, woocommerce, comp, refunded, not_allowed. */
	public static function order_block( $order ) {
		if ( ! self::enabled() ) { return 'disabled'; }
		if ( 'paid' !== (string) $order->payment_status ) { return 'unpaid'; }
		if ( 'woocommerce' === (string) $order->payment_provider ) { return 'woocommerce'; }
		if ( (int) $order->total_minor <= 0 || in_array( (string) $order->payment_provider, Reports\Data::comp_providers(), true ) ) { return 'comp'; }
		if ( (int) $order->refunded_minor >= (int) $order->total_minor ) { return 'refunded'; }
		// Filter documented in PortalSelfService::refund_order_block(); it also decides on self-cancellations.
		return apply_filters( 'wpcap_portal_refund_request_allowed', true, $order ) ? '' : 'not_allowed';
	}

	/**
	 * Why a ticket cannot be self-cancelled ('' = it can): refunded, requested, not_valid, transferred,
	 * too_late (event deadline), comp (nothing paid), currency (fixed fee in another currency).
	 *
	 * @param object $ticket   Row of PortalSelfService::tickets() (event_id, starts_at).
	 * @param object $order    Order row.
	 * @param int[]  $open_ids Tickets of unfinished refunds.
	 */
	public static function ticket_block( $ticket, $order, array $open_ids ) {
		if ( (int) $ticket->refunded ) { return 'refunded'; }
		if ( in_array( (int) $ticket->ticket_id, $open_ids, true ) ) { return 'requested'; }
		if ( 'valid' !== (string) $ticket->status ) { return 'not_valid'; }
		if ( (int) $ticket->transfer_count > 0 ) { return 'transferred'; }
		$config = self::config( (int) ( $ticket->event_id ?? 0 ) );
		if ( self::deadline_ts( $ticket->starts_at, $config['hours'] ) <= Clock::now() ) { return 'too_late'; }
		if ( Refunds::gross_for_tickets( $order, array( (int) $ticket->ticket_id ) ) <= 0 ) { return 'comp'; }
		if ( 'fixed' === $config['fee_type'] && $config['fee_minor'] > 0 && strtoupper( (string) $order->currency ) !== strtoupper( Localization::default_currency() ) ) { return 'currency'; }
		return '';
	}

	/** Buyer-facing message for a block reason. */
	public static function block_message( $reason, $hours = null ) {
		switch ( $reason ) {
			case 'too_late':
				$hours = null === $hours ? (int) Settings::get( 'portal_cancel_hours' ) : (int) $hours;
				return $hours > 0
					/* translators: %d: hours */
					? sprintf( _n( 'Selbst stornieren kannst du nur bis %d Stunde vor Beginn.', 'Selbst stornieren kannst du nur bis %d Stunden vor Beginn.', $hours, 'pass-captain' ), $hours )
					: __( 'Selbst stornieren kannst du nur bis zum Beginn.', 'pass-captain' );
			case 'currency':
				return __( 'Dieses Ticket kann nicht selbst storniert werden; bitte frage die Stornierung an.', 'pass-captain' );
			case 'requested':
				return __( 'Für dieses Ticket läuft bereits eine Stornierung.', 'pass-captain' );
		}
		return PortalSelfService::refund_block_message( $reason );
	}

	/* ------------------------------------------------------------------ Fee and quote */

	/**
	 * Cancellation fee of tickets (minor units of the order currency), computed per event (deadline and fee
	 * may differ per event): fixed = fee × tickets, percent = ticket value × rate (half up), each part at
	 * most the tickets' value (paid ticket price without service fee).
	 *
	 * @param object   $order   Order row.
	 * @param object[] $tickets Ticket rows (PortalSelfService::tickets()).
	 * @return array|\WP_Error fee_minor, parts (event_id => fee_minor, value_minor, hours_before_start).
	 */
	public static function fee( $order, array $tickets ) {
		$groups = array();
		foreach ( $tickets as $ticket ) {
			$event_id = (int) ( $ticket->event_id ?? 0 );
			$groups[ $event_id ]['ids'][] = (int) $ticket->ticket_id;
			$start = (string) $ticket->starts_at;
			if ( ! isset( $groups[ $event_id ]['start'] ) || strcmp( $start, $groups[ $event_id ]['start'] ) < 0 ) { $groups[ $event_id ]['start'] = $start; }
		}
		$total = 0;
		$parts = array();
		foreach ( $groups as $event_id => $group ) {
			$calc = Refunds::preview( $order, $group['ids'], array( 'system' => true ) );
			if ( is_wp_error( $calc ) ) { return $calc; }
			// Ticket value: what goes back without a refunded service fee (a kept one is not in amount_minor).
			$value = max( 0, (int) $calc['amount_minor'] - (int) ( $calc['fee_minor'] ?? 0 ) );
			$config = self::config( $event_id );
			$fee = 'percent' === $config['fee_type'] ? intdiv( $value * $config['fee_bp'] + 5000, 10000 ) : count( $group['ids'] ) * $config['fee_minor'];
			$hours = self::hours_before( $group['start'] );
			/**
			 * Cancellation fee of a buyer self-cancellation (order portal), per event of the cancelled tickets.
			 * Time-tiered fees (Pass Captain Pro) return their own value here.
			 *
			 * @param int   $fee     Fee of the setting or event override (minor units of the order currency).
			 * @param array $context order (row), ticket_ids, event_id, value_minor (paid ticket price without
			 *                       service fee, at most this is kept), currency, config (hours, fee_type,
			 *                       fee_minor, fee_bp, own), starts_at (earliest start, UTC).
			 * @param float $hours   Hours from now until the earliest start of these tickets.
			 */
			$fee = (int) apply_filters( 'wpcap_cancellation_fee', $fee, array(
				'order' => $order,
				'ticket_ids' => $group['ids'],
				'event_id' => (int) $event_id,
				'value_minor' => $value,
				'currency' => (string) $order->currency,
				'config' => $config,
				'starts_at' => $group['start'],
			), $hours );
			$fee = max( 0, min( $value, $fee ) );
			$parts[ $event_id ] = array( 'fee_minor' => $fee, 'value_minor' => $value, 'hours_before_start' => $hours );
			$total += $fee;
		}
		return array( 'fee_minor' => $total, 'parts' => $parts );
	}

	/**
	 * What a self-cancellation of these tickets refunds (shown before the buyer confirms).
	 *
	 * @param object   $order   Order row.
	 * @param object[] $tickets Ticket rows.
	 * @return array|\WP_Error ticket_ids, currency, ticket_value_minor, service_fee_refund_minor,
	 *                         service_fee_kept_minor, cancellation_fee_minor, refund_minor, needs_approval
	 *                         and the formatted amounts (*_formatted).
	 */
	public static function quote( $order, array $tickets ) {
		$ids = array_map( static function ( $t ) { return (int) $t->ticket_id; }, $tickets );
		$base = Refunds::preview( $order, $ids, array( 'system' => true ) );
		if ( is_wp_error( $base ) ) { return $base; }
		$fee = self::fee( $order, $tickets );
		if ( is_wp_error( $fee ) ) { return $fee; }
		$value = max( 0, (int) $base['amount_minor'] - (int) $base['fee_minor'] );
		$cancel_fee = min( $value, (int) $fee['fee_minor'] );
		$final = Refunds::preview( $order, $ids, array( 'system' => true, 'deduct_minor' => $cancel_fee ) );
		if ( is_wp_error( $final ) ) { return $final; }
		$currency = (string) $order->currency;
		$out = array(
			'ticket_ids' => $ids,
			'currency' => $currency,
			'ticket_value_minor' => $value,
			'service_fee_refund_minor' => (int) $base['fee_minor'],
			'service_fee_kept_minor' => (int) $base['fee_kept_minor'],
			'cancellation_fee_minor' => $cancel_fee,
			'refund_minor' => (int) $final['amount_minor'],
			'needs_approval' => (bool) $final['needs_approval'],
		);
		foreach ( array( 'ticket_value', 'service_fee_kept', 'cancellation_fee', 'refund' ) as $key ) {
			$out[ $key . '_formatted' ] = Frontend\Format::money( $out[ $key . '_minor' ], $currency );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ Requests */

	/**
	 * Resolves the buyer's ticket selection: every ticket must belong to the order and be self-cancellable.
	 *
	 * @return array|\WP_Error [order, tickets]
	 */
	private static function selection( $public_id, $token, array $in ) {
		$order = PortalSelfService::order_with_access( $public_id, $token );
		if ( ! $order ) { return new \WP_Error( 'wpcap_order_access_denied', __( 'Der Bestellzugriff ist ungültig.', 'pass-captain' ), array( 'status' => 403 ) ); }
		$block = self::order_block( $order );
		if ( '' !== $block ) {
			return new \WP_Error( 'wpcap_cancel_' . $block, 'disabled' === $block ? __( 'Die Selbststornierung ist nicht verfügbar.', 'pass-captain' ) : self::block_message( $block ), array( 'status' => 409 ) );
		}
		$wanted = array_slice( array_values( array_unique( array_filter( array_map( static function ( $id ) { return strtolower( preg_replace( '/[^a-f0-9]/i', '', Http::str( $id ) ) ); }, (array) ( $in['ticket_public_ids'] ?? array() ) ) ) ) ), 0, PortalSelfService::MAX_TICKETS + 1 );
		if ( ! $wanted ) {
			return new \WP_Error( 'wpcap_cancel_tickets', __( 'Bitte wähle mindestens ein Ticket aus.', 'pass-captain' ), array( 'status' => 400 ) );
		}
		if ( count( $wanted ) > PortalSelfService::MAX_TICKETS ) {
			return new \WP_Error( 'wpcap_cancel_tickets', __( 'Zu viele Tickets ausgewählt.', 'pass-captain' ), array( 'status' => 400 ) );
		}
		$by_public = array();
		foreach ( PortalSelfService::tickets( $order ) as $ticket ) { $by_public[ (string) $ticket->public_id ] = $ticket; }
		$open = PortalSelfService::open_refund_ticket_ids( (int) $order->order_id );
		$tickets = array();
		foreach ( $wanted as $public ) {
			// Tickets of other orders look exactly like unknown ones.
			if ( ! isset( $by_public[ $public ] ) ) {
				return new \WP_Error( 'wpcap_ticket_missing', __( 'Ticket nicht gefunden.', 'pass-captain' ), array( 'status' => 404 ) );
			}
			$why = self::ticket_block( $by_public[ $public ], $order, $open );
			if ( '' !== $why ) {
				return new \WP_Error( 'wpcap_cancel_ticket_' . $why, self::block_message( $why, self::config( (int) $by_public[ $public ]->event_id )['hours'] ), array( 'status' => 409 ) );
			}
			$tickets[] = $by_public[ $public ];
		}
		return array( $order, $tickets );
	}

	/**
	 * Quote for the portal (fee and refund of the selected tickets).
	 *
	 * @param array $in ticket_public_ids.
	 * @return array|\WP_Error quote().
	 */
	public static function quote_request( $public_id, $token, array $in ) {
		if ( ! RateLimit::allow( 'portal-cancel-quote|' . RateLimit::client(), 120, HOUR_IN_SECONDS ) ) {
			return new \WP_Error( 'wpcap_rate_limited', __( 'Zu viele Anfragen. Bitte warte kurz und versuche es erneut.', 'pass-captain' ), array( 'status' => 429 ) );
		}
		$selection = self::selection( $public_id, $token, $in );
		if ( is_wp_error( $selection ) ) { return $selection; }
		return self::quote( $selection[0], $selection[1] );
	}

	/**
	 * Self-cancellation of the buyer: refunds the selected tickets minus the cancellation fee through the
	 * refund engine. Idempotent per form key (idempotency_key): a repeated submit returns the same refund.
	 *
	 * @param array $in ticket_public_ids, idempotency_key, expected_refund_minor (amount the buyer confirmed).
	 * @return array|\WP_Error Public refund view + cancellation_fee_minor, message, reused.
	 */
	public static function cancel( $public_id, $token, array $in ) {
		$order = PortalSelfService::order_with_access( $public_id, $token );
		if ( ! $order ) { return new \WP_Error( 'wpcap_order_access_denied', __( 'Der Bestellzugriff ist ungültig.', 'pass-captain' ), array( 'status' => 403 ) ); }
		$key = substr( preg_replace( '/[^A-Za-z0-9\-]/', '', Http::str( $in['idempotency_key'] ?? '' ) ), 0, 64 );
		if ( strlen( $key ) < 16 ) {
			return new \WP_Error( 'wpcap_refund_key', __( 'Das Formular ist abgelaufen. Bitte lade die Bestellseite neu.', 'pass-captain' ), array( 'status' => 400 ) );
		}
		$refund_key = self::SOURCE . '|' . $key;
		// Double click / repeated submit: the refund of the first submit, nothing is cancelled twice.
		$existing = Refunds::find_by_key( (int) $order->order_id, $refund_key );
		if ( $existing ) { return self::result( $existing ) + array( 'reused' => true ); }
		if ( ! RateLimit::allow( 'portal-cancel-client|' . RateLimit::client(), 20, HOUR_IN_SECONDS ) || ! RateLimit::allow( 'portal-cancel|' . $order->order_id, (int) apply_filters( 'wpcap_portal_refund_rate_limit', 5, $order ), HOUR_IN_SECONDS ) ) {
			return new \WP_Error( 'wpcap_rate_limited', __( 'Zu viele Anfragen. Bitte warte kurz und versuche es erneut.', 'pass-captain' ), array( 'status' => 429 ) );
		}
		if ( ! isset( $in['expected_refund_minor'] ) || ! is_numeric( $in['expected_refund_minor'] ) ) {
			return new \WP_Error( 'wpcap_cancel_confirm', __( 'Bitte bestätige den angezeigten Erstattungsbetrag.', 'pass-captain' ), array( 'status' => 400 ) );
		}
		$expected = (int) $in['expected_refund_minor'];
		$selection = self::selection( $public_id, $token, $in );
		if ( is_wp_error( $selection ) ) { return $selection; }
		list( $order, $tickets ) = $selection;
		$quote = self::quote( $order, $tickets );
		if ( is_wp_error( $quote ) ) { return $quote; }
		if ( $expected !== $quote['refund_minor'] ) {
			return self::changed( $quote );
		}
		$currency = (string) $order->currency;
		$fee = (int) $quote['cancellation_fee_minor'];
		$reason = $fee > 0
			/* translators: %s: cancellation fee */
			? sprintf( __( 'Selbststornierung im Bestellportal (Stornogebühr %s)', 'pass-captain' ), Money::format( $fee, $currency ) )
			: __( 'Selbststornierung im Bestellportal', 'pass-captain' );
		$result = Refunds::request( (int) $order->order_id, $quote['ticket_ids'], $reason, $refund_key, array(
			'system' => true,
			'source' => self::SOURCE,
			'deduct_minor' => $fee,
			'expect_minor' => $expected,
		) );
		if ( is_wp_error( $result ) ) {
			if ( 'wpcap_refund_amount_changed' === $result->get_error_code() ) {
				$again = self::quote( $order, $tickets );
				if ( ! is_wp_error( $again ) ) { return self::changed( $again ); }
			}
			return $result;
		}
		$refund_id = (int) $result['refund_id'];
		Audit::record( 'tickets_self_cancelled', 'order', (int) $order->order_id, array( 'refund_id' => $refund_id, 'tickets' => count( $quote['ticket_ids'] ), 'cancellation_fee_minor' => $fee, 'refund_minor' => (int) $result['amount_minor'], 'status' => (string) $result['status'] ) );
		if ( 'pending_approval' === (string) $result['status'] && is_email( (string) $order->customer_email ) ) {
			$lines = array();
			foreach ( $tickets as $ticket ) { $lines[] = $ticket->event_name . ' — ' . $ticket->ticket_name . ', ' . Orders::format_start( $ticket->starts_at, $ticket->timezone ); }
			$amount_minor = (int) $result['amount_minor'];
			Mail\Mailer::send( 'refund_request_received', (string) $order->customer_email, array(
				'order_id' => Frontend\Format::order_reference( (string) $order->public_id ),
				'ticket_count' => count( $tickets ),
				'ticket_list' => implode( "\n", $lines ),
				'refund_amount' => static function () use ( $amount_minor, $currency ) { return Money::format( $amount_minor, $currency ); },
				'reason' => $reason,
				'portal_link' => Mail\Mailer::link( PortalSelfService::portal_url( (string) $order->public_id, strtolower( (string) $token ) ) ),
			), array(), (string) ( $order->locale ?? '' ) );
		}
		return self::result( $result );
	}

	/** 409 answer with the new quote when the amount changed after the buyer saw it. */
	private static function changed( array $quote ) {
		return new \WP_Error(
			'wpcap_cancel_amount_changed',
			/* translators: 1: cancellation fee, 2: refund amount */
			sprintf( __( 'Der Betrag hat sich geändert: Stornogebühr %1$s, Erstattung %2$s. Bitte bestätige erneut.', 'pass-captain' ), $quote['cancellation_fee_formatted'], $quote['refund_formatted'] ),
			array( 'status' => 409, 'quote' => $quote )
		);
	}

	/** Buyer-safe result of a self-cancellation refund. */
	private static function result( array $refund ) {
		$view = PortalSelfService::public_refund( $refund );
		$kept = (int) ( $refund['deducted_minor'] ?? 0 ) - (int) ( $refund['fee_kept_minor'] ?? 0 );
		$view['cancellation_fee_minor'] = max( 0, $kept );
		$view['message'] = 'pending_approval' === (string) $refund['status']
			? __( 'Deine Stornierung ist eingegangen. Die Erstattung wird nach einer Prüfung ausgezahlt; bis dahin bleiben deine Tickets gültig.', 'pass-captain' )
			/* translators: %s: refund amount */
			: sprintf( __( 'Deine Tickets sind storniert. Wir erstatten %s.', 'pass-captain' ), $view['amount'] );
		return $view;
	}

	public static function rest_quote( \WP_REST_Request $request ) {
		list( $public_id, $token, $params, $error ) = self::rest_input( $request );
		if ( $error ) { return $error; }
		$result = self::quote_request( $public_id, $token, $params );
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	public static function rest_cancel( \WP_REST_Request $request ) {
		list( $public_id, $token, $params, $error ) = self::rest_input( $request );
		if ( $error ) { return $error; }
		$result = self::cancel( $public_id, $token, $params );
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	/** Public id, access token (header X-WPCAP-Access-Token, SEC-7), params and the form proof check. */
	private static function rest_input( \WP_REST_Request $request ) {
		$params = $request->get_json_params() ?: $request->get_params();
		$params = is_array( $params ) ? $params : array();
		$public_id = (string) $request['public_id'];
		$token = (string) Rest\Credentials::token( $request );
		if ( '' === $token ) { $token = (string) ( $params['access_token'] ?? '' ); }
		$error = PortalSelfService::verify_refund_proof( (string) ( $params['nonce'] ?? '' ), $public_id, $token )
			? null
			: new \WP_Error( 'wpcap_nonce', __( 'Das Formular ist abgelaufen. Bitte lade die Bestellseite neu.', 'pass-captain' ), array( 'status' => 403 ) );
		return array( $public_id, $token, $params, $error );
	}

	/* ------------------------------------------------------------------ Portal HTML */

	/** Whether a ticket is offered for self-cancellation (the request form then leaves it out). */
	public static function offers( $ticket, $order, array $open_ids ) {
		return self::enabled() && '' === self::order_block( $order ) && '' === self::ticket_block( $ticket, $order, $open_ids );
	}

	/**
	 * Portal card "Tickets stornieren" ('' while the feature is off or the order cannot be self-cancelled).
	 *
	 * @param object   $order   Order row (access verified).
	 * @param string   $token   Access token.
	 * @param object[] $tickets Ticket rows.
	 */
	public static function portal_html( $order, $token, array $tickets ) {
		// Orders that cannot be self-cancelled at all show nothing here (the request card explains its own rules).
		if ( '' !== self::order_block( $order ) ) { return ''; }
		$html = '<section class="card" aria-labelledby="wpcap-selfcancel-title"><h2 id="wpcap-selfcancel-title">' . esc_html__( 'Tickets stornieren', 'pass-captain' ) . '</h2>';
		$open = PortalSelfService::open_refund_ticket_ids( (int) $order->order_id );
		$options = '';
		$count = 0;
		foreach ( $tickets as $ticket ) {
			$why = self::ticket_block( $ticket, $order, $open );
			$config = self::config( (int) $ticket->event_id );
			$label = $ticket->event_name . ' — ' . $ticket->ticket_name . ', ' . Frontend\Format::event_start( $ticket->starts_at, $ticket->timezone );
			if ( '' === $why ) {
				++$count;
				$terms = sprintf(
					/* translators: 1: deadline (date and time), 2: cancellation fee (e.g. "5,00 € je Ticket") */
					__( 'stornierbar bis %1$s · Stornogebühr: %2$s', 'pass-captain' ),
					Frontend\Format::event_start( gmdate( 'Y-m-d H:i:s', self::deadline_ts( $ticket->starts_at, $config['hours'] ) ), $ticket->timezone ),
					self::fee_label( $config )
				);
				$options .= '<label style="display:flex;gap:.5rem;align-items:flex-start"><input type="checkbox" name="ticket_public_ids[]" value="' . esc_attr( (string) $ticket->public_id ) . '"> <span>' . esc_html( $label ) . '<br><small class="muted">' . esc_html( $terms ) . '</small></span></label>';
			} elseif ( in_array( $why, array( 'too_late', 'currency' ), true ) ) {
				$options .= '<p class="muted"><small>' . esc_html( $label ) . ': ' . esc_html( self::block_message( $why, $config['hours'] ) ) . '</small></p>';
			}
		}
		if ( ! $count ) {
			return '' === $options ? '' : $html . $options . '</section>';
		}
		$html .= '<form class="wpcap-cancel-form"><input type="hidden" name="idempotency_key" value="' . esc_attr( str_replace( '-', '', wp_generate_uuid4() ) ) . '"><input type="hidden" name="nonce" value="' . esc_attr( PortalSelfService::refund_form_sig( (string) $order->public_id, (string) $token ) ) . '">';
		$html .= '<fieldset style="border:0;padding:0;margin:0"><legend>' . esc_html__( 'Welche Tickets möchtest du stornieren?', 'pass-captain' ) . '</legend>' . $options . '</fieldset>';
		$note = trim( (string) Settings::get( 'portal_cancel_note' ) );
		$html .= '<p class="muted"><small>' . esc_html__( 'Die Stornogebühr wird von der Erstattung einbehalten; der Rest wird auf dem Zahlungsweg der Bestellung erstattet.', 'pass-captain' );
		// A425: a kept service fee is named before the cancellation (owner decision 23.11.2026).
		if ( ServiceFee::of_order( $order ) && 'retain' === ServiceFee::buyer_refund_rule() ) {
			$html .= ' ' . esc_html__( 'Die Servicegebühr wird bei einer Stornierung auf deinen Wunsch nicht erstattet.', 'pass-captain' );
		}
		$html .= '' !== $note ? ' ' . esc_html( $note ) : '';
		$html .= '</small></p>';
		$html .= '<p class="wpcap-cancel-quote" role="status" aria-live="polite"></p>';
		$html .= '<button type="submit">' . esc_html__( 'Ausgewählte Tickets stornieren', 'pass-captain' ) . '</button><p class="message" role="status" aria-live="polite"></p></form></section>';
		return $html;
	}

	/** Strings of the portal script. */
	public static function script_strings() {
		return array(
			/* translators: 1: cancellation fee, 2: refund amount */
			'cancelQuote' => __( 'Stornogebühr: %1$s · Erstattung: %2$s', 'pass-captain' ),
			'cancelApproval' => __( 'Die Erstattung wird nach einer Prüfung ausgezahlt.', 'pass-captain' ),
			/* translators: 1: number of tickets, 2: cancellation fee, 3: refund amount */
			'cancelConfirm' => __( 'Ausgewählte Tickets (Anzahl: %1$s) jetzt verbindlich stornieren? Stornogebühr: %2$s, Erstattung: %3$s. Die Tickets werden ungültig.', 'pass-captain' ),
			'cancelConfirmButton' => __( 'Ja, verbindlich stornieren', 'pass-captain' ),
			'cancelFailed' => __( 'Die Stornierung konnte nicht ausgeführt werden.', 'pass-captain' ),
		);
	}

	/* ------------------------------------------------------------------ Event override (admin) */

	/**
	 * Saves or removes the event's own deadline and fee (testable without a request).
	 *
	 * @param array $in event_id, hours ('' = setting), fee_type ('' = setting, fixed, percent), fee (amount of
	 *                  the default currency) or fee_percent.
	 * @return array|\WP_Error saved values.
	 */
	public static function save_event( array $in ) {
		if ( ! current_user_can( self::CAP ) ) { return Admin\Forms::forbidden(); }
		$event_id = Admin\Forms::int( $in, 'event_id' );
		if ( ! $event_id || ! Access::can_access_event( $event_id, self::CAP ) ) { return Admin\Forms::forbidden( __( 'Keine Berechtigung für dieses Event.', 'pass-captain' ) ); }
		$values = array();
		$hours = trim( is_scalar( $in['hours'] ?? '' ) ? (string) ( $in['hours'] ?? '' ) : '' );
		if ( '' !== $hours ) {
			if ( ! preg_match( '/^\d+$/', $hours ) || (int) $hours > 8760 ) {
				return Admin\Forms::error( 'wpcap_cancel_hours', __( 'Die Stornofrist muss eine ganze Zahl von 0 bis 8760 Stunden sein (leer = Einstellung).', 'pass-captain' ), 400, 'hours' );
			}
			$values['hours'] = (int) $hours;
		}
		$type = is_scalar( $in['fee_type'] ?? '' ) ? (string) ( $in['fee_type'] ?? '' ) : '';
		if ( 'fixed' === $type ) {
			$fee = Admin\Forms::parse_money( '' === trim( (string) ( $in['fee'] ?? '' ) ) ? '0' : (string) $in['fee'], Localization::currency_decimals( Localization::default_currency() ) );
			if ( null === $fee ) { return Admin\Forms::error( 'wpcap_cancel_fee', __( 'Die Stornogebühr ist ungültig. Beispiel: 5,00', 'pass-captain' ), 400, 'fee' ); }
			$values += array( 'fee_type' => 'fixed', 'fee_minor' => $fee );
		} elseif ( 'percent' === $type ) {
			$bp = Admin\Forms::parse_percent_bp( (string) ( $in['fee_percent'] ?? '' ) );
			if ( null === $bp ) { return Admin\Forms::error( 'wpcap_cancel_fee_percent', __( 'Die Stornogebühr in Prozent ist ungültig. Beispiel: 10 oder 7,5', 'pass-captain' ), 400, 'fee_percent' ); }
			$values += array( 'fee_type' => 'percent', 'fee_bp' => $bp );
		} elseif ( '' !== $type ) {
			return Admin\Forms::error( 'wpcap_cancel_fee_type', __( 'Die Art der Stornogebühr ist ungültig.', 'pass-captain' ), 400, 'fee_type' );
		}
		$saved = EventOverrides::save( $event_id, self::AREA, $values );
		return is_wp_error( $saved ) ? $saved : array( 'event_id' => $event_id, 'saved' => $values );
	}

	public static function handle_event() {
		Admin\Forms::require_any_cap( array( self::CAP ) ); // Capability first (A145), then the nonce.
		Admin\Forms::verify( self::NONCE );
		$in = Admin\Forms::post();
		$result = self::save_event( $in );
		Admin\Forms::finish( $result, __( 'Stornoregeln gespeichert.', 'pass-captain' ), Admin\Forms::page_url( Admin\EventsPage::SLUG, array( 'view' => 'event', 'event_id' => Admin\Forms::int( $in, 'event_id' ) ) ) . '#wpcap-buyer-cancellation' );
	}

	/** Section "Storno durch Käufer" on the event screen (only while self-cancellation is switched on). */
	public static function render_event_section( $event, $editable ) {
		$event_id = (int) $event->event_id;
		if ( ! self::enabled() || ! Access::can_access_event( $event_id, self::CAP ) ) { return; }
		$own = EventOverrides::get( $event_id, self::AREA );
		$global = self::config( 0 );
		$decimals = Localization::currency_decimals( Localization::default_currency() );
		echo '<h2 id="wpcap-buyer-cancellation">' . esc_html__( 'Storno durch Käufer', 'pass-captain' ) . '</h2>';
		echo '<p class="description">' . esc_html( sprintf(
			/* translators: 1: hours, 2: fee description */
			__( 'Einstellung: Selbststornierung bis %1$d Stunden vor Beginn, Stornogebühr %2$s. Leere Felder übernehmen die Einstellung. Abweichende Fristen und Gebühren bitte rechtlich prüfen lassen.', 'pass-captain' ),
			$global['hours'],
			self::fee_label( $global )
		) ) . '</p>';
		if ( ! $editable ) { return; }
		Admin\Forms::open_form( 'wpcap_storno_rules', self::NONCE );
		Admin\Forms::hidden( 'event_id', $event_id );
		echo '<table class="form-table"><tbody>';
		echo '<tr><th scope="row"><label for="wpcap-cancel-hours">' . esc_html__( 'Stornofrist: Stunden vor Beginn', 'pass-captain' ) . '</label></th><td><input type="number" min="0" max="8760" class="small-text" id="wpcap-cancel-hours" name="hours" value="' . esc_attr( isset( $own['hours'] ) ? (string) (int) $own['hours'] : '' ) . '"></td></tr>';
		echo '<tr><th scope="row"><label for="wpcap-cancel-type">' . esc_html__( 'Art der Stornogebühr', 'pass-captain' ) . '</label></th><td>';
		Admin\Forms::select( 'fee_type', array( '' => __( 'wie Einstellung', 'pass-captain' ), 'fixed' => __( 'fester Betrag je Ticket', 'pass-captain' ), 'percent' => __( 'Prozent vom Ticketpreis', 'pass-captain' ) ), (string) ( $own['fee_type'] ?? '' ), 'wpcap-cancel-type' );
		echo '</td></tr>';
		echo '<tr><th scope="row"><label for="wpcap-cancel-fee">' . esc_html__( 'Stornogebühr je Ticket (fester Betrag)', 'pass-captain' ) . '</label></th><td><input type="text" inputmode="decimal" size="10" id="wpcap-cancel-fee" name="fee" value="' . esc_attr( isset( $own['fee_minor'] ) ? Admin\Forms::money_input( (int) $own['fee_minor'], $decimals ) : '' ) . '"> ' . esc_html( Localization::default_currency() ) . '</td></tr>';
		echo '<tr><th scope="row"><label for="wpcap-cancel-percent">' . esc_html__( 'Stornogebühr in Prozent vom Ticketpreis', 'pass-captain' ) . '</label></th><td><input type="text" inputmode="decimal" size="6" id="wpcap-cancel-percent" name="fee_percent" value="' . esc_attr( isset( $own['fee_bp'] ) ? Admin\Forms::percent_input( (int) $own['fee_bp'] ) : '' ) . '"> %</td></tr>';
		echo '</tbody></table><p><button type="submit" class="button">' . esc_html__( 'Stornoregeln speichern', 'pass-captain' ) . '</button></p></form>';
	}
}
