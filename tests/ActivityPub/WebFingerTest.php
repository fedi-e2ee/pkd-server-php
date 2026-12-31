<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tests\ActivityPub;

use FediE2EE\PKD\Crypto\SecretKey;
use FediE2EE\PKD\Crypto\Exceptions\{
    CryptoException,
    NetworkException,
    NotImplementedException
};
use FediE2EE\PKDServer\{
    ActivityPub\WebFinger,
    AppCache,
    ServerConfig,
    Tests\HttpTestTrait
};
use FediE2EE\PKDServer\Exceptions\{
    CacheException,
    DependencyException,
    FetchException
};
use GuzzleHttp\{
    Client,
    Handler\MockHandler,
    HandlerStack,
    Middleware,
    Psr7\Request,
    Psr7\Response
};
use GuzzleHttp\Exception\{
    ClientException,
    GuzzleException,
    RequestException,
    ServerException
};
use ParagonIE\Certainty\{
    Exception\CertaintyException,
    Fetch
};
use PHPUnit\Framework\{
    MockObject\Exception,
    TestCase
};
use PHPUnit\Framework\Attributes\{
    CoversClass,
    DataProvider,
    UsesClass
};
use Psr\SimpleCache\InvalidArgumentException;
use ReflectionMethod;
use ReflectionProperty;
use SodiumException;
use Throwable;

#[CoversClass(WebFinger::class)]
#[UsesClass(AppCache::class)]
#[UsesClass(ServerConfig::class)]
class WebFingerTest extends TestCase
{
    use HttpTestTrait;

    public function tearDown(): void
    {
        try {
            new WebFinger($this->getConfig())->clearCaches();
        } catch (ServerException $ex) {
            $this->markTestSkipped($ex->getMessage());
        }
    }

    /**
     * @throws Throwable
     */
    public function testCanonicalizeDirectUrlsWithoutNetwork(): void
    {
        $webFinger = new WebFinger($this->getConfig(), $this->getMockClient());
        $actor = 'https://example.com/users/alice';
        $this->assertSame($actor, $webFinger->canonicalize($actor));
        $this->assertSame($actor, $webFinger->canonicalize('http://example.com/users/alice'));
    }

    /**
     * @throws Throwable
     */
    public function testCanonicalizeRequiresActivityPubSelfLink(): void
    {
        $client = $this->getMockClient([
            new Response(200, [], json_encode(['links' => [
                ['rel' => 'self', 'type' => 'text/html', 'href' => 'https://example.com/home'],
                ['rel' => 'other', 'type' => 'application/activity+json', 'href' => 'https://example.com/other'],
            ]]))
        ]);
        $webFinger = new WebFinger($this->getConfig(), $client);
        $this->expectException(NetworkException::class);
        $this->expectExceptionMessage('Could not lookup alice@example.com');
        $webFinger->canonicalize('alice@example.com');
    }

    /**
     * @throws Throwable
     */
    public function testRejectsMalformedWebFingerHost(): void
    {
        $webFinger = new WebFinger($this->getConfig(), $this->getMockClient());
        $this->expectException(NetworkException::class);
        $this->expectExceptionMessage('Invalid WebFinger host');
        $webFinger->fetch('alice@example.com@other.example');
    }

    /**
     * @throws Throwable
     */
    public function testFederationRequestOptions(): void
    {
        $options = WebFinger::requestOptions();
        $this->assertFalse($options['allow_redirects']);
        $this->assertSame('', $options['proxy']);
        $check = $options['curl'][CURLOPT_PREREQFUNCTION];
        $handle = curl_init();
        $this->assertSame(CURL_PREREQFUNC_ABORT, $check($handle, '127.0.0.1'));
        $this->assertSame(CURL_PREREQFUNC_ABORT, $check($handle, '::1'));
        $this->assertSame(CURL_PREREQFUNC_ABORT, $check($handle, '10.0.0.1'));
        $this->assertSame(CURL_PREREQFUNC_OK, $check($handle, '1.1.1.1'));
    }

    /**
     * @throws Throwable
     */
    public function testRejectsInsecureInbox(): void
    {
        $client = $this->getMockClient([
            new Response(200, [], '{"inbox":"http://example.com/inbox"}')
        ]);
        $webFinger = new WebFinger($this->getConfig(), $client);
        $this->expectException(NetworkException::class);
        $webFinger->getInboxUrl('https://example.com/users/alice');
    }

    /**
     * @throws Throwable
     */
    public function testConstructorDefaults(): void
    {
        $webFinger = new WebFinger($this->getConfig());

        $fetchProp = new ReflectionProperty(WebFinger::class, 'fetch');
        $this->assertInstanceOf(Fetch::class, $fetchProp->getValue($webFinger));

        $httpProp = new ReflectionProperty(WebFinger::class, 'http');
        $this->assertInstanceOf(Client::class, $httpProp->getValue($webFinger));
    }

    /**
     * @return void
     * @throws Throwable
     */
    public function testConstructorWithClient(): void
    {
        $client = new Client();
        $webFinger = new WebFinger($this->getConfig(), $client);

        $httpProp = new ReflectionProperty(WebFinger::class, 'http');
        $this->assertSame($client, $httpProp->getValue($webFinger));
    }

    /**
     * @throws Throwable
     */
    public function testClearCaches(): void
    {
        $mockCache = $this->createMock(AppCache::class);
        $mockCache->expects($this->exactly(3))->method('clear')->willReturn(true);

        $webFinger = new WebFinger($this->getConfig());

        $canonicalCacheProp = new ReflectionProperty(WebFinger::class, 'canonicalCache');
        $canonicalCacheProp->setValue($webFinger, $mockCache);

        $inboxCacheProp = new ReflectionProperty(WebFinger::class, 'inboxCache');
        $inboxCacheProp->setValue($webFinger, $mockCache);

        $pkCacheProp = new ReflectionProperty(WebFinger::class, 'pkCache');
        $pkCacheProp->setValue($webFinger, $mockCache);

        $webFinger->clearCaches();
    }

    /**
     * @throws Throwable
     */
    public function testCacheTTLValues(): void
    {
        $webFinger = new WebFinger($this->getConfig());

        $canonicalCacheProp = new ReflectionProperty(WebFinger::class, 'canonicalCache');
        $canonicalCache = $canonicalCacheProp->getValue($webFinger);
        $this->assertSame(
            3600,
            new ReflectionProperty(AppCache::class, 'defaultTTL')->getValue($canonicalCache)
        );

        $inboxCacheProp = new ReflectionProperty(WebFinger::class, 'inboxCache');
        $inboxCache = $inboxCacheProp->getValue($webFinger);
        $this->assertSame(
            60,
            new ReflectionProperty(AppCache::class, 'defaultTTL')->getValue($inboxCache)
        );

        $pkCacheProp = new ReflectionProperty(WebFinger::class, 'pkCache');
        $pkCache = $pkCacheProp->getValue($webFinger);
        $this->assertSame(
            60,
            new ReflectionProperty(AppCache::class, 'defaultTTL')->getValue($pkCache)
        );
    }

    /**
     * @throws Throwable
     */
    public function testExceptionCodes(): void
    {
        $mockHttp = $this->getMockClient([
            new RequestException("Test Exception", new Request('GET', 'test')),
            new RequestException("Test Exception", new Request('GET', 'test')),
        ]);
        $webFinger = new WebFinger($this->getConfig(), $mockHttp);

        try {
            $webFinger->getPublicKey('https://example.com/users/alice');
            $this->fail('Expected FetchException was not thrown');
        } catch (FetchException $e) {
            $this->assertSame(0, $e->getCode());
        }

        try {
            $method = new ReflectionMethod(WebFinger::class, 'getPublicKeyFromActivityPub');
            $method->invoke($webFinger, 'https://example.com/users/alice');
            $this->fail('Expected FetchException was not thrown');
        } catch (FetchException $e) {
            $this->assertSame(0, $e->getCode());
        }
    }

    /**
     * @throws Throwable
     */
    public function testCanonicalizeCache(): void
    {
        // 1. Create a mock Client
        $mockHttp = $this->createMock(Client::class);
        $mockHttp->expects($this->once()) // Expect exactly one call
            ->method('get')
            ->willReturn(new Response(
                200,
                ['Content-Type' => 'application/json'],
                '{"subject":"https://example.com/users/alice","links":[{"rel":"self","type":"application/activity+json","href":"https://example.com/users/alice"}]}'
            ));

        // 2. Instantiate WebFinger with the mock client
        $webFinger = new WebFinger($this->getConfig(), $mockHttp);

        // 3. Call canonicalize twice
        $result1 = $webFinger->canonicalize('alice@example.com');
        $result2 = $webFinger->canonicalize('alice@example.com');

        // 4. Assert the result is correct and the mock expectation is met
        $this->assertSame('https://example.com/users/alice', $result1);
        $this->assertSame('https://example.com/users/alice', $result2);
    }

    public static function trimUsernameProvider(): array
    {
        return [
            ['alice', 'alice'],
            ['     alice/in/chains/    ', 'aliceinchains'],
        ];
    }

    #[DataProvider("trimUsernameProvider")]
    public function testTrimUsername(string $input, string $expected): void
    {
        $wf = new WebFinger();
        $this->assertSame($expected, $wf->trimUsername($input));
    }

    /**
     * @throws Throwable
     */
    public function testGetPublicKeyMultibase(): void
    {
        $sk = SecretKey::generate();
        $pk = $sk->getPublicKey();

        $mockHttp = $this->getMockClient([
            new Response(200, ['Content-Type' => 'application/activity+json'], json_encode([
                'id' => 'https://example.com/users/alice',
                'assertionMethod' => [
                    [
                        'controller' => 'https://example.com/users/alice',
                        'publicKeyMultibase' => $pk->toMultibase()
                    ]
                ]
            ]))
        ]);
        $webFinger = new WebFinger($this->getConfig(), $mockHttp);
        $fetchedPk = $webFinger->getPublicKey('https://example.com/users/alice');
        $this->assertSame($pk->toString(), $fetchedPk->toString());
    }

    /**
     * @throws Throwable
     */
    public function testGetPublicKeyNoSelf(): void
    {
        $mockHttp = $this->getMockClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'links' => [
                    [
                        'type' => 'application/json',
                        'href' => 'https://example.com/users/alicenoself'
                    ],
                    [
                        'rel' => 'self',
                        'type' => 'text/html',
                        'href' => 'https://soatok.blog',
                    ]
                ]
            ]))
        ]);
        $webFinger = new WebFinger($this->getConfig(), $mockHttp);
        $webFinger->clearCaches();
        $this->expectException(FetchException::class);
        $this->expectExceptionMessage('Actor document ID mismatch');
        $webFinger->getPublicKey('https://example.com/users/alicenoself');
    }

    /**
     * @throws Throwable
     */
    public function testGetPublicKeyEmpty(): void
    {
        $mockHttp = $this->getMockClient([
            new Response(200, ['Content-Type' => 'application/activity+json'], json_encode([
                'id' => 'https://example.com/users/alice',
                'assertionMethod' => [
                ]
            ]))
        ]);
        $webFinger = new WebFinger($this->getConfig(), $mockHttp);
        $this->expectException(FetchException::class);
        $this->expectExceptionMessage('Could not find public key for https://example.com/users/alice');
        $webFinger->getPublicKey('https://example.com/users/alice');
    }

    /**
     * @throws Throwable
     */
    public function testGetPublicKeyInvalidBecauseRsa(): void
    {
        $mockHttp = $this->getMockClient([
            new Response(200, ['Content-Type' => 'application/activity+json'], json_encode([
                'id' => 'https://example.com/users/alice',
                'assertionMethod' => [
                    [
                        'controller' => 'https://example.com/users/alice',
                        'publicKeyMultibase' =>
                            "-----BEGIN PUBLIC KEY-----\nMIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAyaTgTt53ph3p5GHgwoGW\nwz5hRfWXSQA08NCOwe0FEgALWos9GCjNFCd723nCHxBtN1qd74MSh/uN88JPIbwx\nKheDp4kxo4YMN5trPaF0e9G6Bj1N02HnanxFLW+gmLbgYO/SZYfWF/M8yLBcu5Y1\nOt0ZxDDDXS9wIQTtBE0ne3YbxgZJAZTU5XqyQ1DxdzYyC5lF6yBaR5UQtCYTnXAA\npVRuUI2Sd6L1E2vl9bSBumZ5IpNxkRnAwIMjeTJB/0AIELh0mE5vwdihOCbdV6al\nUyhKC1+1w/FW6HWcp/JG1kKC8DPIidZ78Bbqv9YFzkAbNni5eSBOsXVBKG78Zsc8\nowIDAQAB\n-----END PUBLIC KEY-----"
                    ]
                ]
            ]))
        ]);
        $webFinger = new WebFinger($this->getConfig(), $mockHttp);
        $this->expectException(FetchException::class);
        $this->expectExceptionMessage('Could not find public key for https://example.com/users/alice');
        $webFinger->getPublicKey('https://example.com/users/alice');
    }

    /**
     * @throws Throwable
     */
    public function testGetPublicKeyPem(): void
    {
        $sk = SecretKey::generate();
        $pk = $sk->getPublicKey();

        $mockHttp = $this->getMockClient([
            new Response(200, ['Content-Type' => 'application/activity+json'], json_encode([
                'id' => 'https://example.com/users/alice',
                'publicKey' => [
                    'owner' => 'https://example.com/users/alice',
                    'publicKeyPem' => $pk->encodePem()
                ]
            ]))
        ]);
        $webFinger = new WebFinger($this->getConfig(), $mockHttp);
        $fetchedPk = $webFinger->getPublicKey('https://example.com/users/alice');
        $this->assertSame($pk->toString(), $fetchedPk->toString());
    }

    /**
     * @throws Throwable
     */
    public function testWebfingerNetworkError(): void
    {
        $mockHttp = $this->getMockClient([
            new Response(500)
        ]);
        $webFinger = new WebFinger($this->getConfig(), $mockHttp);
        $this->expectException(ServerException::class);
        $webFinger->fetch('alice@example.com');
    }

    /**
     * @throws Throwable
     */
    public function testWebfingerInvalidJson(): void
    {
        $mockHttp = $this->getMockClient([
            new Response(200, ['Content-Type' => 'application/json'], 'not json')
        ]);
        $webFinger = new WebFinger($this->getConfig(), $mockHttp);
        $this->expectException(NetworkException::class);
        $webFinger->fetch('alice@example.com');
    }

    /**
     * @throws Throwable
     */
    public function testActivityPubNetworkError(): void
    {
        $actor = 'https://example.com/users/alice';
        $mockHttp = $this->getMockClient([
            new Response(500)
        ]);
        $webFinger = new WebFinger($this->getConfig(), $mockHttp);
        $this->expectException(FetchException::class);
        $this->expectExceptionMessage('Could not fetch ActivityPub data for ' . $actor);
        $webFinger->getPublicKey($actor);
    }

    /**
     * @throws Throwable
     */
    public function testActivityPubInvalidJson(): void
    {
        $actor = 'https://example.com/users/alice';
        $mockHttp = $this->getMockClient([
            new Response(200, ['Content-Type' => 'application/activity+json'], 'not json')
        ]);
        $webFinger = new WebFinger($this->getConfig(), $mockHttp);
        $this->expectException(FetchException::class);
        $this->expectExceptionMessage('Could not parse ActivityPub data for ' . $actor);
        $webFinger->getPublicKey($actor);
    }

    /**
     * @throws Throwable
     */
    public function testNoPublicKey(): void
    {
        $actor = 'https://example.com/users/alice';
        $mockHttp = $this->getMockClient([
            new Response(200, ['Content-Type' => 'application/activity+json'], json_encode([
                'id' => $actor,
                'publicKey' => ['owner' => $actor],
            ]))
        ]);
        $webFinger = new WebFinger($this->getConfig(), $mockHttp);
        $this->expectException(FetchException::class);
        $this->expectExceptionMessage('Could not find public key for ' . $actor);
        $webFinger->getPublicKey($actor);
    }

    public static function inboxUrlProvider(): array
    {
        return [
            ['soatok@furry.engineer', 'https://furry.engineer/users/soatok/inbox'],
            ['fedie2ee@mastodon.social', 'https://mastodon.social/ap/users/115428847654719749/inbox'],
        ];
    }

    /**
     * @throws Throwable
     */
    #[DataProvider("inboxUrlProvider")]
    public function testGetInboxUrl(string $in, string $expect): void
    {
        $config = $this->getConfig();
        $container = [];
        $history = Middleware::history($container);
        $canonical = $expect === 'https://furry.engineer/users/soatok/inbox'
            ? 'https://furry.engineer/users/soatok'
            : 'https://mastodon.social/ap/users/115428847654719749';
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/jrd+json'], json_encode([
                'links' => [['rel' => 'self', 'type' => 'application/activity+json', 'href' => $canonical]]
            ])),
            new Response(200, ['Content-Type' => 'application/activity+json'], json_encode([
                'inbox' => $expect
            ]))
        ]);
        $handlerStack = HandlerStack::create($mock);
        $handlerStack->push($history);
        $mockHttp = new Client(['handler' => $handlerStack]);

        $webFinger = new WebFinger($config, $mockHttp);
        $inboxUrl = $webFinger->getInboxUrl($in);
        $this->assertSame($expect, $inboxUrl);

        // Verify requested URL
        $this->assertCount(2, $container);
        $actorFetch = $container[1]['request'];
        $this->assertSame(
            $canonical,
            (string) $actorFetch->getUri(),
            'Second request should be to the canonical actor URL without .json suffix'
        );
        $this->assertSame(
            'application/activity+json',
            $actorFetch->getHeaderLine('Accept'),
            'Accept header must be emitted for ActivityPub content negotiation'
        );
    }

    /**
     * @throws Throwable
     */
    public function testFetch(): void
    {
        $jsonStr = json_encode(['links' => [
            ['rel' => 'self', 'type' => 'application/activity+json', 'href' => 'https://example.com/users/alice']
        ]]);
        $mockHttp = $this->getMockClient([
            new Response(
                200,
                ['Content-Type' => 'application/json'],
                $jsonStr
            ),
            new Response(
                200,
                ['Content-Type' => 'application/json'],
                $jsonStr
            ),
            new Response(
                200,
                ['Content-Type' => 'application/json'],
                $jsonStr
            ),
            new Response(
                404,
                ['Content-Type' => 'application/json'],
                '',
            )
        ]);
        $webFinger = new WebFinger($this->getConfig(), $mockHttp, $this->getConfig()->getCaCertFetch());
        $res1 = $webFinger->fetch('alice@example.com');
        $res2 = $webFinger->fetch('@alice@example.com');
        $res3 = $webFinger->fetch('@@alice@example.com');
        $this->assertSame($res1['links']['href'], $res2['links']['href']);
        $this->assertSame($res2['links']['href'], $res3['links']['href']);
        $this->assertSame($res3['links']['href'], $res1['links']['href']);

        // The fourth response we loaded up should throw an exception:
        $this->expectException(ClientException::class);
        $webFinger->fetch('@@alice@example.com');
    }

    /**
     * @throws Throwable
     */
    public function testLeadingAtSymbol(): void
    {
        $container = [];
        $history = Middleware::history($container);
        $mock = new MockHandler([
            new Response(
                200,
                ['Content-Type' => 'application/json'],
                '{"subject":"https://example.com/users/alice","links":[{"rel":"self","type":"application/activity+json","href":"https://example.com/users/alice"}]}'
            )
        ]);
        $handlerStack = HandlerStack::create($mock);
        $handlerStack->push($history);
        $mockHttp = new Client(['handler' => $handlerStack]);

        $webFinger = new WebFinger($this->getConfig(), $mockHttp);
        $result = $webFinger->canonicalize('@alice@example.com');
        $this->assertSame('https://example.com/users/alice', $result);
        $this->assertCount(1, $container);
        $this->assertSame(
            'https://example.com/.well-known/webfinger?resource=acct:alice@example.com',
            (string) $container[0]['request']->getUri()
        );
    }

    /**
     * @throws Throwable
     */
    public function testAcceptHeader(): void
    {
        $container = [];
        $history = Middleware::history($container);
        $mock = new MockHandler([
            new Response(
                200,
                ['Content-Type' => 'application/activity+json'],
                '{"inbox":"https://example.com/users/alice/inbox"}'
            ),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push($history);
        $mockHttp = new Client(['handler' => $stack]);

        $webFinger = new WebFinger($this->getConfig(), $mockHttp);
        $webFinger->setCanonicalForTesting(
            'https://example.com/users/alice',
            'https://example.com/users/alice'
        );
        $webFinger->getInboxUrl('https://example.com/users/alice');

        $this->assertCount(1, $container);
        $outgoing = $container[0]['request'];
        $this->assertSame(
            'https://example.com/users/alice',
            (string) $outgoing->getUri(),
            'Request must target the canonical URL (no .json suffix hack)'
        );
        $this->assertSame(
            'application/activity+json',
            $outgoing->getHeaderLine('Accept'),
            'Accept header must reach the wire'
        );
    }

    /**
     * @throws Throwable
     */
    public function testInvalidLinkData(): void
    {
        $sk = SecretKey::generate();
        $pk = $sk->getPublicKey();
        $mockHttp = $this->getMockClient([
            new Response(
                200,
                ['Content-Type' => 'application/json'],
                json_encode([
                    'links' => [
                        ['rel' => 'self', 'type' => 'application/json', 'href' => 'https://example.com/users/alice']
                    ]
                ])
            ),
            new Response(200, ['Content-Type' => 'application/activity+json'], json_encode([
                'publicKey' => [
                    'publicKeyPem' => $pk->encodePem()
                ]
            ]))
        ]);
        $webFinger = new WebFinger($this->getConfig(), $mockHttp);
        $webFinger->clearCaches();
        $this->expectException(FetchException::class);
        $this->expectExceptionMessage('Actor document ID mismatch');
        $webFinger->getPublicKey('https://example.com/users/alice');
    }

    /**
     * @throws Throwable
     */
    public function testMixedValidAndInvalid(): void
    {
        $sk = SecretKey::generate();
        $pk = $sk->getPublicKey();
        $mockHttp = $this->getMockClient([
            new Response(200, ['Content-Type' => 'application/activity+json'], json_encode([
                'id' => 'https://example.com/users/alice',
                'publicKey' => [
                    'owner' => 'https://example.com/users/alice',
                    'publicKeyPem' => $pk->encodePem()
                ]
            ]))
        ]);
        $webFinger = new WebFinger($this->getConfig(), $mockHttp);
        $webFinger->clearCaches();
        $webFinger->setCanonicalForTesting(
            'https://example.com/users/alice',
            'https://example.com/users/alice'
        );
        $got = $webFinger->getPublicKey('https://example.com/users/alice');
        $this->assertSame($pk->toString(), $got->toString());
    }

    /**
     * @throws Throwable
     */
    public function testLogicalOrMutant(): void
    {
        $mockHttp = $this->getMockClient([
            new Response(
                200,
                ['Content-Type' => 'application/activity+json'],
                '{"id":"https://example.com/users/alice","publicKey":{}}'
            )
        ]);
        $webFinger = new WebFinger($this->getConfig(), $mockHttp);
        $this->expectException(FetchException::class);
        $this->expectExceptionMessage('Could not find public key for https://example.com/users/alice');
        $webFinger->getPublicKey('https://example.com/users/alice');
    }

    /**
     * @throws Throwable
     */
    public function testGetPublicKeyWithSlashesInPath(): void
    {
        $sk = SecretKey::generate();
        $pk = $sk->getPublicKey();

        // The path will be /users/alice
        $actorUrl = 'https://example.com/users/alice';

        $mockHttp = $this->getMockClient([
            // First call to WebFinger (triggered by getPublicKey)
            new Response(200, ['Content-Type' => 'application/activity+json'], json_encode([
                'id' => 'https://example.com/users/alice',
                'publicKey' => [
                    'owner' => 'https://example.com/users/alice',
                    'publicKeyPem' => $pk->encodePem()
                ]
            ]))
        ]);

        $webFinger = new WebFinger($this->getConfig(), $mockHttp);
        $fetchedPk = $webFinger->getPublicKey($actorUrl);

        $this->assertSame($pk->toString(), $fetchedPk->toString());
    }
}
