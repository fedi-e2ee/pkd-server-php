<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer;

use FediE2EE\PKD\Crypto\AttributeEncryption\AttributeKeyMap;
use FediE2EE\PKD\Crypto\SymmetricKey;
use FediE2EE\PKDServer\Dependency\WrappedEncryptedRow;
use FediE2EE\PKDServer\Exceptions\{
    DependencyException,
    ProtocolException
};
use FediE2EE\PKDServer\Traits\ConfigTrait;
use ParagonIE\CipherSweet\CipherSweet;
use ParagonIE\CipherSweet\Backend\Key\SymmetricKey as CipherSweetKey;
use ParagonIE\EasyDB\EasyDB;
use SodiumException;
use function hash_equals;

abstract class Table
{
    use ConfigTrait;

    // The initial message refers to a 32-byte all-zero hash.
    private const string ZERO_HASH = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
    public const string FIRST_MESSAGE_ROOT = 'pkd-mr-v1:' . self::ZERO_HASH;

    public readonly CipherSweet $engine;
    public readonly EasyDB $db;
    /** @var array<int|string, mixed> */
    protected array $recordCache = [];

    /**
     * @throws DependencyException
     */
    public function __construct(ServerConfig $config)
    {
        $this->injectConfig($config);
        $this->db = $config->getDb();
        $this->engine = $config->getCipherSweet();
    }

    abstract public function getCipher(): WrappedEncryptedRow;

    /**
     * @return array<string, CipherSweetKey>
     */
    abstract protected function convertKeyMap(AttributeKeyMap $inputMap): array;

    public function clearCache(): void
    {
        $this->recordCache = [];
    }

    public function convertKey(SymmetricKey $inputKey): CipherSweetKey
    {
        return new CipherSweetKey($inputKey->getBytes());
    }

    /**
     * @throws ProtocolException
     */
    public function assertRecentMerkleRoot(string $recentMerkle): void
    {
        if (empty($recentMerkle)) {
            throw new ProtocolException('Empty Merkle Root provided');
        }
        if (!$this->isMerkleRootRecent($recentMerkle)) {
            throw new ProtocolException('Stale or invalid Merkle Root provided');
        }
    }

    /**
     * @api
     */
    public function isMerkleRootRecent(string $merkleRoot, bool $isHighVolume = false): bool
    {
        $count = (int) $this->db->cell('SELECT COUNT(*) FROM pkd_merkle_leaves');
        if ($count === 0) {
            return hash_equals(self::FIRST_MESSAGE_ROOT, $merkleRoot);
        }
        $leaf = $this->db->row(
            'SELECT merkleleafid, root FROM pkd_merkle_leaves WHERE root = ?',
            $merkleRoot
        );
        if (!is_array($leaf)) {
            return false;
        }
        if (!isset($leaf['root'])) {
            return false;
        }
        if (!hash_equals($leaf['root'], $merkleRoot)) {
            return false;
        }
        $age = (int) $this->db->cell(
            'SELECT COUNT(*) FROM pkd_merkle_leaves WHERE merkleleafid > ?',
            $leaf['merkleleafid']
        );
        return $age <= intdiv($count, 2);
    }
}
