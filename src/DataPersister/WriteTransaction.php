<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataPersister;

/**
 * Runs one write in a transaction on the persister that owns it: the CRUD handler wraps
 * every create, update, delete and relationship mutation in it, and the action invoker
 * every action, with a persister only for one called with POST, PATCH, PUT or DELETE.
 *
 * The transaction opens before the write's first step, so a flush a before hook makes
 * joins it, and anything that throws before the commit rolls all of it back. A
 * persister that can't transact runs the write as it is, and inside an Atomic
 * Operations batch the batch owns the transaction, so the write runs in it.
 *
 * Every write gets an {@see AfterCommit} scope, with or without a transaction: the
 * callbacks registered during it run once it commits, or once it returns when there was
 * nothing to commit, and are dropped when it throws.
 *
 * It also gets a {@see BeforeCommitValidation} scope: once the write has applied
 * everything, the entities it collected are checked before the transaction commits, and
 * a failed check rolls the write back. A write without a transaction that leaves entities
 * to check is refused, since nothing could undo it.
 */
final class WriteTransaction
{
    /**
     * @template T
     *
     * @param \Closure(): T $write
     *
     * @return T
     */
    public static function run(?DataPersisterInterface $persister, ?WriteTransactionContext $context, \Closure $write, ?AfterCommit $afterCommit = null, ?BeforeCommitValidation $beforeCommit = null): mixed
    {
        $afterCommit?->open();
        $beforeCommit?->open();
        try {
            $result = self::transact($persister, $context, $write, $beforeCommit);
        } catch (\Throwable $throwable) {
            $beforeCommit?->close();
            $afterCommit?->discard();

            throw $throwable;
        }
        $beforeCommit?->close();
        $afterCommit?->commit();

        return $result;
    }

    /**
     * @template T
     *
     * @param \Closure(): T $write
     *
     * @return T
     */
    private static function transact(?DataPersisterInterface $persister, ?WriteTransactionContext $context, \Closure $write, ?BeforeCommitValidation $beforeCommit): mixed
    {
        // Inside a batch the batch checks everything before it commits.
        if ($context?->isActive() ?? false) {
            return $write();
        }

        if (!$persister instanceof TransactionalDataPersisterInterface) {
            $result = $write();
            $beforeCommit?->refuseWithoutTransaction();

            return $result;
        }

        $persister->beginTransaction();
        try {
            $result = $write();
            $beforeCommit?->validate();
            $persister->commit();
        } catch (\Throwable $throwable) {
            $persister->rollback();

            throw $throwable;
        }

        return $result;
    }
}
