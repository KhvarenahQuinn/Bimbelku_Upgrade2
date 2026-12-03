<?php

namespace Tests\Feature;

use App\Models\AdminActivityLog;
use App\Models\BookingRequest;
use App\Models\LearningPackage;
use App\Models\MatchingOperationLog;
use App\Models\Notification;
use App\Models\Order;
use App\Models\PackagePlan;
use App\Models\PackageSession;
use App\Models\PackageSubject;
use App\Models\Refund;
use App\Models\TeacherOffer;
use App\Models\TeacherReplacementRequest;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminMatchingCancelTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_admin_cancel_is_rejected_before_scheduled_start_time(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        [$package, $subject, $request] = $this->makePackageSearch(
            $student,
            Carbon::parse('2026-12-03 14:00:00', 'Asia/Jakarta'),
            'no_teacher'
        );

        Sanctum::actingAs($admin);

        $this->getJson("/api/admin/tutor-searches/{$request->id}")
            ->assertOk()
            ->assertJsonPath('data.is_past_scheduled_at', false)
            ->assertJsonPath('data.can_cancel_search', false);

        $this->postJson("/api/admin/tutor-searches/{$request->id}/cancel", [
            'reason' => 'Admin mencoba membatalkan sebelum kelas dimulai.',
        ])->assertStatus(422);

        $this->assertSame('no_teacher', $request->fresh()->status);
        $this->assertSame('no_teacher', $subject->fresh()->status);
        $this->assertSame('no_teacher', $package->fresh()->status);
    }

    public function test_admin_cancel_requires_reason_with_minimum_ten_characters(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 15:00:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        [, , $request] = $this->makePackageSearch(
            $student,
            Carbon::parse('2026-12-03 14:00:00', 'Asia/Jakarta'),
            'no_teacher'
        );

        Sanctum::actingAs($admin);

        $this->postJson("/api/admin/tutor-searches/{$request->id}/cancel", [])
            ->assertStatus(422);

        $this->postJson("/api/admin/tutor-searches/{$request->id}/cancel", [
            'reason' => 'singkat',
        ])->assertStatus(422);

        $this->postJson("/api/admin/tutor-searches/{$request->id}/cancel", [
            'reason' => '   pendek   ',
        ])->assertStatus(422);
    }

    public function test_admin_cancel_rejects_replacement_matched_accepted_and_sibling_matched_states(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 15:00:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $validReason = 'Waktu kelas terlewati tanpa kesediaan tutor yang masuk.';

        Sanctum::actingAs($admin);

        // 1. Replacement booking search -> 409
        [$repPackage, $repSubject, $repRequest] = $this->makePackageSearch(
            $student,
            Carbon::parse('2026-12-03 14:00:00', 'Asia/Jakarta'),
            'no_teacher'
        );
        $replacement = TeacherReplacementRequest::create([
            'replacement_code' => 'RPL-TEST-001',
            'learning_package_id' => $repPackage->id,
            'package_subject_id' => $repSubject->id,
            'student_id' => $student->id,
            'old_teacher_id' => $teacher->id,
            'reason_code' => 'tutor_exit',
            'reason_detail' => 'Tutor berhalangan tetap',
            'status' => 'no_teacher',
        ]);
        $repRequest->update(['teacher_replacement_request_id' => $replacement->id]);

        $this->postJson("/api/admin/tutor-searches/{$repRequest->id}/cancel", [
            'reason' => $validReason,
        ])->assertStatus(409);

        // 2. Already matched teacher -> 409
        [, , $matchedRequest] = $this->makePackageSearch(
            $student,
            Carbon::parse('2026-12-03 14:00:00', 'Asia/Jakarta'),
            'teacher_pending'
        );
        $matchedRequest->update(['matched_teacher_id' => $teacher->id]);

        $this->postJson("/api/admin/tutor-searches/{$matchedRequest->id}/cancel", [
            'reason' => $validReason,
        ])->assertStatus(409);

        // 3. Accepted offer present -> 409
        [, , $acceptedOfferRequest] = $this->makePackageSearch(
            $student,
            Carbon::parse('2026-12-03 14:00:00', 'Asia/Jakarta'),
            'teacher_pending'
        );
        TeacherOffer::create([
            'booking_request_id' => $acceptedOfferRequest->id,
            'teacher_id' => $teacher->id,
            'status' => 'accepted',
            'offered_at' => now()->subHours(2),
            'expires_at' => now()->subHour(),
            'responded_at' => now()->subMinutes(70),
        ]);

        $this->postJson("/api/admin/tutor-searches/{$acceptedOfferRequest->id}/cancel", [
            'reason' => $validReason,
        ])->assertStatus(409);

        // 4. Sibling subject already matched on the same package -> 409
        [$multiPackage, , $unmatchedSubjectRequest] = $this->makePackageSearch(
            $student,
            Carbon::parse('2026-12-03 14:00:00', 'Asia/Jakarta'),
            'no_teacher'
        );
        PackageSubject::create([
            'learning_package_id' => $multiPackage->id,
            'subject_name' => 'Fisika',
            'allocated_sessions' => 1,
            'unit_price' => 50000,
            'subtotal_amount' => 50000,
            'status' => 'accepted',
        ]);

        $this->postJson("/api/admin/tutor-searches/{$unmatchedSubjectRequest->id}/cancel", [
            'reason' => $validReason,
        ])->assertStatus(409);
    }

    public function test_admin_cancel_succeeds_after_scheduled_time_and_delegates_to_tutor_not_found_refund(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 14:30:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);

        [$package, $subject, $request, $order] = $this->makePackageSearch(
            $student,
            Carbon::parse('2026-12-03 14:00:00', 'Asia/Jakarta'),
            'no_teacher',
            withPaidOrder: true
        );
        $offer = TeacherOffer::create([
            'booking_request_id' => $request->id,
            'teacher_id' => $teacher->id,
            'status' => 'pending',
            'offered_at' => now()->subHours(2),
            'expires_at' => now()->subMinutes(40),
        ]);

        Sanctum::actingAs($admin);

        $this->getJson("/api/admin/tutor-searches/{$request->id}")
            ->assertOk()
            ->assertJsonPath('data.is_past_scheduled_at', true)
            ->assertJsonPath('data.can_cancel_search', true)
            ->assertJsonPath('data.can_assign_manually', false);

        $internalReason = 'Catatan internal: jadwal sesi sudah terlewati dan kandidat lokal kosong.';
        $this->postJson("/api/admin/tutor-searches/{$request->id}/cancel", [
            'reason' => $internalReason,
        ])
            ->assertOk()
            ->assertJsonPath('data.booking_request_id', $request->id)
            ->assertJsonPath('data.status', 'refund_pending')
            ->assertJsonPath('data.package_status', 'refund_pending')
            ->assertJsonPath('data.refund_status', 'pending')
            ->assertJsonPath('data.refund_source_type', 'no_teacher');

        $this->assertSame('refund_pending', $request->fresh()->status);
        $this->assertSame('refund_pending', $subject->fresh()->status);
        $this->assertSame('refund_pending', $package->fresh()->status);
        $this->assertSame('refund_pending', $order->fresh()->status);
        $this->assertSame('cancelled', $offer->fresh()->status);

        $refund = Refund::query()->where('order_id', $order->id)->firstOrFail();
        $this->assertSame('no_teacher', $refund->source_type);
        $this->assertSame($request->id, $refund->source_id);
        $this->assertSame('Tutor tidak ditemukan', $refund->reason);
        $this->assertSame('pending', $refund->status);
        $this->assertNull($refund->destination_method);
        $this->assertNull($refund->destination_selected_at);
        $this->assertTrue($refund->isAutomatic());

        $studentNotice = Notification::query()
            ->where('user_id', $student->id)
            ->where('target_url', '/student/history')
            ->latest('id')
            ->firstOrFail();
        $this->assertStringNotContainsString('Catatan internal', $studentNotice->message);

        $opLog = MatchingOperationLog::query()
            ->where('booking_request_id', $request->id)
            ->where('action', 'admin_search_cancelled')
            ->firstOrFail();
        $this->assertSame($admin->id, $opLog->actor_id);
        $this->assertSame($internalReason, $opLog->reason);
        $this->assertSame('no_teacher', $opLog->before_state['status']);
        $this->assertSame('refund_pending', $opLog->after_state['status']);

        $activityLog = AdminActivityLog::query()
            ->where('action', 'matching.search_cancelled')
            ->where('target_type', 'booking_request')
            ->where('target_id', $request->id)
            ->firstOrFail();
        $this->assertSame($admin->id, $activityLog->actor_id);
        $this->assertSame($internalReason, $activityLog->metadata['reason']);
        $this->assertSame('no_teacher', $activityLog->metadata['refund_source_type']);

        // Double-submit guard returns 409
        $this->postJson("/api/admin/tutor-searches/{$request->id}/cancel", [
            'reason' => $internalReason,
        ])->assertStatus(409);
    }

    public function test_admin_cancel_also_resolves_expired_unmatched_search_after_scheduled_time(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);

        [$package, $subject, $request, $order] = $this->makePackageSearch(
            $student,
            Carbon::parse('2026-12-02 14:00:00', 'Asia/Jakarta'),
            'expired',
            withPaidOrder: true,
            packageStatus: 'no_teacher'
        );

        Sanctum::actingAs($admin);

        $this->getJson("/api/admin/tutor-searches/{$request->id}")
            ->assertOk()
            ->assertJsonPath('data.is_past_scheduled_at', true)
            ->assertJsonPath('data.can_cancel_search', true);

        $this->postJson("/api/admin/tutor-searches/{$request->id}/cancel", [
            'reason' => 'Permintaan expired kemarin belum mendapatkan tutor.',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'refund_pending')
            ->assertJsonPath('data.refund_source_type', 'no_teacher');

        $this->assertSame('refund_pending', $request->fresh()->status);
        $this->assertSame('refund_pending', $subject->fresh()->status);
        $this->assertSame('refund_pending', $package->fresh()->status);
        $this->assertSame('refund_pending', $order->fresh()->status);

        $refund = Refund::query()->where('order_id', $order->id)->firstOrFail();
        $this->assertSame('no_teacher', $refund->source_type);
        $this->assertNull($refund->destination_method);

        $this->assertDatabaseHas('admin_activity_logs', [
            'actor_id' => $admin->id,
            'action' => 'matching.search_cancelled',
            'target_type' => 'booking_request',
            'target_id' => $request->id,
        ]);
    }

    private function makePackageSearch(
        User $student,
        Carbon $scheduledAt,
        string $requestStatus,
        bool $withPaidOrder = false,
        ?string $packageStatus = null
    ): array {
        $resolvedPackageStatus = $packageStatus ?? $requestStatus;
        $plan = PackagePlan::create([
            'name' => 'Paket Uji Cancel Admin',
            'slug' => 'uji-cancel-admin-'.uniqid(),
            'session_count' => 1,
            'validity_days' => 30,
            'maximum_subjects' => 2,
            'is_active' => false,
        ]);
        $package = LearningPackage::create([
            'student_id' => $student->id,
            'package_plan_id' => $plan->id,
            'package_code' => 'PKG-CANCEL-'.uniqid(),
            'education_level' => 'SMA',
            'grade' => 'Kelas 12',
            'learning_mode' => 'online',
            'duration_hours' => 1,
            'status' => $resolvedPackageStatus,
            'total_sessions' => 1,
            'used_sessions' => 0,
            'subtotal_amount' => 50000,
            'discount_amount' => 0,
            'total_amount' => 50000,
        ]);
        $subject = PackageSubject::create([
            'learning_package_id' => $package->id,
            'subject_name' => 'Matematika',
            'allocated_sessions' => 1,
            'unit_price' => 50000,
            'subtotal_amount' => 50000,
            'status' => $resolvedPackageStatus,
        ]);
        PackageSession::create([
            'package_subject_id' => $subject->id,
            'sequence' => 1,
            'scheduled_start_at' => $scheduledAt,
            'scheduled_end_at' => $scheduledAt->copy()->addHour(),
            'status' => 'planned',
        ]);
        $request = BookingRequest::create([
            'student_id' => $student->id,
            'package_subject_id' => $subject->id,
            'subject_name' => 'Matematika',
            'education_level' => 'SMA',
            'grade' => 'Kelas 12',
            'learning_mode' => 'online',
            'class_type' => 'private',
            'scheduled_date' => $scheduledAt->toDateString(),
            'start_time' => $scheduledAt->format('H:i:s'),
            'end_time' => $scheduledAt->copy()->addHour()->format('H:i:s'),
            'duration_hours' => 1,
            'status' => $requestStatus,
            'search_started_at' => $scheduledAt->copy()->subHours(3),
            'search_expires_at' => $scheduledAt->copy()->subHours(2),
        ]);

        $order = null;
        if ($withPaidOrder) {
            $order = Order::create([
                'user_id' => $student->id,
                'learning_package_id' => $package->id,
                'order_id' => 'ORD-TEST-'.uniqid(),
                'amount' => 50000,
                'status' => 'paid',
            ]);
        }

        return [$package, $subject, $request, $order];
    }
}
