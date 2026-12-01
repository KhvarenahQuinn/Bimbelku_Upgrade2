<?php

return [
    // Gunakan variabel khusus untuk identitas admin utama. SEED_ADMIN_EMAIL
    // dipertahankan sebagai fallback agar instalasi lama tetap kompatibel.
    // SEED_ADMIN_PASSWORD sengaja tidak dimasukkan agar tidak ikut terserialisasi
    // ke bootstrap/cache/config.php saat config:cache aktif.
    'primary_admin_email' => mb_strtolower(trim((string) env(
        'PRIMARY_ADMIN_EMAIL',
        env('SEED_ADMIN_EMAIL', '')
    ))),
    'seed_admin_email' => mb_strtolower(trim((string) env('SEED_ADMIN_EMAIL', ''))),
    'seed_demo_users' => filter_var(env('SEED_DEMO_USERS', false), FILTER_VALIDATE_BOOLEAN),
];
