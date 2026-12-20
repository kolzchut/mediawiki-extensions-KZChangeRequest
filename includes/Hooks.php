<?php

namespace MediaWiki\Extension\KZChangeRequest;

use MediaWiki\Output\Hook\BeforePageDisplayHook;

class Hooks implements BeforePageDisplayHook {

	/**
	 * Default $wgRateLimits['kzchangerequest'], seeded by onRegistration().
	 *
	 * Anonymous readers are counted per address ('ip') and per subnet
	 * ('subnet': a /24 for IPv4, a /64 for IPv6, which one client can rotate
	 * through). There is deliberately no 'anon' key: core counts 'anon' in one
	 * bucket shared by every anonymous user, so three requests from anyone
	 * would lock the form for all readers. The subnet limit is looser than the
	 * per-address one because a /24 can hold many unrelated readers behind
	 * carrier-grade NAT or an office.
	 *
	 * 'ip' and 'subnet' also apply to newly registered users; 'newbie' and
	 * 'user' are per account.
	 */
	public const DEFAULT_RATE_LIMITS = [
		'ip' => [ 5, 3600 ],
		'subnet' => [ 15, 3600 ],
		'newbie' => [ 5, 3600 ],
		'user' => [ 10, 3600 ],
	];

	/**
	 * Seed a conservative default rate limit for the change-request endpoint
	 * so the throttle is active out of the box. Operators can still override
	 * $wgRateLimits['kzchangerequest'] in LocalSettings.
	 *
	 * Wired via the "callback" key in extension.json.
	 */
	public static function onRegistration(): void {
		global $wgRateLimits;
		if ( !isset( $wgRateLimits['kzchangerequest'] ) ) {
			$wgRateLimits['kzchangerequest'] = self::DEFAULT_RATE_LIMITS;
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
