<?php

namespace MediaWiki\Extension\KZChangeRequest;

use Exception;
use MediaWiki\Api\ApiBase;
use MediaWiki\Json\FormatJson;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Sanitizer;
use MediaWiki\Registration\ExtensionRegistry;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use RuntimeException;
use Wikimedia\ObjectCache\EmptyBagOStuff;
use Wikimedia\ParamValidator\ParamValidator;
use Wikimedia\ParamValidator\TypeDef\StringDef;
use WikiPage;

class ApiKZChangeRequest extends ApiBase {
	/**
	 * Cloudflare's documented always-pass Turnstile test secret.
	 *
	 * @see https://developers.cloudflare.com/turnstile/troubleshooting/testing/
	 */
	public const TURNSTILE_TEST_SECRET = '1x0000000000000000000000000000000AA';

	/**
	 * The siteverify error codes that are about the visitor's token. Every
	 * other code is about our request or Cloudflare's service.
	 *
	 * @see https://developers.cloudflare.com/turnstile/get-started/server-side-validation/
	 */
	private const TURNSTILE_TOKEN_ERRORS = [
		'missing-input-response',
		'invalid-input-response',
		'timeout-or-duplicate',
	];

	/** @var LoggerInterface */
	private LoggerInterface $logger;

	/** @inheritDoc */
	public function __construct( $main, $action ) {
		parent::__construct( $main, $action );
		$this->logger = LoggerFactory::getInstance( 'KZChangeRequest' );
	}

	/** @inheritDoc */
	public function execute(): void {
		// $this->dieWithError( 'just because');
		// Validate request
		$params = $this->extractRequestParams();
		$this->requireOnlyOneParameter( $params, 'request' );

		// Throttle before doing any work: each accepted call opens a Jira
		// ticket, and Turnstile tokens (single-use, but mintable in bulk by a
		// solver) do not by themselves cap volume. A default limit is seeded in
		// Hooks::onRegistration so this is active out of the box.
		//
		// The count is taken before the Turnstile check on purpose, so a request
		// with a junk token uses up its sender's budget too. Counting only after
		// Turnstile would leave junk requests unthrottled, each one costing a
		// siteverify callout. These limits are per address, account and network,
		// so junk from one sender cannot lock everyone else out. The overall
		// limit is shared by all anonymous readers, so it is counted further
		// down, after Turnstile.
		//
		// The limiter always runs. In MediaWiki 1.43 pingLimiter() keeps its
		// counters in the MicroStash ($wgMicroStashType, through WRStats), not
		// in the main object cache. So a CACHE_NONE $wgMainCacheType says
		// nothing about whether the throttle works: dev runs exactly that, with
		// a Redis MicroStash. An unusable MicroStash does not block anyone
		// either. Over EmptyBagOStuff every count reads back as zero, so the
		// limiter fails *open* and lets every request through. Turnstile still
		// gates them. Running the limiter is therefore never worse than
		// skipping it, so there is no skip. The warning makes the one case we
		// can see from config visible. A configured store that is down also
		// reads as zero, and this check cannot see that.
		if ( MediaWikiServices::getInstance()->getMicroStash() instanceof EmptyBagOStuff ) {
			$this->logger->warning(
				'KZChangeRequest rate limiting is inactive: the MicroStash ($wgMicroStashType) stores nothing'
			);
		}
		$this->enforceRateLimits( [
			'address' => Hooks::LIMIT_ADDRESS,
			'account' => Hooks::LIMIT_ACCOUNT,
			'network' => Hooks::LIMIT_NETWORK,
		] );

		// Validate the Cloudflare Turnstile token
		if ( !$this->validateTurnstile( $params['cf-turnstile-response'] ) ) {
			$this->dieWithError( 'kzchangerequest-captcha-fail' );
		}

		// Get page info. WikiPage::newFromID() was removed in MediaWiki 1.43;
		// use the WikiPageFactory service instead.
		$page = MediaWikiServices::getInstance()->getWikiPageFactory()
			->newFromID( $params['articleId'] );
		if ( !$page ) {
			$this->dieWithError( 'kzchangerequest-invalid-page' );
		}

		// Counted last, so that only a request about to open a ticket uses up
		// the budget all anonymous readers share.
		$this->enforceRateLimits( [ 'overall' => Hooks::LIMIT_OVERALL ] );

		try {
			// Create Jira ticket
			$this->createJiraTicket( $params, $page );

			$this->getResult()->addValue( null, 'success', 1 );
		} catch ( Exception $e ) {
			$this->logger->error( 'Failed to create Jira ticket', [
				'exception' => $e,
				'articleId' => $params['articleId']
			] );
			$this->dieWithError( 'kzchangerequest-submission-error' );
		}
	}

	/**
	 * Count this request against the given limits, and refuse it if one of them
	 * is used up.
	 *
	 * All limits are checked before any is counted, as core does for the keys
	 * of a single limit. So a reader refused because of their network does not
	 * also use up their own address's budget.
	 *
	 * A refusal logs one warning that names the limit. Alerts read the 'limit'
	 * context value (kolzchut/kz-mediawiki-main#460), so do not rename the keys
	 * without changing them. Log nothing about the sender or the request here.
	 *
	 * @param array<string,string> $limits Names in $wgRateLimits, keyed by what
	 *  the log calls them
	 */
	private function enforceRateLimits( array $limits ): void {
		$user = $this->getUser();
		// An increment of 0 checks a limit without counting.
		foreach ( [ 0, 1 ] as $incrBy ) {
			foreach ( $limits as $limit => $name ) {
				if ( $user->pingLimiter( $name, $incrBy ) ) {
					$this->logger->warning(
						'Change request refused by the {limit} rate limit',
						[ 'limit' => $limit ]
					);
					$this->dieWithError( 'apierror-ratelimited', 'ratelimited' );
				}
			}
		}
	}

	/** @inheritDoc */
	protected function getAllowedParams(): array {
		return [
			'articleId' => [
				ParamValidator::PARAM_TYPE => 'integer',
				ParamValidator::PARAM_REQUIRED => true,
			],
			'request' => [
				ParamValidator::PARAM_TYPE => 'string',
				ParamValidator::PARAM_REQUIRED => true,
				StringDef::PARAM_MAX_CHARS => 5000,
			],
			'contactName' => [
				ParamValidator::PARAM_TYPE => 'string',
				StringDef::PARAM_MAX_CHARS => 200,
			],
			'contactEmail' => [
				ParamValidator::PARAM_TYPE => 'string',
				StringDef::PARAM_MAX_CHARS => 254,
			],
			'cf-turnstile-response' => [
				ParamValidator::PARAM_TYPE => 'string',
				ParamValidator::PARAM_REQUIRED => true,
			],
		];
	}

	/**
	 * Create Jira ticket for the given page
	 * @param array $params
	 * @param WikiPage $page
	 * @return bool
	 */
	private function createJiraTicket( array $params, WikiPage $page ): bool {
		$config = $this->getConfig()->get( 'KZChangeRequestJiraServiceDeskApi' );

		// Validate Jira config
		if ( empty( $config ) || empty( $config['user'] ) || empty( $config['password'] )
			|| empty( $config['serviceDeskId'] ) || empty( $config['requestTypeId'] )
		) {
			// Log only which fields are present/absent — never the secret
			// values themselves. The KZChangeRequest log channel is a
			// bind-mounted file on staging/prod, so dumping the service-desk
			// password here would leak a live credential to anyone with log
			// access.
			$this->logger->error(
				"Missing Jira configuration: "
				. "user={user}, password={password}, serviceDeskId={serviceDeskId}, requestTypeId={requestTypeId}",
				[
					'user' => empty( $config['user'] ) ? 'unset' : 'set',
					'password' => empty( $config['password'] ) ? 'unset' : 'set',
					'serviceDeskId' => empty( $config['serviceDeskId'] ) ? 'unset' : 'set',
					'requestTypeId' => empty( $config['requestTypeId'] ) ? 'unset' : 'set'
				]
			);
			throw new RuntimeException( 'Invalid Jira configuration' );
		}

		// Only trust the contact email once it validates. The same validated
		// value is used both for the customer lookup and for the Jira field
		// below — an address that fails validation is dropped, not stored.
		$customerId = null;
		$rawEmail = $params['contactEmail'] ?? '';
		$email = ( !empty( $rawEmail ) && Sanitizer::validateEmail( $rawEmail ) ) ? $rawEmail : '';
		if ( $email !== '' ) {
			$customerId = $this->jiraGetCustomer( $email, $config );
		}

		// Get page categories
		$pageCategories = [];
		foreach ( $page->getCategories() as $category ) {
			$pageCategories[] = $category->getDBkey();
		}

		// Get page translations
		$translations = $this->getTranslationLanguages( $page->getId() );

		// Prepare ticket fields
		$fields = [
			'summary' => $page->getTitle()->getText(),
			'description' => $params['request'],
			// "Language"
			'customfield_10305' => [ 'value' => $this->getContentLanguageName() ],
			// "Page Title"
			'customfield_10201' => $page->getTitle()->getText(),
			// "Contact Name"
			'customfield_10202' => $params['contactName'] ?? '',
			// "Contact Email"
			'customfield_10203' => $email,
			// "wikipage_categories"
			'customfield_10800' => $pageCategories,
			// "article_translated_to"
			'customfield_11711' => $translations
		];

		// Add content area if extension is loaded
		if ( ExtensionRegistry::getInstance()->isLoaded( 'ArticleContentArea' ) ) {
			$contentArea = \MediaWiki\Extension\ArticleContentArea\ArticleContentArea::getArticleContentArea(
				$page->getTitle()
			);
			if ( $contentArea ) {
				// "content_area"
				$fields['customfield_11691'] = $contentArea;
			}
		}

		// Add short link if format is configured
		$linkFormat = $config['shortLinkFormat'] ?? '';
		if ( !empty( $linkFormat ) ) {
			$link = str_replace(
				[ '$articleId', '$lang' ],
				[ $page->getId(), $this->getContentLanguageCode() ],
				$linkFormat
			);
			// "Link"
			$fields['customfield_11689'] = $link;
		}

		// Create ticket data
		$issueData = [
			'serviceDeskId' => $config['serviceDeskId'],
			'requestTypeId' => $config['requestTypeId'],
			'raiseOnBehalfOf' => $customerId,
			'requestFieldValues' => $fields
		];

		// Submit to Jira
		$response = $this->jiraOpenTicket( $issueData, $config );
		if ( !$response ) {
			throw new RuntimeException( 'Failed to create Jira ticket' );
		}

		return true;
	}

	/**
	 * Query existing Jira customer with the given email
	 * @param string $email End user email address
	 * @param array $jiraConfig
	 * @return string|null Customer ID if found
	 */
	private function jiraGetCustomer( string $email, array $jiraConfig ): ?string {
		$calloutUrl = $jiraConfig['server']
			. "/rest/servicedeskapi/servicedesk/projectKey:{$jiraConfig['project']}/customer";
		$queryData = [
			'limit' => '1',
			'query' => $email,
		];

		$url = wfAppendQuery( $calloutUrl, $queryData );
		$httpRequest = MediaWikiServices::getInstance()->getHttpRequestFactory()
			->create( $url, [
				'username' => $jiraConfig['user'],
				'password' => $jiraConfig['password'],
				'timeout' => 10,
				'connectTimeout' => 5,
			] );

		$httpRequest->setHeader( 'Accept', 'application/json' );
		$httpRequest->setHeader( 'Content-Type', 'application/json' );
		$httpRequest->setHeader( 'X-ExperimentalApi', 'opt-in' );

		try {
			$status = $httpRequest->execute();
			if ( !$status->isOK() ) {
				$this->logger->error(
					"Jira customer query callout failed with message: {errorMsg}",
					[ 'errorMsg' => $this->formatStatus( $status ) ]
				);
				return null;
			}

			$response = FormatJson::decode( $httpRequest->getContent(), true );
			if ( !$response ) {
				$this->logger->error( "Failed to parse Jira customer query response" );
				return null;
			}

			return ( $response['size'] === 0 ) ? null : $response['values'][0]['accountId'];

		} catch ( Exception $e ) {
			$this->logger->error(
				"Jira customer query threw exception: {exceptionMsg}",
				[ 'exceptionMsg' => $e->getMessage() ]
			);
			return null;
		}
	}

	/**
	 * Format an HTTP-request Status into plain text for logging.
	 *
	 * MWHttpRequest::execute() returns a Status; reading it via the deprecated
	 * Status::getMessage()->toString() breaks under MediaWiki 1.42+ (getMessage
	 * is deprecated in favour of StatusFormatter, and Message::toString() now
	 * requires a format argument). Use the StatusFormatter service instead.
	 *
	 * @param \StatusValue $status
	 * @return string
	 */
	private function formatStatus( $status ): string {
		return MediaWikiServices::getInstance()->getFormatterFactory()
			->getStatusFormatter( $this )->getWikiText( $status );
	}

	/**
	 * Open new Jira Service Desk ticket
	 * @param array $issueData Issue parameters to send to Jira
	 * @param array $jiraConfig
	 * @return array|false Decoded JSON response from Jira on success, FALSE on failure
	 */
	private function jiraOpenTicket( array $issueData, array $jiraConfig ) {
		$calloutUrl = $jiraConfig['server'] . '/rest/servicedeskapi/request';
		$postJson = FormatJson::encode( $issueData );

		$httpRequest = MediaWikiServices::getInstance()->getHttpRequestFactory()
			->create( $calloutUrl, [
				'method' => 'POST',
				'postData' => $postJson,
				'username' => $jiraConfig['user'],
				'password' => $jiraConfig['password'],
				'timeout' => 15,
				'connectTimeout' => 5,
			] );

		$httpRequest->setHeader( 'Accept', 'application/json' );
		$httpRequest->setHeader( 'Content-Type', 'application/json' );

		try {
			$status = $httpRequest->execute();
			if ( !$status->isOK() ) {
				$this->logger->error(
					"Jira ticket creation failed with message: {errorMsg}, issueData={issueData}",
					[ 'errorMsg' => $this->formatStatus( $status ), 'issueData' => $postJson ]
				);
				return false;
			}

			$response = FormatJson::decode( $httpRequest->getContent(), true );
			if ( !$response ) {
				$this->logger->error(
					"Failed to parse Jira ticket creation response: {json}",
					[ 'json' => $httpRequest->getContent() ]
				);
				return false;
			}

			return $response;

		} catch ( Exception $e ) {
			$this->logger->error(
				"Jira ticket creation threw exception: {exceptionMsg}",
				[ 'exceptionMsg' => $e->getMessage() ]
			);
			return false;
		}
	}

	/**
	 * Validate a Cloudflare Turnstile token against the siteverify endpoint.
	 *
	 * Replaces the old reCAPTCHA v3 check. Turnstile is pass/fail (no score — the
	 * v3 score was fetched but never thresholded), and echoes the widget's cData
	 * and hostname, which we validate: cData is how this service is told apart
	 * from the other consumers of the one shared platform widget.
	 *
	 * Cloudflare's test secret is answered with hostname 'example.com' and no
	 * cData, so it passes only in development (MW_ENVIRONMENT=development); a
	 * real secret always gets the cData and hostname checks.
	 *
	 * @param string $response Turnstile response token from the client widget
	 * @return bool True if the token is valid for this service, false otherwise
	 */
	private function validateTurnstile( string $response ): bool {
		// Get configuration
		$config = $this->getConfig();
		$secret = $config->get( 'KZChangeRequestTurnstileSecretKey' );
		if ( empty( $secret ) ) {
			$this->logger->error( "Missing KZChangeRequestTurnstileSecretKey configuration" );
			return false;
		}

		$data = [
			'response' => $response,
			'secret' => $secret,
			'remoteip' => $this->getRequest()->getIP(),
		];

		$url = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

		$httpRequest = MediaWikiServices::getInstance()->getHttpRequestFactory()
			->create( $url, [
				'method' => 'POST',
				'postData' => $data,
				'timeout' => 10,
				'connectTimeout' => 5,
			] );

		try {
			$status = $httpRequest->execute();
			if ( !$status->isOK() ) {
				$this->logger->error(
					"Turnstile validation failed with message: {errorMsg}",
					[ 'errorMsg' => $this->formatStatus( $status ) ]
				);
				return false;
			}

			$json = $httpRequest->getContent();
			$result = FormatJson::decode( $json, true );

			if ( !$result ) {
				$this->logger->error( "Failed to parse Turnstile response" );
				return false;
			}

			if ( empty( $result['success'] ) ) {
				$codes = (array)( $result['error-codes'] ?? [] );
				// A rejected token is the check doing its job. Anything else,
				// an unknown code or no code included, needs someone to look.
				$isTokenError = $codes && !array_diff( $codes, self::TURNSTILE_TOKEN_ERRORS );
				$this->logger->log(
					$isTokenError ? LogLevel::WARNING : LogLevel::ERROR,
					"Turnstile validation failed with error: {errorMsg}",
					[ 'errorMsg' => implode( ',', $codes ) ]
				);
				return false;
			}

			if ( $this->isDevelopmentTestSecret( $secret ) ) {
				$this->logger->debug( 'Turnstile test secret accepted in development' );
				return true;
			}

			// Confirm the token was minted for THIS service, not another consumer
			// of the shared platform widget.
			if ( ( $result['cdata'] ?? '' ) !== 'kzchangerequest' ) {
				$this->logger->error(
					"Turnstile cData mismatch: {cdata}",
					[ 'cdata' => $result['cdata'] ?? '(none)' ]
				);
				return false;
			}

			// Defence-in-depth on top of the widget's allowed-hostnames list: the
			// token must have been solved on this wiki's own host. siteverify reports
			// the hostname for real keys; a response without one is not rejected here.
			$expectedHost = parse_url( (string)$config->get( 'Server' ), PHP_URL_HOST );
			$returnedHost = $result['hostname'] ?? '';
			if ( $expectedHost && $returnedHost && $returnedHost !== $expectedHost ) {
				$this->logger->error(
					"Turnstile hostname mismatch: {got} != {expected}",
					[ 'got' => $returnedHost, 'expected' => $expectedHost ]
				);
				return false;
			}

			return true;

		} catch ( Exception $e ) {
			$this->logger->error(
				"Turnstile validation threw exception: {exceptionMsg}",
				[ 'exceptionMsg' => $e->getMessage() ]
			);
			return false;
		}
	}

	/**
	 * @param string $secret The configured Turnstile secret
	 * @return bool Whether it is Cloudflare's test secret and this is a
	 *  development wiki
	 */
	private function isDevelopmentTestSecret( string $secret ): bool {
		return $secret === self::TURNSTILE_TEST_SECRET
			&& getenv( 'MW_ENVIRONMENT' ) === 'development';
	}

		/**
		 * Get translation languages for Jira fields
		 * @param int $articleId
		 * @return array
		 */
	private function getTranslationLanguages( int $articleId ): array {
		$langLinks = $this->getPageLanguageLinks( $articleId );

		// To update a multi-select field by value and not id, we have to pass an
		// object with specific 'value' => $value
		$translations = [];
		foreach ( $langLinks as $key => $val ) {
			$translations[] = [ 'value' => $key ];
		}

		return $translations;
	}

		/**
		 * Get existing interlanguage links
		 * @param int $articleId
		 * @return array
		 */
	private function getPageLanguageLinks( int $articleId ): array {
		$dbr = MediaWikiServices::getInstance()->getConnectionProvider()->getReplicaDatabase();
		$res = $dbr->newSelectQueryBuilder()
			->select( [ 'll_lang', 'll_title' ] )
			->from( 'langlinks' )
			->where( [ 'll_from' => $articleId ] )
			->caller( __METHOD__ )
			->fetchResultSet();

		$links = [];
		foreach ( $res as $row ) {
			$links[$row->ll_lang] = $row->ll_title;
		}

		return $links;
	}

		/**
		 * Get content language code
		 * @return string
		 */
	private function getContentLanguageCode(): string {
		return MediaWikiServices::getInstance()->getContentLanguage()->getCode();
	}

		/**
		 * Get content language name in English
		 * @return string
		 */
	private function getContentLanguageName(): string {
		$languageNameUtils = MediaWikiServices::getInstance()->getLanguageNameUtils();
		return $languageNameUtils->getLanguageName( $this->getContentLanguageCode(), 'en' );
	}

	public function needsToken(): string {
		return 'csrf';
	}
}
