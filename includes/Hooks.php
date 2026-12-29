<?php

namespace MediaWiki\Extension\KZChangeRequest;

use MediaWiki\Output\Hook\BeforePageDisplayHook;

class Hooks implements BeforePageDisplayHook {

	/**
	 * The names of the form's limits in $wgRateLimits. Each thing we count by
	 * has a name of its own because pingLimiter() answers only whether a name
	 * was refused, not which of its keys refused it, and the log has to say
	 * which.
	 */
	public const LIMIT_ADDRESS = 'kzchangerequest';
	public const LIMIT_ACCOUNT = 'kzchangerequest-account';
	public const LIMIT_NETWORK = 'kzchangerequest-network';
	public const LIMIT_OVERALL = 'kzchangerequest-overall';

	/**
	 * Default $wgRateLimits entries, seeded by onRegistration().
	 *
	 * 'ip' and 'subnet' (a /24 for IPv4, a /64 for IPv6, which one client can
	 * rotate through) count anonymous readers and newly registered users. The
	 * network limit is looser than the address one because a /24 can hold many
	 * unrelated readers behind carrier-grade NAT or an office. 'newbie' and
	 * 'user' are per account.
	 *
	 * 'anon' is one bucket shared by every anonymous reader of a wiki, so when
	 * it is full the form is closed to all of them. That is why it is high, and
	 * why it has a name of its own: ApiKZChangeRequest counts it only for a
	 * request that passed Turnstile. Never add an 'anon' key to the other
	 * names, which are counted before that check.
	 */
	public const DEFAULT_RATE_LIMITS = [
		self::LIMIT_ADDRESS => [ 'ip' => [ 5, 3600 ] ],
		self::LIMIT_ACCOUNT => [
			'newbie' => [ 5, 3600 ],
			'user' => [ 10, 3600 ],
		],
		self::LIMIT_NETWORK => [ 'subnet' => [ 30, 3600 ] ],
		self::LIMIT_OVERALL => [ 'anon' => [ 100, 3600 ] ],
	];

	/**
	 * Seed conservative default rate limits for the change-request endpoint
	 * so the throttle is active out of the box. Operators can still override
	 * each name in $wgRateLimits in LocalSettings.
	 *
	 * Wired via the "callback" key in extension.json.
	 */
	public static function onRegistration(): void {
		global $wgRateLimits;
		foreach ( self::DEFAULT_RATE_LIMITS as $name => $limits ) {
			$wgRateLimits[$name] ??= $limits;
		}
	}

	/**
	 * Add the resource loader module for the Change Request button
	 * Pass the user email to the client side
	 *
	 * @see https://www.mediawiki.org/wiki/Manual:Hooks/BeforePageDisplay
	 * @param \OutputPage $out
	 * @param \Skin $skin
	 */
	public function onBeforePageDisplay( $out, $skin ): void {
		$out->addModules( [ 'ext.KZChangeRequest.button' ] );

		$email = $out->getUser()->getEmail();
		if ( $email ) {
			$out->addJsConfigVars( [
				'wgUserEmail' => $email,
			] );
		}
	}
}
