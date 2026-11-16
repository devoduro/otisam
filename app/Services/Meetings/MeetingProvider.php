<?php

namespace App\Services\Meetings;

use Carbon\CarbonInterface;

/** Creates and cancels online meetings for live lessons (Zoom, Google Meet). */
interface MeetingProvider
{
    /** "zoom" or "meet": stored on the lesson. */
    public function key(): string;

    /** True when the API credentials are in .env. */
    public function isConfigured(): bool;

    /** @throws MeetingException when the provider refuses or cannot be reached */
    public function create(string $title, CarbonInterface $start, int $minutes, ?string $agenda): MeetingResult;

    /** Best effort: a meeting that is already gone is not an error. @throws MeetingException */
    public function cancel(string $externalId): void;
}
