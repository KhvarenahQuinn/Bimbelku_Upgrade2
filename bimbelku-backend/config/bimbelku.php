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

    // Lamaran ulang tutor yang ditolak (users.status = 'rejected').
    // Pendaftaran pertama dihitung sebagai pengiriman #1.
    'teacher_max_submissions' => max(1, (int) env('TEACHER_MAX_SUBMISSIONS', 3)),
    'teacher_reapplication_cooldown_hours' => max(0, (int) env('TEACHER_REAPPLICATION_COOLDOWN_HOURS', 24)),
    'teacher_reapplication_min_gap_minutes' => max(0, (int) env('TEACHER_REAPPLICATION_MIN_GAP_MINUTES', 30)),
    // Token hanya berlaku untuk mengirim dokumen ulang, bukan sesi aplikasi.
    'teacher_reapplication_token_minutes' => max(5, (int) env('TEACHER_REAPPLICATION_TOKEN_MINUTES', 30)),
];
