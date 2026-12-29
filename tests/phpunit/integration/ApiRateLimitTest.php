<?php

namespace MediaWiki\Extension\KZChangeRequest\Tests\Integration;

use MediaWiki\Api\ApiUsageException;
use MediaWiki\Extension\KZChangeRequest\Hooks;
use MediaWiki\Http\HttpRequestFactory;
use MediaWiki\MainConfigNames;
use MediaWiki\Status\Status;
use MediaWiki\Tests\Api\ApiTestCase;
use MediaWiki\User\User;
use MWHttpRequest;
use Psr\Log\LogLevel;
use TestLogger;

/**
 * Which requests each change-request limit counts, and what a refusal logs.
 *
 * The limits here are small and stand in for the defaults, which
 * DefaultRateLimitsTest covers. siteverify is stubbed and accepts only the
 * token 'good'. Jira is not configured, so a request that passes every check
 * ends in 'kzchangerequest-submission-error'; no request leaves the test.
 *
 * @covers \MediaWiki\Extension\KZChangeRequest\ApiKZChangeRequest
 * @group KZChangeRequest
 * @group Database
 */
class ApiRateLimitTest extends ApiTestCase {

	private const REFUSED = 'apierror-ratelimited';
	private const CAPTCHA_FAIL = 'kzchangerequest-captcha-fail';
	/** Got as far as opening a ticket */
	private const REACHED_JIRA = 'kzchangerequest-submission-error';

	private TestLogger $logger;
	private int $articleId;
	private string $ip = '127.0.0.1';

	protected function setUp(): void {
		parent::setUp();
		$this->overrideConfigValues( [
			MainConfigNames::RateLimitsExcludedIPs => [],
			MainConfigNames::MicroStashType => CACHE_HASH,
			MainConfigNames::Server => 'https://example.org',
			'KZChangeRequestTurnstileSecretKey' => 'secret',
			'KZChangeRequestJiraServiceDeskApi' => [],
		] );
		$this->articleId = $this->getExistingTestPage()->getId();
		$this->stubSiteverify();
		$this->logger = new TestLogger( true, null, true );
		$this->setLogger( 'KZChangeRequest', $this->logger );
	}

	private function stubSiteverify(): void {
		$factory = $this->createMock( HttpRequestFactory::class );
		$factory->method( 'create' )->willReturnCallback( function ( $url, $options ) {
			$ok = $options['postData']['response'] === 'good';
			$request = $this->createMock( MWHttpRequest::class );
			$request->method( 'execute' )->willReturn( Status::newGood() );
			$request->method( 'getContent' )->willReturn( json_encode(
				$ok ? [ 'success' => true, 'cdata' => 'kzchangerequest' ] : [ 'success' => false ]
			) );
			return $request;
		} );
		$this->setService( 'HttpRequestFactory', $factory );
	}

	/**
	 * Override some of the limits; the rest are too high to matter.
	 */
	private function setLimits( array $limits ): void {
		$high = [ 1000, 3600 ];
		$this->overrideConfigValue( MainConfigNames::RateLimits, $limits + [
			Hooks::LIMIT_ADDRESS => [ 'ip' => $high ],
			Hooks::LIMIT_ACCOUNT => [ 'newbie' => $high, 'user' => $high ],
			Hooks::LIMIT_NETWORK => [ 'subnet' => $high ],
			Hooks::LIMIT_OVERALL => [ 'anon' => $high ],
		] );
	}

	/** @inheritDoc */
	protected function buildFauxRequest( $params, $session ) {
		$request = parent::buildFauxRequest( $params, $session );
		// The limiter reads the sender's address from the request.
		$request->setIP( $this->ip );
		return $request;
	}

	/**
	 * Submit one change request.
	 *
	 * @return string The API error code
	 */
	private function submit( string $ip, string $token = 'good', ?User $user = null, ?int $articleId = null ): string {
		$this->ip = $ip;
		$user ??= $this->getServiceContainer()->getUserFactory()->newAnonymous( $ip );
		try {
			$this->doApiRequestWithToken( [
				'action' => 'kzchangerequest',
				'articleId' => $articleId ?? $this->articleId,
				'request' => 'Private request text',
				'contactEmail' => 'reader@example.org',
				'cf-turnstile-response' => $token,
			], null, $user );
		} catch ( ApiUsageException $e ) {
			return $e->getStatusValue()->getMessages()[0]->getKey();
		}
		return 'success';
	}

	/**
	 * Assert that the refusals logged are exactly these, one warning each, and
	 * that they carry nothing but the limit's name.
	 */
	private function assertRefusalsLogged( array $limits ): void {
		$warnings = array_values( array_filter(
			$this->logger->getBuffer(),
			static fn ( $entry ) => $entry[0] === LogLevel::WARNING
		) );
		$this->assertSame(
			array_map( static fn ( $limit ) => [
				LogLevel::WARNING,
				'Change request refused by the {limit} rate limit',
				[ 'limit' => $limit ],
			], $limits ),
			$warnings
		);
	}

	public function testAddressRefusal(): void {
		$this->setLimits( [ Hooks::LIMIT_ADDRESS => [ 'ip' => [ 1, 3600 ] ] ] );

		$this->assertSame( self::REACHED_JIRA, $this->submit( '192.0.2.1' ) );
		$this->assertSame( self::REFUSED, $this->submit( '192.0.2.1' ) );
		$this->assertSame( self::REACHED_JIRA, $this->submit( '192.0.2.2' ) );
		$this->assertRefusalsLogged( [ 'address' ] );
	}

	public function testNetworkRefusal(): void {
		$this->setLimits( [ Hooks::LIMIT_NETWORK => [ 'subnet' => [ 2, 3600 ] ] ] );

		$this->assertSame( self::REACHED_JIRA, $this->submit( '192.0.2.1' ) );
		$this->assertSame( self::REACHED_JIRA, $this->submit( '192.0.2.2' ) );
		$this->assertSame( self::REFUSED, $this->submit( '192.0.2.3' ) );
		$this->assertSame( self::REACHED_JIRA, $this->submit( '198.51.100.1' ) );
		$this->assertRefusalsLogged( [ 'network' ] );
	}

	public function testNetworkRefusalLeavesTheAddressBudgetAlone(): void {
		$this->setLimits( [
			Hooks::LIMIT_ADDRESS => [ 'ip' => [ 2, 3600 ] ],
			Hooks::LIMIT_NETWORK => [ 'subnet' => [ 1, 3600 ] ],
		] );

		$this->submit( '192.0.2.1' );
		// Were these counted against the address, the third would be refused
		// by the address limit.
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertSame( self::REFUSED, $this->submit( '192.0.2.2' ) );
		}
		$this->assertRefusalsLogged( [ 'network', 'network', 'network' ] );
	}

	public function testAccountRefusal(): void {
		$this->setLimits( [ Hooks::LIMIT_ACCOUNT => [ 'newbie' => [ 1, 3600 ], 'user' => [ 1, 3600 ] ] ] );
		$user = $this->getTestUser()->getUser();

		$this->assertSame( self::REACHED_JIRA, $this->submit( '192.0.2.1', 'good', $user ) );
		$this->assertSame( self::REFUSED, $this->submit( '198.51.100.1', 'good', $user ) );
		$this->assertRefusalsLogged( [ 'account' ] );
	}

	public function testOverallRefusal(): void {
		$this->setLimits( [ Hooks::LIMIT_OVERALL => [ 'anon' => [ 2, 3600 ] ] ] );

		$this->assertSame( self::REACHED_JIRA, $this->submit( '192.0.2.1' ) );
		$this->assertSame( self::REACHED_JIRA, $this->submit( '198.51.100.1' ) );
		$this->assertSame( self::REFUSED, $this->submit( '203.0.113.1' ) );
		// Registered users are not in the shared bucket.
		$this->assertSame(
			self::REACHED_JIRA,
			$this->submit( '203.0.113.1', 'good', $this->getTestUser()->getUser() )
		);
		$this->assertRefusalsLogged( [ 'overall' ] );
	}

	public function testOnlyRequestsAboutToOpenATicketUseTheOverallBudget(): void {
		$this->setLimits( [ Hooks::LIMIT_OVERALL => [ 'anon' => [ 1, 3600 ] ] ] );

		for ( $i = 1; $i <= 5; $i++ ) {
			$this->assertSame( self::CAPTCHA_FAIL, $this->submit( "192.0.2.$i", 'junk' ) );
		}
		$this->assertSame(
			'kzchangerequest-invalid-page',
			$this->submit( '198.51.100.1', 'good', null, 999999 )
		);
		// Another reader still gets through.
		$this->assertSame( self::REACHED_JIRA, $this->submit( '203.0.113.1' ) );
		$this->assertRefusalsLogged( [] );
	}

	public function testJunkTokensStillUseTheSendersBudget(): void {
		$this->setLimits( [ Hooks::LIMIT_ADDRESS => [ 'ip' => [ 2, 3600 ] ] ] );

		$this->assertSame( self::CAPTCHA_FAIL, $this->submit( '192.0.2.1', 'junk' ) );
		$this->assertSame( self::CAPTCHA_FAIL, $this->submit( '192.0.2.1', 'junk' ) );
		$this->assertSame( self::REFUSED, $this->submit( '192.0.2.1', 'junk' ) );
		$this->assertRefusalsLogged( [ 'address' ] );
	}
}
