<?php
declare(strict_types=1);

/**
 * Phase 4F integration harness ONLY. No production routes, API calls or real SMS.
 * Account, activation token, audit and encrypted outbox must succeed or fail together.
 */
final class AtomicApprovedStaffProvisioningTest
{
    private StaffActivationSmsOutboxTest $outbox;

    public function __construct(private PDO $db, string $base64EncryptionKey)
    {
        $this->outbox = new StaffActivationSmsOutboxTest($db, $base64EncryptionKey);
    }

    /** @return array{request_id:int,user_id:int,role:string,dispatch_id:int} */
    public function stage(int $requestId, int $adminId): array
    {
        if (getenv('ECOLOT_STAFF_ATOMIC_TEST') !== '1'
            || getenv('ECOLOT_STAFF_OUTBOX_TEST') !== '1') {
            throw new DomainException('Atomic staff outbox provisioning is disabled by default.');
        }
        $databaseName = $this->db->query('SELECT DATABASE()')->fetchColumn();
        if (!is_string($databaseName)
            || preg_match('/^ecolot_test_[a-z0-9_]+$/D', $databaseName) !== 1) {
            throw new DomainException('Atomic staff provisioning only supports disposable test DBs.');
        }
        if ($requestId <= 0 || $adminId <= 0) {
            throw new InvalidArgumentException('Invalid staff request or administrator.');
        }
        if ($this->db->inTransaction()) {
            throw new LogicException('Atomic staging must own the transaction.');
        }

        $this->db->beginTransaction();
        try {
            $provisioner = new AdminApprovedStaffProvisioningService($this->db);
            $created = $provisioner->provisionWithinAtomicTestTransaction($requestId, $adminId);
            $dispatchId = $this->outbox->stageWithinTransaction(
                $requestId, (int) $created['user_id'], $adminId, (string) $created['activation_code']
            );
            // Do not expose or log plaintext activation code to caller, admin UI, or DB.
            unset($created['activation_code']);
            $this->db->commit();
            return [
                'request_id' => $requestId,
                'user_id' => (int) $created['user_id'],
                'role' => (string) $created['role'],
                'dispatch_id' => $dispatchId,
            ];
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }
}
