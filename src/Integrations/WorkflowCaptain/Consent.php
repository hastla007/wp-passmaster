<?php
/**
 * Bridge to Workflow Captain for the marketing opt-in (owner decision 30.11.2026, suite F-13/S11).
 *
 * Interface as confirmed by Workflow Captain (kept in this one class so it can be adjusted easily):
 * - Filter `workflow_captain_has_consent_v1`: apply_filters( …, false, int $user_id, array $context ) with
 *   $context = [ 'workflow_id' => int, 'event' => string ]. Workflow asks it only before marketing sends and
 *   only for WordPress users (no guests). Only a strict `true` counts. This adapter answers true when Pass
 *   Captain holds an active marketing consent for the user (account e-mail, or the e-mail of the user's own
 *   orders / grants given while logged in, MarketingConsent::hashes_for_user()); it never turns another
 *   plugin's true into something else and leaves the value unchanged when it has no consent.
 * - Action `workflow_captain_unsubscribed_v1`: do_action( …, int $user_id, array $context ) with $context =
 *   [ 'site_id' => int, 'at' => 'Y-m-d\TH:i:s\Z' ]. Workflow sends the one public unsubscribe link (S11); Pass
 *   withdraws its consents of that user (source workflow_unsubscribe, idempotent). On multisite only when
 *   site_id names the current site.
 *
 * Both hooks are added unconditionally: without Workflow Captain nobody applies or fires them. Guest buyers
 * keep their proof by e-mail (wpcap_has_marketing_consent()); Workflow Captain does not reach them yet.
 *
 * @package PassCaptain
 */

namespace PassCaptain\Integrations\WorkflowCaptain;

use PassCaptain\MarketingConsent;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class Consent {
	/** Consent question of Workflow Captain. */
	const FILTER = 'workflow_captain_has_consent_v1';
	/** Unsubscribe signal of Workflow Captain. */
	const UNSUBSCRIBED = 'workflow_captain_unsubscribed_v1';
	/** Source of a withdrawal received from Workflow Captain. */
	const SOURCE = 'workflow_unsubscribe';

	public static function register() {
		add_filter( self::FILTER, array( __CLASS__, 'has_consent' ), 10, 3 );
		add_action( self::UNSUBSCRIBED, array( __CLASS__, 'on_unsubscribed' ), 10, 2 );
	}

	/**
	 * Filter callback: true when Pass Captain holds an active marketing consent for the user, otherwise the
	 * incoming value unchanged (a true of another plugin stays true).
	 *
	 * @param mixed $has_consent Value so far (Workflow starts with false).
	 * @param mixed $user_id     WordPress user ID.
	 * @param mixed $context     workflow_id, event (not needed for the answer).
	 * @return mixed
	 */
	public static function has_consent( $has_consent, $user_id = 0, $context = array() ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- filter signature of Workflow Captain; the answer does not depend on the workflow.
		if ( true === $has_consent ) { return true; }
		$user_id = is_numeric( $user_id ) ? absint( $user_id ) : 0;
		if ( ! $user_id ) { return $has_consent; }
		return MarketingConsent::has_consent_for_user( $user_id ) ? true : $has_consent;
	}

	/**
	 * Action callback for workflow_captain_unsubscribed_v1 (returns nothing); see unsubscribed().
	 *
	 * @param int   $user_id WordPress user ID.
	 * @param array $context site_id, at.
	 */
	public static function on_unsubscribed( $user_id = 0, $context = array() ) {
		self::unsubscribed( $user_id, $context );
	}

	/**
	 * Action callback: the user unsubscribed in Workflow Captain; withdraws Pass Captain's marketing consents of
	 * the user. Ignored for another site of a multisite network.
	 *
	 * @param mixed $user_id WordPress user ID.
	 * @param mixed $context site_id, at.
	 * @return int Number of withdrawn consents.
	 */
	public static function unsubscribed( $user_id = 0, $context = array() ) {
		$user_id = is_numeric( $user_id ) ? absint( $user_id ) : 0;
		if ( ! $user_id ) { return 0; }
		$context = is_array( $context ) ? $context : array();
		if ( function_exists( 'is_multisite' ) && is_multisite() && isset( $context['site_id'] ) && absint( $context['site_id'] ) !== (int) get_current_blog_id() ) { return 0; }
		$at = is_string( $context['at'] ?? null ) ? \PassCaptain\Text::cut( sanitize_text_field( $context['at'] ), 25 ) : '';
		return MarketingConsent::withdraw_for_user( $user_id, self::SOURCE, array( 'note' => '' !== $at ? 'workflow:' . $at : '' ) );
	}
}
