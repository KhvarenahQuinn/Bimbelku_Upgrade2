<?php

namespace App\Services;

use App\Http\Controllers\Api\StudentPackageController;
use App\Models\GuestPackageOrder;
use App\Models\User;
use App\Support\EducationCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Menghubungkan dan mengklaim draf pesanan tamu ke akun murid yang emailnya sama.
 *
 * Penautan dan klaim hanya boleh terjadi setelah email akun terverifikasi dan akun aktif.
 */
class GuestPackageLinkService
{
    public function __construct(
        private readonly StudentPackageController $packages,
        private readonly HourlyRateService $rates,
        private readonly PackageCheckoutService $checkout,
        private readonly PrivateParticipantPricing $pricing,
    ) {}

    public function pendingCodeFor(?User $user): ?string
    {
        if (
            ! $user
            || $user->role !== 'student'
            || $user->status !== 'active'
            || ! $user->email_verified_at
        ) {
            return null;
        }

        $this->expireStaleDrafts();

        $guest = GuestPackageOrder::query()
            ->whereRaw('LOWER(email) = ?', [mb_strtolower(trim((string) $user->email))])
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();

        if (! $guest) {
            return null;
        }

        if (! $guest->student_id) {
            $guest->update(['student_id' => $user->id]);
        }

        return (string) $guest->code;
    }

    /**
     * Klaim draf pesanan tamu secara atomik ke akun murid terverifikasi.
     *
     * @return array<string, mixed>
     */
    public function claimForStudent(User $student, string $code): array
    {
        abort_unless($student->role === 'student' && $student->status === 'active', 403, 'Gunakan akun murid aktif.');
        abort_unless($student->email_verified_at, 403, 'Verifikasi email akun sebelum menghubungkan pesanan.');

        return DB::transaction(function () use ($student, $code) {
            $guest = GuestPackageOrder::query()->where('code', $code)->lockForUpdate()->firstOrFail();

            abort_unless(
                hash_equals(
                    mb_strtolower(trim((string) $guest->email)),
                    mb_strtolower(trim((string) $student->email)),
                ),
                403,
                'Email akun tidak sama dengan email pesanan.'
            );

            if ($guest->status === 'claimed' && $guest->student_id === $student->id && is_array($guest->result_snapshot)) {
                return $guest->result_snapshot;
            }

            abort_unless($guest->status === 'pending' && $guest->expires_at->isFuture(), 422, 'Draf pesanan sudah tidak aktif.');

            $payload = is_array($guest->payload) ? $guest->payload : [];
            $lockedStudent = User::query()->lockForUpdate()->findOrFail($student->id);
            $profileBackfill = [];

            if (($payload['learning_mode'] ?? null) === 'offline') {
                abort_unless($payload['location_consent'] ?? false, 422, 'Persetujuan lokasi diperlukan.');
                if (
                    $lockedStudent->latitude === null
                    && $lockedStudent->longitude === null
                    && blank($lockedStudent->address)
                    && filled($payload['address'] ?? null)
                    && isset($payload['latitude'], $payload['longitude'])
                ) {
                    $profileBackfill['address'] = $payload['address'];
                    $profileBackfill['maps_link'] = $payload['maps_link'] ?? null;
                    $profileBackfill['latitude'] = $payload['latitude'];
                    $profileBackfill['longitude'] = $payload['longitude'];
                    $profileBackfill['location_consent_at'] = now();
                }
            }

            if (
                blank($lockedStudent->student_education_level)
                && blank($lockedStudent->grade)
                && filled($payload['education_level'] ?? null)
                && filled($payload['grade'] ?? null)
                && EducationCatalog::supports((string) $payload['education_level'], (string) $payload['grade'])
            ) {
                $profileBackfill['student_education_level'] = (string) $payload['education_level'];
                $profileBackfill['grade'] = (string) $payload['grade'];
            }

            if (! empty($profileBackfill)) {
                $lockedStudent->update($profileBackfill);
                $student->refresh();
            }

            $quoteRequest = Request::create('/api/guest/packages/quote', 'POST', [
                'package_plan_id' => $payload['package_plan_id'],
                'education_level' => $payload['education_level'],
                'learning_mode' => $payload['learning_mode'],
                'duration_hours' => $payload['duration_hours'],
                'participant_count' => $payload['participant_count'] ?? 1,
                'subjects' => collect($payload['subjects'])->map(fn ($item) => [
                    'curriculum_subject_id' => $item['curriculum_subject_id'],
                    'session_count' => count($item['schedules']),
                ])->all(),
            ]);
            $currentAmount = (int) ($this->packages->previewPromotion($quoteRequest, $this->rates, $this->checkout, $this->pricing)->getData(true)['total_amount'] ?? 0);
            abort_unless($currentAmount === (int) $guest->quoted_total_amount, 409, 'Harga berubah sejak draf dibuat. Hubungi admin atau buat draf baru sebelum pembayaran.');

            $cleanPayload = Arr::except($payload, ['promotion_code', 'promotion_claim_id', 'renewal_of_id']);
            $claimRequest = Request::create('/api/student/packages', 'POST', $cleanPayload);
            $claimRequest->setUserResolver(static fn () => $student);

            $result = $this->packages->store($claimRequest, $this->rates, $this->checkout, $this->pricing)->getData(true);
            $guest->update([
                'status' => 'claimed',
                'student_id' => $student->id,
                'learning_package_id' => $result['data']['id'] ?? null,
                'result_snapshot' => $result,
                'claimed_at' => now(),
            ]);

            return $result;
        }, 3);
    }

    /**
     * Klaim otomatis draf pesanan tamu yang masih aktif ketika murid selesai verifikasi email.
     *
     * @return array<string, mixed>|null
     */
    public function autoClaimForVerifiedStudent(User $student, ?string $preferredCode = null): ?array
    {
        if (
            $student->role !== 'student'
            || $student->status !== 'active'
            || ! $student->email_verified_at
        ) {
            return null;
        }

        $this->expireStaleDrafts();

        $normalizedEmail = mb_strtolower(trim((string) $student->email));
        $trimmedCode = trim((string) $preferredCode);

        $guest = null;
        if ($trimmedCode !== '') {
            $guest = GuestPackageOrder::query()
                ->where('code', $trimmedCode)
                ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
                ->where('status', 'pending')
                ->where('expires_at', '>', now())
                ->first();
        }

        if (! $guest) {
            $guest = GuestPackageOrder::query()
                ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
                ->where('status', 'pending')
                ->where('expires_at', '>', now())
                ->latest('id')
                ->first();
        }

        if (! $guest) {
            return null;
        }

        $result = $this->claimForStudent($student, (string) $guest->code);

        return [
            'code' => (string) $guest->code,
            'learning_package_id' => $result['data']['id'] ?? null,
            'order' => $result['order'] ?? null,
        ];
    }

    private function expireStaleDrafts(): void
    {
        GuestPackageOrder::query()
            ->where('status', 'pending')
            ->where('expires_at', '<=', now())
            ->update(['status' => 'expired']);
    }
}
