<?php

namespace MediaWiki\Extension\KZChangeRequest\Tests\Integration;

use MediaWiki\Api\ApiUsageException;
use MediaWiki\Extension\KZChangeRequest\Hooks;
use MediaWiki\MainConfigNames;
use MediaWiki\Tests\Api\ApiTestCase;
use TestLogger;

/**
 * The change-request throttle depends on the store core's RateLimiter really
 * counts in, the MicroStash, and not on $wgMainCacheType.
 *
 * Every request here carries a junk Turnstile token and no secret is set, so
 * a request the limiter lets through fails with the captcha error and one it
 * stops fails with 'ratelimited'. Nothing reaches Turnstile or Jira.
 *
 * @covers \MediaWiki\Extension\KZChangeRequest\ApiKZChangeRequest
 * @group KZChangeRequest
 * @group Database
 */
class ApiRateLimitStoreTest extends ApiTestCase {

	private TestLogger $logger;

	protected function setUp(): void {
		parent::setUp();
		$this->overrideConfigValues( [
			MainConfigNames::RateLimits => Hooks::DEFAULT_RATE_LIMITS,
			MainConfigNames::RateLimitsExcludedIPs => [],
			'KZChangeRequestTurnstileSecretKey' => '',
		] );
		$this->logger = new TestLogger( true );
		$this->setLogger( 'KZChangeRequest', $this->logger );
	}

	/**
	 * Submit $times change requests as one anonymous reader.
	 *
	 * @return string[] The API error code of each request
	 */
	private function submit( int $times ): array {
		$anon = $this->getServiceContainer()->getUserFactory()->newAnonymous( '127.0.0.1' );
		$codes = [];
		for ( $i = 0; $i < $times; $i++ ) {
			try {
				$this->doApiRequestWithToken( [
					'action' => 'kzchangerequest',
					'articleId' => 1,
					'request' => 'Please update this page',
					'cf-turnstile-response' => 'junk',
				], null, $anon );
				$codes[] = 'success';
			} catch ( ApiUsageException $e ) {
				$codes[] = $e->getStatusValue()->getMessages()[0]->getKey();
			}
		}
		return $codes;
	}

	/**
	 * @return string[] The "rate limiting is inactive" warnings logged so far
	 */
	private function inactiveWarnings(): array {
		return array_values( array_filter(
			array_column( $this->logger->getBuffer(), 1 ),
			static fn ( $message ) => str_contains( $message, 'rate limiting is inactive' )
		) );
	}

	private function expectedThrottledRun(): array {
		$perIp = Hooks::DEFAULT_RATE_LIMITS[Hooks::LIMIT_ADDRESS]['ip'][0];
		return array_merge(
			array_fill( 0, $perIp, 'kzchangerequest-captcha-fail' ),
			[ 'apierror-ratelimited', 'apierror-ratelimited' ]
		);
	}

	public function testThrottleActiveWithoutMainCache(): void {
		$this->overrideConfigValues( [
			MainConfigNames::MainCacheType => CACHE_NONE,
			MainConfigNames::MicroStashType => CACHE_HASH,
		] );

		$expected = $this->expectedThrottledRun();
		$this->assertSame( $expected, $this->submit( count( $expected ) ) );
		$this->assertSame( [], $this->inactiveWarnings() );
	}

	public function testThrottleActiveWithoutMainCacheOnDefaultMicroStash(): void {
		// Dev's shape: no main cache, $wgMicroStashType left at CACHE_ANYTHING,
		// which core resolves past CACHE_NONE to the next configured cache.
		$this->overrideConfigValues( [
			MainConfigNames::MainCacheType => CACHE_NONE,
			MainConfigNames::MessageCacheType => CACHE_HASH,
			MainConfigNames::MicroStashType => CACHE_ANYTHING,
		] );

		$expected = $this->expectedThrottledRun();
		$this->assertSame( $expected, $this->submit( count( $expected ) ) );
	}

	public function testEmptyMicroStashFailsOpenAndWarns(): void {
		// A working main cache does not help: the limiter never reads it.
		$this->overrideConfigValues( [
			MainConfigNames::MainCacheType => CACHE_HASH,
			MainConfigNames::MicroStashType => CACHE_NONE,
		] );

		$times = Hooks::DEFAULT_RATE_LIMITS[Hooks::LIMIT_ADDRESS]['ip'][0] + 2;
		$this->assertSame(
			array_fill( 0, $times, 'kzchangerequest-captcha-fail' ),
			$this->submit( $times )
		);
		$this->assertCount( $times, $this->inactiveWarnings() );
	}
}
