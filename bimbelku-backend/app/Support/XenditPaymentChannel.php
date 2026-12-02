<?php

namespace App\Support;

use Illuminate\Support\Arr;

/**
 * Turns a raw Xendit channel code into the label a student reads on a receipt
 * ("Xendit (Virtual Account BNC)").
 *
 * The Indonesia catalog follows the official channel list at
 * https://docs.xendit.co/docs/available-payment-methods (30 IDR channels,
 * cross-checked against the per-method pages for display names and types).
 * Xendit accepts both the v3 bare code (`BNC`, `INA`, `DC_MANDIRI`) and the
 * longer legacy form (`BNC_VIRTUAL_ACCOUNT`), so every bank is keyed by the
 * short name after `_VIRTUAL_ACCOUNT` is stripped by normalize().
 */
final class XenditPaymentChannel
{
    public const FALLBACK = 'Xendit (Pembayaran Otomatis)';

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
        'BSI' => 'BSI',
        'BJB' => 'BJB',
        'BNC' => 'BNC',
        'INA' => 'Bank Ina',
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
        'DC_MANDIRI' => 'Direct Debit Mandiri',
        'MANDIRI_DIRECT_DEBIT' => 'Direct Debit Mandiri',
        'BCA_ONEKLIK' => 'BCA OneKlik',
    ];

    /** QR CODE. */
    private const QRIS = ['QRIS'];

    /** CARDS. Card brands are listed because a v3 payment can report the
     * brand as `channel_code` instead of the generic `CARDS` family. */
    private const CARDS = [
        'CARDS', 'CARD', 'CREDIT_CARD', 'DEBIT_CARD', 'CARDS_CREDIT',
        'VISA', 'MASTERCARD', 'JCB', 'AMEX',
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

    /** Bounded deep scan for a channel key the preferred paths did not cover. */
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
