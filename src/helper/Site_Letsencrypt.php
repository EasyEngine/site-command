<?php

namespace EE\Site\Type;

use AcmePhp\Cli\Exception\AcmeCliException;
use AcmePhp\Cli\Repository\Repository;
use AcmePhp\Cli\Serializer\PemEncoder;
use AcmePhp\Cli\Serializer\PemNormalizer;
use AcmePhp\Core\AcmeClient;
use AcmePhp\Core\Challenge\ChainValidator;
use AcmePhp\Core\Challenge\Dns\DnsValidator;
use AcmePhp\Core\Challenge\Dns\SimpleDnsSolver;
use AcmePhp\Core\Challenge\Dns\SimpleDnsCloudflareSolver;
use AcmePhp\Core\Challenge\Http\HttpValidator;
use AcmePhp\Core\Challenge\Http\SimpleHttpSolver;
use AcmePhp\Core\Challenge\WaitingValidator;
use AcmePhp\Core\Exception\AcmeCoreServerException;
use AcmePhp\Core\Exception\Protocol\ChallengeNotSupportedException;
use AcmePhp\Core\Exception\Protocol\CertificateRevocationException;
use AcmePhp\Core\Exception\Server\RateLimitedServerException;
use AcmePhp\Core\Protocol\AuthorizationChallenge;
use AcmePhp\Core\Protocol\CertificateOrder;
use AcmePhp\Core\Protocol\ResourcesDirectory;
use AcmePhp\Core\Protocol\RevocationReason;
use AcmePhp\Core\Http\Base64SafeEncoder;
use AcmePhp\Core\Http\SecureHttpClient;
use AcmePhp\Core\Http\ServerErrorHandler;
use AcmePhp\Ssl\Certificate;
use AcmePhp\Ssl\CertificateRequest;
use AcmePhp\Ssl\DistinguishedName;
use AcmePhp\Ssl\Generator\KeyPairGenerator;
use AcmePhp\Ssl\ParsedCertificate;
use AcmePhp\Ssl\Parser\CertificateParser;
use AcmePhp\Ssl\Parser\KeyParser;
use AcmePhp\Ssl\Signer\CertificateRequestSigner;
use AcmePhp\Ssl\Signer\DataSigner;
use GuzzleHttp\Client;
use League\Flysystem\Adapter\Local;
use League\Flysystem\Adapter\NullAdapter;
use League\Flysystem\Filesystem;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\GetSetMethodNormalizer;
use Symfony\Component\Serializer\Serializer;
use function EE\Site\Utils\reload_global_nginx_proxy;
use function EE\Utils\get_config_value;

//TODO: Try to get this code merged in upstream
class EEAcmeClient extends AcmeClient {

	/**
	 * @var string
	 */
	private $account;

	/**
	 * Retrieve the resource account.
	 *
	 * @return string
	 */
	private function getResourceAccount()
	{
		if (!$this->account) {
			$payload = [
				'onlyReturnExisting' => true,
			];

			$this->requestResource('POST', ResourcesDirectory::NEW_ACCOUNT, $payload);
			$this->account = $this->getHttpClient()->getLastLocation();
		}

		return $this->account;
	}

	/**
	 * Same as acmephp's requestOrder(), but skips challenges it can't represent.
	 *
	 * acmephp 1.3 reads a token from every challenge, so one without a token (the draft dns-persist-01 that Pebble 2.10 offers) made the whole order throw. Other types are kept as before: authorize() picks the one its solver supports, or a valid one.
	 *
	 * @param array $domains Domains to order a certificate for.
	 *
	 * @return CertificateOrder
	 */
	public function requestOrder( array $domains ) {
		\Webmozart\Assert\Assert::allStringNotEmpty( $domains, 'requestOrder::$domains expected a list of strings. Got: %s' );

		$payload = [
			'identifiers' => array_map(
				function ( $domain ) {
					return [
						'type'  => 'dns',
						'value' => $domain,
					];
				},
				array_values( $domains )
			),
		];

		$client      = $this->getHttpClient();
		$resourceUrl = $this->getResourceUrl( ResourcesDirectory::NEW_ORDER );
		$response    = $client->request( 'POST', $resourceUrl, $client->signKidPayload( $resourceUrl, $this->getResourceAccount(), $payload ) );
		if ( ! isset( $response['authorizations'] ) || ! $response['authorizations'] ) {
			throw new ChallengeNotSupportedException();
		}

		$orderEndpoint            = $client->getLastLocation();
		$authorizationsChallenges = [];
		$base64encoder            = $client->getBase64Encoder();
		foreach ( $response['authorizations'] as $authorizationEndpoint ) {
			$authorizationsResponse = $client->request( 'POST', $authorizationEndpoint, $client->signKidPayload( $authorizationEndpoint, $this->getResourceAccount(), null ) );
			$domain                 = ( empty( $authorizationsResponse['wildcard'] ) ? '' : '*.' ) . $authorizationsResponse['identifier']['value'];

			// An empty list still reaches authorize(), which reports the domain as unsupported.
			$authorizationsChallenges[ $domain ] = [];
			foreach ( $authorizationsResponse['challenges'] as $challenge ) {
				if ( empty( $challenge['token'] ) || ! is_string( $challenge['token'] ) || ! isset( $challenge['type'], $challenge['status'], $challenge['url'] ) ) {
					\EE::debug( 'Skipping ACME challenge without a token: ' . ( $challenge['type'] ?? '(no type)' ) . ' for ' . $domain );
					continue;
				}
				$authorizationsChallenges[ $domain ][] = new AuthorizationChallenge(
					$authorizationsResponse['identifier']['value'],
					$challenge['status'],
					$challenge['type'],
					$challenge['url'],
					$challenge['token'],
					$challenge['token'] . '.' . $base64encoder->encode( $client->getJWKThumbprint() )
				);
			}
		}

		return new CertificateOrder( $authorizationsChallenges, $orderEndpoint );
	}

	public function revokeAuthorizationChallenge(AuthorizationChallenge $challenge)
	{
		$payload = [
			'identifiers' => [[
						'type' => 'dns',
						'value' => $challenge->getDomain(),
				]]
		];

		$client      = $this->getHttpClient();
		$resourceUrl = $this->getResourceUrl( ResourcesDirectory::NEW_ORDER );
		$response    = $client->request( 'POST', $resourceUrl, $client->signKidPayload( $resourceUrl, $this->getResourceAccount(), $payload ) );
		if ( ! isset( $response['authorizations'] ) || ! $response['authorizations'] ) {
			\EE::warning( 'Challenge not supported for domain' );

			return false;
		}

		$orderEndpoint = $client->getLastLocation();
		foreach ($response['authorizations'] as $authorizationEndpoint) {
			$authorizationsResponse = $client->request('POST', $authorizationEndpoint, $client->signKidPayload($authorizationEndpoint, $this->getResourceAccount(), [ 'status' => 'deactivated' ]));
		}
		return true;
	}
}


/**
 * acmephp's parser requires a subject CN, which certificates from LE's newer profiles (and Pebble's default one) don't have.
 */
class EECertificateParser extends CertificateParser {

	public function parse( Certificate $certificate ) {
		$rawData = openssl_x509_parse( $certificate->getPEM() );

		if ( ! is_array( $rawData ) || isset( $rawData['subject']['CN'] ) || ! isset( $rawData['extensions']['subjectAltName'], $rawData['serialNumber'], $rawData['validFrom_time_t'], $rawData['validTo_time_t'] ) ) {
			return parent::parse( $certificate );
		}

		$san = [];
		foreach ( explode( ',', $rawData['extensions']['subjectAltName'] ) as $item ) {
			if ( false !== strpos( $item, ':' ) ) {
				$san[] = explode( ':', trim( $item ), 2 )[1];
			}
		}
		if ( empty( $san ) ) {
			return parent::parse( $certificate );
		}

		// Use the first SAN as the subject, as LE's classic profile does.
		return new ParsedCertificate(
			$certificate,
			$san[0],
			isset( $rawData['issuer']['CN'] ) ? $rawData['issuer']['CN'] : null,
			$rawData['subject'] === $rawData['issuer'],
			new \DateTime( '@' . $rawData['validFrom_time_t'] ),
			new \DateTime( '@' . $rawData['validTo_time_t'] ),
			$rawData['serialNumber'],
			$san
		);
	}
}

class Site_Letsencrypt {

	private $accountKeyPair;
	private $httpClient;
	private $base64SafeEncoder;
	private $keyParser;
	private $dataSigner;
	private $serverErrorHandler;
	private $serializer;
	private $master;
	private $backup;
	private $client;
	private $repository;
	private $conf_dir;

	/**
	 * @var array TXT values the last authorize() published through the DNS API, by record name.
	 */
	private $published_dns_records = [];

	function __construct() {
		$this->conf_dir = EE_ROOT_DIR . '/services/nginx-proxy/acme-conf';
		$this->setRepository();
		$this->setAcmeClient();
	}

	private function setAcmeClient() {

		if ( ! $this->repository->hasAccountKeyPair() ) {
			// Missing key plus existing LE domain state means the key was lost, not a first run; warn before regenerating.
			if ( $this->hasExistingLetsencryptState() ) {
				\EE::warning( 'Let\'s Encrypt account key not found, but existing certificate state was detected under ' . $this->conf_dir . '. The key appears to have been lost (e.g. host migration or snapshot restore), so a new one is being generated.' );
				\EE::warning( 'Existing certificates stay valid and will be renewed under a new Let\'s Encrypt account, but challenges still pending under the old account cannot be completed and must be restarted.' );
				\EE::warning( 'To keep the old account, restore ' . $this->conf_dir . '/account/ from a backup before the next SSL operation.' );
			}

			\EE::debug( 'No account key pair was found, generating one.' );
			\EE::debug( 'Generating a key pair' );

			$keygen         = new KeyPairGenerator();
			$accountKeyPair = $keygen->generateKeyPair();
			\EE::debug( 'Key pair generated, storing' );
			$this->repository->storeAccountKeyPair( $accountKeyPair );
		} else {
			\EE::debug( 'Loading account keypair' );
			$accountKeyPair = $this->repository->loadAccountKeyPair();
		}

		$this->accountKeyPair ?? $this->accountKeyPair = $accountKeyPair;

		$secureHttpClient = $this->getSecureHttpClient();
		$csrSigner        = new CertificateRequestSigner();

		$this->client = new EEAcmeClient( $secureHttpClient, 'https://acme-v02.api.letsencrypt.org/directory', $csrSigner );

	}

	/**
	 * Checks for AcmePhp's per-domain dirs under acme-conf, which are only created after an account key exists.
	 * nginx-proxy/certs/ is ignored as it also holds custom/self-signed certs.
	 *
	 * @return bool True if prior LE domain state exists.
	 */
	private function hasExistingLetsencryptState() {
		$var_domains  = glob( $this->conf_dir . '/var/*', GLOB_ONLYDIR );
		$cert_domains = glob( $this->conf_dir . '/certs/*', GLOB_ONLYDIR );

		return ! empty( $var_domains ) || ! empty( $cert_domains );
	}

	private function setRepository( $enable_backup = false ) {
		$this->serializer ?? $this->serializer = new Serializer(
			[ new PemNormalizer(), new GetSetMethodNormalizer() ],
			[ new PemEncoder(), new JsonEncoder() ]
		);
		$this->master ?? $this->master = new Filesystem( new Local( $this->conf_dir ) );
		$this->backup ?? $this->backup = new Filesystem( new NullAdapter() );

		$this->repository = new Repository( $this->serializer, $this->master, $this->backup, $enable_backup );
	}

	private function getSecureHttpClient() {
		$this->httpClient ?? $this->httpClient = new Client();
		$this->base64SafeEncoder ?? $this->base64SafeEncoder = new Base64SafeEncoder();
		$this->keyParser ?? $this->keyParser = new KeyParser();
		$this->dataSigner ?? $this->dataSigner = new DataSigner();
		$this->serverErrorHandler ?? $this->serverErrorHandler = new ServerErrorHandler();

		return new SecureHttpClient(
			$this->accountKeyPair,
			$this->httpClient,
			$this->base64SafeEncoder,
			$this->keyParser,
			$this->dataSigner,
			$this->serverErrorHandler
		);
	}

	/**
	 * Function to register mail to letsencrypt.
	 *
	 * @param string $email Mail id to be registered.
	 *
	 * @throws \Exception
	 * @return bool Success.
	 */
	public function register( $email ) {
		try {
			$this->client->registerAccount( null, $email );
		} catch ( \Exception $e ) {
			\EE::warning( 'It seems you\'re in local environment or used invalid email or there is some issue with network, please check logs. Skipping letsencrypt.' );
			throw  $e;
		}
		\EE::debug( "Account with email id: $email registered successfully!" );

		return true;
	}

	/**
	 * Function to authorize the letsencrypt request and get the token for challenge.
	 *
	 * @param array $domains Domains to be authorized.
	 * @param bool $wildcard Is the authorization for wildcard or not.
	 *
	 * @throws \Exception
	 * @return bool Success.
	 */
	public function authorize( Array $domains, $wildcard = false, $preferred_challenge = '' ) {
		$is_solver_dns = ( $wildcard || 'dns' === $preferred_challenge ) ? true : false;
		if ( $is_solver_dns ) {
			$solver = empty ( get_config_value( 'cloudflare-api-key' ) ) ? new SimpleDnsSolver( null, new ConsoleOutput() ) : new SimpleDnsCloudflareSolver( null, new ConsoleOutput() );
		} else {
			$solver = new SimpleHttpSolver();
		}
		$solverName                  = $is_solver_dns ? 'dns-01' : 'http-01';
		$this->published_dns_records = [];
		try {
			$order = $this->client->requestOrder( $domains );
		} catch ( \Exception $e ) {
			// A rate limit is a distinct failure from a non-public domain; emit a clear, actionable message for it.
			if ( $this->is_rate_limit_exception( $e ) ) {
				\EE::warning( 'Let\'s Encrypt rate limit hit for: ' . implode( ', ', $domains ) . ' (' . $e->getMessage() . '). Please wait before retrying. Ref: https://letsencrypt.org/docs/rate-limits/' );
			} else {
				\EE::warning( 'Let\'s Encrypt order request failed (' . $e->getMessage() . '). It seems you\'re in local environment or using non-public domain, please check logs. Skipping letsencrypt.' );
			}

			return false;
		}
		$authorizationChallengesToSolve = [];
		foreach ( $order->getAuthorizationsChallenges() as $domainKey => $authorizationChallenges ) {
			$authorizationChallenge = null;
			foreach ( $authorizationChallenges as $candidate ) {
				if ( 'valid' === $candidate->getStatus() ) {
					\EE::debug( 'Authorization challenge already solved. Challenge: ' . print_r( $candidate, true ) );
					continue 2;
				}
				if ( $solver->supports( $candidate ) ) {
					$authorizationChallenge = $candidate;
					\EE::debug( 'Authorization challenge supported by solver. Solver: ' . $solverName . ' Challenge: ' . $candidate->getType() );
					break;
				}
				\EE::debug( 'Authorization challenge not supported by solver. Solver: ' . $solverName . ' Challenge: ' . $candidate->getType() );
				\EE::debug( print_r( $candidate, true ) );
			}
			if ( null === $authorizationChallenge ) {
				\EE::warning( 'Challenge not supported for domain ' . $domainKey );

				return false;
			}
			\EE::debug( 'Storing authorization challenge. Domain: ' . $domainKey . ' Challenge: ' . print_r( $authorizationChallenge->toArray(), true ) );

			$this->repository->storeDomainAuthorizationChallenge( $domainKey, $authorizationChallenge );
			$authorizationChallengesToSolve[] = $authorizationChallenge;
		}

		/** @var AuthorizationChallenge $authorizationChallenge */
		foreach ( $authorizationChallengesToSolve as $authorizationChallenge ) {
			\EE::debug( 'Solving authorization challenge: Domain: ' . $authorizationChallenge->getDomain() . ' Challenge: ' . print_r( $authorizationChallenge->toArray(), true ) );
			$solver->solve( $authorizationChallenge );

			if ( ! $is_solver_dns ) {
				$token   = $authorizationChallenge->toArray()['token'];
				$payload = $authorizationChallenge->toArray()['payload'];

				$fs        = new \Symfony\Component\Filesystem\Filesystem();
				$rule_file = EE_ROOT_DIR . '/services/nginx-proxy/vhost.d/default';
				$fs->copy( SITE_TEMPLATE_ROOT . '/vhost.d_default_letsencrypt.mustache', $rule_file );
				$this->chmod_unless_link( $rule_file, 0644 );
				$challange_dir  = $this->prepare_http_challenge_dir( true );
				$challange_file = $challange_dir . '/' . $token;
				\EE::debug( 'Creating challange file ' . $challange_file );
				$fs->dumpFile( $challange_file, $payload );
				// dumpFile() keeps the mode of a file it replaces, or follows the umask for a new one.
				$this->chmod_unless_link( $challange_file, 0644 );
				reload_global_nginx_proxy();
			}
		}

		if ( $solver instanceof SimpleDnsCloudflareSolver ) {
			$this->published_dns_records = $solver->get_created_records();
		}

		$this->repository->storeCertificateOrder( $domains, $order );

		return true;
	}

	/**
	 * TXT records the last authorize() published through the DNS API, to wait for before validation.
	 *
	 * @return array Expected values by record name.
	 */
	public function getPublishedDnsRecords() {
		return $this->published_dns_records;
	}

	public function revokeAuthorizationChallenges( array $domains ) {
		foreach ( $domains as $domain ) {
			if ( $this->repository->hasDomainAuthorizationChallenge( $domain ) ) {
				$challenge = $this->repository->loadDomainAuthorizationChallenge( $domain );

				try {
					$this->client->revokeAuthorizationChallenge( $challenge );
					$this->repository->removeDomainAuthorizationChallenge( $domain );
					\EE::debug( 'Domain Authorization Challenge for ' . $domain . ' revoked successfully' );
				} catch ( CertificateRevocationException | AcmeCliException $e ) {
					\EE::debug( $e->getMessage() );
				} catch ( RateLimitedServerException $e ) {
					// Revoking uses new-order too; stop here and let authorize() report the rate limit.
					\EE::debug( $e->getMessage() );

					return;
				}
			} else {
				\EE::debug( 'Domain Authorization Challenge for ' . $domain . ' not found locally' );
			}
		}
	}

	public function revokeCertificates( array $domains ) {
		$reasonCode = null; // ok to be null. LE expects 0 as default reason.

		try {
			$revocationReason = isset( $reasonCode[0] ) ? new RevocationReason( $reasonCode[0] ) : RevocationReason::createDefaultReason();
		} catch ( \InvalidArgumentException $e ) {
			\EE::error( 'Reason code must be one of: ' . PHP_EOL . implode( PHP_EOL, RevocationReason::getFormattedReasons() ) );
		}

		foreach ( $domains as $domain ) {
			if ( gettype( $domain ) === 'string' ) {
				if ( $this->repository->hasDomainCertificate( $domain ) ) {
					$certificate = $this->repository->loadDomainCertificate( $domain );
				} else {
					\EE::debug( 'Certificate for ' . $domain . ' not found locally' );
					continue;
				}
			} elseif ( get_class( $domain ) === 'AcmePhp\Ssl\Certificate' ) {
				$certificate = $domain;
			} else {
				\EE::error( 'Unknown type of certificate ' . get_class( $domain ) );
			}

			try {
				$this->client->revokeCertificate( $certificate, $revocationReason );
				$domain = ( gettype( $domain ) === 'string' ? $domain : get_class( $domain ) ) === 'AcmePhp\Ssl\Certificate' ? array_search( $domain, $domains ) : '';
				\EE::debug( 'Certificate for ' . $domain . ' revoked successfully' );
			} catch ( CertificateRevocationException $e ) {
				\EE::debug( $e->getMessage() );
			}
		}
	}

	public function removeDomain( array $domains ) {
		try {
			$this->repository->removeDomain( $domains );
		} catch ( AcmeCliException $e ) {
			\EE::debug( $e->getMessage() );
		}
	}

	public function loadDomainCertificates( array $domains ) {
		$certificates = [];

		foreach ( $domains as $domain ) {
			if ( $this->repository->hasDomainCertificate( $domain ) ) {
				$certificates[ $domain ] = $this->repository->loadDomainCertificate( $domain );
			}
		}

		return $certificates;
	}

	public function check( Array $domains, $wildcard = false, $preferred_challenge = '', $force = false ) {
		$is_solver_dns = ( $wildcard || 'dns' === $preferred_challenge ) ? true : false;
		\EE::debug( ( 'Starting check with solver ' ) . ( $is_solver_dns ? 'dns' : 'http' ) );
		if ( $is_solver_dns ) {
			$solver = empty ( get_config_value( 'cloudflare-api-key' ) ) ? new SimpleDnsSolver( null, new ConsoleOutput() ) : new SimpleDnsCloudflareSolver( null, new ConsoleOutput() );
		} else {
			$solver = new SimpleHttpSolver();
			// A pending order is validated against the token file an earlier authorize() wrote, so fix up what it left behind.
			try {
				$this->prepare_http_challenge_dir( false );
			} catch ( \Exception $e ) {
				\EE::debug( 'Unable to repair the HTTP-01 challenge dir: ' . $e->getMessage() );
			}
		}
		$validator = new ChainValidator(
			[
				new WaitingValidator( new HttpValidator() ),
				new WaitingValidator( new DnsValidator() )
			]
		);

		$order = null;
		if ( $this->repository->hasCertificateOrder( $domains ) ) {
			$order = $this->repository->loadCertificateOrder( $domains );
			\EE::debug( sprintf( 'Loading the authorization token for domains %s ...', implode( ', ', $domains ) ) );
		}

		// Self-heal stale orders: once LE invalidates or expires (~7 days) an authorization, the stored order can never
		// validate, and only init_le() calls authorize(), so a retry via ssl-verify must rebuild the order here.
		// A live (pending) order is left untouched, so the "DNS not ready yet, retry later" case is unchanged.
		if ( $order && $this->isCertificateOrderStale( $order, $domains, $solver ) ) {
			\EE::debug( 'Stored ACME order is stale/expired; requesting a fresh order.' );
			try {
				$this->revokeAuthorizationChallenges( $domains );
			} catch ( \Exception $e ) {
				\EE::debug( 'Revoking stale authorization challenges failed: ' . $e->getMessage() );
			}
			// The stale order is kept until authorize() overwrites it, so a failed rebuild is retried on the next run.
			if ( ! $this->authorize( $domains, $wildcard, $preferred_challenge ) ) {
				return false;
			}

			// Manual DNS-01 rebuild issues a brand-new TXT token that authorize() only printed above; the old record
			// is now wrong, so validating immediately would fail confusingly. Stop and let the user publish it first.
			// (HTTP-01 wrote the token file + reloaded nginx, and Cloudflare DNS publishes automatically — both fall through.)
			if ( $is_solver_dns && empty( get_config_value( 'cloudflare-api-key' ) ) ) {
				$primary_domain = str_replace( '*.', '', $domains[0] );
				\EE::warning( "The previous ACME order for $primary_domain had expired or failed. A fresh DNS-01 challenge was issued and its new TXT record is printed above." );
				\EE::log( "Publish the new TXT record, then re-run: ee site ssl-verify $primary_domain" . ( $force ? ' --force' : '' ) );

				return false;
			}
			if ( $is_solver_dns ) {
				\EE\Site\Utils\wait_for_dns_txt_records( $this->published_dns_records );
			}

			$order = $this->repository->loadCertificateOrder( $domains );
		}

		$authorizationChallengeToCleanup = [];
		foreach ( $domains as $domain ) {
			if ( $order ) {
				$authorizationChallenge  = null;
				$authorizationChallenges = $order->getAuthorizationChallenges( $domain );
				foreach ( $authorizationChallenges as $challenge ) {
					if ( $solver->supports( $challenge ) ) {
						$authorizationChallenge = $challenge;
						break;
					}
				}
				if ( null === $authorizationChallenge ) {
					\EE::warning( 'Challenge not supported for domain' );

					return false;
				}
			} else {
				if ( ! $this->repository->hasDomainAuthorizationChallenge( $domain ) ) {
					$site   = str_replace( '*.', '', $domains[0] );
					$enable = "ee site update $site --ssl=le" . ( $wildcard ? ' --wildcard' : '' );
					$hint   = "Start a new order with `ee site update $site --ssl=off`, then `$enable`.";
					\EE::error( "Domain: $domain not yet authorized/has not been started of with EasyEngine letsencrypt site creation. $hint" );
				}
				$authorizationChallenge = $this->repository->loadDomainAuthorizationChallenge( $domain );
				if ( ! $solver->supports( $authorizationChallenge ) ) {
					\EE::warning( 'Challenge not supported for domain' );

					return false;
				}
			}
			\EE::debug( 'Challenge loaded.' );

			$authorizationChallenge = $this->client->reloadAuthorization( $authorizationChallenge );
			if ( ! $authorizationChallenge->isValid() ) {
				try {
					\EE::debug( sprintf( 'Testing the challenge for domain %s', $domain ) );
					if ( ! $validator->isValid( $authorizationChallenge ) ) {
						\EE::warning( 'Can not validate challenge for domain ' . $domain );

						return false;
					}

					\EE::debug( sprintf( 'Requesting authorization check for domain %s', $domain ) );
					$this->client->challengeAuthorization( $authorizationChallenge );
					$authorizationChallengeToCleanup[] = $authorizationChallenge;
				} catch ( \Exception $e ) {
					\EE::debug( $e->getMessage() );
					\EE::warning( 'Challenge Authorization failed (' . $e->getMessage() . '). Check logs and check if your domain is pointed correctly to this server.' );

					return false;
				}
			}
		}

		\EE::log( 'The authorization check was successful!' );

		if ( $solver instanceof MultipleChallengesSolverInterface ) {
			$solver->cleanupAll( $authorizationChallengeToCleanup );
		} else {
			/** @var AuthorizationChallenge $authorizationChallenge */
			foreach ( $authorizationChallengeToCleanup as $authorizationChallenge ) {
				$solver->cleanup( $authorizationChallenge );
			}
		}

		return true;
	}

	/**
	 * Determine whether a stored ACME order can no longer be used to validate the given domains.
	 *
	 * An order is stale when LE reports a challenge as `invalid`, answers 404 for it (the authorization expired, which
	 * LE does for orders left pending for ~7 days, or was purged) or when it lacks a challenge for a requested domain.
	 * `pending`, `processing` and `valid` challenges are still live and are NOT stale, so an in-progress retry is kept.
	 *
	 * @param CertificateOrder $order   The loaded order to inspect.
	 * @param array            $domains Requested domains for this order.
	 * @param SolverInterface  $solver  Solver whose challenge type is checked, as in check().
	 *
	 * @return bool True if the order should be discarded and rebuilt.
	 */
	private function isCertificateOrderStale( $order, array $domains, $solver ) {
		foreach ( $domains as $domain ) {
			try {
				// Throws if the order has no challenge for this requested domain (e.g. SAN set changed).
				$authorizationChallenges = $order->getAuthorizationChallenges( $domain );
			} catch ( \Exception $e ) {
				\EE::debug( sprintf( 'No authorization challenge in stored order for %s: %s', $domain, $e->getMessage() ) );

				return true;
			}

			// Check the challenge check() will use: once one challenge is attempted, LE drops the others (404).
			foreach ( $authorizationChallenges as $challenge ) {
				if ( ! $solver->supports( $challenge ) ) {
					continue;
				}

				try {
					// reloadAuthorization refetches the challenge's live status from LE.
					$challenge = $this->client->reloadAuthorization( $challenge );
				} catch ( \Throwable $e ) {
					// LE answers 404 ("Expired authorization") once the authorization has expired.
					if ( $e instanceof AcmeCoreServerException && 404 === $e->getCode() ) {
						\EE::debug( sprintf( 'Authorization for %s has expired or no longer exists: %s', $domain, $e->getMessage() ) );

						return true;
					}

					// Any other failure (5xx, 429, timeouts) is inconclusive, NOT stale: tearing down a healthy
					// in-flight order on a blip would hit the rate-limited newOrder endpoint.
					\EE::debug( sprintf( 'Reloading authorization for %s failed (treating as inconclusive, keeping order): %s', $domain, $e->getMessage() ) );

					return false;
				}

				// A challenge is pending, processing, valid or invalid (RFC 8555 7.1.6); only invalid is unusable.
				if ( ! in_array( $challenge->getStatus(), [ 'pending', 'processing', 'valid' ], true ) ) {
					\EE::debug( sprintf( 'Authorization for %s has stale status "%s".', $domain, $challenge->getStatus() ) );

					return true;
				}

				break;
			}
		}

		return false;
	}

	public function request( $domain, $altNames = [], $email, $force = false ) {
		$alternativeNames = array_unique( $altNames );
		sort( $alternativeNames );

		// Certificate renewal
		if ( $this->hasValidCertificate( $domain, $alternativeNames ) ) {
			\EE::debug( "Certificate found for $domain, executing renewal" );

			return $this->executeRenewal( $domain, $alternativeNames, $email, $force );
		}

		\EE::debug( "No certificate found, executing first request for $domain" );

		// Certificate first request
		return $this->executeFirstRequest( $domain, $alternativeNames, $email );
	}

	/**
	 * Request a first certificate for the given domain.
	 *
	 * @param string $domain
	 * @param array $alternativeNames
	 */
	private function executeFirstRequest( $domain, array $alternativeNames, $email ) {
		\EE::log( 'Executing first request.' );

		// Order first, so a missing order can't replace the key of the certificate that is still served.
		$domains = array_merge( [ $domain ], $alternativeNames );
		\EE::debug( sprintf( 'Loading the order related to the domains %s .', implode( ', ', $domains ) ) );
		if ( ! $this->repository->hasCertificateOrder( $domains ) ) {
			\EE::error( "$domain has not yet been authorized." );
		}
		$order = $this->repository->loadCertificateOrder( $domains );

		// Restored if no certificate is stored below: they belong to the stored certificate, if there is one.
		$previous_key_pair = $this->repository->hasDomainKeyPair( $domain ) ? $this->repository->loadDomainKeyPair( $domain ) : null;
		$previous_dn       = $this->repository->hasDomainDistinguishedName( $domain ) ? $this->repository->loadDomainDistinguishedName( $domain ) : null;

		try {
			// Generate domain key pair
			$keygen        = new KeyPairGenerator();
			$domainKeyPair = $keygen->generateKeyPair();
			$this->repository->storeDomainKeyPair( $domain, $domainKeyPair );

			\EE::debug( "$domain Domain key pair generated and stored" );

			$distinguishedName = $this->getOrCreateDistinguishedName( $domain, $alternativeNames, $email );
			// TODO: ask them ;)
			\EE::debug( 'Distinguished name informations have been stored locally for this domain (they won\'t be asked on renewal).' );

			// Request
			\EE::log( sprintf( 'Requesting first certificate for domain %s.', $domain ) );
			$csr      = new CertificateRequest( $distinguishedName, $domainKeyPair );
			$response = $this->client->finalizeOrder( $order, $csr );
			\EE::log( 'Certificate received' );

			// finalizeOrder() skips the CSR for an already-finalized order and returns that order's certificate, issued for another key.
			if ( ! openssl_x509_check_private_key( $response->getCertificate()->getPEM(), $domainKeyPair->getPrivateKey()->getPEM() ) ) {
				throw new \Exception( 'the returned certificate does not match the new domain key (the stored order was already finalized)' );
			}
		} catch ( \Throwable $e ) {
			// Logged first, so a restore that fails too doesn't hide the reason. Not print_r(): its trace args hold the new private key.
			\EE::debug( (string) $e );
			if ( $previous_key_pair ) {
				$this->repository->storeDomainKeyPair( $domain, $previous_key_pair );
			}
			if ( $previous_dn ) {
				$this->repository->storeDomainDistinguishedName( $domain, $previous_dn );
			}
			$kept = $this->repository->hasDomainCertificate( $domain ) ? ' The current certificate is kept.' : '';
			\EE::warning( sprintf( 'Certificate request for %s failed: %s.%s', $domain, $e->getMessage(), $kept ) );

			return false;
		}

		// Store
		$this->repository->storeDomainCertificate( $domain, $response->getCertificate() );
		\EE::log( 'Certificate stored' );

		// Post-generate actions
		$this->moveCertsToNginxProxy( $domain );

		return true;
	}

	private function moveCertsToNginxProxy( string $domain ) {

		$key_source_file   = strtr( $this->conf_dir . '/' . Repository::PATH_DOMAIN_KEY_PRIVATE, [ '{domain}' => $domain ] );
		$crt_source_file   = strtr( $this->conf_dir . '/' . Repository::PATH_DOMAIN_CERT_FULLCHAIN, [ '{domain}' => $domain ] );
		$chain_source_file = strtr( $this->conf_dir . '/' . Repository::PATH_DOMAIN_CERT_CHAIN, [ '{domain}' => $domain ] );

		$key_dest_file   = EE_ROOT_DIR . '/services/nginx-proxy/certs/' . $domain . '.key';
		$crt_dest_file   = EE_ROOT_DIR . '/services/nginx-proxy/certs/' . $domain . '.crt';
		$chain_dest_file = EE_ROOT_DIR . '/services/nginx-proxy/certs/' . $domain . '.chain.pem';

		// A mismatched pair fails nginx -t, which blocks every later reload of the shared proxy.
		if ( is_readable( $crt_source_file ) && is_readable( $key_source_file ) && ! openssl_x509_check_private_key( file_get_contents( $crt_source_file ), file_get_contents( $key_source_file ) ) ) {
			throw new \Exception( sprintf( 'Certificate %s does not match its private key; not deploying it.', $crt_source_file ) );
		}

		// Stage temps in the destination dir and rename() them in, so a failed copy never leaves a half-written live key/cert.
		// Each rename is atomic, the set is not; an already-renamed file is not rolled back.
		$copy_map = [
			$key_source_file   => $key_dest_file,
			$crt_source_file   => $crt_dest_file,
			$chain_source_file => $chain_dest_file,
		];

		$temp_files = [];
		foreach ( $copy_map as $source => $dest ) {
			$temp = $dest . '.tmp';
			if ( ! copy( $source, $temp ) ) {
				// Include the current temp: a failed copy may still have created a partial file.
				array_map( 'unlink', array_filter( array_merge( array_keys( $temp_files ), [ $temp ] ), 'file_exists' ) );
				throw new \Exception( sprintf( 'Failed to copy certificate file %s to %s.', $source, $temp ) );
			}
			$temp_files[ $temp ] = $dest;
			// Keep the live file's mode on renewal, as the previous in-place copy() did.
			if ( file_exists( $dest ) ) {
				chmod( $temp, fileperms( $dest ) & 0777 );
			}
		}

		foreach ( $temp_files as $temp => $dest ) {
			if ( ! rename( $temp, $dest ) ) {
				array_map( 'unlink', array_filter( array_keys( $temp_files ), 'file_exists' ) );
				throw new \Exception( sprintf( 'Failed to move certificate file %s to %s.', $temp, $dest ) );
			}
		}
	}

	/**
	 * Check expiry if a certificate is already expired.
	 *
	 * @param string $domain
	 */
	public function isAlreadyExpired( $domain ) {

		try {
			// Check expiration date to avoid too much renewal
			\EE::log( "Loading current certificate for $domain" );

			$certificate       = $this->repository->loadDomainCertificate( $domain );
			$certificateParser = new EECertificateParser();
			$parsedCertificate = $certificateParser->parse( $certificate );

			if ( $parsedCertificate->getValidTo()->format( 'U' ) - time() < 0 ) {
				\EE::log(
					sprintf(
						'Current certificate is already expired on %s, renewal is necessary.',
						$parsedCertificate->getValidTo()->format( 'Y-m-d H:i:s' )
					)
				);

				return true;
			}
		} catch ( \Exception $e ) {
			\EE::warning( $e->getMessage() );
		}

		return false;
	}

	/**
	 * Check expiry of a certificate.
	 *
	 * @param string $domain
	 */
	public function isRenewalNecessary( $domain ) {

		// Check expiration date to avoid too much renewal
		\EE::log( "Loading current certificate for $domain" );

		$certificate       = $this->repository->loadDomainCertificate( $domain );
		$certificateParser = new EECertificateParser();
		$parsedCertificate = $certificateParser->parse( $certificate );

		// 3024000 = 35 days.
		if ( $parsedCertificate->getValidTo()->format( 'U' ) - time() >= 3024000 ) {
			\EE::log(
				sprintf(
					'Current certificate is valid until %s, renewal is not necessary.',
					$parsedCertificate->getValidTo()->format( 'Y-m-d H:i:s' )
				)
			);

			return false;
		}

		return true;
	}

	/**
	 * Whether the given exception is a Let's Encrypt `rateLimited` ACME error.
	 *
	 * @param \Throwable $e
	 *
	 * @return bool
	 */
	private function is_rate_limit_exception( $e ) {
		if ( $e instanceof RateLimitedServerException ) {
			return true;
		}

		// No bare "too many" match: it also hits unrelated errors like "Too many open files".
		return false !== stripos( $e->getMessage(), 'ratelimited' );
	}

	/**
	 * Renew a given domain certificate.
	 *
	 * @param string $domain
	 * @param array $alternativeNames
	 * @param string $email
	 * @param bool $force
	 */
	private function executeRenewal( $domain, array $alternativeNames, $email, $force = false ) {
		try {
			// Check expiration date to avoid too much renewal
			\EE::log( "Loading current certificate for $domain" );

			$certificate = $this->repository->loadDomainCertificate( $domain );

			if ( ! $force ) {
				$certificateParser = new EECertificateParser();
				$parsedCertificate = $certificateParser->parse( $certificate );

				// 3024000 = 35 days.
				if ( $parsedCertificate->getValidTo()->format( 'U' ) - time() >= 3024000 ) {

					\EE::log(
						sprintf(
							'Current certificate is valid until %s, renewal is not necessary.',
							$parsedCertificate->getValidTo()->format( 'Y-m-d H:i:s' )
						)
					);

					return true;
				}

				\EE::log(
					sprintf(
						'Current certificate will expire in less than 35 days (%s), renewal is required.',
						$parsedCertificate->getValidTo()->format( 'Y-m-d H:i:s' )
					)
				);
			} else {
				\EE::log( 'Forced renewal.' );
			}

			// Key pair
			\EE::debug( 'Loading domain key pair...' );
			$domainKeyPair = $this->repository->loadDomainKeyPair( $domain );

			// Distinguished name
			\EE::debug( 'Loading domain distinguished name...' );
			$distinguishedName = $this->getOrCreateDistinguishedName( $domain, $alternativeNames, $email );

			// Order
			$domains = array_merge( [ $domain ], $alternativeNames );
			\EE::debug( sprintf( 'Loading the order related to the domains %s.', implode( ', ', $domains ) ) );
			if ( ! $this->repository->hasCertificateOrder( $domains ) ) {
				\EE::error( "$domain has not yet been authorized." );
			}
			$order = $this->repository->loadCertificateOrder( $domains );

			// Renewal
			\EE::log( sprintf( 'Renewing certificate for domain %s.', $domain ) );
			$csr      = new CertificateRequest( $distinguishedName, $domainKeyPair );
			$response = $this->client->finalizeOrder( $order, $csr );
			\EE::log( 'Certificate received' );

			$this->repository->storeDomainCertificate( $domain, $response->getCertificate() );
			\EE::log( 'Certificate stored' );

			// Post-generate actions
			$this->moveCertsToNginxProxy( $domain );
			\EE::log( 'Certificate renewed successfully!' );

			return true;

		} catch ( \Exception $e ) {
			\EE::warning( 'A critical error occurred during certificate renewal: ' . $e->getMessage() );
			\EE::debug( (string) $e );
			// A rate limit is not a misconfigured-domain failure; point the user to the LE rate-limit docs.
			if ( $this->is_rate_limit_exception( $e ) ) {
				\EE::warning( 'Let\'s Encrypt rate limit hit for: ' . $domain . '. Please wait before retrying. Ref: https://letsencrypt.org/docs/rate-limits/' );
			}
			\EE::log( 'You can fix the issue and re-run: ee site ssl-verify ' . $domain . ( $force ? ' --force' : '' ) );

			return false;
		} catch ( \Throwable $e ) {
			\EE::warning( 'A critical error occurred during certificate renewal: ' . $e->getMessage() );
			\EE::debug( (string) $e );
			// A rate limit is not a misconfigured-domain failure; point the user to the LE rate-limit docs.
			if ( $this->is_rate_limit_exception( $e ) ) {
				\EE::warning( 'Let\'s Encrypt rate limit hit for: ' . $domain . '. Please wait before retrying. Ref: https://letsencrypt.org/docs/rate-limits/' );
			}
			\EE::log( 'You can fix the issue and re-run: ee site ssl-verify ' . $domain . ( $force ? ' --force' : '' ) );

			return false;
		}
	}

	private function hasValidCertificate( $domain, array $alternativeNames ) {
		if ( ! $this->repository->hasDomainCertificate( $domain ) ) {
			return false;
		}

		if ( ! $this->repository->hasDomainKeyPair( $domain ) ) {
			return false;
		}

		if ( ! $this->repository->hasDomainDistinguishedName( $domain ) ) {
			return false;
		}

		if ( $this->repository->loadDomainDistinguishedName( $domain )->getSubjectAlternativeNames() !== $alternativeNames ) {
			return false;
		}

		return true;
	}

	/**
	 * Retrieve the stored distinguishedName or create a new one if needed.
	 *
	 * @param string $domain
	 * @param array $alternativeNames
	 *
	 * @return DistinguishedName
	 */
	private function getOrCreateDistinguishedName( $domain, array $alternativeNames, $email ) {
		if ( $this->repository->hasDomainDistinguishedName( $domain ) ) {
			$original = $this->repository->loadDomainDistinguishedName( $domain );

			// Honor an updated le-mail on renewal; fall back to stored email only when none is passed.
			$email_address = ! empty( $email ) ? $email : $original->getEmailAddress();

			$distinguishedName = new DistinguishedName(
				$domain,
				$original->getCountryName(),
				$original->getStateOrProvinceName(),
				$original->getLocalityName(),
				$original->getOrganizationName(),
				$original->getOrganizationalUnitName(),
				$email_address,
				$alternativeNames
			);
		} else {
			// Ask DistinguishedName
			$distinguishedName = new DistinguishedName(
				$domain,
				// TODO: Ask and fill these values properly
				'US',
				'CA',
				'Mountain View',
				'Let\'s Encrypt',
				'Let\'s Encrypt Authority X3',
				$email,
				$alternativeNames
			);

		}

		$this->repository->storeDomainDistinguishedName( $domain, $distinguishedName );

		return $distinguishedName;
	}

	/**
	 * Create the HTTP-01 challenge dir, or repair one a strict umask left 0700 (it outlives a failed verify), so nginx-proxy can read it.
	 * Stale token files are kept: `ssl-verify` retries a pending order against the token on disk.
	 *
	 * @param bool $create Create the dir when it is missing.
	 *
	 * @throws \Symfony\Component\Filesystem\Exception\IOException
	 * @return string The acme-challenge dir.
	 */
	private function prepare_http_challenge_dir( $create ) {
		$fs  = new \Symfony\Component\Filesystem\Filesystem();
		$dir = EE_ROOT_DIR . '/services/nginx-proxy/html';
		clearstatcache();
		foreach ( [ '.well-known', 'acme-challenge' ] as $part ) {
			$dir .= '/' . $part;
			// Only EE creates these, as real dirs; never chmod through a link planted here.
			if ( is_link( $dir ) || is_file( $dir ) ) {
				$fs->remove( $dir );
			}
			if ( ! is_dir( $dir ) ) {
				if ( ! $create ) {
					return $dir;
				}
				$fs->mkdir( $dir, 0755 );
			}
			$fs->chmod( $dir, 0755 );
		}

		foreach ( scandir( $dir ) as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				$this->chmod_unless_link( $dir . '/' . $entry, 0644 );
			}
		}

		return $dir;
	}

	/**
	 * Set a regular file's mode, leaving symlinks (and their targets) alone.
	 */
	private function chmod_unless_link( $file, $mode ) {
		clearstatcache( true, $file );
		if ( ! is_link( $file ) && is_file( $file ) ) {
			( new \Symfony\Component\Filesystem\Filesystem() )->chmod( $file, $mode );
		}
	}

	/**
	 * Cleanup created challenge files and specific rule sets for it.
	 */
	public function cleanup() {

		$fs = new \Symfony\Component\Filesystem\Filesystem();

		$challange_dir = EE_ROOT_DIR . '/services/nginx-proxy/html/.well-known';
		$challange_rule_file = EE_ROOT_DIR . '/services/nginx-proxy/vhost.d/default';
		if ( $fs->exists( $challange_rule_file ) ) {
			$fs->remove( $challange_rule_file );
		}
		if ( $fs->exists( $challange_dir ) ) {
			$fs->remove( $challange_dir );
		}
	}

	/**
	 * Check if a domain has a stored ACME authorization challenge.
	 *
	 * @param string $domain The domain to check for a stored challenge.
	 *
	 * @return bool True if a challenge exists for the domain, false otherwise.
	 */
	public function hasDomainAuthorizationChallenge( $domain ) {
		return $this->repository->hasDomainAuthorizationChallenge( $domain );
	}

	/**
	 * Load the stored ACME authorization challenge for a domain.
	 *
	 * @param string $domain The domain to load the challenge for.
	 *
	 * @return AuthorizationChallenge|null The challenge object, or null if not found.
	 */
	public function loadDomainAuthorizationChallenge( $domain ) {
		return $this->repository->loadDomainAuthorizationChallenge( $domain );
	}
}
