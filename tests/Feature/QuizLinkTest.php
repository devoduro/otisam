<?php

namespace Tests\Feature;

use App\Enums\TeacherVerificationStatus;
use App\Models\Classroom\Assignment;
use App\Models\Classroom\Classroom;
use App\Models\Curriculum\Subject;
use App\Models\User;
use App\Services\Classroom\ClassListImporter;
use Database\Seeders\CurriculumSubjectsSeeder;
use Tests\TestCase;

/** The short link teachers share so students sign in and land on a quiz. */
class QuizLinkTest extends TestCase
{
    private User $teacher;

    private Classroom $classroom;

    private Assignment $quiz;

    /** @var array{name: string, class: string, username: string, pin: string} */
    private array $login;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CurriculumSubjectsSeeder::class);
        $this->teacher = User::factory()->teacher(TeacherVerificationStatus::Approved)->create();
        $computing = Subject::where('slug', 'computing')->firstOrFail();

        $this->actingAs($this->teacher)->post(route('teach.classes.store'), ['name' => '1S12', 'subject_id' => $computing->id, 'joining_open' => '1']);
        $this->classroom = Classroom::firstOrFail();
        $this->post(route('teach.assignments.store', $this->classroom), ['type' => 'quiz', 'title' => 'Section 2 test', 'time_limit_minutes' => 30]);
        $this->quiz = Assignment::firstOrFail();
        $this->post(route('teach.assignments.questions.store', $this->quiz), [
            'type' => 'mcq', 'subject_id' => $computing->id, 'stem' => 'A group of 4 bits is called a', 'options' => ['byte', 'word', 'nibble', 'kilobyte'], 'correct' => 'C',
        ])->assertSessionHasNoErrors();

        $rows = [['name' => 'Ama Owusu', 'class' => null, 'line' => 1]];
        $this->login = app(ClassListImporter::class)->import($this->teacher, $rows, $this->classroom)['created'][0];
        auth()->logout();
    }

    private function publish(): void
    {
        $this->actingAs($this->teacher)->post(route('teach.assignments.publish', $this->quiz))->assertSessionHas('success');
        auth()->logout();
    }

    public function test_the_link_is_short_and_uses_the_quiz_id(): void
    {
        $this->assertSame(url('/q/'.$this->quiz->ulid), route('quiz.link', $this->quiz));
    }

    public function test_a_signed_out_student_signs_in_and_lands_on_the_quiz(): void
    {
        $this->publish();

        $this->get(route('quiz.link', $this->quiz))->assertRedirect(route('login'));
        $this->get(route('login'))->assertOk()->assertSee('Sign in to open &quot;Section 2 test&quot;', false)->assertSee('username and PIN');

        // First sign-in asks for a phone number; skipping it carries on to the quiz.
        $this->post(route('login.attempt'), ['login' => $this->login['username'], 'password' => $this->login['pin']])
            ->assertRedirect(route('learn.phone'));
        $this->get(route('learn.phone'))->assertOk()->assertSee(route('learn.phone', ['skip' => 1]), false);
        $this->get(route('learn.phone', ['skip' => 1]))->assertRedirect(route('quiz.link', $this->quiz));
        $this->get(route('quiz.link', $this->quiz))->assertRedirect(route('learn.assignments.show', $this->quiz));
        $this->get(route('learn.assignments.show', $this->quiz))->assertOk()->assertSee('Section 2 test');
        auth()->logout();

        // Later sign-ins go straight back through the link to the quiz.
        $this->get(route('quiz.link', $this->quiz));
        $this->post(route('login.attempt'), ['login' => $this->login['username'], 'password' => $this->login['pin']])
            ->assertRedirect(route('quiz.link', $this->quiz));
    }

    public function test_saving_a_phone_number_on_first_sign_in_also_carries_on_to_the_quiz(): void
    {
        $this->publish();
        $this->get(route('quiz.link', $this->quiz));
        $this->post(route('login.attempt'), ['login' => $this->login['username'], 'password' => $this->login['pin']])->assertRedirect(route('learn.phone'));

        $this->post(route('learn.phone.store'), ['phone' => '0241234567'])->assertRedirect(route('quiz.link', $this->quiz));
    }

    public function test_skip_without_a_link_goes_to_the_dashboard(): void
    {
        $this->post(route('login.attempt'), ['login' => $this->login['username'], 'password' => $this->login['pin']])->assertRedirect(route('learn.phone'));
        $this->get(route('learn.phone', ['skip' => 1]))->assertRedirect(route('learn.dashboard'));
    }

    public function test_a_signed_in_student_goes_straight_to_the_quiz(): void
    {
        $this->publish();
        $student = User::where('username', $this->login['username'])->firstOrFail();

        $this->actingAs($student)->get(route('quiz.link', $this->quiz))->assertRedirect(route('learn.assignments.show', $this->quiz));
    }

    public function test_a_draft_is_not_named_to_guests_and_not_opened_for_students(): void
    {
        $this->get(route('quiz.link', $this->quiz))->assertRedirect(route('login'));
        $this->get(route('login'))->assertSee('Sign in to open your class work.')->assertDontSee('Section 2 test');

        $student = User::where('username', $this->login['username'])->firstOrFail();
        $this->actingAs($student)->get(route('quiz.link', $this->quiz))->assertRedirect(route('learn.classes.index'))
            ->assertSessionHas('error', 'This work has not been given to your class yet. Ask your teacher.');
    }

    public function test_a_student_outside_the_class_is_told_why(): void
    {
        $this->publish();
        $outsider = User::factory()->student()->create();

        $this->actingAs($outsider)->get(route('quiz.link', $this->quiz))->assertRedirect(route('learn.classes.index'))
            ->assertSessionHas('error', fn ($message) => str_contains($message, 'for the class 1S12, and you are not in it'));
    }

    public function test_a_teacher_opening_the_link_is_sent_home(): void
    {
        $this->publish();

        $this->actingAs($this->teacher)->get(route('quiz.link', $this->quiz))->assertRedirect(route('teach.dashboard'))
            ->assertSessionHas('status', fn ($message) => str_contains($message, 'for students'));
    }

    public function test_an_unknown_or_deleted_quiz_link_is_not_found(): void
    {
        $this->get('/q/01notaquiz000000000000000')->assertNotFound();

        $this->quiz->delete();
        $this->get(route('quiz.link', $this->quiz))->assertNotFound();
    }

    public function test_the_quiz_page_offers_the_link_whatsapp_and_class_message(): void
    {
        $page = $this->actingAs($this->teacher)->get(route('teach.assignments.show', $this->quiz))->assertOk();
        $link = route('quiz.link', $this->quiz);

        $page->assertSee('Share with students')->assertSee('value="'.$link.'"', false)
            ->assertSee('Publish first')
            ->assertSee('https://wa.me/?text='.rawurlencode('Section 2 test: open '.$link.' and sign in with your username and PIN. You have 30 minutes once you start.'), false)
            ->assertSee(route('teach.classes.message', [$this->classroom, 'body' => 'Section 2 test: open '.$link.' and sign in with your username and PIN. You have 30 minutes once you start.']), false);

        $this->post(route('teach.assignments.publish', $this->quiz));
        $this->get(route('teach.assignments.show', $this->quiz))->assertDontSee('Publish first');
    }

    public function test_the_class_message_page_is_filled_in_with_the_link(): void
    {
        $text = 'Section 2 test: open '.route('quiz.link', $this->quiz).' and sign in with your username and PIN.';

        $this->actingAs($this->teacher)->get(route('teach.classes.message', [$this->classroom, 'body' => $text]))->assertOk()
            ->assertSee('>'.e($text).'</textarea>', false);
        $this->get(route('teach.classes.message', [$this->classroom, 'body' => ['not', 'text']]))->assertOk();
    }
}
