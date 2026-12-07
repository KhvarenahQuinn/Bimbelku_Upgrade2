<?php

namespace App\Support;

use App\Models\Order;
use App\Models\PaymentGatewayEvent;
use App\Models\Setting;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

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

    public const ACTIVE_CHANNELS_SETTING_KEY = 'xendit_active_payment_channels';

    /** @var list<string> */
    public const SANDBOX_ONLY_CHANNELS = ['NEXCASH'];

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
        'CARDS_DEBIT',
        'CREDIT_DEBIT_CARD',
        'CARD_PAYMENT',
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
        'DD_BRI',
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
        'DD_BRI' => 'Direct Debit BRI',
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
        'CARDS_DEBIT', 'CREDIT_DEBIT_CARD', 'CARD_PAYMENT',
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
        'payment_method.card.card_information.network',
        'payment_method.qr_code.channel_code',
        'payment_details.channel_code',
        'payment_details.bank_code',
        'payment_details.payment_channel',
        'payment_details.ewallet_type',
        'payment_details.retail_outlet_name',
        'captures.0.channel_code',
        'captures.0.payment_method.channel_code',
        'card_information.network',
        // Payments API v3 moved the channel to the top level of a payment
        // request and of a `payment.capture` webhook. v2 Invoice webhooks
        // also carry `ewallet_type`, `retail_outlet_name`, `payment_channel`, `bank_code`.
        'channel_code',
        'payment_channel',
        'payment_channel_code',
        'gateway_channel',
        'ewallet_type',
        'retail_outlet_name',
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
     * Canonical 32 Xendit Indonesia IDR payment channels across 7 categories.
     *
     * @var list<array{code:string,label:string,category:string,supports_auto_refund:bool,supports_partial_refund:bool}>
     */
    private const CANONICAL_CHANNELS = [
        // E-Wallets (9)
        ['code' => 'SHOPEEPAY', 'label' => 'ShopeePay', 'category' => 'ewallet', 'supports_auto_refund' => true, 'supports_partial_refund' => true],
        ['code' => 'GOPAY', 'label' => 'GoPay', 'category' => 'ewallet', 'supports_auto_refund' => true, 'supports_partial_refund' => true],
        ['code' => 'GOPAY_RECURRING', 'label' => 'GoPay (Recurring)', 'category' => 'ewallet', 'supports_auto_refund' => true, 'supports_partial_refund' => true],
        ['code' => 'DANA', 'label' => 'DANA', 'category' => 'ewallet', 'supports_auto_refund' => true, 'supports_partial_refund' => true],
        ['code' => 'JENIUSPAY', 'label' => 'Jenius Pay', 'category' => 'ewallet', 'supports_auto_refund' => true, 'supports_partial_refund' => true],
        ['code' => 'LINKAJA', 'label' => 'LinkAja', 'category' => 'ewallet', 'supports_auto_refund' => true, 'supports_partial_refund' => false],
        ['code' => 'OVO', 'label' => 'OVO', 'category' => 'ewallet', 'supports_auto_refund' => false, 'supports_partial_refund' => false],
        ['code' => 'ASTRAPAY', 'label' => 'AstraPay', 'category' => 'ewallet', 'supports_auto_refund' => false, 'supports_partial_refund' => false],
        ['code' => 'NEXCASH', 'label' => 'NexCash', 'category' => 'ewallet', 'supports_auto_refund' => false, 'supports_partial_refund' => false],
        // Cards (1)
        ['code' => 'CARDS', 'label' => 'Kartu Kredit/Debit', 'category' => 'card', 'supports_auto_refund' => true, 'supports_partial_refund' => true],
        // QR Code (1)
        ['code' => 'QRIS', 'label' => 'QRIS', 'category' => 'qr_code', 'supports_auto_refund' => true, 'supports_partial_refund' => false],
        // Virtual Accounts (13)
        ['code' => 'BCA_VIRTUAL_ACCOUNT', 'label' => 'Virtual Account BCA', 'category' => 'virtual_account', 'supports_auto_refund' => false, 'supports_partial_refund' => false],
        ['code' => 'MANDIRI_VIRTUAL_ACCOUNT', 'label' => 'Virtual Account Mandiri', 'category' => 'virtual_account', 'supports_auto_refund' => false, 'supports_partial_refund' => false],
        ['code' => 'BNI_VIRTUAL_ACCOUNT', 'label' => 'Virtual Account BNI', 'category' => 'virtual_account', 'supports_auto_refund' => false, 'supports_partial_refund' => false],
        ['code' => 'BRI_VIRTUAL_ACCOUNT', 'label' => 'Virtual Account BRI', 'category' => 'virtual_account', 'supports_auto_refund' => false, 'supports_partial_refund' => false],
        ['code' => 'PERMATA_VIRTUAL_ACCOUNT', 'label' => 'Virtual Account Permata', 'category' => 'virtual_account', 'supports_auto_refund' => false, 'supports_partial_refund' => false],
        ['code' => 'BSI_VIRTUAL_ACCOUNT', 'label' => 'Virtual Account BSI', 'category' => 'virtual_account', 'supports_auto_refund' => false, 'supports_partial_refund' => false],
        ['code' => 'CIMB_VIRTUAL_ACCOUNT', 'label' => 'Virtual Account CIMB Niaga', 'category' => 'virtual_account', 'supports_auto_refund' => false, 'supports_partial_refund' => false],
        ['code' => 'BNC_VIRTUAL_ACCOUNT', 'label' => 'Virtual Account BNC', 'category' => 'virtual_account', 'supports_auto_refund' => false, 'supports_partial_refund' => false],
        ['code' => 'BJB_VIRTUAL_ACCOUNT', 'label' => 'Virtual Account BJB', 'category' => 'virtual_account', 'supports_auto_refund' => false, 'supports_partial_refund' => false],
        ['code' => 'BSS_VIRTUAL_ACCOUNT', 'label' => 'Virtual Account Sahabat Sampoerna', 'category' => 'virtual_account', 'supports_auto_refund' => false, 'supports_partial_refund' => false],
        ['code' => 'HANA_VIRTUAL_ACCOUNT', 'label' => 'Virtual Account Hana', 'category' => 'virtual_account', 'supports_auto_refund' => false, 'supports_partial_refund' => false],
        ['code' => 'MUAMALAT_VIRTUAL_ACCOUNT', 'label' => 'Virtual Account Muamalat', 'category' => 'virtual_account', 'supports_auto_refund' => false, 'supports_partial_refund' => false],
        ['code' => 'INA_VIRTUAL_ACCOUNT', 'label' => 'Virtual Account Bank Ina', 'category' => 'virtual_account', 'supports_auto_refund' => false, 'supports_partial_refund' => false],
        // Direct Debit (2)
        ['code' => 'BRI_DIRECT_DEBIT', 'label' => 'Direct Debit BRI', 'category' => 'direct_debit', 'supports_auto_refund' => true, 'supports_partial_refund' => false],
        ['code' => 'DD_MANDIRI', 'label' => 'Direct Debit Mandiri', 'category' => 'direct_debit', 'supports_auto_refund' => false, 'supports_partial_refund' => false],
        // Retail / Over-the-Counter (2)
        ['code' => 'ALFAMART', 'label' => 'Alfamart', 'category' => 'over_the_counter', 'supports_auto_refund' => false, 'supports_partial_refund' => false],
        ['code' => 'INDOMARET', 'label' => 'Indomaret', 'category' => 'over_the_counter', 'supports_auto_refund' => false, 'supports_partial_refund' => false],
        // PayLater (4)
        ['code' => 'AKULAKU', 'label' => 'Akulaku', 'category' => 'paylater', 'supports_auto_refund' => true, 'supports_partial_refund' => true],
        ['code' => 'ATOME', 'label' => 'Atome', 'category' => 'paylater', 'supports_auto_refund' => true, 'supports_partial_refund' => true],
        ['code' => 'INDODANA', 'label' => 'Indodana', 'category' => 'paylater', 'supports_auto_refund' => true, 'supports_partial_refund' => true],
        ['code' => 'KREDIVO', 'label' => 'Kredivo', 'category' => 'paylater', 'supports_auto_refund' => true, 'supports_partial_refund' => true],
    ];

    /**
     * All 32 canonical Xendit IDR channel codes.
     *
     * @return list<string>
     */
    public static function canonicalCodes(): array
    {
        return array_values(array_map(
            static fn (array $item): string => $item['code'],
            self::CANONICAL_CHANNELS
        ));
    }

    /**
     * Default active channels from config/xendit.php (falling back to all 32 if unset).
     *
     * @return list<string>
     */
    public static function defaultActiveChannels(): array
    {
        $configured = config('xendit.default_active_payment_channels', []);
        $normalized = is_array($configured) ? self::sanitizeChannelList($configured) : [];

        return $normalized !== [] ? $normalized : self::canonicalCodes();
    }

    /**
     * Read custom active channel list directly from DB settings without stale caching.
     *
     * @return list<string>|null
     */
    public static function storedActiveChannels(): ?array
    {
        try {
            if (! Schema::hasTable('settings')) {
                return null;
            }

            $raw = Setting::query()
                ->where('key', self::ACTIVE_CHANNELS_SETTING_KEY)
                ->value('value');
        } catch (\Throwable) {
            return null;
        }

        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return null;
        }

        $normalized = self::sanitizeChannelList($decoded);

        return $normalized !== [] ? $normalized : null;
    }

    /**
     * Resolve active channels with strict precedence:
     * override -> DB settings -> env config -> default active channels.
     *
     * @param  list<string>|null  $overrideChannels
     * @return array{source: 'override'|'database'|'env'|'default', channels: list<string>}
     */
    public static function activeChannelsWithSource(?array $overrideChannels = null): array
    {
        if ($overrideChannels !== null) {
            $normalizedOverride = self::sanitizeChannelList($overrideChannels);
            if ($normalizedOverride !== []) {
                return ['source' => 'override', 'channels' => $normalizedOverride];
            }
        }

        $stored = self::storedActiveChannels();
        if ($stored !== null && $stored !== []) {
            return ['source' => 'database', 'channels' => $stored];
        }

        $envChannels = config('xendit.allowed_payment_channels', []);
        if (is_array($envChannels)) {
            $normalizedEnv = self::sanitizeChannelList($envChannels);
            if ($normalizedEnv !== []) {
                return ['source' => 'env', 'channels' => $normalizedEnv];
            }
        }

        return ['source' => 'default', 'channels' => self::defaultActiveChannels()];
    }

    /**
     * Full 32-channel catalog grouped by 7 categories for the Admin Finance panel.
     *
     * @param  list<string>|null  $activeChannels
     * @return list<array<string, mixed>>
     */
    public static function adminCatalog(?array $activeChannels = null): array
    {
        $active = $activeChannels !== null
            ? self::sanitizeChannelList($activeChannels)
            : self::activeChannelsWithSource()['channels'];
        $activeLookup = array_flip($active);

        $categoryMeta = [
            'qr_code' => 'QR Code',
            'card' => 'Kartu Kredit/Debit',
            'ewallet' => 'E-Wallet',
            'virtual_account' => 'Virtual Account',
            'direct_debit' => 'Direct Debit',
            'over_the_counter' => 'Gerai Retail',
            'paylater' => 'PayLater',
        ];

        $grouped = [];
        foreach ($categoryMeta as $key => $title) {
            $grouped[$key] = [
                'key' => $key,
                'label' => $title,
                'channels' => [],
            ];
        }

        foreach (self::CANONICAL_CHANNELS as $item) {
            $capability = $item['supports_auto_refund']
                ? ($item['supports_partial_refund'] ? 'full_and_partial' : 'full_only')
                : 'wallet_only';
            $capabilityLabel = match ($capability) {
                'full_and_partial' => 'Auto-refund penuh & parsial',
                'full_only' => 'Auto-refund penuh saja',
                default => 'Saldo BimbelKu (instan)',
            };

            $grouped[$item['category']]['channels'][] = [
                'code' => $item['code'],
                'label' => $item['label'],
                'public_label' => self::publicCheckoutLabel($item['code'], $item['label']),
                'category' => $item['category'],
                'supports_auto_refund' => $item['supports_auto_refund'],
                'supports_partial_refund' => $item['supports_partial_refund'],
                'is_sandbox_only' => in_array($item['code'], self::SANDBOX_ONLY_CHANNELS, true),
                'enabled' => isset($activeLookup[$item['code']]),
                'refund_capability' => $capability,
                'refund_capability_label' => $capabilityLabel,
            ];
        }

        return array_values($grouped);
    }

    /**
     * Build dynamic refund-channel policy payload for checkout & order status
     * without making blocking external HTTP calls.
     *
     * @param  list<string>|null  $allowedChannels
     * @return array<string, mixed>
     */
    public static function checkoutPolicy(?array $allowedChannels = null, ?string $settledChannelCode = null, ?string $paymentProvider = 'xendit'): array
    {
        $settledCanonical = self::isSpecific($settledChannelCode) ? self::canonicalCode($settledChannelCode) : null;

        if ($settledCanonical !== null) {
            $matched = collect(self::CANONICAL_CHANNELS)
                ->filter(fn (array $item) => self::canonicalCode($item['code']) === $settledCanonical);
            $channels = $matched->isNotEmpty() ? $matched : collect(self::CANONICAL_CHANNELS);

            $autoRefundChannels = $channels
                ->where('supports_auto_refund', true)
                ->map(fn (array $item) => [
                    'code' => $item['code'],
                    'label' => $item['label'],
                    'category' => $item['category'],
                    'supports_partial_refund' => $item['supports_partial_refund'],
                ])
                ->values()
                ->all();

            $walletRefundChannels = $channels
                ->where('supports_auto_refund', false)
                ->map(fn (array $item) => [
                    'code' => $item['code'],
                    'label' => $item['label'],
                    'category' => $item['category'],
                ])
                ->values()
                ->all();

            return [
                'mode' => 'settled_channel',
                'config_source' => 'settled',
                'settled_channel_code' => trim((string) $settledChannelCode),
                'auto_refund_channels' => $autoRefundChannels,
                'wallet_refund_channels' => $walletRefundChannels,
                'auto_refund_summary' => null,
                'wallet_refund_summary' => null,
                'refund_policy_note' => self::refundPolicyNote($settledChannelCode, $paymentProvider),
            ];
        }

        $resolved = self::activeChannelsWithSource($allowedChannels);
        $activeLookup = array_flip($resolved['channels']);
        $hasGopay = isset($activeLookup['GOPAY']);

        $publicChannels = collect(self::CANONICAL_CHANNELS)
            ->filter(function (array $item) use ($activeLookup, $hasGopay): bool {
                if (! isset($activeLookup[$item['code']])) {
                    return false;
                }
                if (in_array($item['code'], self::SANDBOX_ONLY_CHANNELS, true)) {
                    return false;
                }
                if ($hasGopay && $item['code'] === 'GOPAY_RECURRING') {
                    return false;
                }

                return true;
            })
            ->map(function (array $item): array {
                $item['public_label'] = self::publicCheckoutLabel($item['code'], $item['label']);

                return $item;
            })
            ->values();

        $autoOrder = [
            'QRIS' => 1,
            'CARDS' => 2,
            'GOPAY' => 3,
            'GOPAY_RECURRING' => 4,
            'DANA' => 5,
            'SHOPEEPAY' => 6,
            'LINKAJA' => 7,
            'JENIUSPAY' => 8,
            'BRI_DIRECT_DEBIT' => 9,
            'AKULAKU' => 10,
            'ATOME' => 11,
            'INDODANA' => 12,
            'KREDIVO' => 13,
        ];

        $sortedAuto = $publicChannels
            ->where('supports_auto_refund', true)
            ->sortBy(fn (array $item): int => $autoOrder[$item['code']] ?? 99)
            ->values();

        $autoRefundChannels = $sortedAuto
            ->map(fn (array $item) => [
                'code' => $item['code'],
                'label' => $item['public_label'],
                'category' => $item['category'],
                'supports_partial_refund' => $item['supports_partial_refund'],
            ])
            ->values()
            ->all();

        $walletRefundChannels = $publicChannels
            ->where('supports_auto_refund', false)
            ->map(fn (array $item) => [
                'code' => $item['code'],
                'label' => $item['public_label'],
                'category' => $item['category'],
            ])
            ->values()
            ->all();

        $autoLabels = $sortedAuto->pluck('public_label')->values()->all();
        $fullOnlyLabels = $sortedAuto
            ->where('supports_partial_refund', false)
            ->pluck('public_label')
            ->values()
            ->all();

        $autoRefundSummary = null;
        if ($autoLabels !== []) {
            $autoRefundSummary = self::formatIndonesianList($autoLabels);
            if ($fullOnlyLabels !== []) {
                $autoRefundSummary .= ' (khusus '.self::formatIndonesianList($fullOnlyLabels).' hanya mendukung auto-refund pembatalan penuh 100%; pengembalian sisa sesi di tengah paket otomatis masuk ke Saldo BimbelKu).';
            } else {
                $autoRefundSummary .= '.';
            }
        }

        $walletCollection = $publicChannels->where('supports_auto_refund', false)->values();
        $vaCount = $walletCollection->where('category', 'virtual_account')->count();
        $walletOtherOrder = ['OVO' => 1, 'ASTRAPAY' => 2, 'DD_MANDIRI' => 3];
        $walletOtherLabels = $walletCollection
            ->filter(fn (array $item): bool => ! in_array($item['category'], ['virtual_account', 'over_the_counter'], true))
            ->sortBy(fn (array $item): int => $walletOtherOrder[$item['code']] ?? 99)
            ->pluck('public_label')
            ->values()
            ->all();
        $retailLabels = $walletCollection
            ->where('category', 'over_the_counter')
            ->pluck('public_label')
            ->values()
            ->all();

        $walletParts = [];
        if ($vaCount > 0) {
            $walletParts[] = "Virtual Account ({$vaCount} bank)";
        }
        foreach ($walletOtherLabels as $label) {
            $walletParts[] = $label;
        }
        if ($retailLabels !== []) {
            $walletParts[] = 'Gerai Retail ('.implode(', ', $retailLabels).')';
        }

        $walletRefundSummary = $walletParts !== []
            ? self::formatIndonesianList($walletParts).' (tidak mendukung auto-refund ke penyedia asal; dana dikembalikan 100% secara instan ke Saldo BimbelKu).'
            : null;

        $policyNote = $fullOnlyLabels !== []
            ? 'Auto-refund ke metode asal berlaku untuk kanal bertanda otomatis; kanal lainnya (serta pengembalian sisa sesi di tengah paket pada '.self::formatIndonesianList($fullOnlyLabels).') dikembalikan instan ke Saldo BimbelKu.'
            : 'Auto-refund ke metode asal berlaku untuk kanal bertanda otomatis; kanal lainnya dikembalikan instan ke Saldo BimbelKu.';

        return [
            'mode' => 'configured_channels',
            'config_source' => $resolved['source'],
            'settled_channel_code' => null,
            'auto_refund_channels' => $autoRefundChannels,
            'wallet_refund_channels' => $walletRefundChannels,
            'auto_refund_summary' => $autoRefundSummary,
            'wallet_refund_summary' => $walletRefundSummary,
            'refund_policy_note' => $policyNote,
        ];
    }

    /**
     * @param  array<int, mixed>  $values
     * @return list<string>
     */
    private static function sanitizeChannelList(array $values): array
    {
        $valid = array_flip(self::canonicalCodes());
        $result = [];
        foreach ($values as $value) {
            if (! is_string($value)) {
                continue;
            }
            $canonical = self::canonicalCode($value);
            if ($canonical !== null && isset($valid[$canonical]) && ! in_array($canonical, $result, true)) {
                $result[] = $canonical;
            }
        }

        return $result;
    }

    private static function publicCheckoutLabel(string $code, string $defaultLabel): string
    {
        return match ($code) {
            'CARDS' => 'Kartu Kredit/Debit (nomor kartu)',
            'DD_MANDIRI' => 'Mandiri Direct Debit',
            'GOPAY_RECURRING' => 'GoPay',
            default => $defaultLabel,
        };
    }

    /**
     * @param  list<string>  $items
     */
    private static function formatIndonesianList(array $items): string
    {
        $count = count($items);
        if ($count === 0) {
            return '';
        }
        if ($count === 1) {
            return $items[0];
        }
        if ($count === 2) {
            return $items[0].' dan '.$items[1];
        }

        $last = array_pop($items);

        return implode(', ', $items).', dan '.$last;
    }

    /**
     * Map any supported alias (e.g. DD_BRI, BANK_MANDIRI, VISA, SHOPEE_PAY)
     * to its canonical code in CANONICAL_CHANNELS.
     */
    public static function canonicalCode(?string $raw): ?string
    {
        $channel = self::normalize($raw);
        if ($channel === null || in_array($channel, self::GENERIC, true)) {
            return null;
        }
        if (isset(self::BANKS[$channel])) {
            return match ($channel) {
                'CIMB_NIAGA' => 'CIMB_VIRTUAL_ACCOUNT',
                'BANK_INA' => 'INA_VIRTUAL_ACCOUNT',
                'SAHABAT_SAMPOERNA' => 'BSS_VIRTUAL_ACCOUNT',
                default => $channel.'_VIRTUAL_ACCOUNT',
            };
        }
        if (in_array($channel, self::CARDS, true)) {
            return 'CARDS';
        }
        if (in_array($channel, self::QRIS, true)) {
            return 'QRIS';
        }

        return match ($channel) {
            'SHOPEE_PAY' => 'SHOPEEPAY',
            'JENIUS_PAY' => 'JENIUSPAY',
            'DIRECT_DEBIT_BRI', 'DD_BRI' => 'BRI_DIRECT_DEBIT',
            'DC_MANDIRI', 'MANDIRI_DIRECT_DEBIT', 'DIRECT_DEBIT_MANDIRI' => 'DD_MANDIRI',
            default => $channel,
        };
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
            if (is_string($stored) && self::isSpecific($stored)) {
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
        if (str_starts_with($value, 'BANK_') && strlen($value) > 5) {
            $candidate = substr($value, 5);
            if (isset(self::BANKS[$candidate])) {
                $value = $candidate;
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
        foreach (['channel_code', 'payment_channel', 'gateway_channel', 'bank_code', 'ewallet_type', 'retail_outlet_name'] as $key) {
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
