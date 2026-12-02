<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Kanal pembayaran yang benar-benar dipakai (GOPAY, QRIS, BCA, ...).
     *
     * Webhook menyimpan payload penuh di payment_gateway_events, tetapi order
     * yang selesai lewat return/polling tidak pernah punya baris event. Tanpa
     * kolom ini kuitansi order tersebut jatuh ke label generik
     * "Xendit (Pembayaran Otomatis)" walau murid membayar dengan GoPay.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (! Schema::hasColumn('orders', 'gateway_channel_code')) {
                $table->string('gateway_channel_code', 40)->nullable()->after('gateway_status');
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (Schema::hasColumn('orders', 'gateway_channel_code')) {
                $table->dropColumn('gateway_channel_code');
            }
        });
    }
};
