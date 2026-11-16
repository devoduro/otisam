<?php

namespace Tests\Feature;

use App\Enums\TeacherVerificationStatus;
use App\Jobs\SendNotificationMessage;
use App\Models\Classroom\Assignment;
use App\Models\Classroom\ClassMessage;
use App\Models\Classroom\Classroom;
use App\Models\Classroom\LessonSession;
use App\Models\Classroom\Submission;
use App\Models\Curriculum\Subject;
use App\Models\LoginEvent;
use App\Models\NotificationMessage;
use App\Models\QuestionBank\QuizAttempt;
use App\Models\User;
use App\Services\Classroom\ClassMessenger;
use Database\Seeders\CurriculumSubjectsSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Student activity logs, live lessons (Zoom / Google Meet) and bulk SMS or email for teachers. */
class TeacherToolsTest extends TestCase
{
    private User $teacher;

    private Classroom $class;

    /** @var array<string, User> */
    private array $students = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CurriculumSubjectsSeeder::class);
        Queue::fake();
        Cache::flush();

        $this->teacher = User::factory()->teacher(TeacherVerificationStatus::Approved)->create(['name' => 'Kofi Mensah']);
        $this->class = $this->makeClass($this->teacher, '1S12');
        foreach (['Ama Owusu' => '0241111111', 'Kwame Boateng' => '0242222222', 'Esi Mensah' => null] as $name => $phone) {
            $student = User::factory()->student()->create(['name' => $name, 'phone' => $phone, 'email' => null, 'last_login_at' => null]);
            $this->class->students()->attach($student->id, ['joined_at' => now()]);
            $this->students[$name] = $student;
        }
    }

    private function makeClass(User $teacher, string $name): Classroom
    {
        $class = new Classroom(['name' => $name]);
        $class->forceFill(['teacher_id' => $teacher->id])->save();

        return $class;
    }

    // --- Student activity -------------------------------------------------------------------

    private function quizFor(Classroom $class, string $title = 'Mid-sem'): Assignment
    {
        $quiz = new Assignment(['type' => 'quiz', 'title' => $title]);
        $quiz->forceFill(['classroom_id' => $class->id, 'teacher_id' => $class->teacher_id, 'status' => 'published', 'published_at' => now()])->save();

        return $quiz;
    }

    public function test_teacher_sees_what_each_student_did(): void
    {
        $ama = $this->students['Ama Owusu'];
        $ama->forceFill(['last_login_at' => now()->subHours(2)])->save();
        LoginEvent::create(['user_id' => $ama->id, 'identifier_hash' => 'x', 'success' => true, 'ip_address' => '192.168.10.77', 'user_agent' => 'Mozilla/5.0 (Linux; Android 13) Mobile Safari']);
        LoginEvent::create(['user_id' => $ama->id, 'identifier_hash' => 'x', 'success' => false, 'ip_address' => '10.0.0.9', 'user_agent' => 'Chrome']);
        $quiz = $this->quizFor($this->class);
        (new Submission)->forceFill(['assignment_id' => $quiz->id, 'student_id' => $ama->id, 'started_at' => now()->subHour(), 'submitted_at' => now()->subMinutes(30), 'tab_leaves' => 2, 'score' => 30, 'max_score' => 40])->save();
        $attempt = new QuizAttempt(['kind' => 'practice', 'score' => 7, 'total' => 10, 'seconds' => 300]);
        $attempt->user_id = $ama->id;
        $attempt->subject_id = Subject::where('slug', 'core-mathematics')->value('id');
        $attempt->save();

        $page = $this->actingAs($this->teacher)->get(route('teach.activity.index'))->assertOk()
            ->assertSee('1S12')->assertSee('Ama Owusu')->assertSee('Esi Mensah')
            ->assertSee('signed in')->assertSee('on a phone')
            ->assertSee('submitted quiz')
            ->assertSee('Mid-sem: 30/40, left the page 2×')->assertSee('Core Mathematics: 7/10');
        // Failed sign-ins and addresses never show.
        $page->assertDontSee('192.168.10.77')->assertDontSee('10.0.0.9');
        // Ama: 1 sign-in, 1 of 1 piece of work, 75% average.
        $page->assertSee('1/1')->assertSee('75%');
    }

    public function test_activity_is_limited_to_the_teachers_own_classes_and_can_be_filtered_by_student(): void
    {
        $other = User::factory()->teacher(TeacherVerificationStatus::Approved)->create();
        $theirs = $this->makeClass($other, 'Other class');
        $stranger = User::factory()->student()->create(['name' => 'Yaw Stranger']);
        $theirs->students()->attach($stranger->id, ['joined_at' => now()]);
        LoginEvent::create(['user_id' => $stranger->id, 'identifier_hash' => 'y', 'success' => true, 'user_agent' => 'Chrome']);
        LoginEvent::create(['user_id' => $this->students['Ama Owusu']->id, 'identifier_hash' => 'a', 'success' => true, 'user_agent' => 'Chrome']);
        LoginEvent::create(['user_id' => $this->students['Kwame Boateng']->id, 'identifier_hash' => 'k', 'success' => true, 'user_agent' => 'Chrome']);

        $this->actingAs($this->teacher)->get(route('teach.activity.index'))->assertOk()->assertDontSee('Yaw Stranger')->assertDontSee('Other class');
        $this->get(route('teach.activity.index', ['class' => $theirs->ulid]))->assertNotFound();

        $log = $this->get(route('teach.activity.index', ['class' => $this->class->ulid, 'student' => $this->students['Ama Owusu']->id]))->getContent();
        $logPart = substr($log, strpos($log, 'Activity log'));
        $this->assertStringContainsString('Ama Owusu', $logPart);
        $this->assertStringNotContainsString('Kwame Boateng', $logPart);

        // Students cannot open it.
        $this->actingAs($this->students['Ama Owusu'])->get(route('teach.activity.index'))->assertRedirect(route('learn.dashboard'));
    }

    public function test_activity_downloads_as_spreadsheets_without_formula_injection(): void
    {
        User::whereKey($this->students['Esi Mensah']->id)->update(['name' => '=HYPERLINK("http://evil")']);
        LoginEvent::create(['user_id' => $this->students['Esi Mensah']->id, 'identifier_hash' => 'e', 'success' => true, 'user_agent' => 'Chrome']);

        $summary = $this->actingAs($this->teacher)->get(route('teach.activity.download', ['type' => 'summary']))->assertOk()->streamedContent();
        $this->assertStringContainsString('Class,Student,Username', $summary);
        $this->assertStringContainsString('1S12,"\'=HYPERLINK', $summary);
        $log = $this->get(route('teach.activity.download', ['type' => 'log']))->assertOk()->streamedContent();
        $this->assertStringContainsString('When,Student,Class,What,Details', $log);
        $this->assertStringContainsString('Signed in', $log);
    }

    // --- Bulk SMS and email -----------------------------------------------------------------

    public function test_teacher_texts_the_class_and_it_is_queued_and_logged(): void
    {
        $this->students['Kwame Boateng']->forceFill(['email' => 'kwame@example.com'])->save();

        $this->actingAs($this->teacher)->get(route('teach.classes.message', $this->class))->assertOk()
            ->assertSee('2 of 3 students have a phone number')->assertSee('1 have an email address');
        $this->post(route('teach.classes.message.store', $this->class), ['channel' => 'sms', 'audience' => 'students', 'who' => 'all', 'body' => 'Class starts at 8am tomorrow.'])
            ->assertRedirect(route('teach.classes.message', $this->class))->assertSessionHas('success');

        $sms = NotificationMessage::where('event_key', 'class.message')->where('channel', 'sms')->orderBy('recipient')->get();
        $this->assertSame(['0241111111', '0242222222'], $sms->pluck('recipient')->all());
        $this->assertSame('Class starts at 8am tomorrow. - Kofi Mensah', $sms[0]->body);
        Queue::assertPushed(SendNotificationMessage::class, 2);

        $message = ClassMessage::firstOrFail();
        $this->assertSame([2, 1], [$message->recipients, $message->skipped]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'class.message.sent']);
        $this->get(route('teach.classes.message', $this->class))->assertSee('Class starts at 8am tomorrow.')->assertSee('2 queued');
    }

    public function test_email_goes_to_students_with_an_address_and_can_be_limited_to_chosen_students(): void
    {
        $this->students['Ama Owusu']->forceFill(['email' => 'ama@example.com'])->save();
        $this->students['Kwame Boateng']->forceFill(['email' => 'kwame@example.com'])->save();

        $this->actingAs($this->teacher)->post(route('teach.classes.message.store', $this->class), [
            'channel' => 'mail', 'audience' => 'students', 'who' => 'some', 'students' => [$this->students['Kwame Boateng']->id], 'subject' => 'Bring your books', 'body' => 'Bring your exercise books tomorrow.',
        ])->assertSessionHasNoErrors();

        $mail = NotificationMessage::where('event_key', 'class.message')->get();
        $this->assertCount(1, $mail);
        $this->assertSame(['mail', 'kwame@example.com', 'Bring your books'], [$mail[0]->channel, $mail[0]->recipient, $mail[0]->subject]);
        $this->assertStringContainsString('Kofi Mensah', $mail[0]->body);

        $this->post(route('teach.classes.message.store', $this->class), ['channel' => 'mail', 'audience' => 'students', 'who' => 'some', 'body' => 'Hello everyone here.'])->assertSessionHasErrors('students');
    }

    public function test_students_without_a_phone_are_reached_on_their_guardians_number_once_per_number(): void
    {
        foreach (['Ama Owusu', 'Kwame Boateng', 'Esi Mensah'] as $name) {
            $this->students[$name]->forceFill(['phone' => null])->save();
        }
        // Ama and Kwame are siblings: one parent number. Esi has none.
        $this->students['Ama Owusu']->studentProfile->forceFill(['guardian_phone' => '0205550000'])->save();
        $this->students['Kwame Boateng']->studentProfile->forceFill(['guardian_phone' => '020 555 0000'])->save();

        $this->actingAs($this->teacher)->post(route('teach.classes.message.store', $this->class), ['channel' => 'sms', 'audience' => 'students', 'who' => 'all', 'body' => 'Test message to parents.'])
            ->assertSessionHasErrors('audience');
        $this->post(route('teach.classes.message.store', $this->class), ['channel' => 'sms', 'audience' => 'guardians', 'who' => 'all', 'body' => 'Test message to parents.'])->assertSessionHasNoErrors();

        $sent = NotificationMessage::where('event_key', 'class.message')->get();
        $this->assertSame(['0205550000'], $sent->pluck('recipient')->all());
        $this->assertSame(1, ClassMessage::firstOrFail()->skipped);
    }

    public function test_message_rules_ownership_html_and_the_daily_limit(): void
    {
        $payload = ['channel' => 'sms', 'audience' => 'students', 'who' => 'all', 'body' => 'Short test message.'];
        $other = User::factory()->teacher(TeacherVerificationStatus::Approved)->create();
        $this->actingAs($other)->get(route('teach.classes.message', $this->class))->assertNotFound();
        $this->post(route('teach.classes.message.store', $this->class), $payload)->assertNotFound();
        $this->actingAs($this->students['Ama Owusu'])->post(route('teach.classes.message.store', $this->class), $payload)->assertRedirect(route('learn.dashboard'));

        $this->actingAs($this->teacher)->post(route('teach.classes.message.store', $this->class), ['body' => '<b>Hi</b> everyone'] + $payload)->assertSessionHasErrors('body');

        config(['platform.messaging.daily_limit' => 3]);
        $this->post(route('teach.classes.message.store', $this->class), $payload)->assertSessionHasNoErrors();   // 2 of 3
        $this->post(route('teach.classes.message.store', $this->class), $payload)->assertSessionHasErrors('body'); // would be 4
        $this->assertSame(1, ClassMessage::count());
    }

    public function test_sms_length_is_counted_in_parts(): void
    {
        $this->assertSame(0, ClassMessenger::smsParts(''));
        $this->assertSame(1, ClassMessenger::smsParts(str_repeat('a', 160)));
        $this->assertSame(2, ClassMessenger::smsParts(str_repeat('a', 161)));
        $this->assertSame(1, ClassMessenger::smsParts(str_repeat('é', 70).''));
        // One non-Latin character makes it a 70-character message: 160 characters need 3 parts.
        $this->assertSame(3, ClassMessenger::smsParts(str_repeat('a', 159).'你'));
    }

    // --- Live lessons -----------------------------------------------------------------------

    private function lessonPayload(array $overrides = []): array
    {
        return $overrides + [
            'class' => $this->class->ulid, 'title' => 'Binary numbers revision', 'date' => now()->addDay()->format('Y-m-d'), 'time' => '09:30',
            'duration_minutes' => 45, 'provider' => 'zoom', 'notify' => '1',
        ];
    }

    private function fakeZoom(): void
    {
        config(['services.zoom.account_id' => 'acc', 'services.zoom.client_id' => 'cid', 'services.zoom.client_secret' => 'secret']);
        Http::fake([
            'zoom.us/oauth/token' => Http::response(['access_token' => 'zoom-token', 'expires_in' => 3600]),
            'api.zoom.us/v2/users/me/meetings' => Http::response(['id' => 987654321, 'join_url' => 'https://zoom.us/j/987654321?pwd=abc', 'start_url' => 'https://zoom.us/s/987654321?zak=host', 'password' => 'p4ss']),
            'api.zoom.us/v2/meetings/*' => Http::response('', 204),
        ]);
    }

    public function test_teacher_schedules_a_zoom_lesson_through_the_api_and_the_class_is_told(): void
    {
        $this->fakeZoom();
        $day = now()->addDay()->format('Y-m-d');

        $this->actingAs($this->teacher)->get(route('teach.lessons.index'))->assertOk()->assertSee('Schedule a lesson');
        $this->post(route('teach.lessons.store'), $this->lessonPayload())->assertRedirect(route('teach.lessons.index'))->assertSessionHas('success');

        Http::assertSent(fn ($r) => $r->url() === 'https://api.zoom.us/v2/users/me/meetings'
            && $r->hasHeader('Authorization', 'Bearer zoom-token')
            && $r['topic'] === 'Binary numbers revision (1S12)' && $r['duration'] === 45
            && $r['start_time'] === $day.'T09:30:00Z' && $r['settings']['waiting_room'] === true);

        $lesson = LessonSession::firstOrFail();
        $this->assertSame(['zoom', 'https://zoom.us/j/987654321?pwd=abc', 'https://zoom.us/s/987654321?zak=host', '987654321', 'p4ss'], [$lesson->provider, $lesson->join_url, $lesson->host_url, $lesson->external_id, $lesson->passcode]);
        // All three students are told (SMS where there is a phone, email where there is an address; here two phones).
        $this->assertSame(2, NotificationMessage::where('event_key', 'lesson.scheduled')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'lesson.scheduled']);

        // The teacher gets a Start button with the host link.
        $this->get(route('teach.lessons.index'))->assertSee('Binary numbers revision')->assertSee('zak=host', false);
    }

    public function test_teacher_schedules_a_google_meet_lesson(): void
    {
        config(['services.google.client_id' => 'gid', 'services.google.client_secret' => 'gsecret', 'services.google.refresh_token' => 'refresh']);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'g-token']),
            'www.googleapis.com/calendar/v3/calendars/primary/events*' => Http::response(['id' => 'evt123', 'hangoutLink' => 'https://meet.google.com/abc-defg-hij', 'htmlLink' => 'https://calendar.google.com/event?eid=1']),
        ]);

        $this->actingAs($this->teacher)->post(route('teach.lessons.store'), $this->lessonPayload(['provider' => 'meet']))->assertSessionHas('success');

        Http::assertSent(fn ($r) => str_contains($r->url(), 'conferenceDataVersion=1') && $r['conferenceData']['createRequest']['conferenceSolutionKey']['type'] === 'hangoutsMeet' && $r['end']['dateTime'] === now()->addDay()->format('Y-m-d').'T10:15:00Z');
        $lesson = LessonSession::firstOrFail();
        $this->assertSame(['meet', 'https://meet.google.com/abc-defg-hij', 'evt123'], [$lesson->provider, $lesson->join_url, $lesson->external_id]);
    }

    public function test_provider_problems_are_shown_and_nothing_is_saved(): void
    {
        // Not set up on this site.
        $this->actingAs($this->teacher)->post(route('teach.lessons.store'), $this->lessonPayload())->assertSessionHas('error');
        $this->assertSame(0, LessonSession::count());

        // Zoom refuses the request.
        config(['services.zoom.account_id' => 'acc', 'services.zoom.client_id' => 'cid', 'services.zoom.client_secret' => 'secret']);
        Http::fake([
            'zoom.us/oauth/token' => Http::response(['access_token' => 'zoom-token']),
            'api.zoom.us/v2/users/me/meetings' => Http::response(['code' => 200, 'message' => 'Invalid access token, does not contain scopes'], 400),
        ]);
        $this->post(route('teach.lessons.store'), $this->lessonPayload())->assertSessionHas('error', fn ($m) => str_contains($m, 'Invalid access token'));
        $this->assertSame(0, LessonSession::count());
        $this->assertSame(0, NotificationMessage::where('event_key', 'lesson.scheduled')->count());
    }

    public function test_a_pasted_link_needs_no_api_and_only_https_links_are_accepted(): void
    {
        $this->actingAs($this->teacher)->post(route('teach.lessons.store'), $this->lessonPayload(['provider' => 'link', 'join_url' => 'http://example.com/room']))->assertSessionHasErrors('join_url');
        $this->post(route('teach.lessons.store'), $this->lessonPayload(['provider' => 'link']))->assertSessionHasErrors('join_url');
        $this->post(route('teach.lessons.store'), $this->lessonPayload(['provider' => 'link', 'join_url' => 'javascript:alert(1)']))->assertSessionHasErrors('join_url');
        $this->post(route('teach.lessons.store'), $this->lessonPayload(['provider' => 'link', 'join_url' => 'https://teams.microsoft.com/l/meetup-join/abc', 'notify' => '0']))->assertSessionHas('success');

        Http::assertNothingSent();
        $this->assertSame(0, NotificationMessage::where('event_key', 'lesson.scheduled')->count());
        $this->post(route('teach.lessons.store'), $this->lessonPayload(['provider' => 'link', 'join_url' => 'https://meet.google.com/x', 'date' => now()->subDay()->format('Y-m-d')]))->assertSessionHasErrors('date');
        $other = User::factory()->teacher(TeacherVerificationStatus::Approved)->create();
        $this->actingAs($other)->post(route('teach.lessons.store'), $this->lessonPayload(['provider' => 'link', 'join_url' => 'https://meet.google.com/x']))->assertNotFound();
    }

    public function test_cancelling_removes_the_meeting_and_tells_the_class(): void
    {
        $this->fakeZoom();
        $this->actingAs($this->teacher)->post(route('teach.lessons.store'), $this->lessonPayload());
        $lesson = LessonSession::firstOrFail();

        $other = User::factory()->teacher(TeacherVerificationStatus::Approved)->create();
        $this->actingAs($other)->post(route('teach.lessons.cancel', $lesson))->assertNotFound();

        $this->actingAs($this->teacher)->post(route('teach.lessons.cancel', $lesson))->assertSessionHas('success');
        Http::assertSent(fn ($r) => $r->method() === 'DELETE' && $r->url() === 'https://api.zoom.us/v2/meetings/987654321');
        $this->assertSame('cancelled', $lesson->fresh()->status);
        $this->assertSame(2, NotificationMessage::where('event_key', 'lesson.cancelled')->count());

        $this->actingAs($this->students['Ama Owusu'])->get(route('learn.lessons.index'))->assertOk()->assertDontSee('Binary numbers revision');
    }

    public function test_students_see_the_join_button_only_near_the_start_and_only_for_their_classes(): void
    {
        $session = new LessonSession;
        $session->forceFill(['classroom_id' => $this->class->id, 'teacher_id' => $this->teacher->id, 'title' => 'Binary numbers revision', 'starts_at' => now()->addHours(3), 'duration_minutes' => 40,
            'provider' => 'link', 'join_url' => 'https://meet.google.com/abc-defg-hij', 'status' => 'scheduled'])->save();
        $ama = $this->students['Ama Owusu'];

        $this->actingAs($ama)->get(route('learn.lessons.index'))->assertOk()->assertSee('Binary numbers revision')->assertSee('hours from now')->assertDontSee('meet.google.com');

        $session->forceFill(['starts_at' => now()->addMinutes(10)])->save();
        $this->get(route('learn.lessons.index'))->assertSee('Join lesson')->assertSee('https://meet.google.com/abc-defg-hij');

        $session->forceFill(['starts_at' => now()->subMinutes(30)])->save();
        $this->get(route('learn.lessons.index'))->assertSee('Join lesson');

        $session->forceFill(['starts_at' => now()->subHours(2)])->save();
        $this->get(route('learn.lessons.index'))->assertDontSee('Binary numbers revision');

        $session->forceFill(['starts_at' => now()->addMinutes(10)])->save();
        $this->actingAs(User::factory()->student()->create())->get(route('learn.lessons.index'))->assertDontSee('Binary numbers revision');
        $this->actingAs($this->teacher)->get(route('learn.lessons.index'))->assertRedirect(route('teach.dashboard'));
    }

    public function test_a_reminder_goes_out_once_for_a_lesson_starting_soon(): void
    {
        $soon = new LessonSession;
        $soon->forceFill(['classroom_id' => $this->class->id, 'teacher_id' => $this->teacher->id, 'title' => 'Soon', 'starts_at' => now()->addMinutes(20), 'duration_minutes' => 40, 'provider' => 'link', 'join_url' => 'https://meet.google.com/a', 'status' => 'scheduled'])->save();
        $later = new LessonSession;
        $later->forceFill(['classroom_id' => $this->class->id, 'teacher_id' => $this->teacher->id, 'title' => 'Later', 'starts_at' => now()->addHours(5), 'duration_minutes' => 40, 'provider' => 'link', 'join_url' => 'https://meet.google.com/b', 'status' => 'scheduled'])->save();

        $this->artisan('lessons:remind')->expectsOutputToContain('1 lesson')->assertSuccessful();
        $this->assertSame(2, NotificationMessage::where('event_key', 'lesson.reminder')->count());
        $this->assertNotNull($soon->fresh()->reminder_sent_at);
        $this->assertNull($later->fresh()->reminder_sent_at);

        $this->artisan('lessons:remind')->expectsOutputToContain('0 lesson')->assertSuccessful();
        $this->assertSame(2, NotificationMessage::where('event_key', 'lesson.reminder')->count());
    }

    public function test_class_page_shows_each_students_phone_number(): void
    {
        $this->students['Esi Mensah']->studentProfile->forceFill(['guardian_phone' => '0205550000'])->save();

        $this->actingAs($this->teacher)->get(route('teach.classes.show', $this->class))->assertOk()
            ->assertSee('href="tel:0241111111"', false)->assertSee('0242222222')
            ->assertSee('No phone number')->assertSee('Parent')->assertSee('0205550000');

        // Another teacher cannot see this class, so cannot see the numbers.
        $other = User::factory()->teacher(TeacherVerificationStatus::Approved)->create();
        $this->actingAs($other)->get(route('teach.classes.show', $this->class))->assertNotFound();
    }

    public function test_pages_link_to_the_new_tools(): void
    {
        $this->actingAs($this->teacher)->get(route('teach.classes.show', $this->class))->assertOk()
            ->assertSee('Message class')->assertSee('Live lesson')->assertSee(route('teach.activity.index', ['class' => $this->class->ulid]), false);
        $this->get(route('teach.dashboard'))->assertOk()->assertSee('Student activity')->assertSee('Live lessons');
        $this->actingAs($this->students['Ama Owusu'])->get(route('learn.dashboard'))->assertOk()->assertSee('Live lessons');
    }
}
