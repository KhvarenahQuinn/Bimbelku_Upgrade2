<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\Payout;
use App\Models\Refund;
use App\Models\TeacherPayoutRequest;
use App\Models\User;
use App\Support\XenditPaymentChannel;
use App\Support\XenditPayoutChannelCatalog;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class XenditMoneyMovementService
{
    /**
     * Webhook `data.status` values are taken from the Payouts v3 PayoutStatus
     * enum. The webhook *event* is named `v3_payout.pending_compliance`, but
     * the status inside that payload is the longer form; matching only the
     * event name left the hold path dead in production.
     */
    private const STATUS_PENDING_COMPLIANCE = 'PENDING_COMPLIANCE_ASSESSMENT';

    /** @var list<string> */
    private const TERMINAL_FAILURE_STATUSES = ['FAILED', 'REJECTED', 'CANCELLED', 'EXPIRED', 'COMPLIANCE_REJECTED'];

    /** @var list<string> */
    private const KNOWN_STATUSES = [
        'ACCEPTED', 'PENDING_COMPLIANCE_ASSESSMENT', 'REJECTED', 'ROUTING', 'REQUESTED',
        'READY', 'LOCKED', 'EXPIRED', 'FAILED', 'SUCCEEDED', 'CANCELLED', 'REVERSED',
        // Present in the lifecycle table, absent from the OpenAPI enum. Kept so
        // a compliance rejection still releases instead of stranding funds.
        'COMPLIANCE_REJECTED',
    ];

    /**
     * TeacherPayoutService already injects this service, so the reverse
     * dependency is resolved lazily per call. Injecting it in the constructor
     * creates a container cycle that recurses until PHP runs out of memory.
     */
    private function payouts(): TeacherPayoutService
    {
        return app(TeacherPayoutService::class);
    }

    public function configured(): bool
    {
        return (bool) config('xendit.enabled') && filled(config('xendit.secret_key')) && filled(config('xendit.webhook_token'));
    }

    public function createRefund(Refund $refund): array
    {
        $refund->refresh()->loadMissing('order');
        if (filled($refund->destination_method) && $refund->destination_method !== 'xendit_original') {
            throw new RuntimeException('Refund ini tidak ditujukan ke metode pembayaran asal.');
        }
        if ($refund->status === 'paid' || $refund->gateway_status === 'SUCCEEDED') {
            return $this->refundPayload($refund);
        }
        $breakdown = $refund->tenderBreakdown();
        if ($breakdown['external_funded_amount'] <= 0.009) {
            throw new RuntimeException('Refund ini tidak memiliki bagian pembayaran eksternal.');
        }
        // Payments API v3 refunds reference the captured *payment*, not the
        // payment request. `gateway_payment_id` is filled at settlement time.
        $paymentId = (string) ($refund->order?->gateway_payment_id ?? '');
        if ($paymentId === '') {
            throw new RuntimeException('Referensi pembayaran asal tidak tersedia pada transaksi ini.');
        }
        if (filled($refund->gateway_refund_id) && ! $refund->gatewayFailed()) {
            return $this->refundPayload($refund);
        }

        $channelCode = $refund->order ? XenditPaymentChannel::resolveForOrder($refund->order) : null;
        if (! XenditPaymentChannel::isSpecific($channelCode) && $refund->order) {
            // Lock-free backfill outside DB transactions before failing closed:
            // heals historical/settled orders whose channel was missed on payment.
            try {
                app(GatewayPaymentSettlementService::class)->backfillChannelCode($refund->order);
                $refund->order->refresh();
                $channelCode = XenditPaymentChannel::resolveForOrder($refund->order);
            } catch (\Throwable $exception) {
                report($exception);
            }
        }
        if (! XenditPaymentChannel::supportsAutoRefund($channelCode)) {
            $policyNote = XenditPaymentChannel::refundPolicyNote($channelCode, 'xendit')
                ?? 'Kanal pembayaran ini tidak mendukung auto-refund ke penyedia asal. Pilih Saldo BimbelKu (instan).';
            $refund = $this->storeRefundResponse($refund, [
                'payment_provider' => 'xendit',
                'destination_method' => $refund->destination_method ?: 'xendit_original',
                'destination_selected_at' => $refund->destination_selected_at ?: now(),
                'gateway_status' => 'FAILED',
                'gateway_failure_code' => 'CHANNEL_AUTO_REFUND_UNSUPPORTED',
                'gateway_failure_message' => $policyNote,
                'last_reconciled_at' => now(),
            ]);
            app(RefundSettlementService::class)->markGatewayFailure(
                $refund,
                'CHANNEL_AUTO_REFUND_UNSUPPORTED',
                $policyNote
            );
            Log::channel('payments')->info('xendit_refund_blocked_unsupported_channel', [
                'refund_id' => $refund->id,
                'order_id' => $refund->order_id,
                'channel_code' => $channelCode,
            ]);
            throw new RuntimeException($policyNote);
        }

        $order = $refund->order;
        $originalExternal = $order
            ? round(max(0, (float) $order->external_received_amount > 0
                ? (float) $order->external_received_amount
                : max(0, (float) $order->amount - (float) $order->wallet_applied_amount)), 2)
            : 0.0;
        $refundExternal = round((float) $breakdown['external_funded_amount'], 2);
        $isPartialExternalRefund = $originalExternal > 0.009 && ($refundExternal + 0.009) < $originalExternal;
        if ($isPartialExternalRefund && ! XenditPaymentChannel::supportsPartialAutoRefund($channelCode)) {
            $label = XenditPaymentChannel::label($channelCode);
            $partialNote = "Kanal {$label} hanya mendukung auto-refund penuh ke metode asal. Untuk pengembalian dana sebagian, pilih Saldo BimbelKu (instan).";
            $refund = $this->storeRefundResponse($refund, [
                'payment_provider' => 'xendit',
                'destination_method' => $refund->destination_method ?: 'xendit_original',
                'destination_selected_at' => $refund->destination_selected_at ?: now(),
                'gateway_status' => 'FAILED',
                'gateway_failure_code' => 'PARTIAL_AUTO_REFUND_UNSUPPORTED',
                'gateway_failure_message' => $partialNote,
                'last_reconciled_at' => now(),
            ]);
            app(RefundSettlementService::class)->markGatewayFailure(
                $refund,
                'PARTIAL_AUTO_REFUND_UNSUPPORTED',
                $partialNote
            );
            Log::channel('payments')->info('xendit_partial_refund_blocked_full_only_channel', [
                'refund_id' => $refund->id,
                'order_id' => $refund->order_id,
                'channel_code' => $channelCode,
                'refund_external' => $refundExternal,
                'original_external' => $originalExternal,
            ]);
            throw new RuntimeException($partialNote);
        }

        $reference = $refund->gateway_reference_id ?: $this->refundReference($refund);
        $refund = $this->storeRefundResponse($refund, [
            'payment_provider' => 'xendit',
            'destination_method' => $refund->destination_method ?: 'xendit_original',
            'destination_selected_at' => $refund->destination_selected_at ?: now(),
            'gateway_reference_id' => $reference,
            'gateway_status' => 'SUBMITTING',
            'gateway_failure_code' => null,
            'gateway_failure_message' => null,
        ]);
        if ($refund->status === 'paid' || $refund->gateway_status === 'SUCCEEDED') {
            return $this->refundPayload($refund);
        }
        $response = $this->client()
            ->withHeaders([
                'api-version' => (string) config('xendit.refund_api_version', '2024-11-11'),
                'idempotency-key' => $reference,
            ])
            ->post(config('xendit.base_url').'/v3/refunds', [
                'reference_id' => $reference,
                'payment_id' => $paymentId,
                'amount' => (int) round($breakdown['external_funded_amount']),
                'reason' => 'REQUESTED_BY_CUSTOMER',
                'metadata' => ['refund_id' => (string) $refund->id, 'order_id' => (string) $refund->order_id],
            ]);
        if (! $response->successful()) {
            $body = is_array($response->json()) ? $response->json() : [];
            $definitive = in_array($response->status(), [400, 401, 403, 404, 422], true);
            $failureCode = $body['error_code'] ?? $body['failure_code'] ?? null;
            $failureMessage = $body['message'] ?? null;
            // Kegagalan definitif adalah terminal: status utama harus ikut
            // pindah ke "failed". Menulis hanya gateway_status membuat baris
            // menggantung di "pending" selamanya, tidak terlihat oleh query
            // yang menyaring status, tetapi sudah mati di sisi Xendit.
            if ($definitive) {
                app(RefundSettlementService::class)->markGatewayFailure(
                    $refund,
                    is_string($failureCode) ? $failureCode : null,
                    $this->friendlyRefundFailureMessage(
                        is_string($failureCode) ? $failureCode : null,
                        is_string($failureMessage) ? $failureMessage : null,
                    ),
                );
                $refund = $refund->fresh() ?? $refund;
            } else {
                $refund = $this->storeRefundResponse($refund, array_filter([
                    'gateway_failure_code' => $failureCode,
                    'gateway_failure_message' => $failureMessage,
                    'last_reconciled_at' => now(),
                ], fn ($value) => $value !== null));
            }
            if ($refund->status === 'paid' || $refund->gateway_status === 'SUCCEEDED') {
                return $this->refundPayload($refund);
            }
            Log::channel('payments')->error('xendit_refund_failed', ['status' => $response->status(), 'refund_id' => $refund->id]);
            throw new RuntimeException($definitive
                ? $this->friendlyRefundFailureMessage(is_string($failureCode) ? $failureCode : null, is_string($failureMessage) ? $failureMessage : null)
                : 'Refund otomatis belum dapat dibuat. Periksa saldo operasional dan coba kembali.');
        }
        $data = $response->json();
        $refund = $this->storeRefundResponse($refund, [
            'payment_provider' => 'xendit',
            'destination_method' => $refund->destination_method ?: 'xendit_original',
            'destination_selected_at' => $refund->destination_selected_at ?: now(),
            // v3 names the identifier `refund_id`; `id` is kept as a fallback
            // for any response that still uses the legacy field name.
            'gateway_refund_id' => $data['refund_id'] ?? $data['id'] ?? null,
            'gateway_status' => strtoupper((string) ($data['status'] ?? 'PENDING')),
            'gateway_failure_code' => $data['failure_code'] ?? null,
            'gateway_failure_message' => $data['failure_message'] ?? $data['message'] ?? null,
            'gateway_submitted_at' => now(),
            'last_reconciled_at' => now(),
        ]);

        return $this->refundPayload($refund->fresh());
    }

    /**
     * Xendit returns raw provider codes and English messages. Students must
     * never see "Payment ID specified in refund request is invalid"; map the
     * known terminal reasons to actionable Indonesian copy that points to
     * Saldo BimbelKu as the guaranteed fallback.
     */
    private function friendlyRefundFailureMessage(?string $code, ?string $message): string
    {
        $haystack = mb_strtolower(trim(($code ?? '').' '.($message ?? '')));

        if (str_contains($haystack, 'payment id specified')
            || str_contains($haystack, 'invalid_value_error')
            || str_contains($haystack, 'payment id')) {
            return 'Pengembalian otomatis ke metode pembayaran asal tidak didukung untuk pembayaran Virtual Account ini. Pilih Saldo BimbelKu agar dana langsung masuk dan dapat dipakai belajar.';
        }
        if (str_contains($haystack, 'insufficient') || str_contains($haystack, 'balance')) {
            return 'Saldo operasional BimbelKu belum cukup untuk refund otomatis. Pilih Saldo BimbelKu atau hubungi bantuan.';
        }
        if (str_contains($haystack, 'not_found') || str_contains($haystack, 'not found')) {
            return 'Data pembayaran asal tidak ditemukan di penyedia pembayaran. Pilih Saldo BimbelKu agar dana tetap kembali.';
        }

        return 'Pengembalian dana ke metode pembayaran asal ditolak. Pilih Saldo BimbelKu atau hubungi bantuan.';
    }

    public function retrieveRefund(Refund $refund): array
    {
        $refund->refresh();
        if ($refund->status === 'paid' || $refund->gateway_status === 'SUCCEEDED') {
            return $this->refundPayload($refund);
        }
        if (blank($refund->gateway_refund_id)) {
            return $this->createRefund($refund);
        }

        $response = $this->client()
            ->withHeader('api-version', (string) config('xendit.refund_api_version', '2024-11-11'))
            ->get(config('xendit.base_url').'/v3/refunds/'.rawurlencode((string) $refund->gateway_refund_id));
        if (! $response->successful()) {
            throw new RuntimeException('Status refund belum dapat diperiksa.');
        }
        $data = $response->json();
        $refund = $this->storeRefundResponse($refund, [
            'gateway_status' => strtoupper((string) ($data['status'] ?? $refund->gateway_status ?? 'PENDING')),
            'gateway_failure_code' => $data['failure_code'] ?? null,
            'gateway_failure_message' => $data['failure_message'] ?? $data['message'] ?? null,
            'gateway_submitted_at' => $refund->gateway_submitted_at ?: now(),
            'last_reconciled_at' => now(),
        ]);

        return $this->refundPayload($refund->fresh());
    }

    /** Apply a remote response against current state, not a pre-request model. */
    private function storeRefundResponse(Refund $refund, array $updates): Refund
    {
        return DB::transaction(function () use ($refund, $updates) {
            $current = Refund::query()->lockForUpdate()->findOrFail($refund->id);
            if ($current->status === 'paid' || $current->gateway_status === 'SUCCEEDED') {
                // A webhook may settle the refund while the HTTP request runs.
                // Never undo its success, identifiers, or cleared failure code.
                return $current;
            }
            if (filled($current->destination_method) && $current->destination_method !== 'xendit_original') {
                // Never let an async/late Xendit response overwrite a refund
                // whose destination has already switched to Saldo BimbelKu or bank transfer.
                return $current;
            }
            if (filled($refund->gateway_refund_id) && $current->gateway_refund_id !== $refund->gateway_refund_id) {
                return $current;
            }
            if ($updates !== []) {
                $current->forceFill($updates)->save();
            }

            return $current->fresh();
        }, 3);
    }

    public function createPayout(Payout $payout, User $teacher): array
    {
        $profile = $teacher->teacherProfile;
        $channel = XenditPayoutChannelCatalog::get((string) $payout->payout_channel_code);
        if (! $channel) {
            throw new RuntimeException('Bank tujuan belum mendukung pencairan otomatis.');
        }
        // A REVERSED payout is terminal: retrying it here would silently send
        // the money a second time for an allocation that was already refunded.
        if (in_array($payout->status, ['reversed'], true)) {
            return $this->payoutPayload($payout);
        }
        if (filled($payout->gateway_payout_id) && ! in_array($payout->gateway_status, ['FAILED', 'REJECTED'], true)) {
            return $this->payoutPayload($payout);
        }

        // Xendit rejects an idempotency-key shorter than 10 characters at
        // runtime. A bare id produces "BKU-PAY-1" (9) for the first payout, so
        // the id is padded to a fixed width. The published spec documents only
        // a 100-character maximum; this padding is defensive, not required.
        $reference = $payout->gateway_reference_id ?: $this->payoutReference($payout);
        // Creating the payout is the only place that writes gateway_status
        // directly; every later transition goes through applyGatewayStatus().
        $payout->forceFill(['gateway_reference_id' => $reference, 'gateway_status' => 'SUBMITTING'])->save();
        $names = preg_split('/\s+/', trim((string) $teacher->name), 2) ?: [];
        $givenName = trim((string) ($names[0] ?? '')) ?: 'Tutor';
        $surname = trim((string) ($names[1] ?? ''));
        $amount = (int) round((float) $payout->amount);
        $body = [
            'reference_id' => $reference,
            'recipient' => [
                'type' => 'INDIVIDUAL',
                'given_name' => $givenName,
                // `surname` is documented as "required if type is INDIVIDUAL",
                // but a single-word name has none and the schema does not
                // enforce it. The key is omitted rather than sent as null;
                // whether Xendit accepts a missing surname for a domestic bank
                // payout is unverified, so a sandbox payout should confirm it.
                ...($surname !== '' ? ['surname' => $surname] : []),
                'relationship' => 'EMPLOYEE',
                'details' => array_filter([
                    'personal_email' => $teacher->email,
                    'personal_mobile_number' => $this->normalisePhone((string) ($profile?->phone ?? $teacher->phone ?? '')),
                ]),
                'address' => [
                    'country' => 'ID',
                    // Never substitute a placeholder: an invented street line
                    // would be sent to the bank as the recipient's address.
                    'street_line_1' => $teacher->address,
                    // Required by the v3 validator although the published schema
                    // does not list it. Sourced from the validated city field,
                    // never parsed out of the free-text street address.
                    'city' => (string) ($profile?->location ?? ''),
                ],
                'account_details' => [
                    'currency' => 'IDR',
                    'account_country' => 'ID',
                    'account_holder_name' => $payout->account_name,
                    'account_number' => preg_replace('/\D+/', '', (string) $payout->account_number),
                    'routing_type_1' => $channel['routing_type'],
                    'routing_value_1' => $channel['routing_value'],
                ],
            ],
            'payout_details' => [
                // The v3 validator rejects a payout without source_currency even
                // though the documented example omits it.
                'source_currency' => (string) config('xendit.currency', 'IDR'),
                'destination_currency' => 'IDR',
                'destination_amount' => $amount,
            ],
            'source_of_fund' => 'BUSINESS_REVENUE',
            'purpose_code' => 'SALARY',
            // Bank statements truncate this well before the 100-char API limit
            // (BCA cuts at 15), so a short literal is used instead of a sentence.
            'description' => 'BimbelKu',
            'metadata' => ['payout_id' => (string) $payout->id, 'teacher_id' => (string) $teacher->id],
        ];
        $send = function (array $payload) use ($reference) {
            return $this->client(static fn (RequestException $exception): bool => $exception instanceof ConnectionException)
                ->withHeaders([
                    'api-version' => (string) config('xendit.payout_api_version', '2025-09-01'),
                    'idempotency-key' => $reference,
                ])
                ->post(config('xendit.base_url').'/v3/payouts', $payload);
        };
        // No amount fallback: source_currency is always sent, and a body carrying
        // both source_amount and destination_amount is rejected outright.
        $response = $send($body);
        if (! $response->successful()) {
            // Only a definitive validation/auth rejection releases the reservation.
            // A timeout, conflict, rate limit or server error needs reconciliation.
            if (in_array($response->status(), [400, 401, 403, 404, 422], true)) {
                $payout->forceFill(['gateway_status' => 'FAILED'])->save();
            }
            Log::channel('payouts')->error('xendit_payout_failed', ['status' => $response->status(), 'payout_id' => $payout->id]);
            throw new RuntimeException('Pencairan otomatis belum dapat dibuat. Periksa saldo operasional dan rekening tutor.');
        }
        $data = $response->json();
        $payout->forceFill([
            'payment_provider' => 'xendit',
            'gateway_payout_id' => $data['payout_id'] ?? null,
            'gateway_reference_id' => $reference,
            'gateway_status' => strtoupper((string) ($data['status'] ?? 'ACCEPTED')),
            'gateway_failure_code' => null,
        ])->save();

        return $this->payoutPayload($payout->fresh());
    }

    /**
     * POST yang kehabisan waktu bisa menyisakan baris `processing` tanpa
     * `gateway_payout_id`. Kirim ulang dengan `idempotency-key` yang sama supaya
     * gateway mengembalikan payout yang sudah ada, bukan membuat transfer kedua.
     */
    public function resumePayoutSubmission(Payout $payout): array
    {
        $payout->refresh();
        if ($payout->status !== 'processing' || filled($payout->gateway_payout_id)) {
            return $this->payoutPayload($payout);
        }
        if (strtoupper((string) $payout->gateway_status) !== 'SUBMITTING' || blank($payout->gateway_reference_id)) {
            throw new RuntimeException('Pencairan ini tidak sedang menunggu pengiriman ulang.');
        }

        return $this->createPayout($payout, User::query()->findOrFail($payout->user_id));
    }

    public function retrievePayout(Payout $payout): array
    {
        $payout->refresh();
        if ($payout->status === 'completed') {
            return $this->payoutPayload($payout);
        }
        if (blank($payout->gateway_payout_id)) {
            throw new RuntimeException('Payout belum memiliki ID gateway; periksa antrean pengiriman.');
        }

        try {
            // The v3 API rejects a GET without this header even though only the
            // POST documents it, so every payout call must carry it.
            $response = $this->client()
                ->withHeader('api-version', (string) config('xendit.payout_api_version', '2025-09-01'))
                ->get(config('xendit.base_url').'/v3/payouts/'.$payout->gateway_payout_id);
            if (! $response->successful()) {
                throw new RuntimeException('Status pencairan belum dapat diperiksa dari penyedia pembayaran.');
            }
            $data = $response->json();
            if (filled($data['payout_id'] ?? null) && $data['payout_id'] !== $payout->gateway_payout_id) {
                throw new RuntimeException('Identitas pencairan dari penyedia tidak cocok.');
            }

            return $this->payload(
                $this->applyGatewayStatus(
                    $payout,
                    strtoupper((string) ($data['status'] ?? '')),
                    is_array($data) ? $data : null
                )
            );
        } finally {
            DB::table('payouts')->where('id', $payout->id)->update(['gateway_last_checked_at' => now()]);
        }
    }

    /**
     * Single writer for gateway-driven payout transitions after creation.
     *
     * REVERSED on a settled payout must undo the allocation before releasing,
     * otherwise the tutor permanently loses the money while the ledger still
     * balances. PENDING_COMPLIANCE_ASSESSMENT keeps the reservation locked.
     */
    public function applyGatewayStatus(Payout $payout, string $gatewayStatus, ?array $data = null): Payout
    {
        $status = strtoupper(trim($gatewayStatus));
        $result = DB::transaction(function () use ($payout, $status, $data) {
            $current = Payout::query()->lockForUpdate()->findOrFail($payout->id);
            $previousStatus = (string) $current->status;
            // `reversed` is terminal: a late failure/delivery notice must never
            // reopen it or post a second journal.
            if ($previousStatus === 'reversed' && $status !== 'REVERSED') {
                Log::channel('payouts')->info('Ignored payout transition after reversal', ['payout_id' => $current->id, 'gateway_status' => $status]);

                return $current;
            }
            // A settled payout can only move to `reversed`.
            if ($previousStatus === 'completed' && ! in_array($status, ['SUCCEEDED', 'REVERSED'], true)) {
                Log::channel('payouts')->info('Ignored payout transition after completion', ['payout_id' => $current->id, 'gateway_status' => $status]);

                return $current;
            }
            if ($previousStatus === 'completed' && $status === 'SUCCEEDED') {
                return $current;
            }
            if ($previousStatus === 'failed' && ! in_array($status, ['REVERSED'], true)) {
                return $current;
            }
            // An unrecognised status must be visible: it changes nothing and
            // keeps the reservation, which is the wrong outcome if Xendit has
            // added a terminal status we do not know yet.
            if (! in_array($status, self::KNOWN_STATUSES, true)) {
                Log::channel('payouts')->warning('unknown_payout_status', [
                    'payout_id' => $current->id,
                    'gateway_status' => $status,
                    'gateway_failure_code' => $data['failure_code'] ?? null,
                ]);
            }

            $current->forceFill([
                'gateway_payout_id' => ($data['payout_id'] ?? null) ?: $current->gateway_payout_id,
                'gateway_status' => $status,
                'gateway_failure_code' => $data['failure_code'] ?? $current->gateway_failure_code,
                'gateway_processed_at' => now(),
            ]);
            $current->status = match ($status) {
                // `reversed` is written last, after release() has moved the
                // reservation back; release() refuses terminal statuses.
                'REVERSED' => 'processing',
                self::STATUS_PENDING_COMPLIANCE => 'on_hold',
                'SUCCEEDED' => 'processing',
                default => $previousStatus,
            };
            $current->save();

            if ($status === 'SUCCEEDED') {
                $this->payouts()->complete($current);
            } elseif (in_array($status, [...self::TERMINAL_FAILURE_STATUSES, 'REVERSED'], true)) {
                if ($status === 'REVERSED' && $previousStatus === 'completed') {
                    $this->payouts()->revertCompletedAllocation($current);
                }
                $this->payouts()->release($current, 'Penyedia pembayaran: '.($current->gateway_failure_code ?: $status));
                if ($status === 'REVERSED') {
                    // release() stores the local failure state; this final change
                    // is what makes PayoutObserver post the reversing journal.
                    $current->forceFill(['status' => 'reversed', 'gateway_status' => 'REVERSED'])->save();
                    TeacherPayoutRequest::query()->where('payout_id', $current->id)->update(['status' => 'reversed']);
                }
            } elseif ($status === self::STATUS_PENDING_COMPLIANCE) {
                TeacherPayoutRequest::query()->where('payout_id', $current->id)->update(['status' => 'on_hold']);
            }

            return $current->fresh();
        }, 3);

        $this->notifyPayoutStatus($result, $status);

        return $result;
    }

    private function notifyPayoutStatus(Payout $payout, string $status): void
    {
        $amount = 'Rp'.number_format((float) $payout->amount, 0, ',', '.');
        match (true) {
            $status === 'SUCCEEDED' => Notification::firstOrCreate(['unique_key' => "payout-completed:{$payout->id}"], [
                'user_id' => $payout->user_id,
                'title' => 'Pendapatan berhasil dikirim',
                'message' => "Pencairan sebesar {$amount} berhasil dikirim ke rekening terdaftar.",
                'type' => 'success', 'target_url' => '/guru/dompet',
            ]),
            $status === 'REVERSED' => Notification::firstOrCreate(['unique_key' => "payout-reversed:{$payout->id}"], [
                'user_id' => $payout->user_id,
                'title' => 'Pencairan dikembalikan bank',
                'message' => "Dana {$amount} dikembalikan oleh bank. Perbarui rekening lalu ajukan pencairan kembali.",
                'type' => 'warning', 'target_url' => '/guru/dompet#rekening',
            ]),
            $status === self::STATUS_PENDING_COMPLIANCE => $this->notifyComplianceHold($payout, $amount),
            in_array($status, self::TERMINAL_FAILURE_STATUSES, true) => Notification::firstOrCreate(['unique_key' => "payout-failed:{$payout->id}:{$status}"], [
                'user_id' => $payout->user_id,
                'title' => 'Pencairan belum berhasil',
                'message' => 'Dana belum terkirim dan otomatis kembali menjadi saldo tersedia. Periksa kembali rekening tujuan.',
                'type' => 'warning', 'target_url' => '/guru/dompet#rekening',
            ]),
            default => null,
        };
    }

    private function notifyComplianceHold(Payout $payout, string $amount): void
    {
        Notification::firstOrCreate(['unique_key' => "payout-on-hold:{$payout->id}"], [
            'user_id' => $payout->user_id,
            'title' => 'Pencairan menunggu pemeriksaan',
            'message' => "Pencairan {$amount} sedang diperiksa oleh penyedia pembayaran. Saldo tetap aman.",
            'type' => 'info', 'target_url' => '/guru/dompet',
        ]);
        User::query()
            ->where('role', 'admin')
            ->where('status', 'active')
            ->pluck('id')
            ->each(fn ($adminId) => Notification::firstOrCreate(
                ['unique_key' => "payout-compliance:{$payout->id}:{$adminId}"],
                [
                    'user_id' => $adminId,
                    'title' => 'Pencairan menunggu dokumen Xendit',
                    'message' => "Pencairan tutor #{$payout->user_id} sebesar {$amount} menunggu kelengkapan dokumen di Xendit.",
                    'type' => 'warning',
                    'target_url' => '/admin/finance?tab=payouts',
                ]
            ));
    }

    private function payload(Payout $payout): array
    {
        return [
            'provider' => 'xendit',
            'payout_id' => $payout->gateway_payout_id,
            'status' => $payout->gateway_status,
            'payout_status' => $payout->status,
            'failure_code' => $payout->gateway_failure_code,
        ];
    }

    /**
     * Gateway idempotency keys must be at least 10 characters. Padding the id
     * keeps the length constant regardless of how small the sequence is.
     */
    public function payoutReference(Payout $payout): string
    {
        return 'BKU-PAY-'.str_pad((string) $payout->id, 8, '0', STR_PAD_LEFT);
    }

    public function refundReference(Refund $refund): string
    {
        return 'BKU-RFD-'.str_pad((string) $refund->id, 8, '0', STR_PAD_LEFT);
    }

    private function client(?callable $shouldRetry = null): PendingRequest
    {
        if (! $this->configured()) {
            throw new RuntimeException('Layanan pembayaran otomatis belum dikonfigurasi lengkap.');
        }

        return Http::acceptJson()->asJson()->withBasicAuth((string) config('xendit.secret_key'), '')
            ->connectTimeout(8)->timeout(25)->retry(2, 300, $shouldRetry ?? static function (RequestException $exception) {
                // Only transient failures are retried. A 4xx is a definitive
                // answer and must be surfaced (payout fallback, refund failure).
                $status = $exception->response?->status();
                if ($status !== null && $status >= 400 && $status < 500) {
                    return false;
                }

                return $exception instanceof ConnectionException;
            }, throw: false);
    }

    private function normalisePhone(string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?: '';
        if (str_starts_with($digits, '0')) {
            $digits = '62'.substr($digits, 1);
        }

        return str_starts_with($digits, '62') && strlen($digits) >= 10 ? '+'.$digits : null;
    }

    private function refundPayload(Refund $refund): array
    {
        return ['provider' => 'xendit', 'refund_id' => $refund->gateway_refund_id, 'status' => $refund->gateway_status];
    }

    private function payoutPayload(Payout $payout): array
    {
        return ['provider' => 'xendit', 'payout_id' => $payout->gateway_payout_id, 'status' => $payout->gateway_status];
    }
}
