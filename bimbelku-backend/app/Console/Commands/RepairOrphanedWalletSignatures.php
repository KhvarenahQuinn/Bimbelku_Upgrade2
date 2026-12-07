<?php

namespace App\Console\Commands;

use App\Models\CustomerWalletTransaction;
use App\Models\FinancialAuditLog;
use App\Models\Setting;
use App\Support\WalletLedgerSignature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RepairOrphanedWalletSignatures extends Command
{
    protected $signature = 'wallet:repair-orphaned-signatures
        {--apply : Terapkan pembaruan checksum ke database}
        {--user= : Batasi pemeriksaan dan perbaikan pada user_id tertentu}';

    protected $description = 'Audit dan perbaiki checksum mutasi wallet yatim (refund_id/order_id null akibat penghapusan historis) hanya jika pra-bukti kriptografis cocok';

    public function handle(WalletLedgerSignature $signature): int
    {
        $apply = (bool) $this->option('apply');
        $userOption = $this->option('user');
        $userIdFilter = $userOption !== null && $userOption !== '' ? (int) $userOption : null;

        $query = CustomerWalletTransaction::query()->orderBy('id');
        if ($userIdFilter !== null) {
            $query->where('user_id', $userIdFilter);
        }

        $scanned = 0;
        $alreadyValid = 0;
        $repaired = 0;
        $unrepairable = [];
        $candidates = [];

        $query->each(function (CustomerWalletTransaction $transaction) use (
            $signature,
            &$scanned,
            &$alreadyValid,
            &$unrepairable,
            &$candidates
        ): void {
            $scanned++;
            if ($signature->verify($transaction)) {
                $alreadyValid++;

                return;
            }

            $preProof = $this->verifyOrphanPreProof($transaction, $signature);
            if ($preProof === null) {
                $unrepairable[] = [
                    'id' => $transaction->id,
                    'user_id' => $transaction->user_id,
                    'event_key' => $transaction->event_key,
                    'reason' => 'Pra-bukti HMAC pra-penghapusan tidak cocok atau tidak memenuhi syarat orphan FK SET NULL.',
                ];

                return;
            }

            $candidates[] = [
                'transaction' => $transaction,
                'reconstructed' => $preProof,
            ];
        });

        $this->info(sprintf(
            'Dipindai: %d | Valid: %d | Kandidat orphan terverifikasi: %d | Tidak valid / ditolak: %d',
            $scanned,
            $alreadyValid,
            count($candidates),
            count($unrepairable)
        ));

        foreach ($candidates as $item) {
            /** @var CustomerWalletTransaction $txn */
            $txn = $item['transaction'];
            $rec = $item['reconstructed'];
            $this->line(sprintf(
                '  [OK pre-proof] tx#%d user#%d event=%s current=(refund=%s, order=%s) pre_delete=(refund=%s, order=%s)',
                $txn->id,
                $txn->user_id,
                $txn->event_key,
                $txn->refund_id ?? 'null',
                $txn->order_id ?? 'null',
                $rec['refund_id'] ?? 'null',
                $rec['order_id'] ?? 'null',
            ));
        }

        foreach ($unrepairable as $bad) {
            $this->error(sprintf(
                '  [REJECTED] tx#%d user#%d event=%s: %s',
                $bad['id'],
                $bad['user_id'],
                $bad['event_key'],
                $bad['reason']
            ));
        }

        if (! $apply) {
            $this->comment('Mode --dry-run: tidak ada perubahan database yang ditulis.');

            return $unrepairable === [] ? self::SUCCESS : self::FAILURE;
        }

        if ($candidates !== []) {
            DB::transaction(function () use ($candidates, $signature, $userIdFilter, &$repaired): void {
                $repairedEntries = [];

                foreach ($candidates as $item) {
                    /** @var CustomerWalletTransaction $txn */
                    $txn = CustomerWalletTransaction::query()->lockForUpdate()->findOrFail($item['transaction']->id);
                    if ($signature->verify($txn)) {
                        continue;
                    }

                    $preProof = $this->verifyOrphanPreProof($txn, $signature);
                    if ($preProof === null) {
                        throw new \RuntimeException("Pra-bukti tx#{$txn->id} berubah saat transaksi.");
                    }

                    $newChecksum = $signature->sign($txn->getAttributes());
                    DB::table('customer_wallet_transactions')
                        ->where('id', $txn->id)
                        ->update(['checksum' => $newChecksum]);

                    $repaired++;
                    $repairedEntries[] = [
                        'transaction_id' => $txn->id,
                        'user_id' => $txn->user_id,
                        'event_key' => $txn->event_key,
                        'previous_checksum' => $txn->checksum,
                        'new_checksum' => $newChecksum,
                        'reconstructed_refund_id' => $preProof['refund_id'],
                        'reconstructed_order_id' => $preProof['order_id'],
                    ];
                }

                if ($repairedEntries !== []) {
                    $this->appendFinancialAuditLog($userIdFilter, $repairedEntries);
                }
            }, 3);
        }

        $this->info("Selesai: {$repaired} mutasi wallet orphan diperbarui checksum-nya.");

        return $unrepairable === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Reconstructs the pre-delete FK tuple strictly from immutable row data
     * (`event_key`, `reference_type`/`reference_id`, `metadata['order_id']`).
     * Only nullable FK columns currently equal to NULL can be candidate values;
     * non-null financial figures, balances, directions, or descriptions are never altered.
     *
     * @return array{refund_id: int|null, order_id: int|null}|null
     */
    private function verifyOrphanPreProof(CustomerWalletTransaction $transaction, WalletLedgerSignature $signature): ?array
    {
        if (blank($transaction->checksum)) {
            return null;
        }

        $attributes = $transaction->getAttributes();
        $metadata = is_array($transaction->metadata) ? $transaction->metadata : [];

        $refundIdWasNull = $attributes['refund_id'] === null;
        $orderIdWasNull = $attributes['order_id'] === null;
        if (! $refundIdWasNull && ! $orderIdWasNull) {
            return null;
        }

        $inferredRefundId = $this->inferRefundId($transaction);
        $inferredOrderId = $this->inferOrderId($transaction, $metadata);

        $candidateCombinations = [];
        $refundOptions = $refundIdWasNull
            ? array_values(array_unique(array_filter([$inferredRefundId, null], fn ($v) => true), SORT_REGULAR))
            : [$attributes['refund_id']];
        $orderOptions = $orderIdWasNull
            ? array_values(array_unique(array_filter([$inferredOrderId, null], fn ($v) => true), SORT_REGULAR))
            : [$attributes['order_id']];

        foreach ($refundOptions as $refundCandidate) {
            foreach ($orderOptions as $orderCandidate) {
                if ($refundCandidate === $attributes['refund_id'] && $orderCandidate === $attributes['order_id']) {
                    continue;
                }

                $candidateCombinations[] = [
                    'refund_id' => $refundCandidate,
                    'order_id' => $orderCandidate,
                ];
            }
        }

        foreach ($candidateCombinations as $combination) {
            $reconstructed = $attributes;
            $reconstructed['refund_id'] = $combination['refund_id'];
            $reconstructed['order_id'] = $combination['order_id'];

            if (hash_equals((string) $transaction->checksum, $signature->sign($reconstructed))) {
                return [
                    'refund_id' => $combination['refund_id'] !== null ? (int) $combination['refund_id'] : null,
                    'order_id' => $combination['order_id'] !== null ? (int) $combination['order_id'] : null,
                ];
            }
        }

        return null;
    }

    private function inferRefundId(CustomerWalletTransaction $transaction): ?int
    {
        if (preg_match('/^refund:(\d+):/', (string) $transaction->event_key, $matches)) {
            return (int) $matches[1];
        }
        if ($transaction->reference_type === 'refund' && ctype_digit((string) $transaction->reference_id)) {
            return (int) $transaction->reference_id;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function inferOrderId(CustomerWalletTransaction $transaction, array $metadata): ?int
    {
        if (isset($metadata['order_id']) && is_numeric($metadata['order_id'])) {
            return (int) $metadata['order_id'];
        }
        if (preg_match('/^order:(\d+):/', (string) $transaction->event_key, $matches)) {
            return (int) $matches[1];
        }
        if ($transaction->reference_type === 'order' && ctype_digit((string) $transaction->reference_id)) {
            return (int) $transaction->reference_id;
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $repairedEntries
     */
    private function appendFinancialAuditLog(?int $userIdFilter, array $repairedEntries): void
    {
        Setting::query()
            ->where('key', 'finance_audit_chain_lock')
            ->lockForUpdate()
            ->firstOrCreate(['key' => 'finance_audit_chain_lock'], ['value' => '1']);

        $previousHash = FinancialAuditLog::query()
            ->latest('id')
            ->value('entry_hash');

        $requestId = (string) Str::uuid();
        $action = 'wallet.repair_orphaned_signatures';
        $method = 'CLI';
        $path = 'artisan wallet:repair-orphaned-signatures';
        $status = 200;
        $createdAt = now()->startOfSecond();
        $payload = [
            'user_filter' => $userIdFilter,
            'repaired_count' => count($repairedEntries),
            'entries' => $repairedEntries,
        ];

        $entryHash = hash('sha256', json_encode([
            'previous_hash' => $previousHash,
            'request_id' => $requestId,
            'actor_id' => null,
            'action' => $action,
            'method' => $method,
            'path' => $path,
            'status' => $status,
            'payload' => $payload,
            'created_at' => $createdAt->toISOString(),
        ], JSON_UNESCAPED_UNICODE));

        FinancialAuditLog::create([
            'actor_id' => null,
            'request_id' => $requestId,
            'action' => $action,
            'route_name' => $path,
            'method' => $method,
            'response_status' => $status,
            'target_type' => $userIdFilter !== null ? 'user' : 'customer_wallet_transactions',
            'target_id' => $userIdFilter,
            'payload' => $payload,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'artisan-cli',
            'previous_hash' => $previousHash,
            'entry_hash' => $entryHash,
            'created_at' => $createdAt,
        ]);
    }
}
