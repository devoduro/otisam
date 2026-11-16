<?php

namespace App\Services\Meetings;

use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Google Meet links made as Google Calendar events with a Meet conference. All lessons are created
 * on one Google account of the school (GOOGLE_CALENDAR_ID, "primary" by default) that has granted
 * the Calendar API once; its refresh token is kept in .env (see docs/LIVE_LESSONS.md).
 */
class GoogleMeetProvider implements MeetingProvider
{
    public function key(): string
    {
        return 'meet';
    }

    public function isConfigured(): bool
    {
        return filled(config('services.google.client_id')) && filled(config('services.google.client_secret')) && filled(config('services.google.refresh_token'));
    }

    public function create(string $title, CarbonInterface $start, int $minutes, ?string $agenda): MeetingResult
    {
        $calendar = rawurlencode((string) (config('services.google.calendar_id') ?: 'primary'));
        $response = $this->call(fn (PendingRequest $http) => $http->post("https://www.googleapis.com/calendar/v3/calendars/{$calendar}/events?conferenceDataVersion=1&sendUpdates=none", [
            'summary' => mb_substr($title, 0, 200),
            'description' => $agenda,
            'start' => ['dateTime' => $start->copy()->utc()->format('Y-m-d\TH:i:s\Z'), 'timeZone' => 'UTC'],
            'end' => ['dateTime' => $start->copy()->addMinutes($minutes)->utc()->format('Y-m-d\TH:i:s\Z'), 'timeZone' => 'UTC'],
            'conferenceData' => ['createRequest' => ['requestId' => (string) Str::uuid(), 'conferenceSolutionKey' => ['type' => 'hangoutsMeet']]],
        ]));

        $data = $response->json();
        $link = $data['hangoutLink'] ?? collect($data['conferenceData']['entryPoints'] ?? [])->firstWhere('entryPointType', 'video')['uri'] ?? null;
        if (! $response->successful() || ! $link) {
            throw new MeetingException('Google Meet did not create the meeting: '.($data['error']['message'] ?? 'HTTP '.$response->status()).'.');
        }

        return new MeetingResult($link, $data['htmlLink'] ?? null, $data['id'] ?? null);
    }

    public function cancel(string $externalId): void
    {
        $calendar = rawurlencode((string) (config('services.google.calendar_id') ?: 'primary'));
        $response = $this->call(fn (PendingRequest $http) => $http->delete("https://www.googleapis.com/calendar/v3/calendars/{$calendar}/events/".rawurlencode($externalId).'?sendUpdates=none'));
        // 204 deleted; 404 or 410 already gone.
        if (! $response->successful() && ! in_array($response->status(), [404, 410], true)) {
            throw new MeetingException('Google did not cancel the meeting: '.($response->json('error.message') ?? 'HTTP '.$response->status()).'.');
        }
    }

    private function call(callable $request)
    {
        try {
            $response = $request(Http::timeout(15)->acceptJson()->withToken($this->token()));
            if ($response->status() === 401) {
                Cache::forget('meetings.google.token');
                $response = $request(Http::timeout(15)->acceptJson()->withToken($this->token()));
            }

            return $response;
        } catch (ConnectionException) {
            throw new MeetingException('Google could not be reached. Try again in a moment.');
        }
    }

    private function token(): string
    {
        return Cache::remember('meetings.google.token', 3000, function () {
            $response = Http::timeout(15)->asForm()->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'refresh_token',
                'client_id' => config('services.google.client_id'),
                'client_secret' => config('services.google.client_secret'),
                'refresh_token' => config('services.google.refresh_token'),
            ]);
            if (! $response->successful() || ! $response->json('access_token')) {
                throw new MeetingException('Google refused the school\'s sign-in details. The refresh token may have been revoked: make a new one (see docs/LIVE_LESSONS.md).');
            }

            return $response->json('access_token');
        });
    }
}
