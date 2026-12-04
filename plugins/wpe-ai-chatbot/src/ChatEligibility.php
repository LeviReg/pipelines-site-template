<?php
/**
 * Single chat-eligibility module for WPE AI Chatbot.
 *
 * Answers "may this visitor chat?" in one place, shared by page render
 * and session mint. Returns an allow/deny decision with a reason.
 *
 * @package WPE_AI_Chatbot
 */

declare( strict_types = 1 );

namespace WPE\AI\Chatbot;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class ChatEligibility
 *
 * Centralised eligibility gate: enabled, audience, and agent configured.
 */
class ChatEligibility {

	const REASON_CHATBOT_DISABLED   = 'chatbot_disabled';
	const REASON_ANONYMOUS_DISABLED = 'anonymous_disabled';
	const REASON_AUDIENCE_DISABLED  = 'audience_disabled';
	const REASON_NO_AGENT           = 'no_agent';

	/**
	 * Reason-to-HTTP status mapping. All denials are 403.
	 *
	 * @var array<string, int>
	 */
	const HTTP_STATUS = array(
		self::REASON_CHATBOT_DISABLED   => 403,
		self::REASON_ANONYMOUS_DISABLED => 403,
		self::REASON_AUDIENCE_DISABLED  => 403,
		self::REASON_NO_AGENT           => 403,
	);

	/**
	 * Checks whether the current visitor is eligible to chat.
	 *
	 * Returns null when allowed, or a deny-reason string.
	 *
	 * @since 0.13.0
	 * @return string|null Deny reason, or null when allowed.
	 */
	public static function check(): ?string {
		if ( ! Settings::get( 'chatbot_enabled' ) ) {
			return self::REASON_CHATBOT_DISABLED;
		}

		$audience = is_user_logged_in()
			? SessionAllowance::AUDIENCE_LOGGED_IN
			: SessionAllowance::AUDIENCE_ANONYMOUS;

		return self::check_audience( $audience );
	}

	/**
	 * Returns the resolved audience and agent id when eligible, or a WP_Error.
	 *
	 * @since 0.13.0
	 * @return array{audience: string, agent_id: string}|WP_Error
	 */
	public static function check_or_error() {
		$reason = self::check();

		if ( null === $reason ) {
			$audience = is_user_logged_in()
				? SessionAllowance::AUDIENCE_LOGGED_IN
				: SessionAllowance::AUDIENCE_ANONYMOUS;

			return array(
				'audience' => $audience,
				'agent_id' => AgentSync::agent_id(),
			);
		}

		return new WP_Error(
			$reason,
			self::translated_message( $reason ),
			array( 'status' => self::HTTP_STATUS[ $reason ] )
		);
	}

	/**
	 * Returns whether the current visitor is eligible to chat.
	 *
	 * @since 0.13.0
	 * @return bool
	 */
	public static function is_allowed(): bool {
		return null === self::check();
	}

	/**
	 * Viewer-independent: null when any audience can chat, else a deny reason.
	 *
	 * Skips chatbot_enabled — the admin chip handles that via the toggle.
	 * Returns the most actionable reason when both audiences are denied
	 * (no_agent over audience_disabled).
	 *
	 * @since 0.14.0
	 * @return string|null Deny reason, or null when live.
	 */
	public static function admin_status(): ?string {
		$li   = self::check_audience( SessionAllowance::AUDIENCE_LOGGED_IN );
		$anon = self::check_audience( SessionAllowance::AUDIENCE_ANONYMOUS );

		if ( null === $li || null === $anon ) {
			return null;
		}

		if ( self::REASON_NO_AGENT === $li || self::REASON_NO_AGENT === $anon ) {
			return self::REASON_NO_AGENT;
		}

		return self::REASON_AUDIENCE_DISABLED;
	}

	/**
	 * Returns the admin eligibility payload for JS localization.
	 *
	 * @since 0.14.0
	 * @return array{eligibility_reason: string|null, eligibility_reason_text: string|null}
	 */
	public static function admin_status_payload(): array {
		$reason = self::admin_status();

		return array(
			'eligibility_reason'      => $reason,
			'eligibility_reason_text' => null !== $reason
				? self::translated_message( $reason )
				: null,
		);
	}

	/**
	 * Returns the translated denial message for a reason.
	 *
	 * Uses literal strings to satisfy WordPress i18n sniff requirements.
	 *
	 * @since 0.13.0
	 * @param string $reason Deny reason constant.
	 * @return string
	 */
	public static function translated_message( string $reason ): string {
		switch ( $reason ) {
			case self::REASON_CHATBOT_DISABLED:
				return __( 'The chatbot is not enabled.', 'wpe-ai-chatbot' );
			case self::REASON_ANONYMOUS_DISABLED:
				return __( 'Anonymous chat sessions are not enabled.', 'wpe-ai-chatbot' );
			case self::REASON_AUDIENCE_DISABLED:
				return __( 'Session minting is not enabled for this audience.', 'wpe-ai-chatbot' );
			case self::REASON_NO_AGENT:
				return __( 'Chat agent is not configured.', 'wpe-ai-chatbot' );
			default:
				return '';
		}
	}

	/**
	 * Audience-specific eligibility check, shared by check() and admin_status().
	 *
	 * @since 0.13.0
	 * @param string $audience Audience key.
	 * @return string|null Deny reason, or null when allowed.
	 */
	private static function check_audience( string $audience ): ?string {
		if ( SessionAllowance::AUDIENCE_ANONYMOUS === $audience && ! SessionAllowance::anonymous_enabled() ) {
			return self::REASON_ANONYMOUS_DISABLED;
		}

		if ( ! SessionAllowance::audience_enabled( $audience ) ) {
			return self::REASON_AUDIENCE_DISABLED;
		}

		if ( '' === AgentSync::agent_id() ) {
			return self::REASON_NO_AGENT;
		}

		return null;
	}
}
