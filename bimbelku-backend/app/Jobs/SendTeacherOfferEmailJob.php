<?php

namespace App\Jobs;

use App\Mail\TeacherOfferMail;
use App\Models\BookingRequest;
use App\Models\TeacherOffer;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendTeacherOfferEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Explicit retry backoff (seconds) and exception ceiling so a transient
     * SMTP outage cannot spin-loop the database queue table.
     *
     * @var array<int, int>
     */
    public array $backoff = [15, 60, 180];

    public int $maxExceptions = 3;

    private const CLAIM_LEASE_MINUTES = 2;

    public function __construct(
        public readonly int $offerId,
        public readonly ?int $offeredAtTimestamp = null,
        public readonly ?int $expiresAtTimestamp = null,
    ) {}

    public function retryUntil(): DateTimeInterface
    {
        if ($this->expiresAtTimestamp !== null) {
            return Carbon::createFromTimestamp($this->expiresAtTimestamp);
        }

        $expiresAt = TeacherOffer::query()
            ->whereKey($this->offerId)
            ->value('expires_at');

        return $expiresAt ? Carbon::parse($expiresAt) : now();
    }

    public function handle(): void
    {
        if (! config('services.tutor_offer_email.enabled', false)) {
            $this->logSkip('kill_switch_disabled');

            return;
        }

        $offer = TeacherOffer::query()
            ->with(['bookingRequest', 'teacher'])
            ->find($this->offerId);

        if (! $offer || ! $offer->bookingRequest || ! $offer->teacher) {
            $this->logSkip('offer_or_relation_missing');

            return;
        }

        if ($offer->status !== 'pending') {
            $this->logSkip('not_pending', ['status' => $offer->status]);

            return;
        }

        if (! $offer->expires_at || $offer->expires_at->isPast()) {
            $this->logSkip('expired');

            return;
        }

        if ($this->offeredAtTimestamp !== null && $offer->offered_at?->timestamp !== $this->offeredAtTimestamp) {
            $this->logSkip('stale_wave');

            return;
        }

        $teacher = $offer->teacher;
        if (blank($teacher->email) || $teacher->email_verified_at === null) {
            $this->logSkip('unverified_email', ['teacher_id' => $teacher->id]);

            return;
        }

        $now = now();
        $claimExpiry = $now->copy()->subMinutes(self::CLAIM_LEASE_MINUTES);
        $rawOfferedAt = $offer->getRawOriginal('offered_at');

        $claimQuery = TeacherOffer::query()
            ->whereKey($offer->id)
            ->where('status', 'pending')
            ->where('expires_at', '>', $now)
            ->whereNull('email_sent_at')
            ->where(function ($query) use ($claimExpiry) {
                $query->whereNull('email_claimed_at')
                    ->orWhere('email_claimed_at', '<', $claimExpiry);
            });

        if ($rawOfferedAt !== null) {
            $claimQuery->where('offered_at', $rawOfferedAt);
        }

        $claimed = $claimQuery->update(['email_claimed_at' => $now]);

        if ($claimed === 0) {
            $this->logSkip('already_claimed_or_sent');

            return;
        }

        $mailable = $this->buildMailable($offer, $offer->bookingRequest);

        try {
            Mail::to($teacher->email)->send($mailable);
        } catch (Throwable $exception) {
            // Release the claim so queue retries under $backoff and retryUntil()
            // can re-attempt delivery on transient SMTP/provider failures.
            TeacherOffer::query()
                ->whereKey($offer->id)
                ->whereNull('email_sent_at')
                ->when($rawOfferedAt !== null, fn ($query) => $query->where('offered_at', $rawOfferedAt))
                ->update(['email_claimed_at' => null]);

            throw $exception;
        }

        TeacherOffer::query()
            ->whereKey($offer->id)
            ->when($rawOfferedAt !== null, fn ($query) => $query->where('offered_at', $rawOfferedAt))
            ->update(['email_sent_at' => now()]);
    }

    private function buildMailable(TeacherOffer $offer, BookingRequest $bookingRequest): TeacherOfferMail
    {
        $timezone = 'Asia/Jakarta';
        $learningModeLabel = $bookingRequest->learning_mode === 'offline' ? 'Offline' : 'Online';

        $levelParts = array_values(array_filter([
            filled($bookingRequest->education_level) ? trim((string) $bookingRequest->education_level) : null,
            filled($bookingRequest->grade) ? trim((string) $bookingRequest->grade) : null,
        ]));
        $levelLabel = $levelParts !== [] ? implode(' — ', $levelParts) : '-';

        $scheduleDate = $bookingRequest->scheduled_date?->format('Y-m-d') ?? now($timezone)->format('Y-m-d');
        $startTime = trim((string) ($bookingRequest->start_time ?? '00:00'));
        $endTime = trim((string) ($bookingRequest->end_time ?? ''));

        $startAt = Carbon::parse("{$scheduleDate} {$startTime}", $timezone)->locale('id');
        $scheduleWib = $startAt->translatedFormat('l, d M Y, H:i');
        if ($endTime !== '') {
            $endAt = Carbon::parse("{$scheduleDate} {$endTime}", $timezone)->locale('id');
            $scheduleWib .= '–'.$endAt->format('H:i');
        }
        $scheduleWib .= ' WIB';

        $expiresAtWib = $offer->expires_at
            ->copy()
            ->timezone($timezone)
            ->locale('id')
            ->translatedFormat('d M Y, H:i').' WIB';

        $offerUrl = rtrim((string) config('app.frontend_url', 'http://127.0.0.1:8080'), '/').'/guru/permintaan';
        $distanceKm = $bookingRequest->learning_mode === 'offline' && $offer->distance_km !== null
            ? round((float) $offer->distance_km, 1)
            : null;

        return new TeacherOfferMail(
            tutorName: $offer->teacher?->name,
            subjectName: (string) $bookingRequest->subject_name,
            levelLabel: $levelLabel,
            learningModeLabel: $learningModeLabel,
            scheduleWib: $scheduleWib,
            expiresAtWib: $expiresAtWib,
            offerUrl: $offerUrl,
            distanceKm: $distanceKm,
        );
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function logSkip(string $reason, array $context = []): void
    {
        Log::info('teacher_offer_email.skipped', [
            'offer_id' => $this->offerId,
            'reason' => $reason,
            ...$context,
        ]);
    }
}
