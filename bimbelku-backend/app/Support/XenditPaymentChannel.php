<?php

namespace App\Support;

use App\Models\Order;
use App\Models\PaymentGatewayEvent;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * Single authoritative catalog for Xendit Indonesia payment channels:
 * - Maps raw/v3/display channel codes to student-facing receipt labels.
 * - Defines the canonical 32-channel IDR auto-refund capability matrix
 *   (13 auto-refund true: 10 full+partial, 3 full-only; 19 auto-refund false
 *   incl. OVO CIT-only, NEXCASH, DD_MANDIRI, 13 VAs, 2 retail; fail-safe false
 *   for null/unknown).
 * - Resolves channel codes across orders and processed PaymentGatewayEvents.
 */
final class XenditPaymentChannel
{
    public const FALLBACK = 'Xendit (Pembayaran Otomatis)';

    /**
     * 10 auto-refundable channels supporting both full and partial /v3/refunds
     * (plus card brand and formatting aliases).
     */
    private const AUTO_REFUND_FULL_AND_PARTIAL = [
        'CARDS',
        'CARD',
        'CREDIT_CARD',
        'DEBIT_CARD',
        'CARDS_CREDIT',
        'VISA',
        'MASTERCARD',
        'JCB',
        'AMEX',
        'KARTU_KREDIT_DEBIT',
        'KARTU_KREDIT',
        'SHOPEEPAY',
        'SHOPEE_PAY',
        'GOPAY',
        'GOPAY_RECURRING',
        'DANA',
        'JENIUSPAY',
        'JENIUS_PAY',
        'AKULAKU',
        'ATOME',
        'INDODANA',
        'KREDIVO',
    ];

    /**
     * 3 auto-refundable channels supporting full refunds only (partial
     * refunds must be routed to Saldo BimbelKu).
     */
    private const AUTO_REFUND_FULL_ONLY = [
        'QRIS',
        'LINKAJA',
        'BRI_DIRECT_DEBIT',
        'DIRECT_DEBIT_BRI',
    ];

    /**
     * BANK TRANSFER / Virtual Accounts. Value is the part after
     * "Virtual Account " in the label.
     */
    private const BANKS = [
        'BCA' => 'BCA',
        'BNI' => 'BNI',
        'BRI' => 'BRI',
        'MANDIRI' => 'Mandiri',
        'PERMATA' => 'Permata',
        'CIMB' => 'CIMB Niaga',
        'CIMB_NIAGA' => 'CIMB Niaga',
        'BSI' => 'BSI',
        'BJB' => 'BJB',
        'BNC' => 'BNC',
        'INA' => 'Bank Ina',
        'BANK_INA' => 'Bank Ina',
        'BSS' => 'Sahabat Sampoerna',
        'SAHABAT_SAMPOERNA' => 'Sahabat Sampoerna',
        'MUAMALAT' => 'Muamalat',
        'HANA' => 'Hana',
        'DANAMON' => 'Danamon',
    ];

    /** EWALLET. */
    private const EWALLETS = [
        'GOPAY' => 'GoPay',
        'GOPAY_RECURRING' => 'GoPay',
        'DANA' => 'DANA',
        'OVO' => 'OVO',
        'SHOPEEPAY' => 'ShopeePay',
        'SHOPEE_PAY' => 'ShopeePay',
        'LINKAJA' => 'LinkAja',
        'ASTRAPAY' => 'AstraPay',
        'NEXCASH' => 'NexCash',
        'JENIUSPAY' => 'Jenius Pay',
        'JENIUS_PAY' => 'Jenius Pay',
    ];

    /** OVER THE COUNTER / retail outlets. */
    private const RETAIL = [
        'ALFAMART' => 'Alfamart',
        'INDOMARET' => 'Indomaret',
    ];

    /** PAYLATER. */
    private const PAYLATER = [
        'AKULAKU' => 'Akulaku',
        'KREDIVO' => 'Kredivo',
        'ATOME' => 'Atome',
        'INDODANA' => 'Indodana',
    ];

    /** ONLINE BANKING / direct debit. */
    private const DIRECT_DEBIT = [
        'BRI_DIRECT_DEBIT' => 'Direct Debit BRI',
        'DIRECT_DEBIT_BRI' => 'Direct Debit BRI',
        'DC_MANDIRI' => 'Direct Debit Mandiri',
        'DD_MANDIRI' => 'Direct Debit Mandiri',
        'MANDIRI_DIRECT_DEBIT' => 'Direct Debit Mandiri',
        'DIRECT_DEBIT_MANDIRI' => 'Direct Debit Mandiri',
        'BCA_ONEKLIK' => 'BCA OneKlik',
    ];

    /** QR CODE. */
    private const QRIS = ['QRIS'];

    /** CARDS. Card brands are listed because a v3 payment can report the
     * brand as `channel_code` instead of the generic `CARDS` family. */
    private const CARDS = [
        'CARDS', 'CARD', 'CREDIT_CARD', 'DEBIT_CARD', 'CARDS_CREDIT',
        'VISA', 'MASTERCARD', 'JCB', 'AMEX', 'KARTU_KREDIT_DEBIT', 'KARTU_KREDIT',
    ];

    /**
     * Category words that carry no specific channel. They must never be turned
     * into a label of their own: "Xendit (EWALLET)" would be a regression.
     */
    private const GENERIC = [
        'EWALLET',
        'E_WALLET',
        'VIRTUAL_ACCOUNT',
        'BANK_TRANSFER',
        'BANK',
        'OVER_THE_COUNTER',
        'OTC',
        'ONLINE_BANKING',
        'DIRECT_DEBIT',
        'PAYLATER',
        'PAY_LATER',
        'QR_CODE',
        'QRCODE',
        'QR',
        'PAYMENT_REQUEST',
        'PAYMENT_METHOD',
        'PAY',
        'PAYMENT',
        'OTHER',
        'UNKNOWN',
    ];

    /**
     * Payload paths that carry the specific channel, most specific first.
     * Generic category tokens (such as `payment_method.type`) must never
     * shadow nested channel codes or overwrite a stored channel.
     */
    private const PAYLOAD_PATHS = [
        'payment_method.channel_code',
        'payment_method.channel',
        'payment_method.ewallet.channel_code',
        'payment_method.virtual_account.channel_code',
        'payment_method.virtual_account.bank_code',
        'payment_method.direct_debit.channel_code',
        'payment_method.over_the_counter.channel_code',
        'payment_method.paylater.channel_code',
        'payment_method.bank_transfer.channel_code',
        'payment_method.card.channel_code',
        'payment_method.qr_code.channel_code',
        // Payments API v3 moved the channel to the top level of a payment
        // request and of a `payment.capture` webhook.
        'channel_code',
        'payment_channel',
        'payment_channel_code',
        'gateway_channel',
        'bank_code',
    ];

    /**
     * A stored webhook keeps the event at the root or under `data`. A Session
     * GET never carries the channel, so the v3 payment request and payment
     * objects are unwrapped here as well.
     */
    private const PAYLOAD_PREFIXES = [
        '',
        'data.',
        'payment_session.',
        'data.payment_session.',
        'payment_request.',
        'data.payment_request.',
        'payment.',
        'data.payment.',
    ];

    public static function label(?string $raw): string
    {
        $channel = self::normalize($raw);
        if ($channel === null || in_array($channel, self::GENERIC, true)) {
            return self::FALLBACK;
        }
        if (isset(self::BANKS[$channel])) {
            return 'Xendit (Virtual Account '.self::BANKS[$channel].')';
        }
        if (isset(self::EWALLETS[$channel])) {
            return 'Xendit ('.self::EWALLETS[$channel].')';
        }
        if (isset(self::RETAIL[$channel])) {
            return 'Xendit ('.self::RETAIL[$channel].')';
        }
        if (isset(self::PAYLATER[$channel])) {
            return 'Xendit ('.self::PAYLATER[$channel].')';
        }
        if (isset(self::DIRECT_DEBIT[$channel])) {
            return 'Xendit ('.self::DIRECT_DEBIT[$channel].')';
        }
        if (in_array($channel, self::QRIS, true)) {
            return 'Xendit (QRIS)';
        }
        if (in_array($channel, self::CARDS, true)) {
            return 'Xendit (Kartu Kredit/Debit)';
        }

        return self::FALLBACK;
    }

    /**
     * Whether a raw code resolves to a specific Xendit payment channel (rather
     * than null, a generic category like DIRECT_DEBIT/EWALLET, or fallback).
     */
    public static function isSpecific(?string $raw): bool
    {
        return self::label($raw) !== self::FALLBACK;
    }

    /**
     * Whether a Xendit channel supports automated /v3/refunds API dispatch.
     * Defaults fail-safe to false for unknown, generic, or null channels.
     */
    public static function supportsAutoRefund(?string $raw): bool
    {
        $channel = self::normalize($raw);
        if ($channel === null || in_array($channel, self::GENERIC, true)) {
            return false;
        }

        return in_array($channel, self::AUTO_REFUND_FULL_AND_PARTIAL, true)
            || in_array($channel, self::AUTO_REFUND_FULL_ONLY, true);
    }

    /**
     * Whether a Xendit channel supports partial automated /v3/refunds dispatch.
     */
    public static function supportsPartialAutoRefund(?string $raw): bool
    {
        $channel = self::normalize($raw);
        if ($channel === null || in_array($channel, self::GENERIC, true)) {
            return false;
        }

        return in_array($channel, self::AUTO_REFUND_FULL_AND_PARTIAL, true);
    }

    /**
     * Localized Indonesian refund policy note for student-facing APIs/UI.
     */
    public static function refundPolicyNote(?string $raw, ?string $paymentProvider = 'xendit'): ?string
    {
        if (! in_array((string) $paymentProvider, ['xendit', 'wallet_plus_xendit'], true)) {
            return null;
        }

        if (self::supportsAutoRefund($raw)) {
            $label = self::label($raw);
            if (self::supportsPartialAutoRefund($raw)) {
                return "Kanal {$label} mendukung pengembalian dana otomatis (auto-refund penuh maupun sebagian) ke metode pembayaran asal, atau langsung ke Saldo BimbelKu (instan).";
            }

            return "Kanal {$label} mendukung pengembalian dana otomatis (auto-refund penuh) ke metode pembayaran asal, atau langsung ke Saldo BimbelKu (instan). Untuk refund sebagian, dana diproses ke Saldo BimbelKu (instan).";
        }

        $channel = self::normalize($raw);
        if ($channel === null || in_array($channel, self::GENERIC, true) || self::label($raw) === self::FALLBACK) {
            return 'Kanal pembayaran ini tidak mendukung auto-refund ke penyedia asal. Jika terjadi pembatalan, dana dikembalikan 100% ke Saldo BimbelKu (instan).';
        }

        $label = self::label($raw);

        return "Pembayaran melalui {$label} tidak mendukung auto-refund ke penyedia asal. Jika terjadi pembatalan, dana dikembalikan 100% ke Saldo BimbelKu (instan).";
    }

    /**
     * Resolve the actual Xendit channel code for a single order.
     */
    public static function resolveForOrder(Order $order): ?string
    {
        $resolved = self::resolveForOrders(collect([$order]));

        return $resolved[$order->id] ?? null;
    }

    /**
     * Batch-resolve paid Xendit channel codes for a collection of orders in a
     * single PaymentGatewayEvent query (avoiding N+1 lookups).
     *
     * @param  Collection<int, Order>  $orders
     * @return array<int, string>
     */
    public static function resolveForOrders(Collection $orders): array
    {
        $orderIds = $orders
            ->filter(fn (Order $order) => in_array((string) $order->payment_provider, ['xendit', 'wallet_plus_xendit'], true))
            ->pluck('id')
            ->all();
        $codes = [];
        if ($orderIds !== []) {
            PaymentGatewayEvent::query()
                ->whereIn('order_id', $orderIds)
                ->where('provider', 'xendit')
                ->where('status', 'processed')
                ->orderByDesc('id')
                ->get(['id', 'order_id', 'payload'])
                ->each(function (PaymentGatewayEvent $event) use (&$codes) {
                    $orderId = (int) $event->order_id;
                    if (isset($codes[$orderId])) {
                        return;
                    }
                    $code = self::codeFromPayload(is_array($event->payload) ? $event->payload : null);
                    if (self::isSpecific($code)) {
                        $codes[$orderId] = $code;
                    }
                });
        }

        $orders->each(function (Order $order) use (&$codes) {
            $orderId = (int) $order->id;
            if (isset($codes[$orderId]) && self::isSpecific($codes[$orderId])) {
                return;
            }
            $stored = $order->gateway_channel_code;
            if (is_string($stored) && trim($stored) !== '') {
                $codes[$orderId] = trim($stored);
            }
        });

        return $codes;
    }

    /**
     * First specific channel value found in a stored gateway payload, or null
     * when the payload carries no specific channel (generic category tokens
     * such as DIRECT_DEBIT or VIRTUAL_ACCOUNT are skipped).
     */
    public static function codeFromPayload(?array $payload): ?string
    {
        if (! is_array($payload) || $payload === []) {
            return null;
        }
        foreach (self::PAYLOAD_PATHS as $path) {
            foreach (self::PAYLOAD_PREFIXES as $prefix) {
                $value = Arr::get($payload, $prefix.$path);
                if (is_string($value) && trim($value) !== '' && self::isSpecific($value)) {
                    return trim($value);
                }
            }
        }

        return self::firstChannelKey($payload);
    }

    private static function normalize(?string $raw): ?string
    {
        $value = strtoupper(trim((string) $raw));
        if ($value === '') {
            return null;
        }
        $value = trim((string) preg_replace('/[^A-Z0-9]+/', '_', $value), '_');

        if (str_starts_with($value, 'XENDIT_') && strlen($value) > 7) {
            $value = substr($value, 7);
        }

        // Xendit decorates a channel with its category in either direction:
        // ID_DANA, EWALLET_OVO, VA_BCA, BCA_VIRTUAL_ACCOUNT, BCA_VA.
        foreach (['ID_', 'EWALLET_', 'E_WALLET_', 'VIRTUAL_ACCOUNT_', 'VA_'] as $prefix) {
            if (str_starts_with($value, $prefix) && strlen($value) > strlen($prefix)) {
                $value = substr($value, strlen($prefix));
            }
        }
        foreach (['_VIRTUAL_ACCOUNT', '_VA', '_EWALLET', '_E_WALLET'] as $suffix) {
            if (str_ends_with($value, $suffix) && strlen($value) > strlen($suffix)) {
                $value = substr($value, 0, -strlen($suffix));
            }
        }

        return $value === '' ? null : $value;
    }

    /** Bounded deep scan for a channel key the preferred paths did not cover. */
    private static function firstChannelKey(array $payload, int $depth = 0): ?string
    {
        if ($depth > 4) {
            return null;
        }
        foreach (['channel_code', 'payment_channel', 'gateway_channel', 'bank_code'] as $key) {
            $value = $payload[$key] ?? null;
            if (is_string($value) && trim($value) !== '' && self::isSpecific($value)) {
                return trim($value);
            }
        }
        foreach ($payload as $value) {
            if (is_array($value)) {
                $found = self::firstChannelKey($value, $depth + 1);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }
}
