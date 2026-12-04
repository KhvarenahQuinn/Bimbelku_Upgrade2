@extends('emails.layouts.base')

@section('title', 'Penawaran Kelas Baru — BimbelKu')

@section('preheader')
    <meta name="preheader" content="Ada penawaran kelas {{ $subjectName }} ({{ $learningModeLabel }}). Jawab sebelum {{ $expiresAtWib }}.">
@endsection

@section('content')
    <p style="margin:0 0 16px; font-size:16px; color:#0f172a">Halo{{ filled($tutorName ?? null) ? ' ' . $tutorName : '' }},</p>

    <p style="margin:0 0 20px; font-size:15px; color:#334155">Anda mendapatkan penawaran kelas baru di BimbelKu. Berikut ringkasan jadwalnya:</p>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 24px; border:1px solid #e2e8f0; border-radius:8px; border-collapse:separate; background:#f8fafc">
        <tr>
            <td style="padding:12px 16px; font-size:14px; color:#475569; border-bottom:1px solid #e2e8f0; width:38%">Mata Pelajaran</td>
            <td style="padding:12px 16px; font-size:14px; color:#0f172a; font-weight:600; border-bottom:1px solid #e2e8f0">{{ $subjectName }}</td>
        </tr>
        <tr>
            <td style="padding:12px 16px; font-size:14px; color:#475569; border-bottom:1px solid #e2e8f0">Jenjang / Kelas</td>
            <td style="padding:12px 16px; font-size:14px; color:#0f172a; border-bottom:1px solid #e2e8f0">{{ $levelLabel }}</td>
        </tr>
        <tr>
            <td style="padding:12px 16px; font-size:14px; color:#475569; border-bottom:1px solid #e2e8f0">Mode Belajar</td>
            <td style="padding:12px 16px; font-size:14px; color:#0f172a; border-bottom:1px solid #e2e8f0">{{ $learningModeLabel }}@if($learningModeLabel === 'Offline' && $distanceKm !== null) (estimasi jarak {{ number_format($distanceKm, 1, ',', '.') }} km)@endif</td>
        </tr>
        <tr>
            <td style="padding:12px 16px; font-size:14px; color:#475569; border-bottom:1px solid #e2e8f0">Jadwal Kelas</td>
            <td style="padding:12px 16px; font-size:14px; color:#0f172a; border-bottom:1px solid #e2e8f0">{{ $scheduleWib }}</td>
        </tr>
        <tr>
            <td style="padding:12px 16px; font-size:14px; color:#475569">Batas Respon</td>
            <td style="padding:12px 16px; font-size:14px; color:#c2410c; font-weight:600">{{ $expiresAtWib }}</td>
        </tr>
    </table>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:24px 0">
        <tr>
            <td style="text-align:center">
                <a href="{{ $offerUrl }}" style="display:inline-block; background:#ea580c; color:#ffffff; font-weight:600; font-size:15px; text-decoration:none; padding:14px 28px; border-radius:8px; border:0">Lihat Penawaran Kelas</a>
            </td>
        </tr>
    </table>

    <p style="margin:0 0 16px; font-size:13px; color:#475569">Atau salin tautan ini ke browser Anda:<br><a href="{{ $offerUrl }}" style="color:#ea580c; word-break:break-all">{{ $offerUrl }}</a></p>

    <p style="margin:0; font-size:13px; color:#64748b">Demi privasi murid, kontak dan detail alamat lengkap baru akan ditampilkan di dashboard setelah penawaran diterima.</p>
@endsection
