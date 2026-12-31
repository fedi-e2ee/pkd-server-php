<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tests\RequestHandlers\Api;

use FediE2EE\PKD\Crypto\SecretKey;
use FediE2EE\PKDServer\{
    AppCache,
    Exceptions\DependencyException,
    Exceptions\TableException,
    Math,
    Meta\Params,
    Protocol,
    Scheduled\Witness,
    ServerConfig,
    Table,
    TableCache,
    Tests\HttpTestTrait,
    Traits\ConfigTrait
};
use FediE2EE\PKDServer\ActivityPub\{
    ActivityStream,
    WebFinger
};
use FediE2EE\PKDServer\Dependency\{
    EasyDBHandler,
    SigningKeys,
    WrappedEncryptedRow
};
use FediE2EE\PKDServer\Protocol\{
    KeyWrapping,
    Payload,
    ReplayState,
    RewrapConfig
};
use FediE2EE\PKDServer\RequestHandlers\Api\{
    History,
    HistorySince,
    HistoryView,
    ListKeys,
    ReplicaInfo
};
use FediE2EE\PKDServer\Tables\{
    Actors,
    MerkleState,
    Peers,
    PublicKeys,
    ReplicaActors,
    ReplicaAuxData,
    ReplicaHistory,
    ReplicaPublicKeys,
    TOTP
};
use FediE2EE\PKDServer\Tables\Records\{
    Actor,
    ActorKey,
    MerkleLeaf,
    Peer,
    ReplicaActor,
    ReplicaLeaf
};
use PHPUnit\Framework\Attributes\{
    CoversClass,
    UsesClass
};
use ParagonIE\Certainty\Exception\CertaintyException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use ReflectionException;
use SodiumException;
use Throwable;

#[CoversClass(ReplicaInfo::class)]
#[UsesClass(ActivityStream::class)]
#[UsesClass(AppCache::class)]
#[UsesClass(WebFinger::class)]
#[UsesClass(EasyDBHandler::class)]
#[UsesClass(WrappedEncryptedRow::class)]
#[UsesClass(Protocol::class)]
#[UsesClass(KeyWrapping::class)]
#[UsesClass(Peers::class)]
#[UsesClass(Payload::class)]
#[UsesClass(ServerConfig::class)]
#[UsesClass(Table::class)]
#[UsesClass(TableCache::class)]
#[UsesClass(Actors::class)]
#[UsesClass(MerkleState::class)]
#[UsesClass(PublicKeys::class)]
#[UsesClass(ReplicaActors::class)]
#[UsesClass(ReplicaAuxData::class)]
#[UsesClass(ReplicaHistory::class)]
#[UsesClass(ReplicaPublicKeys::class)]
#[UsesClass(TOTP::class)]
#[UsesClass(Actor::class)]
#[UsesClass(ActorKey::class)]
#[UsesClass(MerkleLeaf::class)]
#[UsesClass(ReplicaActor::class)]
#[UsesClass(ReplicaLeaf::class)]
#[UsesClass(Math::class)]
#[UsesClass(RewrapConfig::class)]
#[UsesClass(Peer::class)]
#[UsesClass(History::class)]
#[UsesClass(HistorySince::class)]
#[UsesClass(HistoryView::class)]
#[UsesClass(ListKeys::class)]
#[UsesClass(Params::class)]
#[UsesClass(ReplayState::class)]
#[UsesClass(SigningKeys::class)]
class ReplicaInfoTest extends TestCase
{
    use ConfigTrait;
    use HttpTestTrait;

    private Peer $peer;
    private string $actor = 'https://example.com/users/alice';
    private string $root;
    private ResponseInterface $view;

    /**
     * @throws Throwable
     */
    public function setUp(): void
    {
        TableCache::instance()->clearCache();
        $this->config = clone $this->getConfig();
        $this->truncateTables();
        $peersTable = $this->table('Peers');
        if (!($peersTable instanceof Peers)) {
            $this->fail('dependency violation');
        }
        $peersTable->create(
            $this->config->getSigningKeys()->publicKey,
            'source.example',
            false,
            true
        );
        $this->addKeyForActor(
            $this->actor,
            SecretKey::generate(),
            new Protocol($this->config),
            $this->config
        );
        $this->root = $this->table('MerkleState')->getLatestRoot();
        $request = $this->makeGetRequest('/api/history');
        $head = $this->instantiateHandler(History::class, $this->config)->handle($request);
        $since = $this->instantiateHandler(HistorySince::class, $this->config)
            ->handle(
                $request->withAttribute(
                    'hash',
                    $this->config->getParams()->getEmptyTreeRoot())
            );
        $this->view = $this->instantiateHandler(HistoryView::class, $this->config)
            ->handle(
                $request->withAttribute('hash', $this->root)
            );
        (new Witness($this->config, $this->getMockClient([$head, $since])))->run();
        $this->assertSame(
            $this->root,
            $peersTable->getPeerByUniqueId($this->peer->uniqueId)->latestRoot
        );
    }

    public function tearDown(): void
    {
        TableCache::instance()->clearCache();
    }

    /**
     * @throws CertaintyException
     * @throws DependencyException
     * @throws ReflectionException
     * @throws SodiumException
     * @throws TableException
     */
    public function testHistoryEndpoints(): void
    {
        /** @var ReplicaInfo $handler */
        $handler = $this->instantiateHandler(ReplicaInfo::class, $this->config);
        $request = $this->makeGetRequest('/')->withAttribute('replica_id', $this->peer->uniqueId);
        $head = json_decode((string) $handler->history($request)->getBody(), true);
        $this->assertSame('1', $head['tree-size']);
        $this->assertSame('fedi-e2ee:v1/api/history', $head['!pkd-context']);
        $this->assertIsString($head['current-time']);
        $this->assertSame([], $head['witnesses']);
        $this->assertSame($this->root, $head['merkle-root']);
        $this->config->withHttpClient($this->getMockClient([$this->view, $this->view]));
        $since = json_decode((string) $handler->historySince($request->withAttribute(
            'hash',
            $this->config->getParams()->getEmptyTreeRoot()
        ))->getBody(), true);
        $this->assertSame($this->root, $since['records'][0]['merkle-root']);
        $view = json_decode(
            (string) $handler->historyView($request->withAttribute('hash', $this->root))->getBody(),
            true
        );
        $original = json_decode((string) $this->view->getBody(), true);
        $this->assertSame($original['created'], $head['created']);
        $this->assertSame('fedi-e2ee:v1/api/history/since', $since['!pkd-context']);
        $this->assertIsString($since['current-time']);
        $this->assertSame($original['message'], $since['records'][0]['message']);
        $this->assertNull($since['records'][0]['rewrapped-keys']);
        $this->assertSame('fedi-e2ee:v1/api/history/view', $view['!pkd-context']);
        $this->assertSame([], $view['witnesses']);
        $this->assertNull($view['rewrapped-keys']);
        $fields = ['entry', 'record-root', 'tree-size', 'merkle-root', 'leaf-index', 'inclusion-proof', 'message'];
        foreach ($fields as $field) {
            $this->assertSame($original[$field], $view[$field]);
        }
    }

    /**
     * @throws CertaintyException
     * @throws DependencyException
     * @throws ReflectionException
     * @throws SodiumException
     * @throws TableException
     */
    public function testActorEndpoints(): void
    {
        /** @var ReplicaInfo $handler */
        $handler = $this->instantiateHandler(ReplicaInfo::class, $this->config);
        $request = $this->makeGetRequest('/')
            ->withAttribute('replica_id', $this->peer->uniqueId)
            ->withAttribute('actor_id', $this->actor);
        $sourceList = $this->instantiateHandler(ListKeys::class, $this->config)
            ->handle($request);
        $this->config->withHttpClient($this->getMockClient([
            $this->view,
            $sourceList,
            $this->view,
            $sourceList,
            $this->view,
            $this->view,
            $this->view,
        ]));
        $list = json_decode((string) $handler->actorKeys($request)->getBody(), true);
        $this->assertSame('1', $list['tree-size']);
        $this->assertSame('fedi-e2ee:v1/api/actor/get-keys', $list['!pkd-context']);
        $this->assertSame($this->actor, $list['actor-id']);
        $key = $list['public-keys'][0];
        $this->assertSame($this->root, $key['record-root']);
        $this->assertSame(
            json_decode((string) $sourceList->getBody(), true)['public-keys'][0]['key-id'],
            $key['key-id']
        );
        $item = json_decode(
            (string) $handler->actorKey($request->withAttribute('key_id', $key['key-id']))->getBody(),
            true
        );
        $this->assertSame($key['entry'], $item['entry']);
        $this->assertSame('fedi-e2ee:v1/api/actor/key-info', $item['!pkd-context']);
        $this->assertSame($key['public-key'], $item['public-key']);
        $this->assertNull($item['revoked']);
        $this->assertNull($item['revoke-root']);
        $aux = json_decode((string) $handler->actorAuxiliary($request)->getBody(), true);
        $this->assertSame([], $aux['auxiliary']);
        $this->assertSame($this->root, $aux['merkle-root']);
        $this->assertSame(
            404,
            $handler->actorAuxiliaryItem(
                $request->withAttribute('aux_data_id', 'unknown')
            )->getStatusCode()
        );
        $response = $handler->actor($request);
        $this->assertSame(200, $response->getStatusCode());
        $info = json_decode((string) $response->getBody(), true);
        $this->assertSame('fedi-e2ee:v1/api/actor/info', $info['!pkd-context']);
        $this->assertSame($this->actor, $info['actor-id']);
        $this->assertSame(1, $info['count-keys']);
        $this->assertSame(0, $info['count-aux']);
        $this->config->getDb()->update(
            'pkd_merkle_leaves',
            ['wrappedkeys' => null],
            ['root' => $this->root]
        );
        $shredded = $this->instantiateHandler(HistoryView::class, $this->config)
            ->handle($request->withAttribute('hash', $this->root));
        $this->config->withHttpClient($this->getMockClient([$shredded, $shredded]));
        $view = json_decode(
            (string) $handler->historyView(
                $request->withAttribute('hash', $this->root)
            )->getBody(),
            true
        );
        $this->assertNull($view['message']);
        $this->assertSame($key['entry'], $view['entry']);
        $this->assertSame(503, $handler->actorKeys($request)->getStatusCode());
    }

    /**
     * @throws ReflectionException
     */
    public function testHandle(): void
    {
        $request = $this->makeGetRequest('/')
            ->withAttribute(
                'replica_id',
                $this->peer->uniqueId
            );
        $body = json_decode((string)
            $this->instantiateHandler(
                ReplicaInfo::class,
                $this->config
            )->handle($request)->getBody(),
            true);
        $this->assertSame('fedi-e2ee:v1/api/replica-info', $body['!pkd-context']);
        $this->assertIsString($body['time']);
        $base = '/api/replica/' . $this->peer->uniqueId;
        $this->assertSame([
            $base . '/actor/:actor_id',
            $base . '/actor/:actor_id/keys',
            $base . '/actor/:actor_id/key/:key_id',
            $base . '/actor/:actor_id/auxiliary',
            $base . '/actor/:actor_id/auxiliary/:aux_data_id',
            $base . '/history',
            $base . '/history/since/:last_hash',
            $base . '/history/view/:hash',
        ], $body['replica-urls']);
    }
}
