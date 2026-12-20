<?php

namespace MediaWiki\Extension\KZChangeRequest\Tests\Integration;

use MediaWiki\Config\ServiceOptions;
use MediaWiki\Extension\KZChangeRequest\Hooks;
use MediaWiki\MainConfigNames;
use MediaWiki\Permissions\RateLimiter;
use MediaWiki\Permissions\RateLimitSubject;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\WRStats\BagOStuffStatsStore;
use Wikimedia\WRStats\WRStatsFactory;

/**
 * Runs the extension's default $wgRateLimits['kzchangerequest'] through core's
 * RateLimiter, the same code pingLimiter() reaches.
 *
 * @covers \MediaWiki\Extension\KZChangeRequest\Hooks
 * @group KZChangeRequest
 */
class DefaultRateLimitsTest extends MediaWikiIntegrationTestCase {

	private const ACTION = 'kzchangerequest';

	protected function setUp(): void {
		parent::setUp();
		$this->setMwGlobals( 'wgRateLimits', [] );
	}

	private function newLimiter( array $limits ): RateLimiter {
		$services = $this->getServiceContainer();
		return new RateLimiter(
			new ServiceOptions( RateLimiter::CONSTRUCTOR_OPTIONS, [
				MainConfigNames::RateLimits => [ self::ACTION => $limits ],
				MainConfigNames::RateLimitsExcludedIPs => [],
			] ),
			new WRStatsFactory( new BagOStuffStatsStore( new HashBagOStuff() ) ),
			null,
			$services->getUserFactory(),
			$services->getUserGroupManager(),
			$services->getHookContainer()
		);
	}

	private function anon( string $ip ): RateLimitSubject {
		return new RateLimitSubject(
			new UserIdentityValue( 0, $ip ),
			$ip,
			[ RateLimitSubject::NEWBIE => true ]
		);
	}

	/**
	 * Submit $times requests from $ip.
	 *
	 * @return int How many of them the limiter let through
	 */
	private function submit( RateLimiter $limiter, string $ip, int $times ): int {
		$passed = 0;
		for ( $i = 0; $i < $times; $i++ ) {
			if ( !$limiter->limit( $this->anon( $ip ), self::ACTION ) ) {
				$passed++;
			}
		}
		return $passed;
	}

	public function testRegistrationSeedsDefaults(): void {
		Hooks::onRegistration();
		$this->assertSame( Hooks::DEFAULT_RATE_LIMITS, $GLOBALS['wgRateLimits'][self::ACTION] );
	}

	public function testRegistrationKeepsOperatorOverride(): void {
		$override = [ 'ip' => [ 1, 60 ] ];
		$this->setMwGlobals( 'wgRateLimits', [ self::ACTION => $override ] );
		Hooks::onRegistration();
		$this->assertSame( $override, $GLOBALS['wgRateLimits'][self::ACTION] );
	}

	public function testNoSharedAnonBucket(): void {
		$this->assertArrayNotHasKey( 'anon', Hooks::DEFAULT_RATE_LIMITS );
	}

	public function testOneAddressDoesNotLimitAnother(): void {
		$limiter = $this->newLimiter( Hooks::DEFAULT_RATE_LIMITS );
		$perIp = Hooks::DEFAULT_RATE_LIMITS['ip'][0];

		// Exhaust one reader's budget...
		$this->assertSame( $perIp, $this->submit( $limiter, '192.0.2.10', $perIp + 1 ) );
		// ...readers elsewhere, in another subnet, are untouched.
		$this->assertSame( $perIp, $this->submit( $limiter, '198.51.100.20', $perIp ) );
		$this->assertSame( $perIp, $this->submit( $limiter, '2001:db8:1::1', $perIp ) );
	}

	public function testOneAddressIsLimited(): void {
		$limiter = $this->newLimiter( Hooks::DEFAULT_RATE_LIMITS );
		$perIp = Hooks::DEFAULT_RATE_LIMITS['ip'][0];

		$this->assertSame( $perIp, $this->submit( $limiter, '192.0.2.10', $perIp + 3 ) );
	}

	public function testOneIpv6SubnetIsLimited(): void {
		$limiter = $this->newLimiter( Hooks::DEFAULT_RATE_LIMITS );
		$perSubnet = Hooks::DEFAULT_RATE_LIMITS['subnet'][0];

		// A client rotating through its /64, one request per address.
		$passed = 0;
		for ( $i = 1; $i <= $perSubnet + 3; $i++ ) {
			$passed += $this->submit( $limiter, sprintf( '2001:db8:0:1::%x', $i ), 1 );
		}
		$this->assertSame( $perSubnet, $passed );

		// The next /64 has its own budget.
		$this->assertSame( 1, $this->submit( $limiter, '2001:db8:0:2::1', 1 ) );
	}

	public function testOneIpv4SubnetIsLimited(): void {
		$limiter = $this->newLimiter( Hooks::DEFAULT_RATE_LIMITS );
		$perSubnet = Hooks::DEFAULT_RATE_LIMITS['subnet'][0];

		$passed = 0;
		for ( $i = 1; $i <= $perSubnet + 3; $i++ ) {
			$passed += $this->submit( $limiter, "203.0.113.$i", 1 );
		}
		$this->assertSame( $perSubnet, $passed );
	}
}
