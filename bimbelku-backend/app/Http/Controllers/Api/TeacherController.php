<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\CurriculumSubject;
use App\Models\Notification;
use App\Models\Payout;
use App\Models\Setting;
use App\Models\TeacherPayoutRequest;
use App\Models\TeacherProfile;
use App\Models\TeacherSubject;
use App\Models\User;
use App\Services\BankAccountNameVerifier;
use App\Services\OneTimeCodeService;
use App\Services\TeacherMatchingService;
use App\Services\TeacherOfferReleaseService;
use App\Services\TeacherPayoutService;
use App\Services\UploadSecurityService;
use App\Support\EducationCatalog;
use App\Support\PublicMedia;
use App\Support\XenditPayoutChannelCatalog;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class TeacherController extends Controller
{
    // ==========================================
    // 1. DATA PROFIL GURU (DASHBOARD)
    // ==========================================
    public function getProfile(Request $request)
    {
        $user = Auth::user()->fresh();

        $profile = $user->teacherProfile;

        if (! $profile) {
            $profile = TeacherProfile::firstOrCreate(['user_id' => $user->id]);
        }

        $profile->load('subjects');

        $inferredChannel = $profile->payout_channel_code ?: XenditPayoutChannelCatalog::inferCode($profile->bank_name);
        if (blank($profile->payout_channel_code) && filled($inferredChannel)) {
            $profile->forceFill(['payout_channel_code' => $inferredChannel])->save();
        }

        $profileData = [
            'id' => $profile->id,
            'user_id' => $profile->user_id,
            'expertise' => $profile->expertise,
            'title' => $profile->title,
            'location' => $profile->location,
            'experience' => $profile->experience,
            'bio' => $profile->bio,
            'linkedin' => $profile->linkedin,
            'teaching_method' => $profile->teaching_method,
            'whatsapp_number' => $profile->whatsapp_number,
            'latitude' => $profile->latitude,
            'longitude' => $profile->longitude,
            'max_travel_km' => $profile->max_travel_km,
            'is_accepting_requests' => (bool) $profile->is_accepting_requests,
            'public_profile_enabled' => (bool) $profile->public_profile_enabled,
            'public_profile_consent_at' => $profile->public_profile_consent_at,
            'public_directory_approved_at' => $profile->public_directory_approved_at,
            'public_display_name' => $profile->public_display_name,
            'public_degree' => $profile->public_degree,
            'public_credentials' => $profile->public_credentials,
            'photo' => $profile->photo,
            'photo_url' => PublicMedia::url($profile->photo),
            'profile_cover_url' => $user->profile_cover_use_default
                ? null
                : PublicMedia::url($user->profile_cover),
            'cv_url' => $profile->cv_file ? "/teachers/{$user->id}/documents/cv_file" : null,
            'identity_document_url' => $profile->identity_document ? "/teachers/{$user->id}/documents/identity_document" : null,
            'live_selfie_url' => $profile->live_selfie ? "/teachers/{$user->id}/documents/live_selfie" : null,
            'qualification_document_url' => $profile->qualification_document ? "/teachers/{$user->id}/documents/qualification_document" : null,
            'certification_document_url' => $profile->certification_document ? "/teachers/{$user->id}/documents/certification_document" : null,
            'bank_name' => $profile->bank_name,
            'payout_channel_code' => $inferredChannel,
            'payout_channel_options' => XenditPayoutChannelCatalog::options(),
            'payout_verification_method' => $profile->payout_verification_method ?? 'otp',
            'payout_verification_method_updated_at' => $profile->payout_verification_method_updated_at?->toIso8601String(),
            'account_number' => $profile->account_number,
            'account_name' => $profile->account_name,
            'bank_account_changed_at' => $profile->bank_account_changed_at?->toIso8601String(),
            'payout_hold_until' => $profile->payout_hold_until?->toIso8601String(),
            'verified_at' => $profile->verified_at?->toIso8601String(),
            'verification_stage' => $profile->verification_stage,
            'verification_notes' => $profile->verification_notes,
            'subjects' => $profile->subjects,
        ];

        $userData = [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'address' => $user->address,
            'maps_link' => $user->maps_link,
            'role' => $user->role,
            'status' => $user->status,
            'avatar' => $user->avatar,
            'profile_cover_use_default' => (bool) $user->profile_cover_use_default,
            'has_password' => (bool) ($user->has_password ?? true),
            'password_updated_at' => $user->password_updated_at?->toIso8601String(),
            'subjects' => $profile->subjects,
        ];

        // Halaman Keamanan tutor memakai dua field ini untuk menentukan apakah
        // dialog ganti kata sandi harus meminta kata sandi lama (akun Google
        // belum punya kata sandi lokal).
        $accountSecurity = [
            'has_password' => (bool) ($user->has_password ?? true),
            'password_updated_at' => $user->password_updated_at?->toIso8601String(),
        ];

        return response()->json([
            'user' => $userData,
            'account_security' => $accountSecurity,
            'profile' => $profileData,
        ]);
    }

    public function updateProfileCover(Request $request, UploadSecurityService $uploads)
    {
        $request->validate([
            'profile_cover' => ['required', 'image', 'mimes:jpeg,jpg,png,webp', 'max:5120'],
        ]);

        $user = $request->user();
        $path = $uploads->store($request->file('profile_cover'), 'profile_covers', 'public');
        try {
            $oldPath = DB::transaction(function () use ($user, $path) {
                $lockedUser = User::query()->lockForUpdate()->findOrFail($user->id);
                $oldPath = $lockedUser->profile_cover;
                $lockedUser->profile_cover = $path;
                $lockedUser->profile_cover_use_default = false;
                $lockedUser->save();

                return $oldPath;
            }, 3);
        } catch (\Throwable $exception) {
            Storage::disk('public')->delete($path);
            throw $exception;
        }

        if ($oldPath && $oldPath !== $path) {
            Storage::disk('public')->delete($oldPath);
        }

        return response()->json([
            'message' => 'Sampul profil berhasil diperbarui.',
            'profile_cover_url' => PublicMedia::url($path),
        ]);
    }

    public function updateProfileLocation(
        Request $request,
        TeacherOfferReleaseService $offerReleaseService,
        TeacherMatchingService $matchingService
    ) {
        $allowedMapHosts = [
            'google.com',
            'www.google.com',
            'maps.google.com',
            'maps.app.goo.gl',
            'goo.gl',
            'openstreetmap.org',
            'www.openstreetmap.org',
        ];

        $validated = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'maps_link' => [
                'nullable',
                'string',
                'max:1500',
                'url:https',
                function (string $attribute, mixed $value, \Closure $fail) use ($allowedMapHosts): void {
                    if ($value === null || trim((string) $value) === '') {
                        return;
                    }
                    $host = strtolower((string) parse_url((string) $value, PHP_URL_HOST));
                    if (! in_array($host, $allowedMapHosts, true)) {
                        $fail('Tautan peta harus menggunakan tautan HTTPS Google Maps atau OpenStreetMap yang valid.');
                    }
                },
            ],
        ]);

        $latitude = round((float) $validated['latitude'], 7);
        $longitude = round((float) $validated['longitude'], 7);
        $mapsLink = isset($validated['maps_link']) && trim((string) $validated['maps_link']) !== ''
            ? trim((string) $validated['maps_link'])
            : sprintf('https://www.google.com/maps?q=%.7F,%.7F', $latitude, $longitude);

        $user = $request->user();
        $profile = null;
        $coordinatesChanged = false;

        DB::transaction(function () use (
            &$user,
            &$profile,
            &$coordinatesChanged,
            $latitude,
            $longitude,
            $mapsLink
        ) {
            $lockedUser = User::query()
                ->lockForUpdate()
                ->findOrFail($user->id);
            $lockedProfile = TeacherProfile::query()
                ->where('user_id', $lockedUser->id)
                ->lockForUpdate()
                ->first() ?? new TeacherProfile(['user_id' => $lockedUser->id]);

            $oldLat = $lockedProfile->latitude !== null ? round((float) $lockedProfile->latitude, 6) : null;
            $oldLng = $lockedProfile->longitude !== null ? round((float) $lockedProfile->longitude, 6) : null;
            $coordinatesChanged = ($oldLat !== round($latitude, 6)) || ($oldLng !== round($longitude, 6));

            $lockedProfile->latitude = $latitude;
            $lockedProfile->longitude = $longitude;
            $lockedProfile->save();

            $lockedUser->maps_link = $mapsLink;
            $lockedUser->save();

            $user = $lockedUser;
            $profile = $lockedProfile;
        }, 3);

        if ($coordinatesChanged) {
            $offerReleaseService
                ->releaseForTeacher(
                    (int) $user->id,
                    'Kelayakan lokasi atau penerimaan tutor berubah'
                )
                ->each(fn ($bookingRequest) => $matchingService->dispatchNextOffer($bookingRequest));
        }

        return response()->json([
            'message' => 'Lokasi profil berhasil diperbarui.',
            'data' => [
                'latitude' => $profile->latitude,
                'longitude' => $profile->longitude,
                'maps_link' => $user->maps_link,
                'coordinates_changed' => $coordinatesChanged,
            ],
            'reverification_required' => false,
        ]);
    }

    public function updateProfile(
        Request $request,
        TeacherOfferReleaseService $offerReleaseService,
        TeacherMatchingService $matchingService,
        UploadSecurityService $uploads
    ) {
        $request->validate([
            'name' => ['nullable', 'string', 'max:255', 'regex:/^[\p{L}\p{M}.,\'’\-\s]+$/u', 'regex:/\pL/u', 'not_regex:/\d/u'],
            'title' => ['nullable', 'string', 'max:150'],
            'location' => ['nullable', 'string', 'max:255', 'regex:/\pL/u'],
            'address' => ['nullable', 'string', 'max:500'],
            'experience' => ['nullable', 'string', 'max:255'],
            'bio' => ['nullable', 'string', 'max:3000'],
            'whatsapp_number' => ['required', 'string', 'max:16', 'regex:/^\+?[0-9]{8,15}$/'],
            'latitude' => ['nullable', 'required_with:longitude', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'required_with:latitude', 'numeric', 'between:-180,180'],
            'max_travel_km' => ['nullable', 'integer', 'min:1', 'max:12'],
            'is_accepting_requests' => ['nullable', 'boolean'],
            'public_profile_enabled' => ['nullable', 'boolean'],
            'public_credentials' => ['nullable', 'string', 'max:300'],
            'public_degree' => ['nullable', 'string', 'max:120'],
            'photo' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:5120'],
            'profile_cover' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:5120'],
            'cv_file' => ['nullable', 'file', 'mimes:pdf', 'max:5120'],
            'identity_document' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'live_selfie' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'qualification_document' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'certification_document' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ], [
            'name.regex' => 'Nama lengkap wajib mengandung huruf.',
            'name.not_regex' => 'Nama lengkap tidak boleh memuat angka.',
            'location.regex' => 'Kota atau wilayah wajib mengandung huruf.',
            'whatsapp_number.regex' => 'Nomor WhatsApp/telepon harus berisi 8–15 angka.',
        ]);

        $user = Auth::user();
        $profile = $user->teacherProfile;

        if (! $profile) {
            $profile = new TeacherProfile;
            $profile->user_id = $user->id;
        }

        $requestedLatitude = $request->filled('latitude') ? (float) $request->latitude : null;
        $requestedLongitude = $request->filled('longitude') ? (float) $request->longitude : null;
        $matchingProfileChanged = false;
        $reverificationRequired = false;

        if ($request->has('title')) {
            $profile->title = $request->title;
        }
        if ($request->has('location')) {
            $profile->location = $request->location;
        }
        if ($request->has('experience')) {
            $profile->experience = $request->experience;
        }
        if ($request->has('bio')) {
            $profile->bio = $request->bio;
        }
        $profile->whatsapp_number = $request->whatsapp_number;
        if ($request->has('latitude')) {
            $profile->latitude = $request->filled('latitude') ? $request->latitude : null;
        }
        if ($request->has('longitude')) {
            $profile->longitude = $request->filled('longitude') ? $request->longitude : null;
        }
        if ($request->has('max_travel_km')) {
            $profile->max_travel_km = max(1, min(12, (int) $request->max_travel_km));
        }
        if ($request->has('is_accepting_requests')) {
            $profile->is_accepting_requests = filter_var($request->is_accepting_requests, FILTER_VALIDATE_BOOLEAN);
        }
        if ($request->has('public_credentials')) {
            $profile->public_credentials = trim((string) $request->public_credentials) ?: null;
        }
        if ($request->has('public_degree')) {
            $profile->public_degree = trim((string) $request->public_degree) ?: null;
        }
        if ($request->has('public_profile_enabled')) {
            $publicEnabled = filter_var($request->public_profile_enabled, FILTER_VALIDATE_BOOLEAN);
            if ($publicEnabled && ! $profile->public_profile_enabled) {
                $profile->public_profile_consent_at = now();
            }
            if (! $publicEnabled) {
                $profile->public_directory_approved_at = null;
            }
            $profile->public_profile_enabled = $publicEnabled;
        }

        $verificationDocuments = [
            'identity_document' => 'teacher_identity',
            'live_selfie' => 'teacher_selfies',
            'qualification_document' => 'teacher_qualifications',
            'certification_document' => 'teacher_certifications',
        ];
        $oldFiles = [];
        $newFiles = [];

        try {
            if ($request->hasFile('photo')) {
                $oldFiles['photo'] = ['public', $profile->photo];
                $newFiles['photo'] = ['public', $uploads->store($request->file('photo'), 'photos', 'public')];
                $profile->photo = $newFiles['photo'][1];
            }
            if ($request->hasFile('profile_cover')) {
                $oldFiles['profile_cover'] = ['public', $user->profile_cover];
                $newFiles['profile_cover'] = [
                    'public',
                    $uploads->store($request->file('profile_cover'), 'profile_covers', 'public'),
                ];
            }
            if ($request->hasFile('cv_file')) {
                $oldFiles['cv_file'] = ['local', $profile->cv_file];
                $newFiles['cv_file'] = ['local', $uploads->store($request->file('cv_file'), 'cvs', 'local')];
                $profile->cv_file = $newFiles['cv_file'][1];
            }
            foreach ($verificationDocuments as $field => $directory) {
                if (! $request->hasFile($field)) {
                    continue;
                }

                $oldFiles[$field] = ['local', $profile->{$field}];
                $newFiles[$field] = ['local', $uploads->store($request->file($field), $directory, 'local')];
                $profile->{$field} = $newFiles[$field][1];
            }

            $verificationChanged = collect($verificationDocuments)
                ->keys()
                ->contains(fn (string $field) => array_key_exists($field, $newFiles))
                || array_key_exists('cv_file', $newFiles);
            DB::transaction(function () use (
                $request,
                &$user,
                &$profile,
                $verificationChanged,
                $requestedLatitude,
                $requestedLongitude,
                $newFiles,
                &$reverificationRequired,
                &$matchingProfileChanged
            ) {
                $lockedUser = User::query()
                    ->lockForUpdate()
                    ->findOrFail($user->id);
                $lockedProfile = TeacherProfile::query()
                    ->where('user_id', $lockedUser->id)
                    ->lockForUpdate()
                    ->first() ?? new TeacherProfile(['user_id' => $lockedUser->id]);

                $normalizeName = static fn (?string $value): string => preg_replace('/\s+/u', ' ', trim((string) $value)) ?? '';
                $identityChanged = $request->filled('name')
                    && $normalizeName((string) $request->name) !== $normalizeName((string) $lockedUser->name);
                $reverificationRequired = ($verificationChanged || $identityChanged)
                    && $lockedUser->status === 'active';
                $oldLat = $lockedProfile->latitude !== null ? round((float) $lockedProfile->latitude, 6) : null;
                $oldLng = $lockedProfile->longitude !== null ? round((float) $lockedProfile->longitude, 6) : null;
                $newLat = $requestedLatitude !== null ? round($requestedLatitude, 6) : null;
                $newLng = $requestedLongitude !== null ? round($requestedLongitude, 6) : null;
                $matchingProfileChanged = (
                    $request->has('latitude')
                    && $newLat !== $oldLat
                ) || (
                    $request->has('longitude')
                    && $newLng !== $oldLng
                ) || (
                    $request->has('max_travel_km')
                    && (int) $request->max_travel_km !== (int) $lockedProfile->max_travel_km
                ) || (
                    $request->has('is_accepting_requests')
                    && filter_var($request->is_accepting_requests, FILTER_VALIDATE_BOOLEAN)
                        !== (bool) $lockedProfile->is_accepting_requests
                );

                $profileChanges = $profile->getDirty();
                $lockedProfile->forceFill($profileChanges);
                if (array_intersect(
                    array_keys($profileChanges),
                    ['title', 'experience', 'bio', 'public_credentials', 'public_degree', 'photo']
                )) {
                    $lockedProfile->public_directory_approved_at = null;
                }
                if ($reverificationRequired) {
                    $lockedProfile->verified_at = null;
                    $lockedProfile->verified_by = null;
                    $lockedProfile->public_directory_approved_at = null;
                    $lockedProfile->is_accepting_requests = false;
                    $lockedUser->status = 'pending';
                }

                $lockedProfile->save();
                if ($request->filled('name')) {
                    $lockedUser->name = $request->name;
                }
                $lockedUser->phone = trim((string) $request->whatsapp_number);
                // Required by payout: Xendit needs a real street line for the
                // transfer recipient. Intentionally not part of the
                // re-verification trigger list, since it is not public identity.
                if ($request->has('address')) {
                    $lockedUser->address = filled($request->address) ? trim((string) $request->address) : null;
                }
                if (isset($newFiles['profile_cover'])) {
                    $lockedUser->profile_cover = $newFiles['profile_cover'][1];
                    $lockedUser->profile_cover_use_default = false;
                }
                $lockedUser->save();

                if ($reverificationRequired) {
                    $lockedUser->tokens()->delete();
                }

                $user = $lockedUser;
                $profile = $lockedProfile;
            }, 3);
        } catch (\Throwable $exception) {
            foreach ($newFiles as [$disk, $path]) {
                Storage::disk($disk)->delete($path);
            }
            throw $exception;
        }

        foreach ($oldFiles as [$disk, $path]) {
            if (! $path) {
                continue;
            }
            Storage::disk($disk)->delete($path);
            if ($disk === 'local') {
                Storage::disk('public')->delete($path);
            }
        }

        if ($reverificationRequired || $matchingProfileChanged) {
            $offerReleaseService
                ->releaseForTeacher(
                    (int) $user->id,
                    $reverificationRequired
                        ? 'Profil tutor masuk pemeriksaan ulang'
                        : 'Kelayakan lokasi atau penerimaan tutor berubah'
                )
                ->each(fn ($bookingRequest) => $matchingService->dispatchNextOffer($bookingRequest));
        }

        return response()->json([
            'message' => $reverificationRequired
                ? 'Identitas atau dokumen diperbarui. Akun masuk pemeriksaan ulang dan sesi login ditutup.'
                : 'Profil berhasil disimpan.',
            'data' => $profile,
            'reverification_required' => $reverificationRequired,
        ]);
    }

    public function syncSubjects(
        Request $request,
        TeacherOfferReleaseService $offerReleaseService,
        TeacherMatchingService $matchingService
    ) {
        $validated = $request->validate([
            'subjects' => ['required', 'array', 'size:1'],
            'subjects.*.name' => ['required', 'string', 'max:120'],
            'subjects.*.levels' => ['required', 'array', 'min:1'],
            'subjects.*.levels.*' => ['required', Rule::in(EducationCatalog::LEVELS)],
            'subjects.*.is_online' => ['required', 'boolean'],
            'subjects.*.is_offline' => ['required', 'boolean'],
            'subjects.*.is_private_active' => ['sometimes', 'boolean'],
            'subjects.*.is_group_active' => ['sometimes', 'boolean'],
        ]);

        $normalizedSubjects = [];
        $seenCatalogIds = [];
        foreach ($validated['subjects'] as $index => $item) {
            $name = trim((string) $item['name']);
            $levels = array_values(array_unique($item['levels']));
            sort($levels);

            if (! $item['is_online'] && ! $item['is_offline']) {
                return response()->json([
                    'message' => 'Setiap mata pelajaran harus memiliki sedikitnya satu mode mengajar aktif.',
                    'errors' => ["subjects.{$index}.is_online" => ['Aktifkan mode online atau offline.']],
                ], 422);
            }

            $catalogSubject = CurriculumSubject::query()
                ->where('is_active', true)
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                ->first();
            if (! $catalogSubject) {
                return response()->json([
                    'message' => 'Pilih seluruh mata pelajaran dari katalog aktif.',
                    'errors' => ["subjects.{$index}.name" => ['Mata pelajaran tidak tersedia pada katalog aktif.']],
                ], 422);
            }
            if (array_diff($levels, $catalogSubject->education_levels ?? [])) {
                return response()->json([
                    'message' => 'Jenjang yang dipilih tidak tersedia pada salah satu mata pelajaran.',
                    'errors' => ["subjects.{$index}.levels" => ['Jenjang tidak cocok dengan mata pelajaran.']],
                ], 422);
            }
            if (isset($seenCatalogIds[$catalogSubject->id])) {
                return response()->json([
                    'message' => 'Mata pelajaran tutor tidak boleh duplikat.',
                    'errors' => ['subjects' => ['Pilih tepat 1 mata pelajaran.']],
                ], 422);
            }
            $seenCatalogIds[$catalogSubject->id] = true;

            $normalizedSubjects[] = [
                'name' => $catalogSubject->name,
                'curriculum_subject_id' => (int) $catalogSubject->id,
                'levels' => $levels,
                'is_online' => (bool) $item['is_online'],
                'is_offline' => (bool) $item['is_offline'],
                // null berarti klien tidak mengirim flag ini; nilainya diwarisi
                // dari baris lama atau default registrasi, bukan dianggap false.
                'is_private_active' => array_key_exists('is_private_active', $item)
                    ? (bool) $item['is_private_active']
                    : null,
                'is_group_active' => array_key_exists('is_group_active', $item)
                    ? (bool) $item['is_group_active']
                    : null,
            ];
        }

        $user = Auth::user();
        $profile = $user->teacherProfile ?: TeacherProfile::firstOrCreate(['user_id' => $user->id]);
        $previousBySubject = $profile->subjects()->get()->keyBy(
            fn (TeacherSubject $subject) => (int) ($subject->curriculum_subject_id ?? 0)
                .':'.mb_strtolower(trim((string) $subject->name))
        );
        // Simpan-replace seluruh baris mapel membuat flag yang tidak dikirim
        // klien hilang. Pertahankan nilai lama, dan untuk mapel baru ikuti
        // default registrasi (kedua mode aktif).
        $normalizedSubjects = collect($normalizedSubjects)
            ->map(function (array $subject) use ($previousBySubject) {
                $previous = $previousBySubject->get(
                    $subject['curriculum_subject_id'].':'.mb_strtolower(trim((string) $subject['name']))
                );
                if ($subject['is_private_active'] === null) {
                    $subject['is_private_active'] = $previous ? (bool) $previous->is_private_active : true;
                }
                if ($subject['is_group_active'] === null) {
                    $subject['is_group_active'] = $previous ? (bool) $previous->is_group_active : true;
                }

                return $subject;
            })
            ->all();
        $reverificationRequired = false;
        $matchingEligibilityChanged = false;

        DB::transaction(function () use (
            $user,
            $profile,
            $normalizedSubjects,
            &$reverificationRequired,
            &$matchingEligibilityChanged
        ) {
            $lockedUser = User::query()
                ->lockForUpdate()
                ->findOrFail($user->id);
            $lockedProfile = TeacherProfile::query()
                ->lockForUpdate()
                ->findOrFail($profile->id);

            $existing = $lockedProfile->subjects()
                ->lockForUpdate()
                ->get()
                ->map(function (TeacherSubject $subject) {
                    $levels = $subject->levels ?? [];
                    sort($levels);

                    return [
                        'curriculum_subject_id' => (int) ($subject->curriculum_subject_id ?? 0),
                        'name' => mb_strtolower(trim((string) $subject->name)),
                        'levels' => array_values($levels),
                        'is_online' => (bool) $subject->is_online,
                        'is_offline' => (bool) $subject->is_offline,
                        'is_private_active' => (bool) $subject->is_private_active,
                        'is_group_active' => (bool) ($subject->is_group_active ?? false),
                    ];
                })
                ->sortBy(fn ($subject) => sprintf('%010d:%s', $subject['curriculum_subject_id'], $subject['name']))
                ->values()
                ->all();

            $incoming = collect($normalizedSubjects)
                ->map(fn ($subject) => [
                    'curriculum_subject_id' => (int) $subject['curriculum_subject_id'],
                    'name' => mb_strtolower(trim((string) $subject['name'])),
                    'levels' => array_values($subject['levels']),
                    'is_online' => (bool) $subject['is_online'],
                    'is_offline' => (bool) $subject['is_offline'],
                    'is_private_active' => (bool) $subject['is_private_active'],
                    'is_group_active' => (bool) $subject['is_group_active'],
                ])
                ->sortBy(fn ($subject) => sprintf('%010d:%s', $subject['curriculum_subject_id'], $subject['name']))
                ->values()
                ->all();

            $existingCompetency = array_map(fn ($subject) => [
                'curriculum_subject_id' => $subject['curriculum_subject_id'],
                'name' => $subject['name'],
                'levels' => $subject['levels'],
            ], $existing);
            $incomingCompetency = array_map(fn ($subject) => [
                'curriculum_subject_id' => $subject['curriculum_subject_id'],
                'name' => $subject['name'],
                'levels' => $subject['levels'],
            ], $incoming);

            $competencyChanged = $existingCompetency !== $incomingCompetency;
            $matchingEligibilityChanged = $competencyChanged || $existing !== $incoming;
            $reverificationRequired = $lockedUser->status === 'active' && $competencyChanged;

            TeacherSubject::where('teacher_profile_id', $lockedProfile->id)->delete();
            foreach ($normalizedSubjects as $subject) {
                TeacherSubject::create([
                    'teacher_profile_id' => $lockedProfile->id,
                    'name' => $subject['name'],
                    'curriculum_subject_id' => $subject['curriculum_subject_id'],
                    'levels' => $subject['levels'],
                    'is_active' => true,
                    'is_online' => $subject['is_online'],
                    'is_offline' => $subject['is_offline'],
                    'is_private_active' => $subject['is_private_active'],
                    'is_group_active' => $subject['is_group_active'],
                ]);
            }

            $expertise = mb_substr(implode(', ', array_column($normalizedSubjects, 'name')), 0, 255);
            $lockedProfile->forceFill([
                'expertise' => $expertise,
                'public_directory_approved_at' => $competencyChanged
                    ? null
                    : $lockedProfile->public_directory_approved_at,
                'is_accepting_requests' => $reverificationRequired
                    ? false
                    : $lockedProfile->is_accepting_requests,
                'verified_at' => $reverificationRequired ? null : $lockedProfile->verified_at,
                'verified_by' => $reverificationRequired ? null : $lockedProfile->verified_by,
            ])->save();

            if ($reverificationRequired) {
                $lockedUser->update(['status' => 'pending']);
                $lockedUser->tokens()->delete();
            }
        }, 3);

        Cache::forget('learning_catalog.payload');

        if ($matchingEligibilityChanged) {
            $offerReleaseService
                ->releaseForTeacher(
                    (int) $user->id,
                    'Kompetensi atau mode mengajar tutor berubah'
                )
                ->each(fn ($bookingRequest) => $matchingService->dispatchNextOffer($bookingRequest));
        }

        return response()->json([
            'message' => $reverificationRequired
                ? 'Kompetensi mengajar diperbarui. Akun masuk pemeriksaan ulang dan sesi login ditutup.'
                : 'Satu mata pelajaran utama dan jenjang berhasil disimpan. Harga ditentukan oleh admin.',
            'reverification_required' => $reverificationRequired,
        ]);
    }

    public function updateBank(Request $request, OneTimeCodeService $oneTimeCodes)
    {
        $validated = $request->validate([
            'payout_channel_code' => ['nullable', 'required_without:bank_name', 'string', Rule::in(XenditPayoutChannelCatalog::codes())],
            'bank_name' => ['nullable', 'required_without:payout_channel_code', 'string', 'max:100', 'regex:/\pL/u'],
            'account_number' => ['required', 'string', 'min:8', 'max:20', 'regex:/^[0-9]+$/'],
            'account_name' => ['required', 'string', 'max:150', 'regex:/\pL/u', 'not_regex:/\d/u'],
            'current_password' => ['nullable', 'string', 'max:200'],
            'otp' => ['nullable', 'string', 'size:6'],
            'verification' => ['nullable', 'array'],
            'verification.otp' => ['nullable', 'string', 'size:6'],
        ], [
            'account_number.min' => 'Nomor rekening atau e-wallet minimal 8 digit.',
            'account_number.max' => 'Nomor rekening atau e-wallet maksimal 20 digit.',
            'account_number.regex' => 'Nomor rekening atau e-wallet hanya boleh berisi angka.',
            'account_name.regex' => 'Nama pemilik rekening wajib mengandung huruf.',
            'account_name.not_regex' => 'Nama pemilik rekening tidak boleh memuat angka.',
        ]);

        $user = Auth::user();
        $profile = TeacherProfile::query()->firstOrCreate(['user_id' => $user->id]);
        // Rekening hanya berubah setelah faktor kedua untuk metode yang dipilih
        // tutor lulus — kebijakan yang sama dengan TeacherPayoutService. Kata
        // sandi saja tidak boleh melewati akun yang memakai OTP.
        $method = $profile->payout_verification_method ?: 'otp';
        $code = (string) ($validated['otp'] ?? $validated['verification']['otp'] ?? '');
        if ($method === 'password') {
            if (blank($validated['current_password'] ?? null)
                || ! Hash::check((string) $validated['current_password'], (string) $user->password)) {
                return response()->json(['message' => 'Kata sandi akun tidak sesuai.'], 422);
            }
        } else {
            if (blank($code)) {
                return response()->json(['message' => 'Kode verifikasi email wajib diisi sebelum mengubah rekening.'], 422);
            }
            $oneTimeCodes->verify($user, OneTimeCodeService::PAYOUT_BANK_CHANGE, $code);
        }
        $normalizeName = static fn (string $name): string => mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? $name));
        if ($normalizeName($validated['account_name']) !== $normalizeName((string) $user->name)) {
            return response()->json(['message' => 'Nama pemilik rekening harus sama dengan nama akun tutor. Pastikan nama akun sesuai KTP sebelum melanjutkan.'], 422);
        }

        $holdHours = min(
            72,
            max(1, (int) (Setting::where('key', 'bank_change_hold_hours')->value('value') ?? 24))
        );
        $normalizedAccount = preg_replace('/\D+/', '', $validated['account_number']) ?? '';
        $channelCode = $validated['payout_channel_code'] ?? XenditPayoutChannelCatalog::inferCode($validated['bank_name'] ?? null);
        abort_unless($channelCode && ($channel = XenditPayoutChannelCatalog::get($channelCode)), 422, 'Bank belum mendukung pencairan otomatis. Pilih bank dari daftar yang tersedia.');
        $holdUntil = now()->addHours($holdHours);

        $result = DB::transaction(function () use (
            $user,
            $validated,
            $method,
            $normalizedAccount,
            $holdUntil, $channel,
            $channelCode
        ) {
            $lockedUser = $user->newQuery()->lockForUpdate()->findOrFail($user->id);
            if ($method === 'password' && ! Hash::check((string) ($validated['current_password'] ?? ''), (string) $lockedUser->password)) {
                abort(422, 'Kata sandi akun tidak sesuai.');
            }

            $profile = TeacherProfile::query()
                ->firstOrCreate(['user_id' => $lockedUser->id]);
            $lockedProfile = TeacherProfile::query()->lockForUpdate()->findOrFail($profile->id);
            $fingerprint = hash_hmac('sha256', implode('|', [
                $channelCode,
                $normalizedAccount,
                mb_strtolower(trim($validated['account_name'])),
            ]), (string) config('app.key'));
            $changed = ! hash_equals(
                (string) ($lockedProfile->bank_account_fingerprint ?? ''),
                $fingerprint
            );

            if ($changed) {
                $lockedProfile->forceFill([
                    'bank_name' => $channel['label'],
                    'payout_channel_code' => $channelCode,
                    'account_number' => trim($validated['account_number']),
                    'account_name' => trim($validated['account_name']),
                    'bank_account_fingerprint' => $fingerprint,
                    'bank_account_changed_at' => now(),
                    'payout_hold_until' => $holdUntil,
                    'bank_details_version' => (int) $lockedProfile->bank_details_version + 1,
                ])->save();
            }

            return [
                'changed' => $changed,
                'payout_hold_until' => $changed
                    ? $holdUntil
                    : $lockedProfile->payout_hold_until,
            ];
        }, 3);

        if ($result['changed']) {
            $bankChangeKey = 'teacher-bank-changed:'.$user->id.':'.$result['payout_hold_until'];
            Notification::updateOrCreate(
                ['unique_key' => $bankChangeKey],
                [
                    'user_id' => $user->id,
                    'title' => 'Rekening pencairan diubah',
                    'message' => 'Pencairan ditahan sementara untuk melindungi saldo setelah perubahan rekening.',
                    'type' => 'warning',
                    'target_url' => '/guru/rekening',
                    'is_read' => false,
                ]
            );
            User::query()
                ->where('role', 'admin')
                ->where('status', 'active')
                ->pluck('id')
                ->each(fn ($adminId) => Notification::updateOrCreate(
                    ['unique_key' => 'teacher-bank-changed-admin:'.$bankChangeKey.':'.$adminId],
                    [
                        'user_id' => $adminId,
                        'title' => 'Perubahan rekening tutor',
                        'message' => "Rekening pencairan {$user->name} berubah. Pencairan ditahan sementara.",
                        'type' => 'warning',
                        'target_url' => '/admin/finance?tab=payouts',
                        'is_read' => false,
                    ]
                ));
        }

        return response()->json([
            'message' => $result['changed']
                ? 'Rekening disimpan. Pencairan ditahan sementara demi keamanan.'
                : 'Data rekening tidak berubah.',
            'payout_hold_until' => $result['payout_hold_until'],
        ]);
    }

    // ==========================================
    // 3. KEUANGAN & GAJI
    // ==========================================
    public function getSalaryData(Request $request)
    {
        $user = $request->user();
        Carbon::setLocale('id');
        $currentAdminFee = Setting::where('key', 'admin_fee')->value('value') ?? 20;
        $profile = TeacherProfile::query()->where('user_id', $user->id)->first();
        $completedBookings = Booking::query()
            ->where('teacher_id', $user->id)
            ->where('status', 'completed')
            ->whereDoesntHave('disputes', fn ($query) => $query->whereNull('resolved_at'));
        // Saldo dibaca dari satu sumber kebenaran di service, bukan dihitung
        // ulang di sini, supaya angka dashboard selalu sama dengan plafon
        // pencairan yang ditegakkan TeacherPayoutService::request().
        $balance = app(TeacherPayoutService::class)->balanceSummary((int) $user->id);
        $balanceRows = (clone $completedBookings)
            ->selectRaw('COALESCE(SUM(gross_amount), 0) AS total_gross')
            ->selectRaw('COALESCE(SUM(gross_amount - teacher_net_amount), 0) AS total_commission')
            ->first();
        $paidPayouts = Payout::query()
            ->where('user_id', $user->id)
            ->where('status', 'completed')
            ->latest()
            ->limit(100)
            ->get();
        $totalWithdrawn = Payout::query()
            ->where('user_id', $user->id)
            ->where('status', 'completed')
            ->sum('amount');
        $readySessionCount = (clone $completedBookings)
            ->whereRaw('(teacher_net_amount - teacher_paid_amount - teacher_reserved_amount) > 0')
            ->count();
        $readyBookings = (clone $completedBookings)
            ->whereRaw('(teacher_net_amount - teacher_paid_amount - teacher_reserved_amount) > 0')
            ->with('bookingRequest:id,subject_name')
            ->oldest('completed_at')
            ->get()
            ->map(fn (Booking $booking) => [
                'id' => $booking->id,
                'subject' => $booking->bookingRequest?->subject_name ?? 'Bimbingan',
                'completed_at' => $booking->completed_at?->toIso8601String(),
                'gross_amount' => (float) $booking->gross_amount,
                'commission_amount' => max(0, (float) $booking->gross_amount - (float) $booking->teacher_net_amount),
                'net_amount' => round(max(0, (float) $booking->teacher_net_amount - (float) $booking->teacher_paid_amount - (float) $booking->teacher_reserved_amount), 2),
                'earned_amount' => (float) $booking->teacher_net_amount,
            ]);
        $newStudentsWeek = Booking::query()
            ->where('teacher_id', $user->id)
            ->where('start_at', '>=', now()->startOfWeek())
            ->withCount('participants')
            ->get()
            ->sum('participants_count');
        $totalStudents = DB::table('booking_participants')
            ->join('bookings', 'booking_participants.booking_id', '=', 'bookings.id')
            ->where('bookings.teacher_id', $user->id)
            ->whereIn('booking_participants.status', ['paid', 'approved', 'no_show_confirmed'])
            ->distinct('booking_participants.student_id')
            ->count('booking_participants.student_id');

        $formattedHistory = $paidPayouts->map(fn ($payout) => [
            'id' => $payout->id,
            'period' => $payout->period,
            'amount' => $payout->amount,
            'created_at' => $payout->created_at?->toIso8601String(),
            'transfer_date' => $payout->created_at?->copy()
                ->timezone(config('app.timezone', 'Asia/Jakarta'))
                ->translatedFormat('d M Y'),
            'total_students' => $payout->total_classes,
            'status' => 'Lunas',
            'proof_url' => $payout->proof_url ? "payouts/{$payout->id}/proof" : null,
        ]);

        return response()->json([
            'current_period' => Carbon::now()->translatedFormat('F Y'),
            'balance' => $balance['available'],
            'pending_amount' => $balance['available'],
            'balances' => [
                'held' => $balance['held'],
                'available' => $balance['available'],
                'overpaid' => $balance['overpaid'],
                'requested' => $balance['requested'],
                'paid' => $balance['paid'],
            ],
            'totals' => [
                'gross' => round((float) ($balanceRows?->total_gross ?? 0)),
                'commission' => round((float) ($balanceRows?->total_commission ?? 0)),
                'net' => round((float) ($balanceRows?->total_gross ?? 0) - (float) ($balanceRows?->total_commission ?? 0)),
            ],
            'new_students_week' => $newStudentsWeek,
            'student_count_week' => $newStudentsWeek,
            'total_students' => $totalStudents,
            'total_income' => round((float) ($balanceRows?->total_gross ?? 0) - (float) ($balanceRows?->total_commission ?? 0)),
            'total_withdrawn' => round($totalWithdrawn),
            'history' => $formattedHistory,
            'share_percent' => 100 - $currentAdminFee,
            'withholding_tax_percent' => min(100, max(0, (float) (Setting::query()->where('key', 'teacher_withholding_tax_percent')->value('value') ?? 0))),
            'bank_name_validation_available' => app(BankAccountNameVerifier::class)->available(),
            'ready_sessions' => $readySessionCount,
            'ready_bookings' => $readyBookings,
            'bank' => [
                'is_complete' => filled($profile?->bank_name)
                    && filled($profile?->account_number)
                    && filled($profile?->account_name),
                'bank_name' => $profile?->bank_name,
                'account_name' => $profile?->account_name,
                'account_number_masked' => $profile?->account_number
                    ? str_repeat('•', max(0, strlen(preg_replace('/\D+/', '', $profile->account_number)) - 4))
                        .substr(preg_replace('/\D+/', '', $profile->account_number), -4)
                    : null,
                'payout_hold_until' => $profile?->payout_hold_until?->toIso8601String(),
            ],
            'payout_requests' => TeacherPayoutRequest::query()
                ->where('teacher_id', $user->id)
                ->latest('requested_at')
                ->limit(50)
                ->get()
                ->map(fn ($item) => [
                    'id' => $item->id,
                    'net_amount' => (float) $item->net_amount,
                    'gross_amount' => (float) $item->gross_amount,
                    'commission_amount' => (float) $item->commission_amount,
                    'requested_amount' => (float) ($item->requested_amount ?? $item->net_amount),
                    'tax_amount' => (float) ($item->tax_amount ?? 0),
                    'status' => $item->status,
                    'requested_at' => $item->requested_at?->toIso8601String(),
                    'processed_at' => $item->processed_at?->toIso8601String(),
                    'review_notes' => $item->review_notes,
                ]),
            'payout_verification' => [
                'method' => $profile?->payout_verification_method ?? 'otp',
                'updated_at' => $profile?->payout_verification_method_updated_at?->toIso8601String(),
            ],
        ]);
    }
}
