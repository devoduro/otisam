<?php

namespace App\Services\Classroom;

use App\Models\Classroom\Classroom;
use App\Models\Classroom\LessonSession;
use App\Models\User;
use App\Services\Audit;
use App\Services\Meetings\GoogleMeetProvider;
use App\Services\Meetings\MeetingException;
use App\Services\Meetings\MeetingProvider;
use App\Services\Meetings\ZoomMeetingProvider;
use App\Services\Notifications\Notifier;
use Carbon\CarbonInterface;

/**
 * Schedules live lessons: makes the Zoom or Google Meet meeting through its API (or keeps a link
 * the teacher pasted), saves the lesson and tells the class. Cancelling removes the meeting again.
 */
class LessonScheduler
{
    /** @var array<string, MeetingProvider> */
    private array $providers;

    public function __construct(private readonly Notifier $notifier)
    {
        $this->providers = ['zoom' => new ZoomMeetingProvider, 'meet' => new GoogleMeetProvider];
    }

    /** Which ways of making a meeting this site can offer: key => whether the API keys are set. */
    public function available(): array
    {
        return ['zoom' => $this->providers['zoom']->isConfigured(), 'meet' => $this->providers['meet']->isConfigured(), 'link' => true];
    }

    /**
     * @param  array{title: string, starts_at: CarbonInterface, duration_minutes: int, provider: string, join_url?: ?string, description?: ?string}  $data
     *
     * @throws MeetingException
     */
    public function schedule(Classroom $classroom, User $teacher, array $data, bool $notify): LessonSession
    {
        if ($data['provider'] === 'link') {
            $join = $data['join_url'];
            $host = $passcode = $external = null;
        } else {
            $provider = $this->providers[$data['provider']];
            if (! $provider->isConfigured()) {
                throw new MeetingException(LessonSession::PROVIDERS[$data['provider']].' is not set up on this site yet. Paste a meeting link instead, or ask the administrator to add the API keys.');
            }
            $meeting = $provider->create($data['title'].' ('.$classroom->name.')', $data['starts_at'], $data['duration_minutes'], $data['description'] ?? null);
            [$join, $host, $external, $passcode] = [$meeting->joinUrl, $meeting->hostUrl, $meeting->externalId, $meeting->passcode];
        }

        $session = new LessonSession;
        $session->forceFill([
            'classroom_id' => $classroom->id,
            'teacher_id' => $teacher->id,
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'starts_at' => $data['starts_at'],
            'duration_minutes' => $data['duration_minutes'],
            'provider' => $data['provider'],
            'join_url' => $join,
            'host_url' => $host,
            'external_id' => $external,
            'passcode' => $passcode,
            'status' => 'scheduled',
        ])->save();

        Audit::record('classroom', 'lesson.scheduled', "Live lesson scheduled: {$session->title} ({$classroom->name}, ".$session->providerLabel().')', $session);
        if ($notify) {
            $this->tell($session, 'lesson.scheduled', 'New live lesson', 'live lesson "'.$session->title.'" is on '.$session->starts_at->format('D j M, g:ia').' ('.$session->duration_minutes.' min). Open '.route('learn.lessons.index').' to join when it starts.');
        }

        return $session;
    }

    /**
     * Cancels the lesson and removes the meeting. Returns a warning when the meeting could not be
     * removed at Zoom or Google (the lesson is cancelled here either way, so students see that).
     */
    public function cancel(LessonSession $session, bool $notify): ?string
    {
        $warning = null;
        if ($session->external_id && isset($this->providers[$session->provider])) {
            try {
                $this->providers[$session->provider]->cancel($session->external_id);
            } catch (MeetingException $e) {
                $warning = $e->getMessage().' Delete it by hand in '.$session->providerLabel().' if it is still there.';
            }
        }
        $session->forceFill(['status' => 'cancelled'])->save();
        Audit::record('classroom', 'lesson.cancelled', "Live lesson cancelled: {$session->title}", $session);
        if ($notify) {
            $this->tell($session, 'lesson.cancelled', 'Live lesson cancelled', 'the live lesson "'.$session->title.'" planned for '.$session->starts_at->format('D j M, g:ia').' is cancelled.');
        }

        return $warning;
    }

    /** Texts and emails the class a reminder about lessons starting within the next 30 minutes, once each. Returns how many lessons. */
    public function remindDue(): int
    {
        $lessons = LessonSession::scheduled()->whereNull('reminder_sent_at')
            ->whereBetween('starts_at', [now()->subMinutes(5), now()->addMinutes(30)])->with('classroom.students')->get();
        foreach ($lessons as $session) {
            $this->tell($session, 'lesson.reminder', 'Live lesson starting soon', 'the live lesson "'.$session->title.'" starts at '.$session->starts_at->format('g:ia').'. Open '.route('learn.lessons.index').' to join.');
            $session->forceFill(['reminder_sent_at' => now()])->save();
        }

        return $lessons->count();
    }

    private function tell(LessonSession $session, string $event, string $subject, string $body): void
    {
        $classroom = $session->classroom()->with('students')->first();
        $app = config('app.name');
        foreach ($classroom->students as $student) {
            $this->notifier->toUser($student, $event, 'classroom', "{$app}: {$subject}: {$session->title}",
                "{$classroom->name}: {$body}", "{$event}.{$session->id}.{$student->id}");
        }
    }
}
