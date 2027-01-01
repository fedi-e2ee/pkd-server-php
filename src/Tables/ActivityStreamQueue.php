<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Tables;

use FediE2EE\PKD\Crypto\AttributeEncryption\AttributeKeyMap;
use FediE2EE\PKDServer\ActivityPub\ActivityStream;
use FediE2EE\PKDServer\Dependency\WrappedEncryptedRow;
use FediE2EE\PKDServer\Exceptions\ActivityPubException;
use FediE2EE\PKDServer\Table;
use JsonException;
use Override;

class ActivityStreamQueue extends Table
{
    private const int MAX_PENDING = 1000;

    #[Override]
    public function getCipher(): WrappedEncryptedRow
    {
        return new WrappedEncryptedRow(
            $this->engine,
            'pkd_activitystream_queue',
            false,
            'queueid'
        );
    }

    #[Override]
    protected function convertKeyMap(AttributeKeyMap $inputMap): array
    {
        return [];
    }

    public function getNextPrimaryKey(): int
    {
        $maxId = $this->db->cell("SELECT MAX(queueid) FROM pkd_activitystream_queue");
        if (!$maxId) {
            return 1;
        }
        return (int) ($maxId) + 1;
    }

    /**
     * @param array<string, string> $identifiers
     * @throws ActivityPubException
     * @throws JsonException
     */
    public function insert(ActivityStream $as, array $identifiers = []): ?int
    {
        $this->db->beginTransaction();
        $nextPrimaryKey = $this->getNextPrimaryKey();
        $pending = $this->db->cell('SELECT COUNT(*) FROM pkd_activitystream_queue WHERE NOT processed');
        if ($pending >= self::MAX_PENDING) {
            $this->db->rollBack();
            return null;
        }
        $this->db->insert(
            'pkd_activitystream_queue',
            [
                'queueid' => $nextPrimaryKey,
                'message' => (string) $as,
                'rate_limits' => self::jsonEncode($identifiers),
                'processed' => false,
                'successful' => false,
            ]
        );
        if (!$this->db->commit()) {
            $this->db->rollBack();
            throw new ActivityPubException('A database error occurred.');
        }
        return $nextPrimaryKey;
    }
}
