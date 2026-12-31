<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Protocol;

use FediE2EE\PKD\Crypto\{
    AttributeEncryption\Version1,
    Enums\ProtocolVersion,
    Exceptions\BundleException,
    Exceptions\CryptoException,
    Exceptions\InputException,
    Exceptions\JsonException,
    Exceptions\NotImplementedException,
    Merkle\IncrementalTree,
    PublicKey,
    Revocation
};
use FediE2EE\PKD\Crypto\Protocol\{
    CanonicalJson,
    HistoricalRecord,
    LogEntry,
    ProtocolPayload
};
use DateMalformedStringException;
use FediE2EE\PKDServer\{
    Exceptions\DependencyException,
    Exceptions\ProtocolException,
    Exceptions\TableException,
    ServerConfig,
    Table,
    Tables\Peers,
    Traits\AuxDataIdTrait};
use FediE2EE\PKD\Extensions\ExtensionException;
use JsonException as BaseJsonException;
use ParagonIE\ConstantTime\Base64UrlSafe;
use ParagonIE\PQCrypto\Exception\MLDSAInternalException;
use SodiumException;

final class ReplayState
{
    use AuxDataIdTrait;

    private const array EMPTY_ACTOR = [
        'keys' => [],
        'aux' => [],
        'revoked' => [],
        'revoked-aux' => [],
        'fireproof' => false
    ];

    /** @var array<string, array<string, mixed>> */
    private array $actors = [];
    /** @var array<string, true> */
    private array $revoked = [];
    /** @var array<string, true> */
    private array $seen = [];
    /** @var array<string, int> */
    private array $sizes = [];
    public readonly IncrementalTree $tree;

    public function __construct(
        private readonly ServerConfig $config,
        private readonly PublicKey    $directoryKey,
        private readonly string       $logUrl,
        private readonly ?int         $sourcePeerId = null,
    ) {
        $this->tree = new IncrementalTree();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function actor(string $actor): ?array
    {
        return $this->actors[$actor] ?? null;
    }

    private function recent(string $root, bool $checkpoint = false): bool
    {
        $size = $this->tree->getSize();
        if ($size === 0) {
            $expected = $checkpoint ? $this->tree->getEncodedRoot() : Table::FIRST_MESSAGE_ROOT;
            return hash_equals($expected, $root);
        }
        return isset($this->sizes[$root]) && $size - $this->sizes[$root] <= intdiv($size, 2);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @throws BaseJsonException
     * @throws BundleException
     * @throws CryptoException
     * @throws InputException
     * @throws JsonException
     * @throws MLDSAInternalException
     * @throws NotImplementedException
     * @throws ProtocolException
     * @throws SodiumException
     */
    public function append(array $row): string
    {
        $json = $row['encrypted-message'];
        $record = CanonicalJson::object($json);
        if (CanonicalJson::encode($record) !== ProtocolPayload::canonicalRecord($json)) {
            throw new ProtocolException('History contains fields outside the committed record');
        }
        $entry = HistoricalRecord::fromArray($row)->serializeForMerkle();
        if (!LogEntry::decode($entry)->verify($this->directoryKey, $json)) {
            throw new ProtocolException('Invalid directory entry signature');
        }
        $locator = $row['merkle-root'];
        if ($record->action === 'RevokeKeyThirdParty') {
            $this->revokeToken($record->{'revocation-token'});
        } else {
            $time = $record->message->time ?? null;
            if (!is_string($time)) {
                throw new ProtocolException('Invalid historical timestamp');
            }
            if ((string) (int) $time !== $time) {
                throw new ProtocolException('Invalid historical timestamp');
            }
            $input = Payload::signatureInput($json);
            $id = hash('sha256', $input);
            if (isset($this->seen[$id])) {
                throw new ProtocolException('Repeated signed action');
            }
            $this->seen[$id] = true;
            $signature = Base64UrlSafe::decodeNoPadding($record->signature);
            if ($record->action === 'Checkpoint') {
                $this->checkpoint((array) $record->message, $signature, $input, $locator, $json);
            } else {
                $root = $record->{'recent-merkle-root'};
                if (!$this->recent($root)) {
                    throw new ProtocolException('Invalid historical recent root');
                }
                $fields = self::disclosure(
                    $record->action,
                    (array) $record->message,
                    $row['message']['message'] ?? null,
                    $root
                );
                $this->transition($record->action, $fields, $signature, $input, [
                    'record-root' => $locator, 'created' => $row['created'],
                ]);
            }
        }
        $this->tree->addLeaf($entry);
        if ($this->tree->getEncodedRoot() !== $locator) {
            throw new ProtocolException('History is not a consecutive extension');
        }
        $this->sizes[$locator] = $this->tree->getSize();
        return $entry;
    }

    /**
     * @param array<string, string> $m
     *
     * @throws CryptoException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws InputException
     * @throws MLDSAInternalException
     * @throws NotImplementedException
     * @throws ProtocolException
     * @throws SodiumException
     * @throws TableException
     */
    private function checkpoint(
        array $m,
        string $signature,
        string $input,
        string $locator,
        string $json
    ): void {
        if ($m['to-directory'] !== $this->logUrl) {
            throw new ProtocolException('Invalid checkpoint binding');
        }
        if (!$this->recent($m['to-validated-root'], true)) {
            throw new ProtocolException('Invalid checkpoint binding');
        }
        ProtocolVersion::V1->decodeMerkleRoot($m['from-root']);
        $pk = PublicKey::fromString($m['from-public-key']);
        LogEntry::assertKeyIsAllowed($pk);
        if (!$pk->verify($signature, $input)) {
            throw new ProtocolException('Unverified checkpoint signer');
        }

        // A previously validated checkpoint retains its exact sender binding across key rotation.
        if ($this->hasValidatedRecord($locator, $json)) {
            return;
        }
        $sender = $m['from-directory'];
        if ($sender === $this->config->getParams()->logUrl) {
            if (!hash_equals($this->config->getSigningKeys()->publicKey->toString(), $pk->toString())) {
                throw new ProtocolException('Checkpoint does not match the local signing key');
            }
            return;
        }
        $peers = new Peers($this->config);
        $peer = $peers->getPeerByLogUrl($sender);
        if (!hash_equals($peer->publicKey->toString(), $pk->toString())) {
            $peers->assertCurrentCheckpointKey($peer, $pk);
        }
    }

    /**
     * @throws DependencyException
     */
    private function hasValidatedRecord(string $locator, string $json): bool
    {
        $db = $this->config->getDb();
        if ($this->sourcePeerId !== null) {
            $hash = $db->cell(
                'SELECT contenthash FROM pkd_replica_history WHERE peer = ? AND root = ?',
                $this->sourcePeerId,
                $locator
            );
        } elseif ($this->logUrl === $this->config->getParams()->logUrl) {
            $hash = $db->cell('SELECT contenthash FROM pkd_merkle_leaves WHERE root = ?', $locator);
        } else {
            return false;
        }
        return is_string($hash) && hash_equals($hash, bin2hex(LogEntry::recordHash($json)));
    }

    /**
     * @param array<string, mixed> $committed
     * @param array<string, mixed>|null $plain
     * @return array<string, string>
     *
     * @throws ProtocolException
     * @throws SodiumException
     */
    public static function disclosure(string $action, array $committed, ?array $plain, string $root): array
    {
        if ($plain === null) {
            throw new ProtocolException('Incomplete historical disclosure');
        }
        if (array_diff_key($plain, $committed)) {
            throw new ProtocolException('Incomplete historical disclosure');
        }
        if (array_diff_key($committed, $plain)) {
            throw new ProtocolException('Incomplete historical disclosure');
        }
        $required = Payload::encryptedFields($action, $committed);
        $verified = [];
        foreach ($plain as $name => $value) {
            $ciphertext = $committed[$name];
            if (!is_string($ciphertext)) {
                throw new ProtocolException('Invalid historical attribute');
            }
            if (!is_string($value)) {
                throw new ProtocolException('Invalid historical attribute');
            }
            $verified[$name] = $value;
            if ($ciphertext === $value && !in_array($name, $required, true)) {
                continue;
            }
            if (!(new Version1())->verifyCommitment($name, $value, $root, Base64UrlSafe::decodeNoPadding($ciphertext))) {
                throw new ProtocolException('Disclosure does not match its commitment');
            }
        }
        return $verified;
    }

    /**
     * @throws CryptoException
     * @throws ProtocolException
     */
    private function revokeToken(string $token): void
    {
        $identity = (new Revocation())->verifiedIdentity($token);
        $key = 'mldsa44:' . Base64UrlSafe::encodeUnpadded($identity['public-key']);
        if (isset($this->revoked[$key])) {
            throw new ProtocolException('Duplicate global revocation in history');
        }
        $this->revoked[$key] = true;
        foreach ($this->actors as &$actor) {
            if (isset($actor['keys'][$key])) {
                unset($actor['keys'][$key]);
                $actor['revoked'][$key] = true;
                if (!$actor['keys']) {
                    $actor['revoked-aux'] += $actor['aux'];
                    $actor['aux'] = [];
                }
            }
        }
    }

    /**
     * @param array<string, string> $m
     * @param array{record-root: string, created: string} $row
     *
     * @throws CryptoException
     * @throws DependencyException
     * @throws ExtensionException
     * @throws MLDSAInternalException
     * @throws NotImplementedException
     * @throws ProtocolException
     * @throws SodiumException
     */
    private function transition(string $action, array $m, string $signature, string $input, array $row): void
    {
        foreach (['actor', 'old-actor', 'new-actor', 'operator'] as $field) {
            if (!isset($m[$field])) {
                continue;
            }
            if (!str_starts_with($m[$field], 'https://')) {
                throw new ProtocolException('Expected a canonical HTTPS Actor ID');
            }
            if (!filter_var($m[$field], FILTER_VALIDATE_URL)) {
                throw new ProtocolException('Expected a canonical HTTPS Actor ID');
            }
        }
        if (array_key_exists('otp', $m)) {
            throw new ProtocolException('OTP in committed record');
        }
        $id = $m['old-actor'] ?? $m['actor'];
        if (!isset($this->actors[$id]) && $action !== 'AddKey') {
            throw new ProtocolException('Unknown historical actor');
        }
        $this->actors[$id] ??= self::EMPTY_ACTOR;
        $actor = &$this->actors[$id];
        $keys = array_keys($action === 'BurnDown'
            ? ($this->actors[$m['operator']]['keys'] ?? [])
            : $actor['keys']);
        $key = '';
        if (isset($m['public-key'])) {
            $publicKey = PublicKey::fromString($m['public-key']);
            LogEntry::assertKeyIsAllowed($publicKey);
            $key = Payload::wireKey($publicKey);
        }
        if (!$keys && $action === 'AddKey') {
            $keys = [$key];
        }
        if ($action === 'RevokeKey') {
            $keys = array_diff($keys, [$key]);
        }
        $authorized = false;
        foreach ($keys as $candidate) {
            if (!is_string($candidate)) {
                throw new ProtocolException('Invalid historical key');
            }
            if (PublicKey::fromString($candidate)->verify($signature, $input)) {
                $authorized = true;
                break;
            }
        }
        if (!$authorized) {
            throw new ProtocolException('No authorized historical signer');
        }
        switch ($action) {
            case 'AddKey':
                if (isset($this->revoked[$key])) {
                    throw new ProtocolException('Key enrollment unavailable');
                }
                if (isset($actor['revoked'][$key])) {
                    throw new ProtocolException('Key enrollment unavailable');
                }
                if (isset($actor['keys'][$key])) {
                    throw new ProtocolException('Key enrollment unavailable');
                }
                $actor['keys'][$key] = $row + ['public-key' => $key];
                break;
            case 'RevokeKey':
                if (!isset($actor['keys'][$key])) {
                    throw new ProtocolException('Key is not active');
                }
                unset($actor['keys'][$key]);
                $actor['revoked'][$key] = true;
                break;
            case 'BurnDown':
                if ($actor['fireproof']) {
                    throw new ProtocolException('Invalid reset target');
                }
                if (!Payload::sameOrigin($m['operator'], $id)) {
                    throw new ProtocolException('Invalid reset target');
                }
                $actor['revoked'] += $actor['keys'];
                $actor['keys'] = [];
                $actor['revoked-aux'] += $actor['aux'];
                $actor['aux'] = [];
                break;
            case 'MoveIdentity':
                $dest = $m['new-actor'];
                if ($dest === $id) {
                    throw new ProtocolException('Invalid move destination');
                }
                if (($this->actors[$dest] ?? self::EMPTY_ACTOR) !== self::EMPTY_ACTOR) {
                    throw new ProtocolException('Invalid move destination');
                }
                $this->actors[$dest] = $actor;
                $actor = self::EMPTY_ACTOR;
                break;
            case 'Fireproof':
            case 'UndoFireproof':
                $enabled = $action === 'Fireproof';
                if ($actor['fireproof'] === $enabled) {
                    throw new ProtocolException('Invalid Fireproof transition');
                }
                $actor['fireproof'] = $enabled;
                break;
            case 'AddAuxData':
            case 'RevokeAuxData':
                $type = $m['aux-type'];
                $auxId = isset($m['aux-data']) ? self::getAuxDataId($type, $m['aux-data']) : $m['aux-id'];
                if (isset($m['aux-id']) && $auxId !== $m['aux-id']) {
                    throw new ProtocolException('Invalid auxiliary identifier');
                }
                if ($action === 'AddAuxData') {
                    $extension = $this->config->getAuxDataRegistry()->get(
                        $type,
                        $this->config->getAuxDataTypeAllowList()
                    );
                    if (isset($actor['aux'][$auxId])) {
                        throw new ProtocolException('Invalid auxiliary enrollment');
                    }
                    if (!$extension->isValid($m['aux-data'])) {
                        throw new ProtocolException('Invalid auxiliary enrollment');
                    }
                    $actor['aux'][$auxId] = $row + [
                            'aux-id' => $auxId,
                            'aux-type' => $type,
                            'aux-data' => $m['aux-data']
                        ];
                } else {
                    if (($actor['aux'][$auxId]['aux-type'] ?? null) !== $type) {
                        throw new ProtocolException('Unknown auxiliary record');
                    }
                    unset($actor['aux'][$auxId]);
                    $actor['revoked-aux'][$auxId] = true;
                }
                break;
            default:
                throw new ProtocolException('Unknown historical action');
        }
    }
}
