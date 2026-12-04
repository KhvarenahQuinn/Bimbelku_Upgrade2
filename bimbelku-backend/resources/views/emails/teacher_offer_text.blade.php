Halo{{ filled($tutorName ?? null) ? ' ' . $tutorName : '' }},

Anda mendapatkan penawaran kelas baru di BimbelKu:
- Mata Pelajaran: {{ $subjectName }}
- Jenjang / Kelas: {{ $levelLabel }}
- Mode Belajar: {{ $learningModeLabel }}@if($learningModeLabel === 'Offline' && $distanceKm !== null) (estimasi jarak {{ number_format($distanceKm, 1, ',', '.') }} km)@endif
- Jadwal Kelas: {{ $scheduleWib }}
- Batas Respon: {{ $expiresAtWib }}

Buka halaman penawaran untuk menerima atau menolak sebelum batas waktu berakhir:
{!! $offerUrl !!}

Demi privasi murid, kontak dan detail alamat lengkap baru akan ditampilkan di dashboard setelah penawaran diterima.
