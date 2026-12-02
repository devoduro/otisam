<?php

namespace Tests\Feature;

use App\Enums\TeacherVerificationStatus;
use App\Models\Classroom\Assignment;
use App\Models\Classroom\Classroom;
use App\Models\Classroom\Submission;
use App\Models\Curriculum\Subject;
use App\Models\User;
use Database\Seeders\CurriculumSubjectsSeeder;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Teachers print who took part in a quiz and who did not. */
class QuizParticipationTest extends TestCase
{
    private User $teacher;

    private Classroom $classroom;

    private Assignment $quiz;

    /** @var array<string, User> */
    private array $students = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CurriculumSubjectsSeeder::class);
        $this->teacher = User::factory()->teacher(TeacherVerificationStatus::Approved)->create();
        $this->teacher->teacherProfile->update(['school_name' => 'Accra Academy']);
        $computing = Subject::where('slug', 'computing')->firstOrFail();

        $this->actingAs($this->teacher)->post(route('teach.classes.store'), ['name' => '1S12', 'subject_id' => $computing->id, 'joining_open' => '1']);
        $this->classroom = Classroom::firstOrFail();
        $this->post(route('teach.assignments.store', $this->classroom), ['type' => 'quiz', 'title' => 'Section 2 test', 'time_limit_minutes' => 30]);
        $this->quiz = Assignment::firstOrFail();
        foreach (['Q1', 'Q2'] as $stem) {
            $this->post(route('teach.assignments.questions.store', $this->quiz), [
                'type' => 'mcq', 'subject_id' => $computing->id, 'stem' => "{$stem}: pick B", 'options' => ['w', 'x', 'y', 'z'], 'correct' => 'B',
            ])->assertSessionHasNoErrors();
        }
        $this->post(route('teach.assignments.publish', $this->quiz))->assertSessionHas('success');

        foreach (['Yaw Mensah', 'Ama Owusu', 'Esi Asante', 'Kofi Boateng'] as $name) {
            $student = User::factory()->student()->create(['name' => $name]);
            $this->classroom->students()->attach($student->id, ['joined_at' => now()]);
            $this->students[explode(' ', $name)[0]] = $student;
        }
        $this->students['Esi']->studentProfile()->updateOrCreate([], ['guardian_phone' => '0201112222']);

        // Ama scores 50%, Kofi 100%; Esi started but never submitted; Yaw never opened it.
        $this->sit('Ama', 1, 600);
        $this->sit('Kofi', 2, 300);
        (new Submission)->forceFill(['assignment_id' => $this->quiz->id, 'student_id' => $this->students['Esi']->id, 'started_at' => now()])->save();
    }

    private function sit(string $name, int $right, int $seconds): void
    {
        $started = now()->subHour();
        (new Submission)->forceFill([
            'assignment_id' => $this->quiz->id, 'student_id' => $this->students[$name]->id, 'started_at' => $started,
            'submitted_at' => $started->copy()->addSeconds($seconds), 'graded_at' => now(), 'answers' => [], 'score' => $right, 'max_score' => 2,
        ])->save();
    }

    private function printed(array $query = []): TestResponse
    {
        return $this->actingAs($this->teacher)->get(route('teach.assignments.participation', [$this->quiz] + $query))->assertOk();
    }

    public function test_both_lists_with_counts(): void
    {
        $page = $this->printed();

        $page->assertSee('Accra Academy')->assertSee('Section 2 test')->assertSee('Class 1S12')
            ->assertSee('Students in class: <b>4</b>', false)->assertSee('Took part: <b>2</b>', false)->assertSee('Did not take part: <b>2</b>', false)
            ->assertSee('of these, 1 started but did not submit')
            ->assertSeeInOrder(['Took part (2)', 'Ama Owusu', '1/2', '50%', '10:00', 'Kofi Boateng', '2/2', '100%', '5:00',
                'Did not take part (2)', 'Esi Asante', 'Started, not submitted', 'Yaw Mensah', 'Not started'])
            ->assertSee('Reason / remarks');
    }

    public function test_took_part_can_be_ordered_by_score(): void
    {
        $this->printed(['order' => 'score'])->assertSeeInOrder(['Took part (2)', 'Kofi Boateng', 'Ama Owusu', 'Did not take part']);
    }

    public function test_one_list_at_a_time(): void
    {
        $this->printed(['show' => 'missed'])->assertDontSee('Took part (2)')->assertDontSee('Kofi Boateng')->assertSee('Yaw Mensah');
        $this->printed(['show' => 'took'])->assertSee('Kofi Boateng')->assertDontSee('Did not take part (2)')->assertDontSee('Yaw Mensah');
    }

    public function test_phone_numbers_only_when_asked(): void
    {
        $this->printed()->assertDontSee('0201112222')->assertDontSee('Parent/guardian');
        $this->printed(['phones' => 1])->assertSee('Parent/guardian')->assertSee('0201112222')->assertSee($this->students['Yaw']->phone);
    }

    public function test_empty_lists_say_so(): void
    {
        Submission::query()->delete();
        $this->printed()->assertSee('No student has submitted this quiz yet.')->assertSee('Did not take part (4)');

        foreach ($this->students as $name => $student) {
            $this->sit($name, 2, 60);
        }
        $this->printed()->assertSee('Every student in the class took part.')->assertSee('Took part (4)');
    }

    public function test_quiz_and_results_pages_link_to_it(): void
    {
        $link = route('teach.assignments.participation', $this->quiz);

        $this->actingAs($this->teacher)->get(route('teach.assignments.show', $this->quiz))->assertSee($link, false)->assertSee('Who took part');
        $this->get(route('teach.assignments.report', $this->quiz))->assertSee($link, false);
    }

    public function test_only_the_quiz_teacher_can_print_it(): void
    {
        $other = User::factory()->teacher(TeacherVerificationStatus::Approved)->create();
        $this->actingAs($other)->get(route('teach.assignments.participation', $this->quiz))->assertNotFound();
        $this->actingAs($this->students['Ama'])->get(route('teach.assignments.participation', $this->quiz))->assertRedirect();
    }

    public function test_bad_options_are_rejected(): void
    {
        $this->actingAs($this->teacher)->get(route('teach.assignments.participation', [$this->quiz, 'show' => 'everyone']))->assertSessionHasErrors('show');
    }
}
