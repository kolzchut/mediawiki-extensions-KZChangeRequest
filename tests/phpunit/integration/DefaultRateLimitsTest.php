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
 * Runs the extension's default $wgRateLimits entries through core's
 * RateLimiter, the same code pingLimiter() reaches.
 *
 * @covers \MediaWiki\Extension\KZChangeRequest\Hooks
 * @group KZChangeRequest
 */
class DefaultRateLimitsTest extends MediaWikiIntegrationTestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->setMwGlobals( 'wgRateLimits', [] );
	}

	private function newLimiter(): RateLimiter {
		$services = $this->getServiceContainer();
		return new RateLimiter(
			new ServiceOptions( RateLimiter::CONSTRUCTOR_OPTIONS, [
				MainConfigNames::RateLimits => Hooks::DEFAULT_RATE_LIMITS,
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
	 * Count $times requests from $ip against the limit $name.
	 *
	 * @return int How many of them the limiter let through
	 */
	private function submit( RateLimiter $limiter, string $name, string $ip, int $times ): int {
		$passed = 0;
		for ( $i = 0; $i < $times; $i++ ) {
			if ( !$limiter->limit( $this->anon( $ip ), $name ) ) {
				$passed++;
			}
		}
		return $passed;
	}

	public function testRegistrationSeedsDefaults(): void {
		Hooks::onRegistration();
		$this->assertSame( Hooks::DEFAULT_RATE_LIMITS, $GLOBALS['wgRateLimits'] );
	}

	public function testRegistrationKeepsOperatorOverride(): void {
		$override = [ 'ip' => [ 1, 60 ] ];
		$this->setMwGlobals( 'wgRateLimits', [ Hooks::LIMIT_ADDRESS => $override ] );
		Hooks::onRegistration();
		// Each name is seeded on its own, so the others still get their defaults.
		$this->assertSame(
			[ Hooks::LIMIT_ADDRESS => $override ] + Hooks::DEFAULT_RATE_LIMITS,
			$GLOBALS['wgRateLimits']
		);
	}

	public function testOnlyTheOverallLimitIsShared(): void {
		// A shared bucket under a name counted before Turnstile would let junk
		// requests close the form to every reader.
		$shared = array_filter( Hooks::DEFAULT_RATE_LIMITS, static fn ( $limits ) => isset( $limits['anon'] ) );
		$this->assertSame( [ Hooks::LIMIT_OVERALL ], array_keys( $shared ) );
	}

	public function testOverallLimitCountsAllAnonymousReadersTogether(): void {
		$limiter = $this->newLimiter();
		$overall = Hooks::DEFAULT_RATE_LIMITS[Hooks::LIMIT_OVERALL]['anon'][0];

		$passed = 0;
		for ( $i = 1; $i <= $overall + 3; $i++ ) {
			$passed += $this->submit( $limiter, Hooks::LIMIT_OVERALL, "198.51.$i.1", 1 );
		}
		$this->assertSame( $overall, $passed );
	}

	public function testOneAddressDoesNotLimitAnother(): void {
		$limiter = $this->newLimiter();
		$perIp = Hooks::DEFAULT_RATE_LIMITS[Hooks::LIMIT_ADDRESS]['ip'][0];

		// Exhaust one reader's budget...
		$this->assertSame( $perIp, $this->submit( $limiter, Hooks::LIMIT_ADDRESS, '192.0.2.10', $perIp + 1 ) );
		// ...readers elsewhere, in another subnet, are untouched.
		$this->assertSame( $perIp, $this->submit( $limiter, Hooks::LIMIT_ADDRESS, '198.51.100.20', $perIp ) );
		$this->assertSame( $perIp, $this->submit( $limiter, Hooks::LIMIT_ADDRESS, '2001:db8:1::1', $perIp ) );
	}

	public function testOneAddressIsLimited(): void {
		$limiter = $this->newLimiter();
		$perIp = Hooks::DEFAULT_RATE_LIMITS[Hooks::LIMIT_ADDRESS]['ip'][0];

		$this->assertSame( $perIp, $this->submit( $limiter, Hooks::LIMIT_ADDRESS, '192.0.2.10', $perIp + 3 ) );
	}

	public function testOneIpv6SubnetIsLimited(): void {
		$limiter = $this->newLimiter();
		$perSubnet = Hooks::DEFAULT_RATE_LIMITS[Hooks::LIMIT_NETWORK]['subnet'][0];

		// A client rotating through its /64, one request per address.
		$passed = 0;
		for ( $i = 1; $i <= $perSubnet + 3; $i++ ) {
			$passed += $this->submit( $limiter, Hooks::LIMIT_NETWORK, sprintf( '2001:db8:0:1::%x', $i ), 1 );
		}
		$this->assertSame( $perSubnet, $passed );

		// The next /64 has its own budget.
		$this->assertSame( 1, $this->submit( $limiter, Hooks::LIMIT_NETWORK, '2001:db8:0:2::1', 1 ) );
	}

	public function testOneIpv4SubnetIsLimited(): void {
		$limiter = $this->newLimiter();
		$perSubnet = Hooks::DEFAULT_RATE_LIMITS[Hooks::LIMIT_NETWORK]['subnet'][0];

		$passed = 0;
		for ( $i = 1; $i <= $perSubnet + 3; $i++ ) {
			$passed += $this->submit( $limiter, Hooks::LIMIT_NETWORK, "203.0.113.$i", 1 );
		}
		$this->assertSame( $perSubnet, $passed );
	}
}
