<?php

namespace Tests\Feature;

use App\Enums\TeacherVerificationStatus;
use App\Models\AuditLog;
use App\Models\Classroom\Assignment;
use App\Models\Classroom\Classroom;
use App\Models\Classroom\Submission;
use App\Models\Curriculum\Subject;
use App\Models\QuestionBank\Question;
use App\Models\QuestionBank\QuestionKey;
use App\Models\User;
use App\Services\Classroom\QuizRemarker;
use Database\Seeders\CurriculumSubjectsSeeder;
use Tests\TestCase;

/** Re-marking a quiz after students submitted it, and seeing each student's answers. */
class QuizRemarkTest extends TestCase
{
    private User $teacher;

    private Subject $computing;

    private Classroom $classroom;

    private Assignment $quiz;

    /** @var array<string, Question> mcq, tf, fill */
    private array $q = [];

    /** @var array<string, User> */
    private array $students = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CurriculumSubjectsSeeder::class);
        $this->teacher = User::factory()->teacher(TeacherVerificationStatus::Approved)->create();
        $this->computing = Subject::where('slug', 'computing')->firstOrFail();

        $this->actingAs($this->teacher)->post(route('teach.classes.store'), ['name' => '1S12', 'subject_id' => $this->computing->id, 'joining_open' => '1']);
        $this->classroom = Classroom::firstOrFail();
        $this->quiz = $this->newQuiz($this->classroom, 'Section 2 test');

        foreach (['Ama Owusu', 'Kofi Boateng', 'Esi Asante'] as $name) {
            $student = User::factory()->student()->create(['name' => $name]);
            $this->classroom->students()->attach($student->id, ['joined_at' => now()]);
            $this->students[explode(' ', $name)[0]] = $student;
        }

        // Ama: B, True, "application software" (2/3). Kofi: C, False, "Application" (1/3). Esi: B, True, blank (2/3).
        $this->sit('Ama', ['B', 'A', 'application software']);
        $this->sit('Kofi', ['C', 'B', 'Application']);
        $this->sit('Esi', ['B', 'A', null]);
        app(QuizRemarker::class)->rescore($this->quiz);
        auth()->logout();
    }

    private function newQuiz(Classroom $classroom, string $title): Assignment
    {
        $this->actingAs($this->teacher)->post(route('teach.assignments.store', $classroom), ['type' => 'quiz', 'title' => $title]);
        $quiz = Assignment::where('title', $title)->where('classroom_id', $classroom->id)->firstOrFail();
        $write = fn (array $f) => $this->post(route('teach.assignments.questions.store', $quiz), $f + ['subject_id' => $this->computing->id])->assertSessionHasNoErrors();
        $write(['type' => 'mcq', 'stem' => 'A group of 4 bits is called a', 'options' => ['byte', 'nibble', 'word', 'kilobyte'], 'correct' => 'B']);
        $write(['type' => 'true_false', 'stem' => 'RAM is volatile.', 'tf_correct' => 'A']);
        $write(['type' => 'fill_in', 'stem' => '____ software carries out specific tasks for the user.', 'accepted' => ['Application']]);
        $this->post(route('teach.assignments.publish', $quiz))->assertSessionHas('success');
        $questions = $quiz->questions()->get()->values();
        $this->q = ['mcq' => $questions[0], 'tf' => $questions[1], 'fill' => $questions[2]];

        return $quiz;
    }

    private function sit(string $name, array $answers): void
    {
        (new Submission)->forceFill([
            'assignment_id' => $this->quiz->id, 'student_id' => $this->students[$name]->id, 'started_at' => now()->subMinutes(20), 'submitted_at' => now()->subMinutes(5),
            'answers' => array_combine([$this->q['mcq']->ulid, $this->q['tf']->ulid, $this->q['fill']->ulid], $answers), 'score' => 0, 'max_score' => 3,
        ])->save();
    }

    private function score(string $name): float
    {
        return (float) Submission::where('assignment_id', $this->quiz->id)->where('student_id', $this->students[$name]->id)->value('score');
    }

    private function as(): static
    {
        return $this->actingAs($this->teacher);
    }

    public function test_results_page_shows_every_answer_the_grid_and_links_to_each_paper(): void
    {
        $this->assertSame([2.0, 1.0, 2.0], [$this->score('Ama'), $this->score('Kofi'), $this->score('Esi')]);
        $ama = Submission::where('student_id', $this->students['Ama']->id)->value('id');

        $page = $this->as()->get(route('teach.assignments.report', $this->quiz))->assertOk();
        $page->assertSee('Answer grid')->assertSee('data-answer-grid', false)
            ->assertSee(route('teach.assignments.answers', [$this->quiz, $ama]), false)
            ->assertSee('title="Q3: application software"', false)->assertSee('title="Q3: left blank"', false)
            ->assertSee('Answers given and re-marking')
            ->assertSeeInOrder(['"Application"', '× 1', '"application software"', '× 1', 'Accept as correct'], false)
            ->assertSee('chosen by 2')->assertSee('Make this the correct answer');
    }

    public function test_accepting_an_answer_re_marks_every_paper(): void
    {
        $this->as()->post(route('teach.assignments.remark.accept', [$this->quiz, $this->q['fill']]), ['answer' => 'application software'])
            ->assertRedirect(route('teach.assignments.report', $this->quiz).'#q-'.$this->q['fill']->ulid)
            ->assertSessionHas('success', '"application software" is now accepted. All papers were marked again: 1 score(s) changed (Ama Owusu 2 → 3).');

        $this->assertSame([3.0, 1.0, 2.0], [$this->score('Ama'), $this->score('Kofi'), $this->score('Esi')]);
        $this->assertTrue(AuditLog::where('action', 'quiz.remarked')->where('description', 'like', '%accepted "application software"%')->exists());

        // Spacing and capitals do not matter, and the same answer cannot be accepted twice.
        $this->post(route('teach.assignments.remark.accept', [$this->quiz, $this->q['fill']]), ['answer' => '  Application   SOFTWARE '])->assertSessionHasErrors('answer');
    }

    public function test_re_marking_changes_only_this_quiz(): void
    {
        $other = Classroom::forceCreate(['ulid' => (string) str()->ulid(), 'teacher_id' => $this->teacher->id, 'name' => '1S13', 'join_code' => 'ABC234']);
        $fill = $this->q['fill'];
        $copy = Assignment::forceCreate(['ulid' => (string) str()->ulid(), 'classroom_id' => $other->id, 'teacher_id' => $this->teacher->id, 'type' => 'quiz', 'title' => 'Copy', 'status' => 'published']);
        $revisionBefore = $this->quiz->questions()->whereKey($fill->id)->first()->pivot->question_revision_id;
        $copy->questions()->attach($fill->id, ['question_revision_id' => $revisionBefore, 'sort' => 1, 'marks' => 1]);

        $this->as()->post(route('teach.assignments.remark.accept', [$this->quiz, $fill]), ['answer' => 'application software']);

        $revisionAfter = $this->quiz->questions()->whereKey($fill->id)->first()->pivot->question_revision_id;
        $this->assertNotSame($revisionBefore, $revisionAfter);
        $this->assertSame(['Application', 'application software'], QuestionKey::where('question_revision_id', $revisionAfter)->value('key')['accepted']);
        $this->assertSame(['Application'], QuestionKey::where('question_revision_id', $revisionBefore)->value('key')['accepted'], 'The other quiz keeps its key.');
        $this->assertSame($revisionBefore, $copy->questions()->first()->pivot->question_revision_id);
        $this->assertSame($revisionBefore, $fill->fresh()->current_revision_id, 'The question itself keeps its current version.');
    }

    public function test_stop_accepting_an_answer(): void
    {
        $remark = fn (string $route, string $answer) => $this->as()->post(route("teach.assignments.remark.{$route}", [$this->quiz, $this->q['fill']]), ['answer' => $answer]);

        $remark('unaccept', 'Application')->assertSessionHasErrors('answer');
        $remark('accept', 'application software');
        $remark('unaccept', 'application')->assertSessionHas('success', fn ($m) => str_contains($m, 'Kofi Boateng 1 → 0'));
        $this->assertSame([3.0, 0.0], [$this->score('Ama'), $this->score('Kofi')]);
        $remark('unaccept', 'not accepted anyway')->assertSessionHasErrors('answer');
    }

    public function test_changing_the_correct_option(): void
    {
        $this->as()->post(route('teach.assignments.remark.correct', [$this->quiz, $this->q['mcq']]), ['option' => 'C'])
            ->assertSessionHas('success', fn ($m) => str_contains($m, '3 score(s) changed'));
        $this->assertSame([1.0, 2.0, 1.0], [$this->score('Ama'), $this->score('Kofi'), $this->score('Esi')]);

        $this->post(route('teach.assignments.remark.correct', [$this->quiz, $this->q['mcq']]), ['option' => 'C'])->assertSessionHasErrors('option');
        $this->post(route('teach.assignments.remark.correct', [$this->quiz, $this->q['mcq']]), ['option' => 'E'])->assertSessionHasErrors('option');
        $this->post(route('teach.assignments.remark.correct', [$this->quiz, $this->q['tf']]), ['option' => 'B'])->assertSessionHas('success');
        $this->post(route('teach.assignments.remark.accept', [$this->quiz, $this->q['mcq']]), ['answer' => 'nibble'])->assertSessionHasErrors('answer');
    }

    public function test_the_student_sees_the_new_score(): void
    {
        $this->as()->post(route('teach.assignments.remark.accept', [$this->quiz, $this->q['fill']]), ['answer' => 'application software']);
        auth()->logout();

        $this->actingAs($this->students['Ama'])->get(route('learn.assignments.show', $this->quiz))->assertOk()->assertSee('3 / 3');
    }

    public function test_a_students_answer_sheet_shows_where_marks_were_lost(): void
    {
        $ama = Submission::where('student_id', $this->students['Ama']->id)->firstOrFail();

        $page = $this->as()->get(route('teach.assignments.answers', [$this->quiz, $ama]))->assertOk();
        $page->assertSee('Ama Owusu')->assertSee('Lost marks on:')->assertSee('Q3')
            ->assertSeeInOrder(['A group of 4 bits', 'Answered:', 'B. nibble', 'RAM is volatile', 'True', 'carries out specific tasks', 'application software', 'Correct answer:', 'Application'])
            ->assertSee('2/3');

        $esi = Submission::where('student_id', $this->students['Esi']->id)->firstOrFail();
        $this->get(route('teach.assignments.answers', [$this->quiz, $esi]))->assertSee('Left blank');
    }

    public function test_only_the_quiz_teacher_sees_answers_or_re_marks(): void
    {
        $ama = Submission::where('student_id', $this->students['Ama']->id)->firstOrFail();
        $other = User::factory()->teacher(TeacherVerificationStatus::Approved)->create();

        $this->actingAs($other)->get(route('teach.assignments.answers', [$this->quiz, $ama]))->assertNotFound();
        $this->actingAs($other)->post(route('teach.assignments.remark.accept', [$this->quiz, $this->q['fill']]), ['answer' => 'application software'])->assertNotFound();
        $this->assertSame(2.0, $this->score('Ama'));

        $this->actingAs($this->students['Ama'])->get(route('teach.assignments.answers', [$this->quiz, $ama]))->assertRedirect();
    }

    public function test_answer_sheet_needs_a_submitted_paper_from_this_quiz(): void
    {
        $started = (new Submission)->forceFill(['assignment_id' => $this->quiz->id, 'student_id' => User::factory()->student()->create()->id, 'started_at' => now()]);
        $started->save();

        $this->as()->get(route('teach.assignments.answers', [$this->quiz, $started]))->assertNotFound();
    }

    public function test_fill_in_questions_can_have_up_to_ten_accepted_answers(): void
    {
        $this->as()->post(route('teach.assignments.store', $this->classroom), ['type' => 'quiz', 'title' => 'Draft']);
        $draft = Assignment::where('title', 'Draft')->firstOrFail();
        $store = fn (int $n) => $this->post(route('teach.assignments.questions.store', $draft), [
            'type' => 'fill_in', 'subject_id' => $this->computing->id, 'stem' => "Answer {$n} ____", 'accepted' => array_map(fn ($i) => "answer {$i}", range(1, $n)),
        ]);

        $store(10)->assertSessionHasNoErrors();
        $store(11)->assertSessionHasErrors('accepted');
    }
}
