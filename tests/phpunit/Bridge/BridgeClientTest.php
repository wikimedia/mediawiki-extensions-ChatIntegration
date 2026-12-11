<?php

namespace MediaWiki\Extension\ChatIntegration\Tests\Bridge;

use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\ChatIntegration\Bridge\BridgeClient;
use MediaWiki\Extension\ChatIntegration\IChatClient;
use MediaWiki\Http\HttpRequestFactory;
use MWHttpRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\ObjectCache\WANObjectCache;

/**
 * @covers \MediaWiki\Extension\ChatIntegration\Bridge\BridgeClient
 */
class BridgeClientTest extends TestCase {

	private const BRIDGE = [ 'url' => 'http://chat:3000', 'token' => 'secret' ];

	/**
	 * @covers \MediaWiki\Extension\ChatIntegration\Bridge\BridgeClient::getAvailableClients
	 */
	public function testGetAvailableClientsIntersectsImplementedAndConnected(): void {
		$factory = $this->createFactory( 1, 200, [ 'connections' => [ 'slack', 'wiki', 'ai-chat' ] ] );
		$client = $this->createBridgeClient( self::BRIDGE, [ 'slack', 'msteams' ], $factory );

		$this->assertSame( [ 'slack' ], array_keys( $client->getAvailableClients() ) );
		// Memoized within the instance
		$this->assertSame( [ 'slack' ], array_keys( $client->getAvailableClients() ) );
	}

	/**
	 * @covers \MediaWiki\Extension\ChatIntegration\Bridge\BridgeClient::getAvailableClients
	 */
	public function testGetAvailableClientsUsesSharedCache(): void {
		$cache = new WANObjectCache( [ 'cache' => new HashBagOStuff() ] );
		$factory = $this->createFactory( 1, 200, [ 'connections' => [ 'slack' ] ] );

		// Two instances, as in two web requests: only the first one asks the bridge
		$first = $this->createBridgeClient( self::BRIDGE, [ 'slack' ], $factory, $cache );
		$second = $this->createBridgeClient( self::BRIDGE, [ 'slack' ], $factory, $cache );

		$this->assertSame( [ 'slack' ], array_keys( $first->getAvailableClients() ) );
		$this->assertSame( [ 'slack' ], array_keys( $second->getAvailableClients() ) );
	}

	/**
	 * @covers \MediaWiki\Extension\ChatIntegration\Bridge\BridgeClient::getAvailableClients
	 */
	public function testGetAvailableClientsCachesUnreachableBridge(): void {
		$cache = new WANObjectCache( [ 'cache' => new HashBagOStuff() ] );
		$factory = $this->createFactory( 1, 503, [] );

		$first = $this->createBridgeClient( self::BRIDGE, [ 'slack' ], $factory, $cache );
		$second = $this->createBridgeClient( self::BRIDGE, [ 'slack' ], $factory, $cache );

		$this->assertSame( [], $first->getAvailableClients() );
		$this->assertSame( [], $second->getAvailableClients() );
	}

	/**
	 * @covers \MediaWiki\Extension\ChatIntegration\Bridge\BridgeClient::getAvailableClients
	 * @dataProvider provideNoRequest
	 */
	public function testGetAvailableClientsWithoutRequest( $bridgeConfig, array $implemented ): void {
		$factory = $this->createFactory( 0, 200, [] );
		$client = $this->createBridgeClient( $bridgeConfig, $implemented, $factory );

		$this->assertSame( [], $client->getAvailableClients() );
	}

	public static function provideNoRequest(): array {
		return [
			'no bridge config' => [ null, [ 'slack' ] ],
			'empty bridge url' => [ [ 'url' => '', 'token' => '' ], [ 'slack' ] ],
			'no implemented clients' => [ self::BRIDGE, [] ],
		];
	}

	/**
	 * @covers \MediaWiki\Extension\ChatIntegration\Bridge\BridgeClient::isConfigured
	 * @dataProvider provideIsConfigured
	 */
	public function testIsConfigured( $bridgeConfig, bool $expected ): void {
		$client = $this->createBridgeClient( $bridgeConfig, [], $this->createFactory( 0, 200, [] ) );

		$this->assertSame( $expected, $client->isConfigured() );
	}

	public static function provideIsConfigured(): array {
		return [
			'configured' => [ self::BRIDGE, true ],
			'not an array' => [ null, false ],
			'empty url' => [ [ 'url' => '', 'token' => 'x' ], false ],
		];
	}

	/**
	 * @covers \MediaWiki\Extension\ChatIntegration\Bridge\BridgeClient::status
	 */
	public function testStatusIsNotCached(): void {
		$cache = new WANObjectCache( [ 'cache' => new HashBagOStuff() ] );
		$factory = $this->createFactory( 2, 200, [ 'status' => 'ok', 'connections' => [] ] );
		$client = $this->createBridgeClient( self::BRIDGE, [ 'slack' ], $factory, $cache );

		$this->assertSame( 'ok', $client->status()['status'] );
		$this->assertSame( 'ok', $client->status()['status'] );
	}

	/**
	 * @param int $expectedRequests
	 * @param int $status
	 * @param array $body
	 * @return HttpRequestFactory
	 */
	private function createFactory( int $expectedRequests, int $status, array $body ): HttpRequestFactory {
		$request = $this->createMock( MWHttpRequest::class );
		$request->method( 'getStatus' )->willReturn( $status );
		$request->method( 'getContent' )->willReturn( $body ? json_encode( $body ) : '' );
		$request->method( 'getResponseHeader' )->willReturn( 'application/json' );

		$factory = $this->createMock( HttpRequestFactory::class );
		$factory->expects( $this->exactly( $expectedRequests ) )
			->method( 'create' )
			->with(
				'http://chat:3000/status',
				$this->callback( static function ( array $options ) {
					// The status call must never wait for the default HTTP timeout
					return $options['method'] === 'GET'
						&& isset( $options['timeout'] )
						&& isset( $options['connectTimeout'] );
				} )
			)
			->willReturn( $request );
		return $factory;
	}

	/**
	 * @param mixed $bridgeConfig
	 * @param string[] $implementedKeys
	 * @param HttpRequestFactory $factory
	 * @param WANObjectCache|null $cache
	 * @return BridgeClient
	 */
	private function createBridgeClient(
		$bridgeConfig, array $implementedKeys, HttpRequestFactory $factory, ?WANObjectCache $cache = null
	): BridgeClient {
		$clients = [];
		foreach ( $implementedKeys as $key ) {
			$client = $this->createMock( IChatClient::class );
			$client->method( 'getKey' )->willReturn( $key );
			$clients[] = $client;
		}
		return new BridgeClient(
			new HashConfig( [ 'ChatIntegrationBridge' => $bridgeConfig ] ),
			$factory,
			$clients,
			new NullLogger(),
			$cache
		);
	}
}
