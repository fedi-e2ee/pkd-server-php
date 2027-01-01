<?php
declare(strict_types=1);
namespace FediE2EE\PKDServer\Traits;

use FediE2EE\PKDServer\Exceptions\{
    DependencyException,
    TableException
};
use Psr\Http\Message\ResponseInterface;
use Throwable;

trait SnapshotTrait
{
    use ReqTrait;

    /**
     * @throws DependencyException
     * @throws TableException
     */
    protected function snapshot(callable $read): ResponseInterface
    {
        $db = $this->config()->getDb();
        if ($db->getDriver() === 'mysql') {
            $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }
        $db->beginTransaction();
        try {
            if ($db->getDriver() === 'pgsql') {
                $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }
            $response = $read();
            $db->commit();
            return $response;
        } catch (Throwable $e) {
            $db->rollBack();
            $code = $e->getCode();
            throw new TableException($e->getMessage(), is_int($code) ? $code : 0, $e);
        }
    }
}
