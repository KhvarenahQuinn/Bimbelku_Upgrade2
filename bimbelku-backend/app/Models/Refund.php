<?php

namespace App\Models;

use App\Models\Concerns\HasAutomaticPublicCode;
use Illuminate\Database\Eloquent\Model;

class Refund extends Model
{
    use HasAutomaticPublicCode;

    /**
     * Kolom penyelesaian dijaga dari mass assignment: identitas gateway,
     * status terminal, waktu proses, dan bukti transfer hanya boleh ditulis
     * service lewat forceFill() dengan kunci eksplisit. Kolom identitas
     * (user_id, order_id) dan nominal sengaja tidak dijaga karena ketiganya
     * harus ditetapkan saat pembuatan refund; nilainya divalidasi service,
     * bukan berasal langsung dari input request.
     */
    protected $guarded = ['id', 'status', 'gateway_refund_id', 'gateway_status', 'processed_at', 'proof'];

    protected $hidden = ['proof'];

    protected $appends = ['proof_url'];

    protected $casts = [
        'amount' => 'decimal:2',
        'wallet_refund_amount' => 'decimal:2',
        'external_refund_amount' => 'decimal:2',
        'processed_at' => 'datetime',
        'destination_selected_at' => 'datetime',
        'destination_selection_version' => 'integer',
        'gateway_submitted_at' => 'datetime',
        'gateway_processed_at' => 'datetime',
        'last_reconciled_at' => 'datetime',
        'decision_actor_id' => 'integer',
    ];

    /**
     * Refunds caused by an objective condition never wait for admin approval.
     * Keep this rule in one place so the observer, settlement service, and
     * scheduler cannot drift apart.
     */
    public function isAutomatic(): bool
    {
        if (in_array($this->source_type, ['teacher_replacement', 'late_gateway_payment', 'no_teacher', 'tutor_exit'], true)) {
            return true;
        }

        if ($this->order?->learning_package_id && $this->destination_method === 'bimbelku_balance') {
            return true;
        }

        // Kelas Bersama yang dibatalkan karena kuota minimum tidak terpenuhi
        // wajib kembali ke murid tanpa menunggu admin. Dicek lewat relasi order
        // (bukan hanya teks alasan) agar perubahan copy tidak memutus jalur ini.
        if ($this->order?->cheap_class_enrollment_id && $this->isUnderQuotaCancellation()) {
            return true;
        }

        return in_array(mb_strtolower(trim((string) $this->reason)), [
            'tutor tidak ditemukan',
            'paket dibatalkan murid saat pencarian tutor',
            'jumlah peserta terverifikasi belum mencapai kuota minimum.',
        ], true);
    }

    /**
     * A Kelas Bersama refund created when registration closed below the
     * minimum participant count. The tutor was locked before students enrolled
     * and never earned anything, so this refund is an obligation owed in full
     * to the student and must not be classified as a tutor-share deduction.
     */
    public function isUnderQuotaCancellation(): bool
    {
        $reason = mb_strtolower(trim((string) $this->reason));

        return str_contains($reason, 'kuota minimum')
            || str_contains($reason, 'minimum participants')
            || str_contains($reason, 'peserta terverifikasi');
    }

    /** @var list<string> */
    public const UNSUPPORTED_AUTO_REFUND_FAILURE_CODES = [
        'CHANNEL_AUTO_REFUND_UNSUPPORTED',
        'PARTIAL_AUTO_REFUND_UNSUPPORTED',
    ];

    public function gatewayFailed(): bool
    {
        return in_array(strtoupper((string) $this->gateway_status), ['FAILED', 'REJECTED', 'CANCELLED', 'EXPIRED'], true);
    }

    public function hasUnsupportedAutoRefundFailure(): bool
    {
        return in_array(
            strtoupper(trim((string) $this->gateway_failure_code)),
            self::UNSUPPORTED_AUTO_REFUND_FAILURE_CODES,
            true
        );
    }

    /**
     * Whether this refund has already been dispatched to (or is actively
     * awaiting settlement from) the external payment gateway. While in-flight,
     * switching to Saldo BimbelKu must stay blocked to prevent double refunds.
     */
    public function isGatewayInFlight(): bool
    {
        if ($this->status === 'paid' || $this->status === 'failed' || $this->gatewayFailed()) {
            return false;
        }
        if ($this->destination_method !== 'xendit_original') {
            return false;
        }

        $gatewayStatus = strtoupper(trim((string) $this->gateway_status));
        if ($gatewayStatus === 'SUCCEEDED') {
            return false;
        }

        return filled($this->gateway_refund_id)
            || filled($this->gateway_submitted_at)
            || in_array($gatewayStatus, ['SUBMITTING', 'REQUESTED', 'PENDING', 'PROCESSING', 'ACCEPTED', 'REQUIRES_ACTION'], true);
    }

    /**
     * Only refunds that never left the admin queue (rejected/cancelled) release
     * their reserved value. Everything else still consumes the cap.
     */
    public function reservesFunds(): bool
    {
        return ! in_array((string) $this->status, ['cancelled', 'rejected'], true);
    }

    protected function automaticPublicCodeColumn(): string
    {
        return 'refund_code';
    }

    protected function buildAutomaticPublicCode(): string
    {
        $isCheapClass = (bool) $this->order()->whereNotNull('cheap_class_enrollment_id')->exists();

        return ($isCheapClass ? 'RFD-KM-' : 'RFD-').$this->paddedPublicId();
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function booking()
    {
        return $this->belongsTo(Booking::class);
    }

    public function processor()
    {
        return $this->belongsTo(User::class, 'processed_by');
    }

    public function walletTransaction()
    {
        return $this->hasOne(CustomerWalletTransaction::class, 'refund_id');
    }

    /**
     * Preserve the original payment tender on refund. Store credit is
     * non-withdrawable, so the portion originally paid from Saldo BimbelKu
     * must always return to Saldo BimbelKu.
     *
     * @return array{total_amount:float,wallet_funded_amount:float,external_funded_amount:float}
     */
    public function tenderBreakdown(): array
    {
        if ($this->wallet_refund_amount !== null && $this->external_refund_amount !== null) {
            return [
                'total_amount' => round((float) $this->amount, 2),
                'wallet_funded_amount' => round((float) $this->wallet_refund_amount, 2),
                'external_funded_amount' => round((float) $this->external_refund_amount, 2),
            ];
        }
        $order = $this->relationLoaded('order') ? $this->getRelation('order') : $this->order()->first();
        $total = round(max(0, (float) $this->amount), 2);
        $orderAmount = round(max(0, (float) ($order?->amount ?? $total)), 2);
        $walletApplied = min(
            $orderAmount,
            round(max(0, (float) ($order?->wallet_applied_amount ?? 0)), 2)
        );

        // Production refunds are currently full-order refunds. The ratio also
        // keeps a future partial refund proportional instead of cashing out
        // store credit by accident.
        $walletFunded = $orderAmount > 0
            ? round($total * ($walletApplied / $orderAmount), 2)
            : 0.0;
        $walletFunded = min($total, $walletApplied, max(0, $walletFunded));
        $externalFunded = round(max(0, $total - $walletFunded), 2);

        return [
            'total_amount' => $total,
            'wallet_funded_amount' => $walletFunded,
            'external_funded_amount' => $externalFunded,
        ];
    }

    /**
     * Derive settled wallet vs. external refund amounts from destination_method
     * (cross-checked against walletTransaction) without altering tenderBreakdown().
     *
     * @return array{total_amount:float,wallet_settled_amount:float,external_settled_amount:float}
     */
    public function destinationBreakdown(): array
    {
        $tender = $this->tenderBreakdown();
        $total = $tender['total_amount'];
        $walletTxn = $this->relationLoaded('walletTransaction')
            ? $this->getRelation('walletTransaction')
            : $this->walletTransaction()->first();
        $walletTxnAmount = $walletTxn ? round(max(0, (float) $walletTxn->amount), 2) : null;

        $method = (string) $this->destination_method;
        if ($method === 'bimbelku_balance') {
            $walletSettled = $walletTxnAmount !== null
                ? min($total, $walletTxnAmount)
                : $total;
        } elseif (in_array($method, ['xendit_original', 'bank_transfer'], true)) {
            $walletSettled = $walletTxnAmount !== null
                ? min($total, $walletTxnAmount)
                : min($total, $tender['wallet_funded_amount']);
        } else {
            $walletSettled = $walletTxnAmount !== null
                ? min($total, $walletTxnAmount)
                : $tender['wallet_funded_amount'];
        }
        $externalSettled = round(max(0, $total - $walletSettled), 2);

        return [
            'total_amount' => $total,
            'wallet_settled_amount' => $walletSettled,
            'external_settled_amount' => $externalSettled,
        ];
    }

    public function getProofUrlAttribute(): ?string
    {
        return $this->proof ? "refunds/{$this->id}/proof" : null;
    }
}
