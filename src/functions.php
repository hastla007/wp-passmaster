<?php
/**
 * Global convenience functions of the public add-on API (thin wrappers around PassCaptain\Api\*).
 * Loaded by pass-captain.php; guarded so an add-on may ship identical fallbacks.
 *
 * @package PassCaptain
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

if ( ! function_exists( 'wpcap_get_invoice' ) ) {
	/**
	 * Invoice document as a stable array (contract version 1), see PassCaptain\Api\Invoices::get().
	 *
	 * @param int    $id   Document id (invoice_id, credit_note_id or settlement_id; correction_reversal: credit_note_id).
	 * @param string $type invoice|correction|settlement|correction_reversal.
	 * @return array<string,mixed>|null
	 */
	function wpcap_get_invoice( $id, $type = 'invoice' ) {
		return PassCaptain\Api\Invoices::get( $id, $type );
	}
}

if ( ! function_exists( 'wpcap_confirm_pos_payment' ) ) {
	/**
	 * Confirms the card-terminal payment of a box office sale (e.g. from a verified provider webhook),
	 * see PassCaptain\BoxOffice\Service::confirm_device_payment(). Idempotent; books the sale once.
	 *
	 * @param int|string $order_id  Order ID or the sale_key passed to DeviceGatewayInterface::start().
	 * @param string     $reference Payment reference of the provider.
	 * @param array      $payment   Optional (contract 1.1): amount_minor and currency actually charged;
	 *                              a difference to the order is never booked (amount_mismatch).
	 * @return true|WP_Error
	 */
	function wpcap_confirm_pos_payment( $order_id, $reference, $payment = array() ) {
		return PassCaptain\BoxOffice\Service::confirm_device_payment( (string) $order_id, (string) $reference, (array) $payment );
	}
}

if ( ! function_exists( 'wpcap_api_request_can' ) ) {
	/**
	 * Checks the developer API key of a REST request for a scope (and event), see PassCaptain\Api\Auth::request_can().
	 *
	 * @param WP_REST_Request $request  REST request with header X-WPCAP-Key.
	 * @param string          $scope    Scope, e.g. "orders.write".
	 * @param int|null        $event_id Event; null = parameter event_id of the request.
	 * @return true|WP_Error
	 */
	function wpcap_api_request_can( WP_REST_Request $request, $scope, $event_id = null ) {
		return PassCaptain\Api\Auth::request_can( $request, $scope, $event_id );
	}
}

if ( ! function_exists( 'wpcap_get_ticket' ) ) {
	/**
	 * Ticket → order, event, occurrence without personal data (contract ticket_read 1.x, A709),
	 * see PassCaptain\Api\Tickets::get().
	 *
	 * @param int|string $ticket Ticket id (int) or public ticket id (string).
	 * @return array<string,mixed>|null
	 */
	function wpcap_get_ticket( $ticket ) {
		return PassCaptain\Api\Tickets::get( $ticket );
	}
}

/*
 * Read facade (contract 1.3.0): state of orders, tickets, refunds, occurrences and events as flat arrays
 * without personal data or codes, see PassCaptain\Api\ReadFacade. Pure reads without capability checks:
 * the calling plugin decides who may see the result. Null when the record does not exist.
 */

if ( ! function_exists( 'wpcap_get_order_state' ) ) {
	/**
	 * State of an order, see PassCaptain\Api\ReadFacade::order().
	 *
	 * @param int|string $id Order ID or public_id (32 hex characters).
	 * @return array<string,mixed>|null
	 */
	function wpcap_get_order_state( $id ) {
		return PassCaptain\Api\ReadFacade::order( $id );
	}
}

if ( ! function_exists( 'wpcap_get_ticket_state' ) ) {
	/**
	 * State of a ticket, see PassCaptain\Api\ReadFacade::ticket().
	 *
	 * @param int|string $id Ticket ID or public_id (32 hex characters).
	 * @return array<string,mixed>|null
	 */
	function wpcap_get_ticket_state( $id ) {
		return PassCaptain\Api\ReadFacade::ticket( $id );
	}
}

if ( ! function_exists( 'wpcap_get_refund_state' ) ) {
	/**
	 * State of a refund, see PassCaptain\Api\ReadFacade::refund().
	 *
	 * @param int|string $id Refund ID.
	 * @return array<string,mixed>|null
	 */
	function wpcap_get_refund_state( $id ) {
		return PassCaptain\Api\ReadFacade::refund( $id );
	}
}

if ( ! function_exists( 'wpcap_get_occurrence_state' ) ) {
	/**
	 * State of an occurrence, see PassCaptain\Api\ReadFacade::occurrence().
	 *
	 * @param int|string $id Occurrence ID.
	 * @return array<string,mixed>|null
	 */
	function wpcap_get_occurrence_state( $id ) {
		return PassCaptain\Api\ReadFacade::occurrence( $id );
	}
}

if ( ! function_exists( 'wpcap_get_event_state' ) ) {
	/**
	 * State of an event, see PassCaptain\Api\ReadFacade::event().
	 *
	 * @param int|string $id Event ID.
	 * @return array<string,mixed>|null
	 */
	function wpcap_get_event_state( $id ) {
		return PassCaptain\Api\ReadFacade::event( $id );
	}
}

/*
 * Consent state (PC-4b, owner decision 08.12.2026): per consent of an order or ticket the identifier, kind,
 * state (granted, withdrawn, never_given), text version and time – never contact data. See
 * PassCaptain\Api\ReadFacade::order_consents() and ::ticket_consents(). Null when the record does not exist.
 */

if ( ! function_exists( 'wpcap_get_order_consent_state' ) ) {
	/**
	 * Consent state of an order (checkout consents and the consents of its tickets).
	 *
	 * @param int|string $id Order ID or public_id (32 hex characters).
	 * @return array<string,mixed>|null
	 */
	function wpcap_get_order_consent_state( $id ) {
		return PassCaptain\Api\ReadFacade::order_consents( $id );
	}
}

if ( ! function_exists( 'wpcap_get_ticket_consent_state' ) ) {
	/**
	 * Consent state of a ticket (its consents and the checkout consents of its order).
	 *
	 * @param int|string $id Ticket ID or public_id (32 hex characters).
	 * @return array<string,mixed>|null
	 */
	function wpcap_get_ticket_consent_state( $id ) {
		return PassCaptain\Api\ReadFacade::ticket_consents( $id );
	}
}

/*
 * Read service for connectors (contract 1.4.0, PASS-E17-01): a ticket or an order with occurrence, event,
 * holder and check-ins, see PassCaptain\Api\TicketDetails. The holder's e-mail address only with the
 * capability wpcap_read_holder_email (audited). Null when the record does not exist.
 */

if ( ! function_exists( 'wpcap_get_ticket_details' ) ) {
	/**
	 * Details of a ticket, see PassCaptain\Api\TicketDetails::ticket().
	 *
	 * @param int|string $id   Ticket ID or public_id (32 hex characters).
	 * @param array      $args include_email, user_id, source.
	 * @return array<string,mixed>|null
	 */
	function wpcap_get_ticket_details( $id, $args = array() ) {
		return PassCaptain\Api\TicketDetails::ticket( $id, (array) $args );
	}
}

if ( ! function_exists( 'wpcap_get_order_ticket_details' ) ) {
	/**
	 * Details of an order and its tickets, see PassCaptain\Api\TicketDetails::order().
	 *
	 * @param int|string $id   Order ID or public_id (32 hex characters).
	 * @param array      $args include_email, user_id, source.
	 * @return array<string,mixed>|null
	 */
	function wpcap_get_order_ticket_details( $id, $args = array() ) {
		return PassCaptain\Api\TicketDetails::order( $id, (array) $args );
	}
}

/*
 * Contract 1.5.0 (C9): ticket IDs per occurrence, event or ticket type and the event catalogue for connectors,
 * see PassCaptain\Api\TicketDetails. No personal data; null for invalid arguments.
 */

if ( ! function_exists( 'wpcap_get_ticket_ids' ) ) {
	/**
	 * Public IDs of the tickets of an occurrence, event or ticket type, see PassCaptain\Api\TicketDetails::ticket_ids().
	 *
	 * @param array $args occurrence_id|event_id|ticket_type_id, statuses, limit, after.
	 * @return array<string,mixed>|null
	 */
	function wpcap_get_ticket_ids( $args = array() ) {
		return PassCaptain\Api\TicketDetails::ticket_ids( (array) $args );
	}
}

if ( ! function_exists( 'wpcap_get_event_catalog' ) ) {
	/**
	 * Events with their ticket types, also without future occurrences, see PassCaptain\Api\TicketDetails::catalog().
	 *
	 * @param array $args statuses, limit, after.
	 * @return array<string,mixed>|null
	 */
	function wpcap_get_event_catalog( $args = array() ) {
		return PassCaptain\Api\TicketDetails::catalog( (array) $args );
	}
}

if ( ! function_exists( 'wpcap_connector_audit' ) ) {
	/**
	 * Audit entry of a connector without personal data (contract 1.4.0, PASS-E17-01), see
	 * PassCaptain\Integrations\ConnectorAudit::record(). Rate-limited per connector.
	 *
	 * @param string $source      Key of a connector registered through wp_pass_captain_connectors_v1.
	 * @param string $action      Action code, stored as connector_log_<action>.
	 * @param string $object_type connector|order|ticket|occurrence|event|refund ('' = connector).
	 * @param int    $object_id   Object ID.
	 * @param array  $details     Flat details: code keys, values int/float/bool/null or codes.
	 * @return true|WP_Error
	 */
	function wpcap_connector_audit( $source, $action, $object_type = '', $object_id = 0, $details = array() ) {
		return PassCaptain\Integrations\ConnectorAudit::record( $source, $action, $object_type, $object_id, $details );
	}
}

if ( ! function_exists( 'wpcap_set_connector_enabled' ) ) {
	/**
	 * Opts a connector in or out (contract 1.4.0, PASS-E17-01) instead of writing the option
	 * wpcap_enabled_connectors, see PassCaptain\Integrations\ConnectorRegistry::set_enabled().
	 * Needs manage_options (or WP-CLI); enabling needs a registered connector; audited.
	 *
	 * @param string $key     Connector key.
	 * @param bool   $enabled True = opt in, false = opt out.
	 * @return true|WP_Error
	 */
	function wpcap_set_connector_enabled( $key, $enabled ) {
		return PassCaptain\Integrations\ConnectorRegistry::set_enabled( $key, $enabled );
	}
}

if ( ! function_exists( 'wpcap_is_connector_enabled' ) ) {
	/**
	 * Whether a connector is opted in (contract 1.4.0), see PassCaptain\Integrations\ConnectorRegistry::is_enabled().
	 *
	 * @param string $key Connector key.
	 * @return bool
	 */
	function wpcap_is_connector_enabled( $key ) {
		return PassCaptain\Integrations\ConnectorRegistry::is_enabled( $key );
	}
}

/*
 * Public write actions (contract actions 1.0.0, WPCAP_CONTRACT_VERSION 1.4.0; PC-7; actions 1.1.0 in 1.6.0: P6-06;
 * actions 1.2.0 in 1.7.0: release_capacity, retry_after),
 * see PassCaptain\Api\Actions.
 * Each checks the capability of the current user or of $args['user_id'], runs the regular core service,
 * writes an audit entry and returns a result array (with `action`, `replayed`) or a WP_Error. Optional
 * $args['idempotency_key'] (8–64 characters): the same key with the same arguments returns the stored result.
 */

if ( ! function_exists( 'wpcap_resend_ticket_mail' ) ) {
	/**
	 * Sends the ticket mail of an order again (capability wpcap_manage_orders).
	 *
	 * @param int|string $order Order ID or public order ID.
	 * @param array      $args  new_codes (bool, default false), user_id, idempotency_key.
	 * @return array<string,mixed>|WP_Error
	 */
	function wpcap_resend_ticket_mail( $order, $args = array() ) {
		return PassCaptain\Api\Actions::resend_ticket_mail( $order, (array) $args );
	}
}

if ( ! function_exists( 'wpcap_revoke_ticket' ) ) {
	/**
	 * Revokes a ticket without refund (capability wpcap_manage_orders). Since contract 1.7.0 (actions 1.2.0)
	 * $args['release_capacity'] = true puts the seat back on sale; the result reports capacity_released.
	 *
	 * @param int|string $ticket Ticket ID or public ticket ID.
	 * @param string     $reason Reason (required).
	 * @param array      $args   release_capacity (bool, default false), user_id, idempotency_key.
	 * @return array<string,mixed>|WP_Error
	 */
	function wpcap_revoke_ticket( $ticket, $reason, $args = array() ) {
		return PassCaptain\Api\Actions::revoke_ticket( $ticket, $reason, (array) $args );
	}
}

if ( ! function_exists( 'wpcap_cancel_event' ) ) {
	/**
	 * Cancels an event through the regular cancellation (capability wpcap_manage_events).
	 *
	 * @param int    $event_id Event ID.
	 * @param string $reason   Reason (required).
	 * @param array  $args     user_id, idempotency_key.
	 * @return array<string,mixed>|WP_Error
	 */
	function wpcap_cancel_event( $event_id, $reason, $args = array() ) {
		return PassCaptain\Api\Actions::cancel_event( $event_id, $reason, (array) $args );
	}
}

if ( ! function_exists( 'wpcap_reschedule_occurrence' ) ) {
	/**
	 * Moves a date (capability wpcap_manage_events).
	 *
	 * @param int         $occurrence_id Occurrence ID.
	 * @param string      $starts_at     New start, ISO 8601 with time zone.
	 * @param string|null $ends_at       New end (ISO 8601) or null to keep the duration.
	 * @param array       $args          user_id, idempotency_key.
	 * @return array<string,mixed>|WP_Error
	 */
	function wpcap_reschedule_occurrence( $occurrence_id, $starts_at, $ends_at = null, $args = array() ) {
		return PassCaptain\Api\Actions::reschedule_occurrence( $occurrence_id, $starts_at, $ends_at, (array) $args );
	}
}

if ( ! function_exists( 'wpcap_confirm_attendance' ) ) {
	/**
	 * Confirms an allowed attendance without a scan (capability wpcap_checkin).
	 *
	 * @param int|string $ticket Ticket ID or public ticket ID.
	 * @param string     $method manual, list, session or online.
	 * @param array      $args   user_id, idempotency_key.
	 * @return array<string,mixed>|WP_Error
	 */
	function wpcap_confirm_attendance( $ticket, $method = 'manual', $args = array() ) {
		return PassCaptain\Api\Actions::confirm_attendance( $ticket, $method, (array) $args );
	}
}

/*
 * Contract 1.6.0 (P6-06): further actions (contract actions 1.1.0) and reads for add-ons, so they need no core
 * internals: reissue a ticket, undo a check-in, admit a scanned code (PassCaptain\Api\Actions, same rules as
 * above), the payment instruction text of a manual payment and the order limits (PassCaptain\Api\OrderInfo,
 * pure reads without capability checks like the read facade).
 */

if ( ! function_exists( 'wpcap_reissue_ticket' ) ) {
	/**
	 * Reissues a valid ticket of a paid order: new code, the old code stops working; mails the new ticket to
	 * its holder unless send_mail is false (capability wpcap_manage_orders and access to the ticket's event).
	 * The result never contains the code or the recipient.
	 *
	 * @param int|string $ticket Ticket ID or public ticket ID.
	 * @param array      $args   send_mail (bool, default true), reason (string, audit), user_id, idempotency_key.
	 * @return array<string,mixed>|WP_Error {action, replayed, ticket_id, status: reissued, mailed}
	 */
	function wpcap_reissue_ticket( $ticket, $args = array() ) {
		return PassCaptain\Api\Actions::reissue_ticket( $ticket, (array) $args );
	}
}

if ( ! function_exists( 'wpcap_undo_checkin' ) ) {
	/**
	 * Takes back the latest admission of a ticket (capability wpcap_checkin and check-in access to the
	 * ticket's date; the undo rules apply, including the capability wpcap_undo_checkin). Single-entry tickets
	 * become valid again, repeatable admission policies lose their latest entry.
	 *
	 * @param int|string $ticket Ticket ID or public ticket ID.
	 * @param array      $args   reason (required), occurrence_id, area_id, user_id, idempotency_key.
	 * @return array<string,mixed>|WP_Error {action, replayed, ticket_id, status: undone, ticket_status, remaining_entries}
	 */
	function wpcap_undo_checkin( $ticket, $args = array() ) {
		return PassCaptain\Api\Actions::undo_checkin( $ticket, (array) $args );
	}
}

if ( ! function_exists( 'wpcap_check_in_code' ) ) {
	/**
	 * Admits a scanned ticket code for a third-party scanner through the regular check-in (capability
	 * wpcap_checkin and check-in access to the date). A code of another event or date is refused
	 * (wpcap_action_wrong_event, 409), an unknown code is wpcap_action_not_found (404). The code is never
	 * echoed or logged.
	 *
	 * @param string $code Scanned code.
	 * @param array  $args event_id (required), occurrence_id, area_id, user_id, idempotency_key.
	 * @return array<string,mixed>|WP_Error {action, replayed, ticket_id, status: checked_in|already|refused, result}
	 */
	function wpcap_check_in_code( $code, $args = array() ) {
		return PassCaptain\Api\Actions::check_in_code( $code, (array) $args );
	}
}

if ( ! function_exists( 'wpcap_get_payment_instructions' ) ) {
	/**
	 * Payment instruction text of an order with manual payment (bank transfer), see
	 * PassCaptain\Api\OrderInfo::payment_instructions(). No side effects (no payment attempt).
	 *
	 * @param int|string $order Order ID or public order ID.
	 * @return string|null Null when the order is unknown or not paid manually.
	 */
	function wpcap_get_payment_instructions( $order ) {
		return PassCaptain\Api\OrderInfo::payment_instructions( $order );
	}
}

if ( ! function_exists( 'wpcap_get_order_limits' ) ) {
	/**
	 * Limits of one order in the checkout, see PassCaptain\Api\OrderInfo::limits(); with ticket type IDs also
	 * max_per_order and max_quantity per type (key ticket_types).
	 *
	 * @param int[] $ticket_type_ids Optional ticket type IDs.
	 * @return array<string,mixed>
	 */
	function wpcap_get_order_limits( $ticket_type_ids = array() ) {
		return PassCaptain\Api\OrderInfo::limits( (array) $ticket_type_ids );
	}
}

/*
 * Contract 1.6.0 (P6-06b): ordering for add-ons without core internals – create an order on behalf of a buyer and
 * cancel an unpaid order (PassCaptain\Api\Actions, actions 1.1.0; also with an authorised developer API key as
 * $args['api_request']), the lines of an order and the checkout options (PassCaptain\Api\OrderInfo, pure reads) and
 * the developer API key of a REST request (PassCaptain\Api\Auth::key_for(), never the secret).
 */

if ( ! function_exists( 'wpcap_create_order' ) ) {
	/**
	 * Creates an order on behalf of a buyer through the regular checkout service with all its checks
	 * (capability wpcap_manage_orders and order rights for every ordered date, or an authorised API key of the
	 * ordered event in $args['api_request']). Payment manual (bank transfer) or free; the buyer gets the order mail.
	 * idempotency_key is required: the same key with the same order returns that order, another order is a conflict.
	 * Refusals carry a data.reason of the closed list PassCaptain\Api\Actions::ORDER_REASONS; legacy_idempotency
	 * ({namespace, key}) finds an order the add-on created earlier with Orders::create() itself.
	 *
	 * @param array $order Buyer input: email, items, payment_provider (manual|free), attendees, billing, accept_terms,
	 *                     terms_version, confirm_age, campaign_codes, locale, buyer_locale, buyer_name, seats (optional:
	 *                     {"<ticket_type_id>": [seat_id, …]}, for packages keyed by the seated component; else best seats).
	 * @param array $args  idempotency_key (required), user_id or api_request, legacy_idempotency.
	 * @return array<string,mixed>|WP_Error {action, replayed, order_id, order_reference, status, payment_status, total_minor …}
	 */
	function wpcap_create_order( $order, $args = array() ) {
		return PassCaptain\Api\Actions::create_order( (array) $order, (array) $args );
	}
}

if ( ! function_exists( 'wpcap_cancel_order' ) ) {
	/**
	 * Cancels an unpaid order (pending payment or expired hold) through the regular cancellation; its tickets go
	 * back on sale (capability wpcap_manage_orders and order rights, or an authorised API key of the order's event).
	 * A paid order is refused (wpcap_action_order_paid, 409): it is cancelled through a refund.
	 *
	 * @param int|string $order Order ID or public order ID.
	 * @param array      $args  reason (required), user_id or api_request, idempotency_key.
	 * @return array<string,mixed>|WP_Error {action, replayed, order_id, status: cancelled, payment_status, previous_payment_status}
	 */
	function wpcap_cancel_order( $order, $args = array() ) {
		return PassCaptain\Api\Actions::cancel_order( $order, (array) $args );
	}
}

if ( ! function_exists( 'wpcap_get_order_items' ) ) {
	/**
	 * Lines of an order (ticket type, date, event, quantity, amounts), the service fee, the ticket count and the end
	 * of the active hold, without personal data, see PassCaptain\Api\OrderInfo::items().
	 *
	 * @param int|string $order Order ID or public order ID.
	 * @return array<string,mixed>|null Null when the order is unknown.
	 */
	function wpcap_get_order_items( $order ) {
		return PassCaptain\Api\OrderInfo::items( $order );
	}
}

if ( ! function_exists( 'wpcap_get_checkout_options' ) ) {
	/**
	 * Checkout options without secrets: usable payment providers (id, title), the providers of wpcap_create_order(),
	 * holds, require_terms and terms_version, see PassCaptain\Api\OrderInfo::checkout_options().
	 *
	 * @param array $args currency, locale.
	 * @return array<string,mixed>
	 */
	function wpcap_get_checkout_options( $args = array() ) {
		return PassCaptain\Api\OrderInfo::checkout_options( (array) $args );
	}
}

if ( ! function_exists( 'wpcap_api_request_key' ) ) {
	/**
	 * Developer API key that wpcap_api_request_can() authorised for this request (api_key_id, user_id of the key
	 * owner, event_id, scopes, scope), or null; never the secret. See PassCaptain\Api\Auth::key_for().
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return array<string,mixed>|null
	 */
	function wpcap_api_request_key( WP_REST_Request $request ) {
		return PassCaptain\Api\Auth::key_for( $request );
	}
}

/*
 * Marketing opt-in at purchase (contract 1.7.0, owner decision 30.11.2026), see PassCaptain\MarketingConsent.
 * Pass Captain records the optional opt-in of its checkouts; other plugins (Workflow Captain) ask for the state
 * and report unsubscriptions. The e-mail address itself is never stored or logged in clear.
 */

if ( ! function_exists( 'wpcap_has_marketing_consent' ) ) {
	/**
	 * Whether the e-mail address currently consents to marketing e-mails: the latest record of that address
	 * is a grant (given at checkout and not withdrawn since).
	 *
	 * @param string $email E-mail address.
	 * @return bool
	 */
	function wpcap_has_marketing_consent( $email ) {
		return PassCaptain\MarketingConsent::has_consent( $email );
	}
}

if ( ! function_exists( 'wpcap_withdraw_marketing_consent' ) ) {
	/**
	 * Records the withdrawal of the marketing consent of an e-mail address. Idempotent: true also when there
	 * is no consent to withdraw. Audit entry and action wpcap_marketing_consent_changed name only the keyed
	 * hash of the address.
	 *
	 * @param string $email E-mail address.
	 * @param array  $args  source (default "api"; e.g. "workflow_unsubscribe"), note (max. 190 characters).
	 * @return true|WP_Error WP_Error wpcap_marketing_invalid_email for an invalid address.
	 */
	function wpcap_withdraw_marketing_consent( $email, $args = array() ) {
		return PassCaptain\MarketingConsent::withdraw( $email, (array) $args );
	}
}

/*
 * Customer overview for helpdesk plugins (contract 1.23.0, e.g. the "Customer 360" sidebar of Support Captain Pro),
 * see PassCaptain\Api\Customers. The viewer/actor needs wpcap_manage_orders; only records in their event scope are
 * returned. No ticket codes, QR or pass secrets, attendee names or addresses.
 */

if ( ! function_exists( 'wpcap_get_customer_tickets' ) ) {
	/**
	 * Tickets and festival/multi-day passes a customer bought (order buyer) or that were issued to them, newest first.
	 *
	 * @param int|string $email_or_user_id E-mail address (trimmed, case-insensitive) or WordPress user id (the account's
	 *                                     orders plus everything matching the account's e-mail address).
	 * @param array      $args             limit (default 20, at most 100), viewer (user id, default the current user).
	 * @return array<string,mixed>|WP_Error items (ticket_id, kind ticket|pass, event_id, event_title, occurrence_id,
	 *                                      starts_at, status, order_id, checked_in), total, truncated; WP_Error
	 *                                      wpcap_forbidden or wpcap_invalid_customer.
	 */
	function wpcap_get_customer_tickets( $email_or_user_id, $args = array() ) {
		return PassCaptain\Api\Customers::tickets( $email_or_user_id, (array) $args );
	}
}

if ( ! function_exists( 'wpcap_get_member_passes' ) ) {
	/**
	 * Member passes of an e-mail address with the fields of GET /member-passes (no code), newest first.
	 *
	 * @param string $email E-mail address (trimmed, case-insensitive).
	 * @param array  $args  limit (default 50, at most 200), viewer (user id, default the current user).
	 * @return array<string,mixed>|WP_Error items, total, truncated; WP_Error wpcap_forbidden or wpcap_invalid_customer.
	 */
	function wpcap_get_member_passes( $email, $args = array() ) {
		return PassCaptain\Api\Customers::member_passes( $email, (array) $args );
	}
}

if ( ! function_exists( 'wpcap_extend_member_pass' ) ) {
	/**
	 * Extends a member pass to a later end. Administrators extend directly; other staff only request the extension,
	 * which a second person approves or rejects (POST /member-passes/{id}/approve|reject, four-eyes rule as for issuing).
	 *
	 * @param int    $pass_id     Pass id.
	 * @param string $valid_until New end: Y-m-d (end of that day, site time zone) or Y-m-d H:i:s (UTC).
	 * @param array  $args        reason (required), actor_id (user id, default the current user).
	 * @return array<string,mixed>|WP_Error pass_id, valid_until (UTC Y-m-d H:i:s), status extended|pending_approval|unchanged;
	 *                                      WP_Error wpcap_forbidden, wpcap_pass_not_found, wpcap_reason_required,
	 *                                      wpcap_invalid_date or wpcap_pass_not_extendable.
	 */
	function wpcap_extend_member_pass( $pass_id, $valid_until, $args = array() ) {
		return PassCaptain\Api\Customers::extend_member_pass( $pass_id, $valid_until, (array) $args );
	}
}
