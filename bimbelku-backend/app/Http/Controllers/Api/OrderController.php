<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\LearningPackage;
use App\Models\Notification;
use App\Models\Order;
use App\Models\PackageRenewal;
use App\Models\PackageSession;
use App\Models\PaymentGatewayEvent;
use App\Models\PaymentSetting;
use App\Models\Refund;
use App\Models\User;
use App\Services\CheapClassService;
use App\Services\CustomerWalletService;
use App\Services\GatewayPaymentSettlementService;
use App\Services\PackageCheckoutService;
use App\Services\PaymentPinService;
use App\Services\PaymentReconciliationService;
use App\Services\RefundSettlementService;
use App\Services\ScheduleReleaseService;
use App\Services\UploadSecurityService;
use App\Services\XenditPaymentService;
use App\Support\RefundStatusPresenter;
use App\Support\XenditPaymentChannel;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class OrderController extends Controller
{
    private const RECEIPT_ELIGIBLE_STATUSES = ['paid', 'refund_pending', 'partially_refunded', 'refunded'];

    private const REFUND_RECEIPT_ELIGIBLE_STATUSES = ['refunded', 'partially_refunded'];
    public function pay(
        Request $request,
        int $id,
        CheapClassService $cheapClassService,
        PackageCheckoutService $packageCheckoutService,
        CustomerWalletService $wallets,
        PaymentReconciliationService $reconciliation,
        UploadSecurityService $uploads,
        PaymentPinService $paymentPins
    ) {
        $walletInput = $request->validate([
            'use_wallet' => ['sometimes', 'boolean'],
            'wallet_expected_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_pin' => ['nullable', 'digits:6'],
        ]);

        $order = Order::query()
            ->where('user_id', $request->user()->id)
            ->with(['booking', 'participant.bookingRequest', 'learningPackage.subjects.sessions.booking', 'cheapClassEnrollment.cheapClass'])
            ->findOrFail($id);

        if (! in_array($order->status, ['pending', 'rejected', 'partially_paid'], true)) {
            return $this->paymentError('Tagihan ini sudah tidak dapat dibayar. Periksa status tagihan sebelum mencoba lagi.', 422, 'invoice_not_payable');
        }

        $isTopUp = $order->status === 'partially_paid';
        $useWallet = $isTopUp
            ? (float) $order->wallet_reserved_amount > 0
            : (bool) ($walletInput['use_wallet'] ?? false);
        $clientWalletExpected = $useWallet && array_key_exists('wallet_expected_amount', $walletInput)
            ? round((float) $walletInput['wallet_expected_amount'], 2)
            : null;
        // A top-up reuses the wallet hold authorized on the first payment.
        // Asking for the PIN again would block the top-up because the client
        // intentionally only submits proof for the remaining bank transfer.
        if ($useWallet && ! $isTopUp) {
            $paymentPin = (string) ($walletInput['payment_pin'] ?? '');
            if (! filled($request->user()->payment_pin_hash)) {
                return $this->paymentError('Buat PIN pembayaran terlebih dahulu untuk menggunakan Saldo BimbelKu.', 409, 'payment_pin_setup_required');
            }
            $pinCheck = $paymentPins->verify($request->user(), $paymentPin);
            if (! $pinCheck['ok']) {
                return $this->paymentError($pinCheck['message'], $pinCheck['status'], $pinCheck['code']);
            }
        }

        $walletQuote = $wallets->quoteForOrder($order, (int) $request->user()->id);
        if ($useWallet && ! $walletQuote['supported']) {
            return $this->paymentError(
                'Saldo BimbelKu hanya tersedia untuk Paket Belajar dan Kelas Kelompok. Tagihan arsip lama tetap memakai transfer.',
                422,
                'wallet_not_supported'
            );
        }
        $walletAmount = $isTopUp
            ? round((float) $order->wallet_reserved_amount, 2)
            : ($useWallet ? round((float) $walletQuote['usable_amount'], 2) : 0.0);
        $orderTotalDue = round(max(0, (float) $order->amount - (float) $order->external_received_amount), 2);
        if ($useWallet && ! $isTopUp && $walletAmount + 0.009 < $orderTotalDue) {
            return $this->paymentError(
                'Saldo BimbelKu belum mencukupi seluruh tagihan. Pembayaran saldo hanya tersedia bila saldo menutup penuh; gunakan metode pembayaran lain untuk tagihan ini.',
                422,
                'wallet_full_payment_required'
            );
        }
        if ($useWallet && ! $isTopUp && $clientWalletExpected !== null && abs($walletAmount - $clientWalletExpected) > 0.009) {
            return $this->paymentError(
                'Saldo yang tersedia berubah. Muat ulang pembayaran sebelum melanjutkan.',
                409,
                'wallet_balance_changed'
            );
        }
        $externalDue = round(max(
            0,
            (float) $order->amount - $walletAmount - (float) $order->external_received_amount
        ), 2);

        if ((bool) config('xendit.enabled') && $externalDue > 0) {
            return $this->paymentError(
                'Pembayaran manual sudah dinonaktifkan. Gunakan pembayaran otomatis.',
                410,
                'manual_payment_retired'
            );
        }

        if ($externalDue > 0) {
            $paymentSettings = PaymentSetting::query()->first();
            if (
                ! $paymentSettings
                || blank($paymentSettings->bank_name)
                || blank($paymentSettings->account_number)
                || blank($paymentSettings->account_name)
            ) {
                return $this->paymentError(
                    'Metode pembayaran belum siap. Admin perlu melengkapi rekening tujuan sebelum bukti dapat dikirim.',
                    503,
                    'payment_settings_unavailable'
                );
            }
        }

        $required = $externalDue > 0 ? 'required' : 'nullable';
        $validated = $request->validate([
            'file' => [$required, 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'sender_name' => [$required, 'string', 'max:150', 'regex:/\pL/u', 'not_regex:/\d/u'],
            'bank_name' => [$required, 'string', 'max:100', 'regex:/\pL/u'],
            'sender_account_number' => [$required, 'string', 'min:8', 'max:20', 'regex:/^[0-9]+$/'],
            'use_wallet' => ['sometimes', 'boolean'],
            'wallet_expected_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_pin' => ['nullable', 'digits:6'],
        ], [
            'sender_name.regex' => 'Nama pemilik rekening wajib mengandung huruf.',
            'sender_name.not_regex' => 'Nama pemilik rekening tidak boleh memuat angka.',
            'bank_name.regex' => 'Nama bank atau e-wallet wajib mengandung huruf.',
            'sender_account_number.min' => 'Nomor rekening atau e-wallet minimal 8 digit.',
            'sender_account_number.max' => 'Nomor rekening atau e-wallet maksimal 20 digit.',
            'sender_account_number.regex' => 'Nomor rekening atau e-wallet hanya boleh berisi angka.',
        ]);
        $validated['use_wallet'] = $useWallet;
        $validated['wallet_expected_amount'] = $useWallet ? ($clientWalletExpected ?? $walletAmount) : 0;
        $validated['external_due'] = $externalDue;

        if ($order->learning_package_id) {
            return $this->payPackage($request, $order, $validated, $packageCheckoutService, $wallets, $reconciliation, $uploads);
        }
        if ($order->cheap_class_enrollment_id) {
            return $this->payCheapClass($request, $order, $validated, $cheapClassService, $reconciliation, $uploads);
        }

        return $this->paymentError('Tagihan arsip pemesanan langsung sudah dipensiunkan.', 410, 'legacy_order_retired');
    }

    public function getActiveOrder(
        Request $request,
        CheapClassService $cheapClassService,
        PaymentReconciliationService $reconciliation
    ) {
        $cheapClassService->refreshLifecycle();
        $order = Order::query()
            ->where('user_id', $request->user()->id)
            ->whereIn('status', ['pending', 'rejected', 'partially_paid'])
            ->where(function ($query) {
                $query->whereNotNull('learning_package_id')
                    ->orWhereNotNull('cheap_class_enrollment_id');
            })
            ->with(['learningPackage.plan', 'cheapClassEnrollment.cheapClass'])
            ->latest()
            ->first();

        if (! $order) {
            return response()->json(null);
        }
        if ($order->learning_package_id) {
            if ($order->learningPackage?->payment_due_at?->isPast()) {
                $this->expirePackageOrder($order, $reconciliation);

                return response()->json(null);
            }
            if (! in_array($order->learningPackage?->status, ['awaiting_payment', 'payment_rejected', 'partially_paid'], true)) {
                return response()->json(null);
            }
        } elseif ($order->cheap_class_enrollment_id) {
            $enrollment = $order->cheapClassEnrollment;
            $class = $enrollment?->cheapClass;
            if (! $enrollment || ! $class || ! in_array($enrollment->status, ['seat_held', 'payment_rejected', 'partially_paid'], true) || ! $enrollment->seat_expires_at?->isFuture()) {
                return response()->json(null);
            }
        } else {
            return response()->json(null);
        }

        $details = is_array($order->class_details_snapshot)
            ? $order->class_details_snapshot
            : json_decode((string) $order->class_details_snapshot, true);
        $cheapEnrollment = $order->cheapClassEnrollment;
        $cheapClass = $cheapEnrollment?->cheapClass;
        $isCheapClass = $order->cheap_class_enrollment_id !== null;
        $canCancel = $isCheapClass
            && $cheapEnrollment
            && $cheapClass?->registration_deadline?->isFuture()
            && in_array($cheapEnrollment->status, ['seat_held', 'payment_rejected'], true)
            && in_array($order->status, ['pending', 'rejected'], true);
        $canResubmit = $isCheapClass
            && $cheapEnrollment?->status === 'payment_rejected'
            && $order->status === 'rejected'
            && $cheapEnrollment?->seat_expires_at?->isFuture()
            && $cheapClass?->registration_deadline?->isFuture()
            && in_array($cheapClass?->status, ['open', 'registration_closed', 'awaiting_verification'], true)
            && $cheapClass->enrollments()->where('status', 'confirmed')->count() < (int) $cheapClass->maximum_participants;

        return response()->json([
            'order_id' => $order->id,
            'order_number' => $order->order_id,
            'amount' => $order->amount,
            'status' => $order->status,
            'rejection_reason' => $order->payment_rejection_reason,
            'created_at' => $order->created_at?->toIso8601String(),
            'payment_due_at' => ($order->learningPackage?->payment_due_at ?? $order->cheapClassEnrollment?->seat_expires_at)?->toIso8601String(),
            'subject' => $details['subject'] ?? 'Kelas',
            'type' => ucfirst((string) ($details['method'] ?? 'online')).' · '.(
                $isCheapClass
                    ? 'Kelas Kelompok'
                    : ($order->learning_package_id ? 'Paket Belajar' : 'Privat 1-on-1')
            ),
            'tutor_name' => $details['teacher_name'] ?? 'Tutor',
            'scheduled_at' => $details['start_at'] ?? null,
            'subtotal_amount' => $order->subtotal_amount,
            'discount_amount' => $order->discount_amount,
            'package_name' => $details['package_name'] ?? null,
            'duration_hours' => (int) ($details['duration_hours'] ?? $order->learningPackage?->duration_hours ?? 1),
            'total_learning_hours' => (int) ($details['total_learning_hours'] ?? 0),
            'order_kind' => $isCheapClass ? 'cheap_class' : ($order->learning_package_id ? 'package' : 'booking'),
            'enrollment_status' => $cheapEnrollment?->status,
            'cheap_class_status' => $cheapClass?->status,
            'cheap_class_cancellation_reason' => $cheapClass?->cancellation_reason,
            'can_cancel' => (bool) $canCancel,
            'can_resubmit' => (bool) $canResubmit,
            'will_refund_if_accepted' => false,
            'external_received_amount' => (float) $order->external_received_amount,
            'payment_outstanding_amount' => (float) ($order->payment_outstanding_amount ?: max(0, (float) $order->amount - (float) $order->wallet_reserved_amount - (float) $order->external_received_amount)),
            'payment_reconciliation_status' => $order->payment_reconciliation_status,
            'top_up_due_at' => $order->top_up_due_at,
            'refund_channel_policy' => XenditPaymentChannel::checkoutPolicy(),
        ]);
    }

    public function cancelOrder(
        Request $request,
        int $id,
        CheapClassService $cheapClassService,
        XenditPaymentService $gateway,
        GatewayPaymentSettlementService $settlement
    ) {
        $order = Order::query()->where('user_id', $request->user()->id)
            ->with(['learningPackage', 'cheapClassEnrollment.cheapClass'])->findOrFail($id);
        try {
            $payment = Cache::lock('gateway-order-settlement:'.$order->id, 180)->block(15,
                function () use ($order, $request, $cheapClassService, $gateway) {
                    $current = $order->fresh(['learningPackage', 'cheapClassEnrollment.cheapClass']);
                    if ($current->status === 'cancelled') {
                        // Also close checkout links left behind by older code.
                        return $gateway->cancelSession($current);
                    }
                    abort_unless(in_array($current->status, ['pending', 'rejected'], true), 422,
                        'Tagihan tidak dapat dibatalkan setelah pembayaran diterima atau sedang diperiksa.');
                    abort_unless($current->learning_package_id || $current->cheap_class_enrollment_id, 410,
                        'Tagihan arsip pemesanan langsung sudah dipensiunkan.');
                    if ($enrollment = $current->cheapClassEnrollment) {
                        abort_unless(in_array($enrollment->status, ['seat_held', 'payment_rejected'], true)
                            && $enrollment->cheapClass?->registration_deadline?->isFuture(), 422,
                            'Keikutsertaan sudah tidak dapat dibatalkan.');
                    }
                    $paid = $gateway->cancelSession($current);
                    if ($paid !== null) {
                        return $paid;
                    }
                    if ($current->cheap_class_enrollment_id) {
                        $cheapClassService->cancelEnrollment($current->cheapClassEnrollment, $request->user());
                    } else {
                        $this->cancelPackageOrder($current);
                    }

                    return null;
                });
            if ($payment !== null) {
                // Settlement uses the same lock: run it after releasing the
                // cancellation lock so a payment race cannot deadlock.
                $settlement->settle($order, $payment);

                return response()->json(['message' => 'Pembayaran sudah diterima. Tagihan belum bayar tidak dapat dibatalkan; periksa status pesanan atau pengembalian dana di Riwayat Pembayaran.'], 422);
            }

            return response()->json(['message' => 'Pesanan dan checkout pembayaran berhasil dibatalkan.']);
        } catch (\RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 502);
        }
    }

    public function index(
        Request $request,
        CheapClassService $cheapClassService,
        PaymentReconciliationService $reconciliation,
        RefundSettlementService $refundSettlement
    ) {
        $cheapClassService->refreshLifecycle();

        // Let the student's transaction history settle a gateway refund that
        // already succeeded, even if the webhook or scheduler was missed.
        $refundSettlement->reconcileDue($request->user()->id, 5, 10);

        Order::query()
            ->where('user_id', $request->user()->id)
            ->whereIn('status', ['pending', 'rejected', 'partially_paid'])
            ->whereNotNull('learning_package_id')
            ->whereHas('learningPackage', fn ($packages) => $packages
                ->whereNotNull('payment_due_at')
                ->where('payment_due_at', '<=', now()))
            ->with('learningPackage')
            ->get()
            ->each(fn (Order $order) => $this->expirePackageOrder($order, $reconciliation));

        $orders = Order::query()
            ->where('user_id', $request->user()->id)
            ->where(function ($query) {
                $query->whereNotNull('learning_package_id')
                    ->orWhereNotNull('cheap_class_enrollment_id');
            })
            // Paket sumber demo adalah riwayat belajar buatan, bukan transaksi
            // yang dibayar murid. Simpan untuk alur renewal, tetapi jangan
            // tampilkan sebagai pembayaran kedua di riwayat murid.
            ->where(function ($query) {
                $query->whereNull('order_id')
                    ->orWhere('order_id', 'not like', 'DEMO-RENEW-OLD-%');
            })
            ->with([
                'refund.walletTransaction',
                'refunds' => fn ($query) => $query->where('status', 'paid')->with('walletTransaction')->orderBy('id'),
                'learningPackage.plan',
                'learningPackage.subjects.assignedTeacher:id,name',
                'cheapClassEnrollment.cheapClass.teacher:id,name',
                'booking.teacher:id,name',
            ])
            ->latest()
            ->paginate(20);

        // Resolve the paid channel once for the whole page so the detail modal
        // and the PDF show the same specific method without an N+1 lookup.
        $xenditChannelCodes = $this->resolveXenditChannelCodes($orders->getCollection());

        $orders->getCollection()->transform(function (Order $order) use ($xenditChannelCodes) {
            $details = is_array($order->class_details_snapshot)
                ? $order->class_details_snapshot
                : json_decode((string) $order->class_details_snapshot, true);
            $isCheapClass = $order->cheap_class_enrollment_id !== null;
            $orderKind = $isCheapClass ? 'cheap_class' : 'package';
            $cheapEnrollment = $order->cheapClassEnrollment;
            $cheapClass = $cheapEnrollment?->cheapClass;
            $channelCode = $xenditChannelCodes[$order->id] ?? null;
            $presentation = $this->buildReceiptPresentation($order, $channelCode);
            $isXendit = in_array((string) $order->payment_provider, ['xendit', 'wallet_plus_xendit'], true);
            $supportsAutoRefund = $isXendit && XenditPaymentChannel::supportsAutoRefund($channelCode);
            $supportsPartialAutoRefund = $isXendit && XenditPaymentChannel::supportsPartialAutoRefund($channelCode);
            $refundPolicyNote = $isXendit
                ? XenditPaymentChannel::refundPolicyNote($channelCode, (string) $order->payment_provider)
                : null;
            $refundPayload = null;
            if ($order->refund) {
                $breakdown = $order->refund->tenderBreakdown();
                $dest = $order->refund->destinationBreakdown();
                $refundPayload = array_merge(
                    $order->refund->toArray(),
                    RefundStatusPresenter::present($order->refund, $channelCode, true),
                    [
                        'wallet_funded_amount' => $breakdown['wallet_funded_amount'],
                        'external_funded_amount' => $breakdown['external_funded_amount'],
                        'wallet_settled_amount' => $dest['wallet_settled_amount'],
                        'external_settled_amount' => $dest['external_settled_amount'],
                    ]
                );
            }
            $refundReceiptEligible = in_array((string) $order->status, self::REFUND_RECEIPT_ELIGIBLE_STATUSES, true)
                && $order->refunds->contains(fn (Refund $refund) => (string) $refund->status === 'paid');
            $refundSummary = $refundReceiptEligible
                ? $this->buildRefundReceiptPresentation($order, $order->refunds, $channelCode)
                : null;

            return [
                'id' => $order->id,
                'order_id' => $order->order_id,
                'amount' => $order->amount,
                'status' => $order->status,
                'created_at' => $order->created_at?->toIso8601String(),
                'verified_at' => $order->verified_at?->toIso8601String(),
                'gateway_paid_at' => $order->gateway_paid_at?->toIso8601String(),
                'paid_at' => $presentation['paid_at'],
                'payment_proof_url' => $order->payment_proof_url,
                'subject' => $details['subject'] ?? '-',
                'tutor_name' => $presentation['tutor_name'],
                'type' => ucfirst((string) ($details['method'] ?? 'online')).' · '.(
                    $orderKind === 'cheap_class'
                        ? 'Kelas Kelompok'
                        : 'Paket Belajar'
                ),
                'learning_mode' => $presentation['learning_mode'],
                'schedule' => $details['start_at'] ?? null,
                'payment_due_at' => ($order->learningPackage?->payment_due_at ?? $order->cheapClassEnrollment?->seat_expires_at)?->toIso8601String(),
                'booking_id' => $order->booking_id,
                'learning_package_id' => $order->learning_package_id,
                'renewal_of_id' => $order->learningPackage?->renewal_of_id,
                'package_name' => $order->learningPackage?->plan?->name,
                'order_kind' => $orderKind,
                'duration_hours' => $presentation['duration_hours'],
                'total_learning_hours' => $presentation['total_learning_hours'],
                'subtotal_amount' => $order->subtotal_amount,
                'discount_amount' => $order->discount_amount,
                'wallet_reserved_amount' => (float) $order->wallet_reserved_amount,
                'wallet_applied_amount' => $presentation['wallet_applied_amount'],
                'external_payment_amount' => round(max(0, (float) $order->amount - (float) $order->wallet_reserved_amount - (float) $order->wallet_applied_amount - (float) $order->external_received_amount), 2),
                'external_received_amount' => $presentation['external_received_amount'],
                'settled_external_amount' => $presentation['settled_external_amount'],
                'payment_provider' => $order->payment_provider,
                'gateway_channel_code' => $channelCode,
                'payment_channel_label' => $presentation['payment_channel_label'],
                'supports_auto_refund' => $supportsAutoRefund,
                'supports_partial_auto_refund' => $supportsPartialAutoRefund,
                'refund_policy_note' => $refundPolicyNote,
                'payment_reference' => $presentation['payment_reference'],
                'xendit_reference' => $presentation['xendit_reference'],
                'gateway_payment_id' => $order->gateway_payment_id,
                'gateway_payment_request_id' => $order->gateway_payment_request_id ?? $order->xendit_payment_request_id,
                'receipt_eligible' => $presentation['receipt_eligible'],
                'refund_receipt_eligible' => $refundReceiptEligible,
                'refund_summary' => $refundSummary,
                'gateway_status' => $order->gateway_status,
                'gateway_session_id' => $order->gateway_session_id,
                'gateway_expires_at' => $order->gateway_expires_at?->toIso8601String(),
                'enrollment_status' => $cheapEnrollment?->status,
                'cheap_class_status' => $cheapClass?->status,
                'cheap_class_cancellation_reason' => $cheapClass?->cancellation_reason,
                'refund' => $refundPayload,
                'payment_rejection_reason' => $order->payment_rejection_reason,
            ];
        });

        return response()->json($orders);
    }

    public function receipt(Request $request, int $order)
    {
        $record = Order::query()
            ->whereKey($order)
            ->where('user_id', $request->user()->id)
            ->where(function ($query) {
                $query->whereNull('order_id')
                    ->orWhere('order_id', 'not like', 'DEMO-RENEW-OLD-%');
            })
            ->with([
                'user:id,name,email',
                'learningPackage.plan',
                'learningPackage.subjects.assignedTeacher:id,name',
                'cheapClassEnrollment.cheapClass.teacher:id,name',
                'booking.teacher:id,name',
                'refund',
            ])
            ->firstOrFail();

        if (! in_array((string) $record->status, self::RECEIPT_ELIGIBLE_STATUSES, true)) {
            return response()->json([
                'message' => 'Kuitansi hanya tersedia untuk transaksi yang sudah dibayar atau diselesaikan.',
                'error_code' => 'receipt_not_eligible',
            ], 409);
        }

        $lock = Cache::lock('student-receipt:'.$request->user()->id, 15);
        if (! $lock->get()) {
            return response()->json([
                'message' => 'Pembuatan kuitansi PDF sebelumnya masih berjalan. Tunggu beberapa detik lalu coba lagi.',
                'error_code' => 'student_receipt_in_progress',
            ], 429);
        }

        try {
            $receipt = $this->buildReceiptPresentation(
                $record,
                $this->resolveXenditChannelCodes(collect([$record]))[$record->id] ?? null
            );
            $generatedAt = now()->timezone('Asia/Jakarta');

            $options = new Options;
            $options->set('isRemoteEnabled', false);
            $options->set('isPhpEnabled', false);
            $dompdf = new Dompdf($options);
            $dompdf->setPaper('A4', 'portrait');
            $dompdf->loadHtml(view('reports.payment-receipt', [
                'order' => $record,
                'student' => $record->user,
                'receipt' => $receipt,
                'generatedAt' => $generatedAt,
            ])->render());
            $dompdf->render();

            $safeCode = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $receipt['order_code']);
            if (! is_string($safeCode) || $safeCode === '') {
                $safeCode = 'order-'.$record->id;
            }
            $filename = 'Kuitansi-BimbelKu-'.$safeCode.'.pdf';

            return response($dompdf->output(), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
                'Cache-Control' => 'private, no-store, max-age=0',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } finally {
            $lock->release();
        }
    }

    public function refundReceipt(Request $request, int $order)
    {
        $record = Order::query()
            ->whereKey($order)
            ->where('user_id', $request->user()->id)
            ->where(function ($query) {
                $query->whereNull('order_id')
                    ->orWhere('order_id', 'not like', 'DEMO-RENEW-OLD-%');
            })
            ->whereIn('status', self::REFUND_RECEIPT_ELIGIBLE_STATUSES)
            ->with([
                'user:id,name,email',
                'learningPackage.plan',
                'learningPackage.subjects.assignedTeacher:id,name',
                'cheapClassEnrollment.cheapClass.teacher:id,name',
                'booking.teacher:id,name',
                'refunds' => fn ($query) => $query
                    ->where('status', 'paid')
                    ->with('walletTransaction')
                    ->orderBy('id'),
            ])
            ->first();

        if (! $record || $record->refunds->isEmpty()) {
            return response()->json([
                'message' => 'Data tidak ditemukan.',
            ], 404);
        }

        $lock = Cache::lock('student-refund-receipt:'.$request->user()->id, 15);
        if (! $lock->get()) {
            return response()->json([
                'message' => 'Pembuatan nota pengembalian dana PDF sebelumnya masih berjalan. Tunggu beberapa detik lalu coba lagi.',
                'error_code' => 'student_refund_receipt_in_progress',
            ], 429);
        }

        try {
            $refundReceipt = $this->buildRefundReceiptPresentation(
                $record,
                $record->refunds,
                $this->resolveXenditChannelCodes(collect([$record]))[$record->id] ?? null
            );
            $generatedAt = now()->timezone('Asia/Jakarta');

            $options = new Options;
            $options->set('isRemoteEnabled', false);
            $options->set('isPhpEnabled', false);
            $options->set('isHtml5ParserEnabled', true);
            $dompdf = new Dompdf($options);
            $dompdf->setPaper('A4', 'portrait');
            $dompdf->loadHtml(view('reports.refund-receipt', [
                'order' => $record,
                'student' => $record->user,
                'receipt' => $refundReceipt,
                'generatedAt' => $generatedAt,
            ])->render());
            $dompdf->render();

            $safeCode = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $refundReceipt['order_code']);
            if (! is_string($safeCode) || $safeCode === '') {
                $safeCode = 'order-'.$record->id;
            }
            $filename = 'Nota-Refund-BimbelKu-'.$safeCode.'.pdf';

            return response($dompdf->output(), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
                'Cache-Control' => 'private, no-store, max-age=0',
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "default-src 'none'",
            ]);
        } finally {
            $lock->release();
        }
    }

    /**
     * Kanal pembayaran yang benar-benar dipakai, dibaca dari payload gateway
     * yang tersimpan. Satu query untuk satu halaman riwayat.
     *
     * @param  Collection<int, Order>  $orders
     * @return array<int, string>
     */
    private function resolveXenditChannelCodes(Collection $orders): array
    {
        return XenditPaymentChannel::resolveForOrders($orders);
    }

    /**
     * Resolve live locked tutor name across Kelas Bersama, LearningPackage, and
     * Booking while suppressing checkout-time placeholder strings.
     */
    private function resolveLiveTutorName(Order $order, array $details): string
    {
        $placeholders = [
            '',
            '-',
            'tutor diumumkan setelah kelas dikonfirmasi',
            'dicari setelah pembayaran',
            'tutor ditentukan setelah pembayaran',
        ];

        $candidates = [
            $order->cheapClassEnrollment?->cheapClass?->teacher?->name,
            $order->learningPackage?->subjects?->pluck('assignedTeacher.name')->filter()->unique()->implode(', '),
            $order->booking?->teacher?->name,
            $details['teacher_name'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            $trimmed = trim((string) $candidate);
            if ($trimmed !== '' && ! in_array(mb_strtolower($trimmed), $placeholders, true)) {
                return $trimmed;
            }
        }

        return '-';
    }

    /**
     * Satu sumber kebenaran nominal & metadata kuitansi untuk modal detail dan PDF.
     */
    private function buildReceiptPresentation(Order $order, ?string $xenditChannelCode = null): array
    {
        $details = is_array($order->class_details_snapshot)
            ? $order->class_details_snapshot
            : (json_decode((string) $order->class_details_snapshot, true) ?: []);
        $isCheapClass = $order->cheap_class_enrollment_id !== null;
        $orderKind = $isCheapClass ? 'cheap_class' : ($order->learning_package_id ? 'package' : 'booking');

        $rawMode = $details['method'] ?? $order->learningPackage?->learning_mode ?? ($isCheapClass ? 'online' : null);
        $learningMode = match (strtolower(trim((string) $rawMode))) {
            'offline', 'tatap_muka', 'tatap muka' => 'Tatap Muka',
            default => 'Online',
        };

        $receiptEligible = in_array((string) $order->status, self::RECEIPT_ELIGIBLE_STATUSES, true);
        $amount = round((float) $order->amount, 2);
        $subtotalAmount = round((float) ($order->subtotal_amount ?? $amount), 2);
        $discountAmount = round((float) ($order->discount_amount ?? 0), 2);
        $walletAppliedAmount = round(max(0, (float) $order->wallet_applied_amount), 2);
        $externalReceivedAmount = round(max(0, (float) $order->external_received_amount), 2);

        $settledExternalAmount = $externalReceivedAmount > 0
            ? $externalReceivedAmount
            : (($receiptEligible && $amount > 0 && $order->payment_provider !== 'bimbelku_wallet')
                ? round(max(0, $amount - $walletAppliedAmount), 2)
                : 0.0);

        $isTerminalUnpaid = in_array((string) $order->status, ['expired', 'cancelled', 'failed'], true);
        $xenditLabel = XenditPaymentChannel::isSpecific($xenditChannelCode)
            ? XenditPaymentChannel::label($xenditChannelCode)
            : ($isTerminalUnpaid
                ? ((string) $order->status === 'expired'
                    ? 'Xendit (Belum dipilih sebelum kedaluwarsa)'
                    : 'Xendit (Belum dipilih)')
                : XenditPaymentChannel::FALLBACK);
        $paymentChannelLabel = match ($order->payment_provider) {
            'bimbelku_wallet' => 'Saldo BimbelKu',
            'xendit' => $xenditLabel,
            'wallet_plus_xendit' => ($xenditChannelCode !== null && XenditPaymentChannel::isSpecific($xenditChannelCode))
                ? 'Saldo BimbelKu + '.$xenditLabel
                : 'Saldo BimbelKu + Xendit',
            'manual_transfer' => 'Transfer Manual',
            'wallet_plus_manual_transfer' => 'Saldo BimbelKu + Transfer Manual',
            default => $walletAppliedAmount > 0 && $settledExternalAmount <= 0 ? 'Saldo BimbelKu' : 'Pembayaran BimbelKu',
        };

        $paymentReference = collect([
            $order->gateway_payment_id,
            $order->gateway_reference_id,
            $order->xendit_payment_request_id,
            $order->gateway_payment_request_id,
        ])->first(fn ($value) => filled($value));

        $distinctGatewayReference = filled($order->gateway_reference_id)
            && (string) $order->gateway_reference_id !== (string) $order->order_id
            ? (string) $order->gateway_reference_id
            : null;
        $xenditReference = collect([
            $order->gateway_payment_id,
            $order->gateway_payment_request_id,
            $order->xendit_payment_request_id,
            $order->gateway_session_id,
            $distinctGatewayReference,
        ])->first(fn ($value) => filled($value));

        $paidAtRaw = $receiptEligible
            ? ($order->gateway_paid_at ?? $order->verified_at ?? $order->payment_submitted_at ?? $order->created_at)
            : null;
        $paidAtWib = $paidAtRaw ? Carbon::parse($paidAtRaw)->timezone('Asia/Jakarta') : null;

        $statusStamp = match ((string) $order->status) {
            'paid' => ['label' => 'LUNAS', 'tone' => 'paid'],
            'refund_pending' => ['label' => 'PROSES REFUND', 'tone' => 'refund_pending'],
            'partially_refunded' => ['label' => 'REFUND SEBAGIAN', 'tone' => 'refunded'],
            'refunded' => ['label' => 'REFUND SELESAI', 'tone' => 'refunded'],
            default => ['label' => strtoupper((string) $order->status), 'tone' => 'other'],
        };

        return [
            'order_code' => $order->order_id ?: 'ORD-'.$order->id,
            'subject' => trim((string) ($details['subject'] ?? '')) ?: 'Kelas BimbelKu',
            'tutor_name' => $this->resolveLiveTutorName($order, $details),
            'package_name' => $order->learningPackage?->plan?->name
                ?? ($details['package_name'] ?? ($isCheapClass ? ($order->cheapClassEnrollment?->cheapClass?->title ?? 'Kelas Bersama') : null)),
            'learning_mode' => $learningMode,
            'order_kind' => $orderKind,
            'amount' => $amount,
            'subtotal_amount' => $subtotalAmount,
            'discount_amount' => $discountAmount,
            'wallet_applied_amount' => $walletAppliedAmount,
            'external_received_amount' => $externalReceivedAmount,
            'settled_external_amount' => $settledExternalAmount,
            'payment_provider' => $order->payment_provider,
            'payment_channel_label' => $paymentChannelLabel,
            'payment_reference' => $paymentReference ? (string) $paymentReference : null,
            'xendit_reference' => $xenditReference ? (string) $xenditReference : null,
            'paid_at' => $paidAtWib?->toIso8601String(),
            'paid_at_wib_label' => $paidAtWib ? $paidAtWib->format('d M Y, H:i').' WIB' : null,
            'receipt_eligible' => $receiptEligible,
            'receipt_status_label' => $statusStamp['label'],
            'receipt_status_tone' => $statusStamp['tone'],
            'duration_hours' => (int) ($details['duration_hours'] ?? $order->learningPackage?->duration_hours ?? 1),
            'total_learning_hours' => (int) ($details['total_learning_hours'] ?? 0),
            'schedule' => $details['start_at'] ?? null,
        ];
    }

    /**
     * Satu sumber kebenaran untuk Nota Pengembalian Dana (terkonsolidasi atas semua refund berstatus paid).
     *
     * @param  Collection<int, Refund>  $paidRefunds
     */
    private function buildRefundReceiptPresentation(Order $order, Collection $paidRefunds, ?string $xenditChannelCode = null): array
    {
        $base = $this->buildReceiptPresentation($order, $xenditChannelCode);
        $originalExternalLabel = in_array((string) $order->payment_provider, ['xendit', 'wallet_plus_xendit'], true)
            ? XenditPaymentChannel::label($xenditChannelCode)
            : $base['payment_channel_label'];

        $totalRefunded = 0.0;
        $totalWalletRefunded = 0.0;
        $totalExternalRefunded = 0.0;
        $latestCompletedAt = null;
        $items = [];
        $destinations = [];
        $externalDestinations = [];
        $references = [];
        $reasons = [];

        foreach ($paidRefunds as $refund) {
            $breakdown = $refund->destinationBreakdown();
            $amount = round((float) $breakdown['total_amount'], 2);
            $walletPart = round((float) $breakdown['wallet_settled_amount'], 2);
            $externalPart = round((float) $breakdown['external_settled_amount'], 2);

            $totalRefunded = round($totalRefunded + $amount, 2);
            $totalWalletRefunded = round($totalWalletRefunded + $walletPart, 2);
            $totalExternalRefunded = round($totalExternalRefunded + $externalPart, 2);

            $destinationLabel = $this->formatRefundDestinationLabel(
                $refund,
                $walletPart,
                $externalPart,
                $originalExternalLabel
            );
            $destinations[] = $destinationLabel;

            if ($externalPart > 0.009) {
                $externalDestinations[] = $this->formatExternalRefundChannelLabel($refund, $originalExternalLabel);
            }

            $reference = $refund->gateway_refund_id
                ?: ($refund->refund_code
                    ?: ($refund->walletTransaction
                        ? 'WLT-'.$refund->walletTransaction->id
                        : 'RFD-'.$refund->id));
            $references[] = (string) $reference;

            $reasonText = trim((string) $refund->reason);
            if ($reasonText !== '') {
                $reasons[] = $reasonText;
            }

            $completedRaw = $refund->gateway_processed_at ?? $refund->processed_at ?? $refund->updated_at;
            $completedWib = $completedRaw ? Carbon::parse($completedRaw)->timezone('Asia/Jakarta') : null;
            if ($completedWib && (! $latestCompletedAt || $completedWib->greaterThan($latestCompletedAt))) {
                $latestCompletedAt = $completedWib;
            }

            $items[] = [
                'refund_code' => $refund->refund_code ?: 'RFD-'.$refund->id,
                'reference' => (string) $reference,
                'destination_label' => $destinationLabel,
                'completed_at_wib_label' => $completedWib ? $completedWib->format('d M Y, H:i').' WIB' : '-',
                'amount' => $amount,
                'wallet_settled_amount' => $walletPart,
                'external_settled_amount' => $externalPart,
                'wallet_funded_amount' => $walletPart,
                'external_funded_amount' => $externalPart,
                'reason' => $reasonText !== '' ? $reasonText : 'Pengembalian dana transaksi',
            ];
        }

        $isPartial = (string) $order->status === 'partially_refunded';
        $originalAmount = round((float) $base['amount'], 2);
        $netPaidAmount = round(max(0, $originalAmount - $totalRefunded), 2);

        $uniqueDestinations = array_values(array_unique($destinations));
        $uniqueExternalDestinations = array_values(array_unique($externalDestinations));
        $uniqueReferences = array_values(array_unique($references));
        $uniqueReasons = array_values(array_unique($reasons));

        return array_merge($base, [
            'refund_status_label' => $isPartial ? 'REFUND SEBAGIAN' : 'REFUND SELESAI',
            'refund_status_tone' => $isPartial ? 'partial' : 'full',
            'original_payment_channel_label' => $base['payment_channel_label'],
            'original_amount' => $originalAmount,
            'total_refunded_amount' => $totalRefunded,
            'total_wallet_refunded_amount' => $totalWalletRefunded,
            'total_external_refunded_amount' => $totalExternalRefunded,
            'external_destination_label' => $uniqueExternalDestinations !== []
                ? implode('; ', $uniqueExternalDestinations)
                : 'metode pembayaran asal / rekening',
            'net_paid_amount' => $netPaidAmount,
            'destination_label' => $uniqueDestinations !== [] ? implode('; ', $uniqueDestinations) : 'Saldo BimbelKu',
            'refund_reference' => $uniqueReferences !== [] ? implode(', ', $uniqueReferences) : '-',
            'refund_reason' => $uniqueReasons !== [] ? implode('; ', $uniqueReasons) : 'Pengembalian dana transaksi',
            'completed_at_wib_label' => $latestCompletedAt ? $latestCompletedAt->format('d M Y, H:i').' WIB' : '-',
            'refund_items' => $items,
        ]);
    }

    private function formatExternalRefundChannelLabel(Refund $refund, string $originalExternalLabel): string
    {
        if ((string) $refund->destination_method === 'bank_transfer') {
            $rawAccount = preg_replace('/\s+/', '', (string) $refund->destination_account_number);
            $maskedAccount = '';
            if (is_string($rawAccount) && $rawAccount !== '') {
                $maskedAccount = strlen($rawAccount) > 4
                    ? '****'.substr($rawAccount, -4)
                    : '****';
            }
            $bankName = trim((string) $refund->destination_bank_name);

            return 'Transfer Bank '.($bankName !== '' ? $bankName : 'Rekening Tujuan')
                .($maskedAccount !== '' ? ' ('.$maskedAccount.')' : '');
        }

        return 'Metode pembayaran asal ('.$originalExternalLabel.')';
    }

    private function formatRefundDestinationLabel(
        Refund $refund,
        float $walletPart,
        float $externalPart,
        string $originalExternalLabel
    ): string {
        $method = (string) $refund->destination_method;

        if ($method === 'bimbelku_balance' || ($externalPart <= 0.009 && $walletPart > 0.009)) {
            return 'Saldo BimbelKu';
        }

        $externalLabel = $this->formatExternalRefundChannelLabel($refund, $originalExternalLabel);

        return $walletPart > 0.009 ? 'Saldo BimbelKu + '.$externalLabel : $externalLabel;
    }

    private function payCheapClass(Request $request, Order $order, array $validated, CheapClassService $cheapClassService, PaymentReconciliationService $reconciliation, UploadSecurityService $uploads)
    {
        $path = $validated['external_due'] > 0
            ? $uploads->store($request->file('file'), 'payment_proofs', 'local')
            : null;
        $previousProof = $order->payment_proof;
        $autoVerifyResult = null;
        try {
            $submit = function () use ($cheapClassService, $order, $validated, $path) {
                $cheapClassService->submitPayment(
                    $order,
                    $validated,
                    $path,
                    (bool) $validated['use_wallet'],
                    (float) $validated['wallet_expected_amount']
                );
            };

            if ((float) $validated['external_due'] <= 0) {
                // Full-wallet checkout harus atomik. Jika verifikasi otomatis
                // gagal, reserve/order/ledger ikut rollback sehingga saldo tidak
                // tertahan pada submitted order tanpa bukti transfer.
                $autoVerifyResult = DB::transaction(function () use ($submit, $cheapClassService, $order) {
                    $submit();

                    return $cheapClassService->verifyPayment($order->fresh(), 'paid', '', null);
                }, 3);
            } else {
                $submit();
            }
        } catch (\Throwable $exception) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }

            if ($exception instanceof HttpExceptionInterface) {
                $message = $exception->getMessage();
                if ($exception->getStatusCode() === 409 && str_contains($message, 'Saldo yang tersedia berubah')) {
                    return $this->paymentError($message, 409, 'wallet_balance_changed');
                }
                if ($exception->getStatusCode() === 503 && str_contains($message, 'pemeriksaan integritas')) {
                    return $this->paymentError($message, 503, 'wallet_integrity_locked');
                }
                if ($exception->getStatusCode() === 422 && $message === 'Batas pembayaran sudah berakhir.') {
                    $cheapClassService->refreshLifecycle(false);

                    return $this->paymentError(
                        'Batas pembayaran sudah berakhir. Tagihan tidak lagi menerima bukti transfer.',
                        422,
                        'payment_expired'
                    );
                }
                if ($exception->getStatusCode() === 422 && in_array($message, [
                    'Tagihan Kelas Kelompok tidak memiliki data peserta yang valid.',
                    'Tagihan ini sudah tidak dapat dibayar.',
                    'Kursi tidak lagi menerima pembayaran.',
                    'Kelas tidak lagi menerima pembayaran.',
                    'Kuota peserta terverifikasi sudah penuh sehingga bukti tidak dapat dikirim ulang.',
                ], true)) {
                    return $this->paymentError($message, 422, 'invoice_not_payable');
                }
            }
            throw $exception;
        }

        if ($path) {
            $reconciliation->recordSubmission($order->fresh(), $path, $validated);
        }

        if ((float) $validated['external_due'] <= 0) {
            $result = $autoVerifyResult ?? ['message' => 'Pembayaran dengan Saldo BimbelKu berhasil.'];

            return response()->json([
                'message' => $result['message'] ?? 'Pembayaran dengan Saldo BimbelKu berhasil.',
                'status' => $order->fresh()->status,
                'wallet_used' => (float) $order->fresh()->wallet_applied_amount,
                'external_due' => 0,
            ]);
        }

        return response()->json([
            'message' => (float) $validated['wallet_expected_amount'] > 0
                ? 'Saldo BimbelKu sudah dialokasikan. Bukti transfer sisa tagihan berhasil dikirim untuk diperiksa.'
                : 'Bukti transfer berhasil dikirim. Kursi tetap aman selama admin memeriksa bukti.',
            'status' => 'submitted',
            'wallet_reserved' => (float) $order->fresh()->wallet_reserved_amount,
            'external_due' => (float) $validated['external_due'],
        ]);
    }

    private function payPackage(
        Request $request,
        Order $order,
        array $validated,
        PackageCheckoutService $packageCheckoutService,
        CustomerWalletService $wallets,
        PaymentReconciliationService $reconciliation,
        UploadSecurityService $uploads
    ) {
        $package = $order->learningPackage;
        if (! $package || ! in_array($package->status, ['awaiting_payment', 'payment_rejected', 'partially_paid'], true)) {
            return $this->paymentError('Paket tidak lagi menunggu pembayaran. Periksa status paket sebelum mencoba lagi.', 422, 'package_not_payable');
        }
        if ($package->payment_due_at?->isPast()) {
            $this->expirePackageOrder($order, $reconciliation);

            return $this->paymentError('Batas pembayaran paket sudah berakhir. Buat tagihan baru sebelum membayar.', 422, 'payment_expired');
        }
        if ($conflict = $this->findPackagePaymentConflict($package)) {
            return $this->scheduleConflictResponse($conflict);
        }

        $path = $validated['external_due'] > 0
            ? $uploads->store($request->file('file'), 'payment_proofs', 'local')
            : null;
        $previousProof = null;
        $activationResult = null;
        try {
            $submit = function () use ($order, $path, $validated, $wallets, &$previousProof) {
                $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
                User::query()->lockForUpdate()->findOrFail($lockedOrder->user_id);
                $package = $lockedOrder->learningPackage()->lockForUpdate()->firstOrFail();
                abort_unless(
                    in_array($lockedOrder->status, ['pending', 'rejected', 'partially_paid'], true)
                        && in_array($package->status, ['awaiting_payment', 'payment_rejected', 'partially_paid'], true),
                    422,
                    'Tagihan paket sudah tidak dapat dibayar.'
                );
                abort_if($package->payment_due_at?->isPast(), 422, 'Batas pembayaran paket sudah berakhir. Tagihan tidak lagi menerima bukti transfer.');
                if ($conflict = $this->findPackagePaymentConflict($package)) {
                    abort(422, $conflict['message']);
                }

                $walletReserved = (float) $lockedOrder->wallet_reserved_amount > 0
                    ? (float) $lockedOrder->wallet_reserved_amount
                    : ($validated['use_wallet']
                    ? $wallets->reserveForPayment(
                        $lockedOrder,
                        (int) $lockedOrder->user_id,
                        (float) $validated['wallet_expected_amount'],
                        (int) $lockedOrder->user_id
                    )
                    : 0.0);
                $externalDue = round(max(0, (float) $lockedOrder->amount - $walletReserved - (float) $lockedOrder->external_received_amount), 2);
                abort_if($externalDue > 0 && ! $path, 422, 'Bukti pembayaran eksternal wajib diunggah untuk sisa tagihan.');
                abort_if($externalDue <= 0 && $path, 422, 'Tagihan ini sudah tertutup penuh oleh Saldo BimbelKu.');

                $previousProof = $lockedOrder->payment_proof;
                $lockedOrder->update([
                    'status' => 'submitted',
                    'payment_proof' => $path,
                    'sender_name' => $validated['sender_name'] ?? null,
                    'bank_name' => $validated['bank_name'] ?? null,
                    'sender_account_number' => $validated['sender_account_number'] ?? null,
                    'payment_rejection_reason' => null,
                    'payment_submitted_at' => now(),
                ]);
                $package->update(['status' => 'payment_submitted']);
                $package->subjects()
                    ->with(['sessions.booking', 'bookingRequest'])
                    ->get()
                    ->each(function ($subject) {
                        $subject->update(['status' => 'payment_submitted']);
                        $subject->bookingRequest?->update(['status' => 'payment_submitted']);
                        $subject->sessions->each(function ($session) {
                            $session->update(['status' => 'payment_submitted']);
                            $session->booking?->update(['status' => 'payment_submitted']);
                            $session->booking?->participants()->update(['status' => 'payment_submitted']);
                        });
                    });
            };

            if ((float) $validated['external_due'] <= 0) {
                // Reserve + auto-settlement full wallet berada pada transaksi
                // luar yang sama. Exception saat aktivasi tidak boleh meninggalkan
                // saldo tertahan pada submitted order tanpa bukti transfer.
                DB::transaction(function () use ($submit, $packageCheckoutService, $order, &$activationResult) {
                    $submit();
                    $activationResult = $packageCheckoutService->activatePaidPackage($order->fresh(), null);
                }, 3);
            } else {
                DB::transaction($submit, 3);
            }
        } catch (\Throwable $exception) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            if ($exception instanceof HttpExceptionInterface && $exception->getStatusCode() === 409 && str_contains($exception->getMessage(), 'Saldo yang tersedia berubah')) {
                return $this->paymentError($exception->getMessage(), 409, 'wallet_balance_changed');
            }
            if ($exception instanceof HttpExceptionInterface && $exception->getStatusCode() === 503 && str_contains($exception->getMessage(), 'pemeriksaan integritas')) {
                return $this->paymentError($exception->getMessage(), 503, 'wallet_integrity_locked');
            }
            throw $exception;
        }

        if ($path) {
            $reconciliation->recordSubmission($order->fresh(), $path, $validated);
        }

        if ((float) $validated['external_due'] <= 0) {
            $result = $activationResult ?? 'matching';

            return response()->json([
                'message' => $result === 'refund_pending'
                    ? 'Saldo diterapkan, tetapi sesi pertama sudah dimulai. Refund penuh masuk antrean admin.'
                    : ($result === 'no_teacher'
                        ? 'Pembayaran dengan Saldo BimbelKu diterima. Sistem belum menemukan tutor yang tersedia.'
                        : 'Pembayaran dengan Saldo BimbelKu diterima dan pencarian tutor dimulai.'),
                'status' => $order->fresh()->status,
                'wallet_used' => (float) $order->fresh()->wallet_applied_amount,
                'external_due' => 0,
            ]);
        }

        User::query()->where('role', 'admin')->pluck('id')->each(
            fn (int $adminId) => Notification::updateOrCreate(
                ['unique_key' => "package-payment-proof:{$order->id}:{$adminId}"],
                [
                    'user_id' => $adminId,
                    'title' => 'Bukti pembayaran paket',
                    'message' => "Tagihan {$order->order_id} menunggu pemeriksaan.",
                    'type' => 'info',
                    'target_url' => '/admin/finance?tab=payments',
                    'is_read' => false,
                ]
            )
        );

        return response()->json([
            'message' => (float) $validated['wallet_expected_amount'] > 0
                ? 'Saldo BimbelKu sudah dialokasikan. Bukti transfer sisa tagihan paket berhasil dikirim.'
                : 'Bukti transfer paket berhasil dikirim.',
            'status' => 'submitted',
            'wallet_reserved' => (float) $order->fresh()->wallet_reserved_amount,
            'external_due' => (float) $validated['external_due'],
        ]);
    }

    private function paymentError(string $message, int $status, string $code, array $extra = [])
    {
        return response()->json([
            'message' => $message,
            'error_code' => $code,
            ...$extra,
        ], $status);
    }

    private function scheduleConflictResponse(array $conflict)
    {
        return $this->paymentError(
            $conflict['message'],
            422,
            'schedule_conflict',
            ['conflict' => $conflict['conflict']]
        );
    }

    private function findBookingPaymentConflict(Booking $booking): ?array
    {
        if (! $booking->start_at || ! $booking->end_at) {
            return null;
        }

        $hasConflict = Booking::query()
            ->where('student_id', $booking->student_id)
            ->where('id', '!=', $booking->id)
            ->whereIn('status', [
                'awaiting_payment', 'payment_submitted', 'confirmed', 'in_progress',
                'awaiting_student_approval', 'disputed', 'admin_review_required',
            ])
            ->where('start_at', '<', $booking->end_at)
            ->where('end_at', '>', $booking->start_at)
            // Only a fully released order or the session's own released
            // request frees the slot; a partial refund keeps the rest.
            ->whereDoesntHave('order', fn ($order) => $order
                ->whereIn('status', ['refunded', 'cancelled', 'expired']))
            ->whereDoesntHave('bookingRequest', fn ($bookingRequest) => $bookingRequest
                ->whereIn('status', ['refund_pending', 'refunded', 'cancelled', 'payment_expired', 'expired']))
            ->whereDoesntHave('bookingRequest.packageSubject.package', fn ($package) => $package
                ->whereIn('status', ['refund_pending', 'refunded', 'cancelled', 'payment_expired']))
            ->exists();

        if (! $hasConflict) {
            return null;
        }

        return $this->scheduleConflictPayload(
            'Kelas',
            $booking->start_at,
            $booking->end_at
        );
    }

    private function findPackagePaymentConflict(LearningPackage $package): ?array
    {
        $package->loadMissing('subjects.sessions');

        foreach ($package->subjects as $subject) {
            foreach ($subject->sessions as $session) {
                if (! $session->scheduled_start_at || ! $session->scheduled_end_at) {
                    continue;
                }

                $bookingConflict = Booking::query()
                    ->where('student_id', $package->student_id)
                    ->whereIn('status', [
                        'awaiting_payment', 'payment_submitted', 'confirmed', 'in_progress',
                        'awaiting_student_approval', 'disputed', 'admin_review_required',
                    ])
                    ->where('start_at', '<', $session->scheduled_end_at)
                    ->where('end_at', '>', $session->scheduled_start_at)
                    ->whereDoesntHave('order', fn ($order) => $order
                        ->whereIn('status', ['refunded', 'cancelled', 'expired']))
                    ->whereDoesntHave('bookingRequest', fn ($bookingRequest) => $bookingRequest
                        ->whereIn('status', ['refund_pending', 'refunded', 'cancelled', 'payment_expired', 'expired']))
                    ->whereDoesntHave('bookingRequest.packageSubject.package', fn ($other) => $other
                        ->whereIn('status', ['refund_pending', 'refunded', 'cancelled', 'payment_expired']))
                    ->whereDoesntHave('bookingRequest.packageSubject', fn ($query) => $query
                        ->where('learning_package_id', $package->id))
                    ->exists();

                $packageConflict = PackageSession::query()
                    ->where('id', '!=', $session->id)
                    ->whereHas('subject.package', fn ($query) => $query
                        ->where('student_id', $package->student_id)
                        ->where('id', '!=', $package->id)
                        ->whereNotIn('status', ['cancelled', 'payment_expired', 'completed', 'refund_pending', 'refunded']))
                    ->whereNotIn('status', ['cancelled', 'payment_expired', 'completed', 'refund_pending', 'refunded'])
                    ->where('scheduled_start_at', '<', $session->scheduled_end_at)
                    ->where('scheduled_end_at', '>', $session->scheduled_start_at)
                    ->exists();

                if ($bookingConflict || $packageConflict) {
                    return $this->scheduleConflictPayload(
                        $subject->subject_name ?: 'Sesi paket',
                        $session->scheduled_start_at,
                        $session->scheduled_end_at
                    );
                }
            }
        }

        return null;
    }

    private function scheduleConflictPayload(string $subject, $start, $end): array
    {
        $timezone = config('app.timezone', 'Asia/Jakarta');
        $localStart = $start->copy()->timezone($timezone);
        $localEnd = $end->copy()->timezone($timezone);
        $startLabel = $localStart->format('d/m/Y H.i');
        $endLabel = $localEnd->format('H.i');

        return [
            'message' => "Jadwal {$subject} pada {$startLabel}–{$endLabel} bertabrakan dengan kelas atau paket lain yang masih aktif. Jika belum transfer, jangan lanjutkan pembayaran dan atur ulang jadwal. Jika sudah transfer, jangan membayar ulang; hubungi admin melalui Bantuan agar pembayaran dapat ditindaklanjuti.",
            'conflict' => [
                'subject' => $subject,
                'start_at' => $localStart->toIso8601String(),
                'end_at' => $localEnd->toIso8601String(),
            ],
        ];
    }

    private function expirePackageOrder(
        Order $order,
        PaymentReconciliationService $reconciliation
    ): void {
        DB::transaction(function () use ($order, $reconciliation) {
            $lockedOrder = Order::query()->lockForUpdate()->find($order->id);
            if (! $lockedOrder || ! in_array($lockedOrder->status, ['pending', 'rejected', 'partially_paid'], true)) {
                return;
            }
            $package = $lockedOrder->learningPackage()->lockForUpdate()->first();
            $reconciliation->returnExpiredPartialPayment($lockedOrder);
            $lockedOrder->update(['status' => 'expired']);
            if (! $package) {
                return;
            }

            $package->update(['status' => 'payment_expired', 'payment_due_at' => null]);
            $package->subjects()->with(['sessions.booking.bookingRequest', 'bookingRequest.offers'])->get()->each(
                function ($subject) {
                    $subject->update(['status' => 'payment_expired']);
                    $subject->bookingRequest?->update(['status' => 'payment_expired']);
                    $subject->bookingRequest?->offers()
                        ->whereIn('status', ['pending', 'accepted'])
                        ->update(['status' => 'cancelled', 'responded_at' => now()]);
                    $subject->sessions->each(function ($session) {
                        $session->update(['status' => 'payment_expired']);
                        $session->booking?->update(['status' => 'payment_expired', 'payout_status' => 'cancelled']);
                        $session->booking?->participants()->update(['status' => 'payment_expired']);
                        $bookingRequest = $session->booking?->bookingRequest;
                        $bookingRequest?->update(['status' => 'payment_expired']);
                        if ($bookingRequest) {
                            $bookingRequest->offers()
                                ->whereIn('status', ['pending', 'accepted'])
                                ->update(['status' => 'cancelled', 'responded_at' => now()]);
                        }
                    });
                }
            );
            $package->promotionClaims()
                ->where('status', 'reserved')
                ->update(['status' => 'available', 'released_at' => now(), 'learning_package_id' => null]);
            app(ScheduleReleaseService::class)->releasePackage($package, 'payment_expired', 'payment_expired');
            PackageRenewal::query()
                ->where('new_package_id', $package->id)
                ->whereIn('status', ['requested', 'tutor_accepted'])
                ->update(['status' => 'cancelled']);
            Notification::updateOrCreate(
                ['unique_key' => "package-payment-expired:{$lockedOrder->id}:{$lockedOrder->user_id}"],
                [
                    'user_id' => $lockedOrder->user_id,
                    'title' => 'Batas pembayaran paket berakhir',
                    'message' => 'Tagihan dibatalkan karena batas waktu pembayaran sudah berakhir.',
                    'type' => 'warning',
                    'target_url' => '/student/history',
                    'is_read' => false,
                ]
            );
        }, 3);
    }

    private function cancelPackageOrder(Order $order): void
    {
        DB::transaction(function () use ($order) {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            abort_unless(in_array($lockedOrder->status, ['pending', 'rejected'], true), 422);
            $package = $lockedOrder->learningPackage()->lockForUpdate()->firstOrFail();
            $lockedOrder->update(['status' => 'cancelled']);
            $package->update(['status' => 'cancelled', 'payment_due_at' => null]);
            $package->subjects()->with(['sessions.booking.bookingRequest', 'bookingRequest.offers'])->get()->each(
                function ($subject) {
                    $subject->update(['status' => 'cancelled']);
                    $subject->bookingRequest?->update(['status' => 'cancelled']);
                    $subject->bookingRequest?->offers()
                        ->whereIn('status', ['pending', 'accepted'])
                        ->update(['status' => 'cancelled', 'responded_at' => now()]);
                    $subject->sessions->each(function ($session) {
                        $session->update(['status' => 'cancelled']);
                        $session->booking?->update(['status' => 'cancelled', 'payout_status' => 'cancelled']);
                        $session->booking?->participants()->update(['status' => 'cancelled']);
                        $bookingRequest = $session->booking?->bookingRequest;
                        $bookingRequest?->update(['status' => 'cancelled']);
                        if ($bookingRequest) {
                            $bookingRequest->offers()
                                ->whereIn('status', ['pending', 'accepted'])
                                ->update(['status' => 'cancelled', 'responded_at' => now()]);
                        }
                    });
                }
            );
            $package->promotionClaims()
                ->where('status', 'reserved')
                ->update(['status' => 'available', 'released_at' => now(), 'learning_package_id' => null]);
            app(ScheduleReleaseService::class)->releasePackage($package, 'cancelled', 'cancelled');
            PackageRenewal::query()
                ->where('new_package_id', $package->id)
                ->whereIn('status', ['requested', 'tutor_accepted'])
                ->update(['status' => 'cancelled']);
        }, 3);
    }
}
