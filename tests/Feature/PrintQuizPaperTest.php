<?php

namespace Tests\Feature;

use App\Enums\TeacherVerificationStatus;
use App\Models\Classroom\Assignment;
use App\Models\Classroom\Classroom;
use App\Models\Curriculum\Subject;
use App\Models\User;
use Database\Seeders\CurriculumSubjectsSeeder;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Teachers print a class quiz as a paper test, with an optional answer grid and marking key. */
class PrintQuizPaperTest extends TestCase
{
    private User $teacher;

    private Assignment $quiz;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CurriculumSubjectsSeeder::class);
        $this->teacher = User::factory()->teacher(TeacherVerificationStatus::Approved)->create();
        $this->teacher->teacherProfile->update(['school_name' => 'Accra Academy']);
        $computing = Subject::where('slug', 'computing')->firstOrFail();

        $this->actingAs($this->teacher)->post(route('teach.classes.store'), ['name' => '1S12', 'subject_id' => $computing->id, 'joining_open' => '1']);
        $this->post(route('teach.assignments.store', Classroom::firstOrFail()), ['type' => 'quiz', 'title' => 'Computing mid-sem exam', 'time_limit_minutes' => 30, 'shuffle_options' => '1']);
        $this->quiz = Assignment::firstOrFail();

        $write = fn (array $fields) => $this->post(route('teach.assignments.questions.store', $this->quiz), $fields + ['subject_id' => $computing->id])->assertSessionHasNoErrors();
        $write(['type' => 'mcq', 'stem' => 'A group of 4 bits is called a', 'options' => ['byte', 'word', 'nibble', 'kilobyte'], 'correct' => 'C']);
        $write(['type' => 'true_false', 'stem' => 'RAM keeps its data when the power is off.', 'tf_correct' => 'B']);
        $write(['type' => 'fill_in', 'stem' => 'The brain of the computer is the ____.', 'accepted' => ['CPU', 'processor']]);
    }

    private function printed(array $query = []): TestResponse
    {
        return $this->actingAs($this->teacher)->get(route('teach.assignments.print', [$this->quiz] + $query))->assertOk();
    }

    public function test_quiz_page_links_to_print(): void
    {
        $this->get(route('teach.assignments.show', $this->quiz))->assertOk()->assertSee(route('teach.assignments.print', $this->quiz), false);
    }

    public function test_question_paper_has_header_candidate_lines_and_every_question(): void
    {
        $page = $this->printed();

        $page->assertSee('Accra Academy')->assertSee('Computing mid-sem exam')->assertSee('Time: 30 minutes')->assertSee('Total: 3 marks')
            ->assertSee('Index No.')->assertSee('Instructions')->assertSee('Answer ALL questions.')->assertSee('END OF PAPER');
        // Questions in their set order, options in their stored order (A–D), not shuffled.
        $page->assertSeeInOrder(['A group of 4 bits is called a', '<b>A.</b> byte', '<b>B.</b> word', '<b>C.</b> nibble', '<b>D.</b> kilobyte', 'RAM keeps its data', 'True  /  False', 'The brain of the computer is the'], false);
        // The fill-in blank becomes a writing line.
        $page->assertSee('The brain of the computer is the <span class="blank">&nbsp;</span>.', false);
    }

    public function test_question_paper_does_not_give_away_the_answers(): void
    {
        $page = $this->printed();

        $page->assertDontSee('Marking key')->assertDontSee('processor')->assertDontSee('answer grid');
    }

    public function test_answer_key_lists_the_correct_answers(): void
    {
        $key = $this->printed(['part' => 'key']);

        $key->assertSee('Marking key: Computing mid-sem exam')->assertDontSee('END OF PAPER')->assertDontSee('Index No.')
            ->assertSeeInOrder(['C. nibble', 'False', 'CPU / processor']);
    }

    public function test_paper_and_key_together_put_the_key_on_its_own_page(): void
    {
        $both = $this->printed(['part' => 'both']);

        $both->assertSeeInOrder(['END OF PAPER', 'class="page-break"', 'Marking key'], false);
    }

    public function test_optional_answer_grid_and_layout_choices(): void
    {
        $page = $this->printed(['grid' => 1, 'columns' => 2, 'size' => 'small']);

        $page->assertSee('answer grid')->assertSee('<span class="bubble">C</span>', false)->assertSee('<span class="bubble">T</span>', false)
            ->assertSee('on paper')->assertSee('class="questions two"', false)->assertSee('font-size: 10.5pt', false);
    }

    public function test_bad_options_are_rejected(): void
    {
        $this->actingAs($this->teacher)->get(route('teach.assignments.print', [$this->quiz, 'part' => 'everything']))->assertSessionHasErrors('part');
    }

    public function test_only_the_quiz_teacher_can_print_it(): void
    {
        $other = User::factory()->teacher(TeacherVerificationStatus::Approved)->create();
        $this->actingAs($other)->get(route('teach.assignments.print', $this->quiz))->assertNotFound();

        $student = User::factory()->student()->create();
        $this->actingAs($student)->get(route('teach.assignments.print', $this->quiz))->assertRedirect();
    }

    public function test_written_assignments_have_no_printed_paper(): void
    {
        $this->post(route('teach.assignments.store', Classroom::firstOrFail()), ['type' => 'assignment', 'title' => 'Essay']);
        $essay = Assignment::where('type', 'assignment')->firstOrFail();

        $this->get(route('teach.assignments.print', $essay))->assertNotFound();
    }
}
