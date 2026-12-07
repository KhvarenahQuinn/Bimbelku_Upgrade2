<?php

namespace App\Services;

use App\Models\CheapClass;
use App\Models\Notification;
use App\Models\Order;
use App\Models\PackageRenewal;
use App\Models\Refund;
use App\Support\XenditPaymentChannel;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class GatewayPaymentSettlementService
{
    public function __construct(
        private readonly XenditPaymentService $xendit,
        private readonly PackageCheckoutService $packages,
        private readonly CheapClassService $cheapClasses,
        private readonly RefundSettlementService $refunds,
        private readonly CustomerWalletService $wallets,
        private readonly ScheduleReleaseService $scheduleRelease,
    ) {}

    public function settle(Order $order, array $data): void
    {
        $xendit = $this->xendit;
        $packages = $this->packages;
        $cheapClasses = $this->cheapClasses;
        Cache::lock('gateway-order-settlement:'.$order->id, 180)->block(15, function () use ($order, $data, $xendit, $packages, $cheapClasses) {
            $current = $order->fresh();
            $sessionId = Arr::get($data, 'payment_session_id') ?? Arr::get($data, 'session_id') ?? Arr::get($data, 'payment_session.id');
            $reference = Arr::get($data, 'reference_id') ?? Arr::get($data, 'payment_session.reference_id');
            if ((filled($sessionId) && filled($current->gateway_session_id) && $sessionId !== $current->gateway_session_id)
                || (filled($reference) && $reference !== $current->gateway_reference_id)) {
                throw new RuntimeException('Identitas pembayaran tidak cocok dengan checkout tagihan.');
            }
            if (in_array($current->status, ['paid', 'refund_pending', 'partially_refunded', 'refunded'], true)) {
                // A duplicate webhook or a later return-page sync is the only
                // chance to label an order that was settled before the channel
                // column existed. Resolve once, then it is cached on the row.
                $this->backfillChannelCode($current, $data);
                if ($current->status === 'refund_pending' && $current->payment_reconciliation_status === 'late_payment_refund') {
                    $current->forceFill([
                        'gateway_payment_id' => Arr::get($data, 'payment_id') ?? Arr::get($data, 'payment.id') ?? $current->gateway_payment_id,
                        'gateway_payment_request_id' => Arr::get($data, 'payment_request_id') ?? Arr::get($data, 'payment_request.id') ?? $current->gateway_payment_request_id,
                        'xendit_payment_request_id' => Arr::get($data, 'payment_request_id') ?? Arr::get($data, 'payment_request.id') ?? $current->xendit_payment_request_id,
                    ])->save();
                    if ($current->refund) {
                        $this->refunds->startAutomatic($current->refund);
                    }
                }

                return;
            }

            $paidAmount = $this->paidAmount($data);
            if ($current->status !== 'submitted') {
                $expectedAmount = $current->gateway_expected_amount ?? $xendit->externalDue($current);
                // Expiry releases wallet holds. For legacy sessions without a
                // stored quote, the authenticated receipt can be smaller than
                // the invoice; refund only the money that actually arrived.
                $late = $this->mustRefund($current);
                if ($late && $current->gateway_expected_amount === null) {
                    $expectedAmount = $paidAmount <= (float) $current->amount ? $paidAmount : (float) $current->amount;
                }
                if ($paidAmount <= 0 || abs($paidAmount - $expectedAmount) > 0.009) {
                    throw new RuntimeException('Nominal pembayaran tidak sama dengan tagihan.');
                }

                // Resolved before the transaction so a slow Xendit read never
                // holds a row lock on a payment that already moved money. The
                // session GET is the first place a brand-new Payment Session
                // order exposes `py-...`/`pr-...`, so those candidates are
                // handed to the resolver directly instead of relying on a
                // later backfill.
                $meta = $this->channelMetadata($current, $data);

                DB::transaction(function () use ($current, $data, $paidAmount, $meta) {
                    $locked = Order::query()->lockForUpdate()->findOrFail($current->id);
                    if (in_array($locked->status, ['paid', 'refund_pending', 'partially_refunded', 'refunded'], true)) {
                        return;
                    }
                    if ($locked->status === 'submitted' && $locked->gateway_status === 'COMPLETED') {
                        return;
                    }

                    if ($this->mustRefund($locked)) {
                        $this->recordLateReceipt($locked, $data, $paidAmount, $meta);

                        return;
                    }
                    abort_unless(in_array($locked->status, ['pending', 'rejected', 'partially_paid'], true), 409, 'Tagihan tidak lagi dapat diselesaikan.');
                    $resolvedChannel = XenditPaymentChannel::isSpecific($meta['channel_code'])
                        ? $meta['channel_code']
                        : (XenditPaymentChannel::isSpecific($locked->gateway_channel_code)
                            ? $locked->gateway_channel_code
                            : ($locked->gateway_channel_code ?: $meta['channel_code']));
                    $resolvedProvider = ((float) $locked->wallet_reserved_amount > 0.009
                        || (float) $locked->wallet_applied_amount > 0.009
                        || $locked->payment_provider === 'wallet_plus_xendit')
                        ? 'wallet_plus_xendit'
                        : 'xendit';
                    $locked->forceFill([
                        'payment_provider' => $resolvedProvider,
                        'gateway_payment_id' => Arr::get($data, 'payment_id') ?? Arr::get($data, 'payment.id') ?? Arr::get($data, 'data.payment_id') ?? $locked->gateway_payment_id,
                        'gateway_payment_request_id' => Arr::get($data, 'payment_request_id') ?? Arr::get($data, 'payment_request.id') ?? Arr::get($data, 'data.payment_request_id') ?? $meta['payment_request_id'] ?? $locked->gateway_payment_request_id,
                        'xendit_payment_request_id' => Arr::get($data, 'payment_request_id') ?? Arr::get($data, 'payment_request.id') ?? Arr::get($data, 'data.payment_request_id') ?? $meta['payment_request_id'] ?? $locked->xendit_payment_request_id,
                        'gateway_status' => 'COMPLETED',
                        'gateway_channel_code' => $resolvedChannel,
                        'gateway_session_id' => Arr::get($data, 'payment_session_id') ?? Arr::get($data, 'session_id') ?? Arr::get($data, 'payment_session.id') ?? $locked->gateway_session_id,
                        'gateway_creation_uncertain' => false,
                        'gateway_paid_at' => now(),
                        'status' => 'submitted',
                        'external_received_amount' => round((float) $locked->external_received_amount + ($paidAmount > 0 ? $paidAmount : max(0, (float) $locked->amount - (float) $locked->wallet_reserved_amount)), 2),
                        'payment_outstanding_amount' => 0,
                        'payment_surplus_amount' => 0,
                        'payment_reconciliation_status' => 'exact',
                        'payment_submitted_at' => now(),
                        'payment_rejection_reason' => null,
                    ])->save();
                }, 3);
            }

            $fresh = $order->fresh();
            if ($fresh->payment_reconciliation_status === 'late_payment_refund' && $fresh->refund) {
                $this->refunds->startAutomatic($fresh->refund);

                return;
            }
            if ($fresh->status !== 'submitted') {
                return;
            }
            if ($fresh->learning_package_id) {
                $packages->activatePaidPackage($fresh, null);
            } elseif ($fresh->cheap_class_enrollment_id) {
                $result = $cheapClasses->verifyPayment($fresh, 'paid', '', null);
                if (! empty($result['class_id'])) {
                    $class = CheapClass::find($result['class_id']);
                    if ($class) {
                        $cheapClasses->finalizeIfReady($class);
                    }
                }
            }
        });
    }

    private function mustRefund(Order $order): bool
    {
        if (in_array($order->status, ['expired', 'cancelled'], true)) {
            return true;
        }
        $deadline = $order->learningPackage?->payment_due_at ?? $order->cheapClassEnrollment?->seat_expires_at;
        if ($deadline && ! $deadline->isFuture()) {
            return true;
        }
        if ($order->learningPackage && in_array($order->learningPackage->status, ['cancelled', 'payment_expired'], true)) {
            return true;
        }

        return $order->cheapClassEnrollment
            && (in_array($order->cheapClassEnrollment->status, ['cancelled', 'payment_expired', 'cancellation_pending'], true)
                || $order->cheapClassEnrollment->cheapClass?->status === 'cancelled');
    }

    private function recordLateReceipt(Order $order, array $data, float $amount, ?array $meta = null): void
    {
        $meta ??= $this->channelMetadata($order, $data);
        // A released wallet reservation is NOT part of the external refund.
        $this->wallets->releaseReserved($order, null, 'late_gateway_payment');
        $order->refresh();
        $resolvedProvider = (float) $order->wallet_applied_amount > 0.009 ? 'wallet_plus_xendit' : 'xendit';
        $resolvedChannel = XenditPaymentChannel::isSpecific($meta['channel_code'])
            ? $meta['channel_code']
            : (XenditPaymentChannel::isSpecific($order->gateway_channel_code)
                ? $order->gateway_channel_code
                : ($order->gateway_channel_code ?: $meta['channel_code']));
        $order->forceFill([
            'payment_provider' => $resolvedProvider,
            'gateway_payment_id' => Arr::get($data, 'payment_id') ?? Arr::get($data, 'payment.id') ?? Arr::get($data, 'data.payment_id') ?? $order->gateway_payment_id,
            'gateway_payment_request_id' => Arr::get($data, 'payment_request_id') ?? Arr::get($data, 'payment_request.id') ?? Arr::get($data, 'data.payment_request_id') ?? $meta['payment_request_id'] ?? $order->gateway_payment_request_id,
            'xendit_payment_request_id' => Arr::get($data, 'payment_request_id') ?? Arr::get($data, 'payment_request.id') ?? Arr::get($data, 'data.payment_request_id') ?? $meta['payment_request_id'] ?? $order->xendit_payment_request_id,
            'gateway_status' => 'COMPLETED',
            'gateway_channel_code' => $resolvedChannel,
            'gateway_session_id' => Arr::get($data, 'payment_session_id') ?? Arr::get($data, 'session_id') ?? Arr::get($data, 'payment_session.id') ?? $order->gateway_session_id,
            'gateway_creation_uncertain' => false,
            'gateway_expected_amount' => $amount,
            'gateway_paid_at' => now(),
            'external_received_amount' => round((float) $order->external_received_amount + $amount, 2),
            'payment_outstanding_amount' => 0,
            'payment_reconciliation_status' => 'late_payment_refund',
            'verified_at' => now(),
            'status' => 'refund_pending',
        ])->save();
        if ($package = $order->learningPackage) {
            $package->update(['status' => 'refund_pending', 'payment_due_at' => null]);
            $package->subjects()->with('bookingRequest')->get()->each(function ($subject) {
                $subject->update(['status' => 'refund_pending']);
                $subject->sessions()->update(['status' => 'cancelled']);
                $subject->bookingRequest?->update(['status' => 'cancelled']);
                $subject->bookingRequest?->offers()->whereIn('status', ['pending', 'accepted'])
                    ->update(['status' => 'cancelled', 'responded_at' => now()]);
            });
            $this->scheduleRelease->releasePackage($package, 'cancelled', 'cancelled');
            $package->promotionClaims()->where('status', 'reserved')->update([
                'status' => 'available', 'released_at' => now(), 'learning_package_id' => null,
            ]);
            PackageRenewal::query()->where('new_package_id', $package->id)
                ->whereIn('status', ['requested', 'tutor_accepted'])->update(['status' => 'cancelled']);
        }
        $order->cheapClassEnrollment?->update(['status' => 'refund_pending']);
        Refund::firstOrCreate(['order_id' => $order->id], [
            'user_id' => $order->user_id,
            'amount' => $amount,
            'wallet_refund_amount' => 0,
            'external_refund_amount' => $amount,
            'reason' => 'Pembayaran diterima setelah tagihan berakhir atau dibatalkan',
            'source_type' => 'late_gateway_payment',
            'status' => 'pending',
            'destination_method' => 'xendit_original',
            'destination_selected_at' => now(),
        ]);
        Notification::firstOrCreate(['unique_key' => "late-payment-refund:{$order->id}"], [
            'user_id' => $order->user_id,
            'title' => 'Pembayaran diterima, pengembalian dana diproses',
            'message' => 'Dana masuk setelah tagihan berakhir atau dibatalkan. Pesanan tidak diaktifkan kembali; pengembalian ke metode pembayaran asal diproses otomatis. Pantau status di Riwayat Pembayaran.',
            'type' => 'warning',
            'target_url' => '/student/history',
        ]);
    }

    private function paidAmount(array $data): float
    {
        return (float) (Arr::get($data, 'amount') ?? Arr::get($data, 'payment_details.amount') ?? Arr::get($data, 'payment.amount') ?? 0);
    }

    /**
     * Channel metadata that actually paid this order.
     *
     * A webhook payload answers immediately. A return-page or polling sync only
     * has a Session GET, which never carries the channel, so the v3 payment
     * request and then the v3 payment object are asked once. Every path is
     * non-fatal: a missing label must not abort a settlement that moved money.
     *
     * @return array{channel_code:?string, payment_request_id:?string}
     */
    private function channelMetadata(Order $order, array $data = [], ?string $paymentId = null, ?string $paymentRequestId = null): array
    {
        $fromPayload = XenditPaymentChannel::codeFromPayload($data);
        if ($fromPayload !== null) {
            return ['channel_code' => $fromPayload, 'payment_request_id' => null];
        }

        try {
            $identifiers = $this->sessionIdentifiers($data);

            return $this->xendit->resolveChannelMetadata(
                $order,
                $paymentId ?? $identifiers['payment_id'],
                $paymentRequestId ?? $identifiers['payment_request_id'],
            );
        } catch (\Throwable $exception) {
            report($exception);

            return ['channel_code' => null, 'payment_request_id' => null];
        }
    }

    /**
     * Payment ids a Session GET or a webhook payload already carries. A fresh
     * Payment Session order has neither of them on the row yet, so these are
     * the only candidates available before the paid transition is persisted.
     *
     * @return array{payment_id:?string, payment_request_id:?string}
     */
    private function sessionIdentifiers(array $data): array
    {
        $first = fn (array $paths) => collect($paths)
            ->map(fn (string $path) => Arr::get($data, $path))
            ->first(fn ($value) => is_string($value) && trim($value) !== '');

        $paymentId = $first(['payment_id', 'payment.id', 'latest_payment_id', 'data.payment_id', 'data.payment.id']);
        $requestId = $first(['payment_request_id', 'latest_payment_request_id', 'payment_request.id', 'payment.payment_request_id', 'data.payment_request_id', 'data.latest_payment_request_id']);

        return [
            'payment_id' => is_string($paymentId) ? trim($paymentId) : null,
            'payment_request_id' => is_string($requestId) ? trim($requestId) : null,
        ];
    }

    /**
     * Label an order that was settled before its channel was known. Called by the
     * return-page sync for orders that are already paid, so an old receipt heals
     * on the next visit instead of staying generic forever.
     */
    public function backfillChannelCode(Order $order, array $data = []): bool
    {
        $hasSpecificChannel = XenditPaymentChannel::isSpecific($order->gateway_channel_code);
        if ($hasSpecificChannel && filled($order->xendit_payment_request_id)) {
            return false;
        }

        $meta = $this->channelMetadata($order, $data);

        return DB::transaction(function () use ($order, $meta) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $lockedHasSpecific = XenditPaymentChannel::isSpecific($locked->gateway_channel_code);
            $updates = [];
            if (! $lockedHasSpecific && XenditPaymentChannel::isSpecific($meta['channel_code'])) {
                $updates['gateway_channel_code'] = $meta['channel_code'];
            }
            // A Payment Session checkout can settle without storing the payment
            // request id; the payment object returns it, so keep it once known.
            if (blank($locked->xendit_payment_request_id) && filled($meta['payment_request_id'])) {
                $updates['xendit_payment_request_id'] = $meta['payment_request_id'];
                if (blank($locked->gateway_payment_request_id)) {
                    $updates['gateway_payment_request_id'] = $meta['payment_request_id'];
                }
            }

            if ($updates === []) {
                return false;
            }

            $locked->forceFill($updates)->save();

            return true;
        }, 3);
    }
}
