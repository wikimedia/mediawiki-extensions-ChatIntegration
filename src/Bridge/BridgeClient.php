<?php

namespace MediaWiki\Extension\ChatIntegration\Bridge;

use Exception;
use MediaWiki\Config\Config;
use MediaWiki\Extension\ChatIntegration\IChatClient;
use MediaWiki\Http\HttpRequestFactory;
use Psr\Log\LoggerInterface;
use Wikimedia\ObjectCache\WANObjectCache;

class BridgeClient {

	/** Seconds the connections reported by the bridge are cached */
	protected const CONNECTIONS_TTL = 300;

	/** Seconds an unreachable bridge is not asked again */
	protected const CONNECTIONS_FAILURE_TTL = 30;

	protected const STATUS_TIMEOUT = 5;

	protected const STATUS_CONNECT_TIMEOUT = 2;

	private array $implementedClients = [];

	private ?array $availableClients = null;

	/**
	 * @param Config $config
	 * @param HttpRequestFactory $requestFactory
	 * @param array $possibleClients
	 * @param LoggerInterface $logger
	 * @param WANObjectCache|null $cache
	 */
	public function __construct(
		private readonly Config $config,
		private readonly HttpRequestFactory $requestFactory,
		array $possibleClients,
		private readonly LoggerInterface $logger,
		private readonly ?WANObjectCache $cache = null
	) {
		foreach ( $possibleClients as $client ) {
			$this->implementedClients[$client->getKey()] = $client;
		}
	}

	/**
	 * @param BridgeMessage $message
	 * @return void
	 * @throws Exception
	 */
	public function sendMessage( BridgeMessage $message ) {
		$this->request( 'POST', '/receive', [
			'postData' => json_encode( $message ),
		] );
	}

	/**
	 * @param string $name
	 * @return IChatClient|null
	 * @throws Exception
	 */
	public function getClient( string $name ): ?IChatClient {
		if ( !isset( $this->getAvailableClients()[$name] ) ) {
			return null;
		}
		return $this->availableClients[$name];
	}

	/**
	 * Called on every request (e.g. from `SetupAfterCache`), so it must not hit the bridge
	 * each time: the connections reported by the bridge are cached, see `getConnections()`.
	 *
	 * @return IChatClient[]
	 */
	public function getAvailableClients(): array {
		if ( $this->availableClients === null ) {
			$this->availableClients = [];
			if ( !$this->implementedClients || !$this->isConfigured() ) {
				return $this->availableClients;
			}
			$keys = array_intersect(
				array_keys( $this->implementedClients ),
				$this->getConnections()
			);
			foreach ( $keys as $key ) {
				$this->availableClients[$key] = $this->implementedClients[$key];
			}
		}

		return $this->availableClients;
	}

	/**
	 * @return bool
	 */
	public function isConfigured(): bool {
		$bridgeConfig = $this->config->get( 'ChatIntegrationBridge' );
		return is_array( $bridgeConfig ) && !empty( $bridgeConfig['url'] );
	}

	/**
	 * Keys of the connections the bridge reports, cached for `CONNECTIONS_TTL` seconds
	 * (`CONNECTIONS_FAILURE_TTL` if the bridge can not be reached)
	 *
	 * @return string[]
	 */
	private function getConnections(): array {
		if ( !$this->cache ) {
			return $this->fetchConnections();
		}
		return $this->cache->getWithSetCallback(
			$this->cache->makeKey( 'chatintegration-bridge-connections' ),
			static::CONNECTIONS_TTL,
			function ( $oldValue, &$ttl ) {
				try {
					return $this->fetchConnections( true );
				} catch ( Exception $e ) {
					$ttl = static::CONNECTIONS_FAILURE_TTL;
					return [];
				}
			}
		);
	}

	/**
	 * @param bool $throw
	 * @return string[]
	 * @throws Exception If `$throw` is set and the bridge can not be reached
	 */
	private function fetchConnections( bool $throw = false ): array {
		try {
			$response = $this->request( 'GET', '/status', [
				'timeout' => static::STATUS_TIMEOUT,
				'connectTimeout' => static::STATUS_CONNECT_TIMEOUT,
			] );
		} catch ( Exception $e ) {
			if ( $throw ) {
				throw $e;
			}
			return [];
		}
		return array_values( array_filter( (array)( $response['connections'] ?? [] ), 'is_string' ) );
	}

	/**
	 * Uncached, e.g. for health checks
	 *
	 * @return array
	 * @throws Exception
	 */
	public function status(): array {
		return $this->request( 'GET', '/status', [
			'timeout' => static::STATUS_TIMEOUT,
			'connectTimeout' => static::STATUS_CONNECT_TIMEOUT,
		] );
	}

	/**
	 * @param string $method
	 * @param string $path
	 * @param array $options
	 * @return array
	 * @throws Exception
	 */
	public function request( string $method, string $path, array $options = [] ): array {
		$bridgeConfig = $this->config->get( 'ChatIntegrationBridge' );
		if ( !is_array( $bridgeConfig ) ) {
			throw new Exception(
				'ChatIntegrationBridge configuration is not set or invalid.'
			);
		}
		$options['method'] = $method;
		$url = $bridgeConfig['url'] ?? '';
		if ( !$url ) {
			return [];
		}
		if ( $path ) {
			$url = rtrim( $url, '/' ) . '/' . ltrim( $path, '/' );
		}
		$request = $this->requestFactory->create( $url, $options );
		$request->setHeader( 'Authorization', 'Bearer ' . $bridgeConfig['token'] );
		$request->setHeader( 'x-platform', 'wiki' );
		$request->setHeader( 'Content-Type', 'application/json' );
		$request->execute();

		if ( $request->getStatus() !== 200 || empty( $request->getContent() ) ) {
			$this->logger->error( 'Connection to the bridge failed' );
			throw new Exception( 'Connection to the bridge failed' );
		}
		if ( $request->getResponseHeader( 'Content-Type' ) === 'application/json' ) {
			$response = json_decode( $request->getContent(), true );
			if ( json_last_error() !== JSON_ERROR_NONE ) {
				$this->logger->error( 'Failed to retrieve response from bridge: {error}', [
					'error' => json_last_error_msg()
				] );
				return [];
			}
			return $response;
		}
		return [];
	}
}
