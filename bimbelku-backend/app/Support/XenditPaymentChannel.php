<?php

namespace App\Support;

use Illuminate\Support\Arr;

/**
 * Turns the raw channel Xendit recorded on a gateway event payload into a label
 * a student can read on the receipt ("Xendit (Virtual Account BCA)").
 */
final class XenditPaymentChannel
{
    public const FALLBACK = 'Xendit (Pembayaran Otomatis)';

    /** Bank codes Xendit exposes as virtual accounts. */
    private const BANKS = [
        'BCA' => 'BCA',
        'MANDIRI' => 'Mandiri',
        'BNI' => 'BNI',
        'BRI' => 'BRI',
        'PERMATA' => 'Permata',
        'CIMB' => 'CIMB Niaga',
        'BSI' => 'BSI',
        'BJB' => 'BJB',
        'DANAMON' => 'Danamon',
        'SAHABAT_SAMPOERNA' => 'Sahabat Sampoerna',
    ];

    private const EWALLETS = [
        'DANA' => 'DANA',
        'OVO' => 'OVO',
        'SHOPEEPAY' => 'ShopeePay',
        'SHOPEE_PAY' => 'ShopeePay',
        'LINKAJA' => 'LinkAja',
        'GOPAY' => 'GoPay',
        'ASTRAPAY' => 'AstraPay',
        'JENIUSPAY' => 'Jenius Pay',
    ];

    private const QRIS = ['QRIS', 'QR_CODE', 'QRCODE'];

    private const CARDS = ['CREDIT_CARD', 'CARD', 'CARDS', 'DEBIT_CARD'];

    /**
     * Payload paths that carry the channel, most specific first. `type` is a
     * last resort because it may hold a generic category such as EWALLET.
     */
    private const PAYLOAD_PATHS = [
        'payment_method.channel_code',
        'payment_method.channel',
        'payment_method.ewallet.channel_code',
        'payment_method.virtual_account.channel_code',
        'payment_method.card.channel_code',
        'payment_method.qr_code.channel_code',
        // Payments API v3 moved the channel to the top level of a payment
        // request and of a `payment.capture` webhook.
        'channel_code',
        'payment_channel',
        'payment_channel_code',
        'gateway_channel',
        'payment_method.type',
    ];

    /**
     * A stored webhook keeps the event at the root or under `data`. A Session
     * GET never carries the channel, so the v3 payment request object is also
     * unwrapped here: `payment_request.channel_code`, `payment.channel_code`.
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
        if ($channel === null) {
            return self::FALLBACK;
        }
        if (isset(self::BANKS[$channel])) {
            return 'Xendit (Virtual Account '.self::BANKS[$channel].')';
        }
        if (isset(self::EWALLETS[$channel])) {
            return 'Xendit ('.self::EWALLETS[$channel].')';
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
     * First channel-ish value found in a stored gateway payload, or null when
     * the payload carries no channel at all.
     */
    public static function codeFromPayload(?array $payload): ?string
    {
        if (! is_array($payload) || $payload === []) {
            return null;
        }
        foreach (self::PAYLOAD_PATHS as $path) {
            foreach (self::PAYLOAD_PREFIXES as $prefix) {
                $value = Arr::get($payload, $prefix.$path);
                if (is_string($value) && trim($value) !== '') {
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

    /**
     * Bounded deep scan for a channel key the preferred paths did not cover.
     * `payment_method` is skipped by the caller's allow-list, so a nested
     * virtual-account object is still found here under a shorter depth.
     */
    private static function firstChannelKey(array $payload, int $depth = 0): ?string
    {
        if ($depth > 4) {
            return null;
        }
        foreach (['channel_code', 'payment_channel', 'gateway_channel'] as $key) {
            $value = $payload[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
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
