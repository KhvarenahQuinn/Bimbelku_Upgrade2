<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * PII-safe tutor offer email. Accepts only allowlisted non-PII primitives —
 * never Eloquent BookingRequest or student User models — so student phone,
 * email, street address, maps link, and coordinates cannot leak pre-acceptance.
 */
class TeacherOfferMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly ?string $tutorName,
        public readonly string $subjectName,
        public readonly string $levelLabel,
        public readonly string $learningModeLabel,
        public readonly string $scheduleWib,
        public readonly string $expiresAtWib,
        public readonly string $offerUrl,
        public readonly ?float $distanceKm = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Penawaran Kelas Baru: {$this->subjectName} ({$this->learningModeLabel}) — BimbelKu",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.teacher_offer',
            text: 'emails.teacher_offer_text',
            with: [
                'tutorName' => $this->tutorName,
                'subjectName' => $this->subjectName,
                'levelLabel' => $this->levelLabel,
                'learningModeLabel' => $this->learningModeLabel,
                'scheduleWib' => $this->scheduleWib,
                'expiresAtWib' => $this->expiresAtWib,
                'offerUrl' => $this->offerUrl,
                'distanceKm' => $this->distanceKm,
            ],
        );
    }
}
