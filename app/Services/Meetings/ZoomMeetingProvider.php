<?php

namespace App\Services\Meetings;

use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Zoom meetings through a Server-to-Server OAuth app (marketplace.zoom.us → Develop → Build App →
 * Server-to-Server OAuth, with the scopes meeting:write:meeting:admin and meeting:delete:meeting:admin).
 * Every lesson is created under one Zoom account of the school (ZOOM_HOST_USER, "me" by default).
 */
class ZoomMeetingProvider implements MeetingProvider
{
    public function key(): string
    {
        return 'zoom';
    }

    public function isConfigured(): bool
    {
        return filled(config('services.zoom.account_id')) && filled(config('services.zoom.client_id')) && filled(config('services.zoom.client_secret'));
    }

    public function create(string $title, CarbonInterface $start, int $minutes, ?string $agenda): MeetingResult
    {
        $host = rawurlencode((string) (config('services.zoom.host_user') ?: 'me'));
        $response = $this->call(fn (PendingRequest $http) => $http->post("https://api.zoom.us/v2/users/{$host}/meetings", [
            'topic' => mb_substr($title, 0, 200),
            'type' => 2,
            'start_time' => $start->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'duration' => $minutes,
            'timezone' => 'UTC',
            'agenda' => $agenda ? mb_substr($agenda, 0, 2000) : null,
            // Students wait in a lobby until the teacher lets them in, and arrive muted.
            'settings' => ['waiting_room' => true, 'join_before_host' => false, 'mute_upon_entry' => true, 'approval_type' => 2],
        ]));

        $data = $response->json();
        if (! $response->successful() || empty($data['join_url'])) {
            throw new MeetingException('Zoom did not create the meeting: '.($data['message'] ?? 'HTTP '.$response->status()).'.');
        }

        return new MeetingResult($data['join_url'], $data['start_url'] ?? null, isset($data['id']) ? (string) $data['id'] : null, $data['password'] ?? null);
    }

    public function cancel(string $externalId): void
    {
        $response = $this->call(fn (PendingRequest $http) => $http->delete('https://api.zoom.us/v2/meetings/'.rawurlencode($externalId)));
        // 204 deleted, 404 already gone.
        if (! $response->successful() && $response->status() !== 404) {
            throw new MeetingException('Zoom did not cancel the meeting: '.($response->json('message') ?? 'HTTP '.$response->status()).'.');
        }
    }

    /** Runs a request with a fresh access token, retrying once if Zoom says the token is stale. */
    private function call(callable $request)
    {
        try {
            $response = $request(Http::timeout(15)->acceptJson()->withToken($this->token()));
            if ($response->status() === 401) {
                Cache::forget('meetings.zoom.token');
                $response = $request(Http::timeout(15)->acceptJson()->withToken($this->token()));
            }

            return $response;
        } catch (ConnectionException) {
            throw new MeetingException('Zoom could not be reached. Try again in a moment.');
        }
    }

    private function token(): string
    {
        return Cache::remember('meetings.zoom.token', 3000, function () {
            $response = Http::timeout(15)->asForm()
                ->withBasicAuth((string) config('services.zoom.client_id'), (string) config('services.zoom.client_secret'))
                ->post('https://zoom.us/oauth/token', ['grant_type' => 'account_credentials', 'account_id' => config('services.zoom.account_id')]);
            if (! $response->successful() || ! $response->json('access_token')) {
                throw new MeetingException('Zoom refused the school\'s sign-in details. Check ZOOM_ACCOUNT_ID, ZOOM_CLIENT_ID and ZOOM_CLIENT_SECRET.');
            }

            return $response->json('access_token');
        });
    }
}
