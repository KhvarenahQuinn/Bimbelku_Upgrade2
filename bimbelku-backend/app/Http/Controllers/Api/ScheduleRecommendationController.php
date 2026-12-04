<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BookingRequest;
use App\Models\CurriculumSubject;
use App\Models\LearningTimeSlot;
use App\Models\PackageSession;
use App\Models\PackageSubject;
use App\Models\Setting;
use App\Models\User;
use App\Services\TeacherMatchingService;
use App\Support\EducationCatalog;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

class ScheduleRecommendationController extends Controller
{
    public const PLATFORM_MAX_OFFLINE_RADIUS_KM = 12;

    private const NEAREST_DATE_LOOKAHEAD_DAYS = 14;

    public function __invoke(Request $request, TeacherMatchingService $matchingService)
    {
        $isPost = $request->isMethod('post');

        if ($request->has('weekdays') && is_string($request->input('weekdays'))) {
            $parsedWeekdays = array_values(array_filter(
                array_map('trim', explode(',', (string) $request->input('weekdays'))),
                static fn (string $value): bool => $value !== ''
            ));
            $request->merge(['weekdays' => $parsedWeekdays]);
        }

        $validated = $request->validate([
            'curriculum_subject_id' => ['required', 'integer', 'exists:curriculum_subjects,id'],
            'education_level' => ['required', Rule::in(EducationCatalog::LEVELS)],
            'grade' => [$isPost ? 'required' : 'nullable', 'string', 'max:100'],
            'learning_mode' => ['required', Rule::in(['online', 'offline'])],
            'duration_hours' => [$isPost ? 'required' : 'nullable', 'integer', Rule::in([1, 2])],
            'schedule_start_date' => [$isPost ? 'required' : 'nullable', 'date_format:Y-m-d'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'weekdays' => [$isPost ? 'required' : 'nullable', 'array', 'min:1', 'max:4'],
            'weekdays.*' => ['required', 'integer', 'between:1,7', 'distinct'],
            'session_count' => [$isPost ? 'required' : 'nullable', 'integer', 'between:1,60'],
            'current_time' => ['nullable', 'date_format:H:i'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $timezone = config('app.timezone', 'Asia/Jakarta');
        $student = $request->user();
        $learningMode = $validated['learning_mode'];

        $latitude = array_key_exists('latitude', $validated) && $validated['latitude'] !== null
            ? (float) $validated['latitude']
            : ($student?->latitude !== null ? (float) $student->latitude : null);
        $longitude = array_key_exists('longitude', $validated) && $validated['longitude'] !== null
            ? (float) $validated['longitude']
            : ($student?->longitude !== null ? (float) $student->longitude : null);

        if ($learningMode === 'offline') {
            abort_if(
                $latitude === null || $longitude === null,
                422,
                $student !== null
                    ? 'Lengkapi titik lokasi profil sebelum meminta rekomendasi jadwal offline.'
                    : 'Koordinat lokasi wajib diisi untuk memeriksa rekomendasi jadwal offline.'
            );
        }

        $subject = CurriculumSubject::query()
            ->where('is_active', true)
            ->findOrFail($validated['curriculum_subject_id']);

        $maxRadiusKm = $this->platformMaxOfflineRadiusKm();
        $duration = (int) ($validated['duration_hours'] ?? 1);
        $sessionCount = (int) ($validated['session_count'] ?? 1);
        $grade = (string) ($validated['grade'] ?? '');
        $requestedDate = $validated['schedule_start_date']
            ?? $validated['date']
            ?? now($timezone)->addDay()->toDateString();

        $weekdays = ! empty($validated['weekdays'])
            ? collect($validated['weekdays'])->map(fn ($day) => (int) $day)->unique()->sort()->values()->all()
            : [Carbon::createFromFormat('Y-m-d', $requestedDate, $timezone)->dayOfWeekIso];

        $leadHours = min(72, max(1, (int) (
            Setting::query()->where('key', 'booking_lead_hours')->value('value') ?? 24
        )));
        $threshold = now($timezone)->addHours($leadHours);
        $preferredMinutes = $this->minutes($validated['current_time'] ?? '18:00');

        $nearbyTutors = $this->activeMatchingTutors(
            $subject,
            $validated['education_level'],
            $learningMode,
            $latitude,
            $longitude,
            $maxRadiusKm
        );
        $nearbyTutorCount = $nearbyTutors->count();

        $activeTimeSlots = LearningTimeSlot::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('start_time')
            ->get();

        $evaluatedSlots = $activeTimeSlots
            ->map(function (LearningTimeSlot $slot) use (
                $validated,
                $student,
                $subject,
                $grade,
                $learningMode,
                $latitude,
                $longitude,
                $maxRadiusKm,
                $duration,
                $requestedDate,
                $weekdays,
                $sessionCount,
                $threshold,
                $matchingService,
                $preferredMinutes
            ) {
                $time = substr((string) $slot->start_time, 0, 5);
                if (substr($time, 3, 2) !== '00' || $this->minutes($time) + ($duration * 60) > 23 * 60) {
                    return null;
                }

                $starts = $this->buildStarts(
                    $requestedDate,
                    $weekdays,
                    $sessionCount,
                    $time
                );
                if ($starts->isEmpty() || $starts->first()->lt($threshold)) {
                    return null;
                }

                $preview = $this->buildPreviewRequest(
                    studentId: $student?->id ?? 0,
                    subject: $subject,
                    educationLevel: $validated['education_level'],
                    grade: $grade,
                    learningMode: $learningMode,
                    duration: $duration,
                    starts: $starts,
                    latitude: $latitude,
                    longitude: $longitude,
                    maxRadiusKm: $maxRadiusKm
                );

                $candidateCount = $matchingService->availableCandidateCountForPreview($preview);

                return [
                    'time' => $time,
                    'candidate_count' => $candidateCount,
                    'availability' => $this->availabilityLabel($candidateCount),
                    'schedules' => $starts->map(fn (Carbon $start) => $start->format('Y-m-d\TH:i'))->all(),
                    'distance_from_current_minutes' => abs($this->minutes($time) - $preferredMinutes),
                ];
            })
            ->filter()
            ->sort(function (array $a, array $b) {
                $candidateOrder = $b['candidate_count'] <=> $a['candidate_count'];

                return $candidateOrder !== 0
                    ? $candidateOrder
                    : ($a['distance_from_current_minutes'] <=> $b['distance_from_current_minutes']);
            })
            ->map(function (array $item) {
                unset($item['distance_from_current_minutes']);

                return $item;
            })
            ->values();

        $recommendations = $evaluatedSlots->take(3)->values();
        $slots = $evaluatedSlots
            ->filter(fn (array $item) => $item['candidate_count'] > 0)
            ->take(3)
            ->values();

        $nearestAvailableDate = null;
        if ($nearbyTutorCount > 0 && $slots->isEmpty()) {
            $nearestAvailableDate = $this->findNearestAvailableDate(
                nearbyTutors: $nearbyTutors,
                activeTimeSlots: $activeTimeSlots,
                matchingService: $matchingService,
                studentId: $student?->id ?? 0,
                subject: $subject,
                educationLevel: $validated['education_level'],
                grade: $grade,
                learningMode: $learningMode,
                duration: $duration,
                requestedDate: $requestedDate,
                threshold: $threshold,
                latitude: $latitude,
                longitude: $longitude,
                maxRadiusKm: $maxRadiusKm,
                timezone: $timezone
            );
        }

        return response()->json([
            'mode' => 'preserve_days',
            'weekdays' => $weekdays,
            'lead_hours' => $leadHours,
            'max_radius_km' => $maxRadiusKm,
            'nearby_tutor_count' => $nearbyTutorCount,
            'slots' => $slots,
            'nearest_available_date' => $nearestAvailableDate,
            'recommendations' => $recommendations,
            'message' => $slots->isNotEmpty()
                ? 'Rekomendasi mempertahankan hari pilihanmu dan memeriksa guru yang sama untuk seluruh sesi.'
                : 'Belum ada guru yang terlihat untuk pola hari ini. Kamu tetap dapat memakai jadwalmu atau mencoba alternatif hari secara terpisah.',
        ]);
    }

    private function platformMaxOfflineRadiusKm(): int
    {
        $configured = Setting::query()
            ->where('key', 'max_offline_radius_km')
            ->value('value');

        if ($configured === null) {
            return self::PLATFORM_MAX_OFFLINE_RADIUS_KM;
        }

        return max(1, min(self::PLATFORM_MAX_OFFLINE_RADIUS_KM, (int) $configured));
    }

    private function activeMatchingTutors(
        CurriculumSubject $subject,
        string $educationLevel,
        string $learningMode,
        ?float $latitude,
        ?float $longitude,
        int $maxRadiusKm
    ): Collection {
        $modeColumn = $learningMode === 'offline' ? 'is_offline' : 'is_online';

        $query = User::query()
            ->where('role', 'teacher')
            ->where('status', 'active')
            ->whereHas('teacherProfile', function ($profiles) {
                $profiles->whereNotNull('verified_at')
                    ->where('is_accepting_requests', true)
                    ->where(function ($cooldown) {
                        $cooldown->whereNull('suspended_until')
                            ->orWhere('suspended_until', '<=', now());
                    });
            })
            ->whereHas('teacherProfile.subjects', function ($subjects) use ($subject, $educationLevel, $modeColumn) {
                $subjects->where(function ($identity) use ($subject) {
                    $identity->where('curriculum_subject_id', $subject->id)
                        ->orWhere(function ($legacy) use ($subject) {
                            $legacy->whereNull('curriculum_subject_id')
                                ->where('name', $subject->name);
                        });
                })
                    ->where('is_active', true)
                    ->where($modeColumn, true)
                    ->where('is_private_active', true)
                    ->where(function ($levels) use ($educationLevel) {
                        $levels->whereNull('levels')
                            ->orWhereJsonContains('levels', $educationLevel);
                    });
            })
            ->with([
                'teacherProfile:id,user_id,latitude,longitude,max_travel_km',
                'availabilities',
            ]);

        if ($learningMode === 'offline' && $latitude !== null && $longitude !== null) {
            $latitudeDelta = $maxRadiusKm / 111;
            $longitudeScale = max(0.2, abs(cos(deg2rad($latitude))));
            $longitudeDelta = $maxRadiusKm / (111 * $longitudeScale);

            $query->whereHas('teacherProfile', function ($profiles) use (
                $latitude,
                $longitude,
                $latitudeDelta,
                $longitudeDelta
            ) {
                $profiles
                    ->whereBetween('latitude', [$latitude - $latitudeDelta, $latitude + $latitudeDelta])
                    ->whereBetween('longitude', [$longitude - $longitudeDelta, $longitude + $longitudeDelta]);
            });
        }

        $tutors = $query->limit(500)->get();

        if ($learningMode !== 'offline') {
            return $tutors->values();
        }

        return $tutors->filter(function (User $teacher) use ($latitude, $longitude, $maxRadiusKm) {
            $profile = $teacher->teacherProfile;
            if (
                $latitude === null
                || $longitude === null
                || $profile?->latitude === null
                || $profile?->longitude === null
            ) {
                return false;
            }

            $distance = $this->distanceKm(
                $latitude,
                $longitude,
                (float) $profile->latitude,
                (float) $profile->longitude
            );
            $effectiveRadius = min(
                $maxRadiusKm,
                max(1, (int) ($profile->max_travel_km ?: $maxRadiusKm))
            );

            return $distance <= $effectiveRadius;
        })->values();
    }

    private function findNearestAvailableDate(
        Collection $nearbyTutors,
        Collection $activeTimeSlots,
        TeacherMatchingService $matchingService,
        int $studentId,
        CurriculumSubject $subject,
        string $educationLevel,
        string $grade,
        string $learningMode,
        int $duration,
        string $requestedDate,
        Carbon $threshold,
        ?float $latitude,
        ?float $longitude,
        int $maxRadiusKm,
        string $timezone
    ): ?string {
        $baseDate = Carbon::createFromFormat('Y-m-d', $requestedDate, $timezone)->startOfDay();
        $dayMap = [
            1 => 'Senin',
            2 => 'Selasa',
            3 => 'Rabu',
            4 => 'Kamis',
            5 => 'Jumat',
            6 => 'Sabtu',
            7 => 'Minggu',
        ];

        for ($offset = 1; $offset <= self::NEAREST_DATE_LOOKAHEAD_DAYS; $offset++) {
            $candidateDate = $baseDate->copy()->addDays($offset);
            $dayName = $dayMap[$candidateDate->dayOfWeekIso];

            $tutorsForDay = $nearbyTutors->filter(function (User $teacher) use ($dayName) {
                return $teacher->availabilities->contains(
                    fn ($availability) => $availability->day === $dayName && $availability->is_active
                );
            });

            if ($tutorsForDay->isEmpty()) {
                continue;
            }

            foreach ($activeTimeSlots as $slot) {
                $time = substr((string) $slot->start_time, 0, 5);
                if (substr($time, 3, 2) !== '00' || $this->minutes($time) + ($duration * 60) > 23 * 60) {
                    continue;
                }

                $startAt = Carbon::createFromFormat(
                    'Y-m-d H:i',
                    $candidateDate->toDateString().' '.$time,
                    $timezone
                );
                if ($startAt->lt($threshold)) {
                    continue;
                }

                $endTime = $startAt->copy()->addHours($duration)->format('H:i');
                $potentiallyCovered = $tutorsForDay->contains(function (User $teacher) use ($dayName, $time, $endTime) {
                    $availability = $teacher->availabilities->first(
                        fn ($item) => $item->day === $dayName && $item->is_active
                    );

                    return $availability?->covers($time, $endTime) ?? false;
                });

                if (! $potentiallyCovered) {
                    continue;
                }

                $preview = $this->buildPreviewRequest(
                    studentId: $studentId,
                    subject: $subject,
                    educationLevel: $educationLevel,
                    grade: $grade,
                    learningMode: $learningMode,
                    duration: $duration,
                    starts: collect([$startAt]),
                    latitude: $latitude,
                    longitude: $longitude,
                    maxRadiusKm: $maxRadiusKm
                );

                if ($matchingService->availableCandidateCountForPreview($preview) > 0) {
                    return $candidateDate->toDateString();
                }
            }
        }

        return null;
    }

    private function buildPreviewRequest(
        int $studentId,
        CurriculumSubject $subject,
        string $educationLevel,
        string $grade,
        string $learningMode,
        int $duration,
        Collection $starts,
        ?float $latitude,
        ?float $longitude,
        int $maxRadiusKm
    ): BookingRequest {
        $firstStart = $starts->first();
        $preview = new BookingRequest;
        $preview->forceFill([
            'student_id' => $studentId,
            'package_subject_id' => -1,
            'curriculum_subject_id' => $subject->id,
            'subject_name' => $subject->name,
            'education_level' => $educationLevel,
            'grade' => $grade,
            'learning_mode' => $learningMode,
            'class_type' => 'private',
            'scheduled_date' => $firstStart->toDateString(),
            'start_time' => $firstStart->format('H:i:s'),
            'end_time' => $firstStart->copy()->addHours($duration)->format('H:i:s'),
            'duration_hours' => $duration,
            'latitude' => $learningMode === 'offline' ? $latitude : null,
            'longitude' => $learningMode === 'offline' ? $longitude : null,
            'search_radius_km' => $learningMode === 'offline' ? $maxRadiusKm : null,
        ]);

        $packageSubject = new PackageSubject;
        $packageSubject->setRelation('sessions', $starts->values()->map(
            fn (Carbon $start, int $index) => (new PackageSession)->forceFill([
                'sequence' => $index + 1,
                'scheduled_start_at' => $start,
                'scheduled_end_at' => $start->copy()->addHours($duration),
            ])
        ));
        $preview->setRelation('packageSubject', $packageSubject);

        return $preview;
    }

    private function buildStarts(string $date, array $weekdays, int $count, string $time): Collection
    {
        $timezone = config('app.timezone', 'Asia/Jakarta');
        $cursor = Carbon::createFromFormat('Y-m-d H:i', $date.' '.$time, $timezone);
        $selectedDays = collect($weekdays)->map(fn ($day) => (int) $day)->unique();
        $starts = collect();
        $guard = 0;

        while ($starts->count() < $count && $guard < 730) {
            if ($selectedDays->contains($cursor->dayOfWeekIso)) {
                $starts->push($cursor->copy());
            }
            $cursor->addDay();
            $guard++;
        }

        return $starts;
    }

    private function minutes(string $time): int
    {
        [$hour, $minute] = array_map('intval', explode(':', $time));

        return ($hour * 60) + $minute;
    }

    private function availabilityLabel(int $count): string
    {
        return match (true) {
            $count >= 6 => 'very_high',
            $count >= 3 => 'high',
            $count >= 1 => 'limited',
            default => 'unavailable',
        };
    }

    private function distanceKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $earthRadius = 6371;
        $latDelta = deg2rad($lat2 - $lat1);
        $lonDelta = deg2rad($lon2 - $lon1);
        $a = sin($latDelta / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($lonDelta / 2) ** 2;

        return round($earthRadius * 2 * atan2(sqrt($a), sqrt(1 - $a)), 2);
    }
}
