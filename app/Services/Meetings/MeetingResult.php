<?php

namespace App\Services\Meetings;

final class MeetingResult
{
    public function __construct(
        public readonly string $joinUrl,
        public readonly ?string $hostUrl,
        public readonly ?string $externalId,
        public readonly ?string $passcode = null,
    ) {}
}
