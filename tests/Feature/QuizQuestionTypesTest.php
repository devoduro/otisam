<?php

namespace Tests\Feature;

use App\Enums\TeacherVerificationStatus;
use App\Models\Classroom\Assignment;
use App\Models\Classroom\Classroom;
use App\Models\Classroom\Submission;
use App\Models\Curriculum\Subject;
use App\Models\QuestionBank\Question;
use App\Models\QuestionBank\QuestionKey;
use App\Models\User;
use App\Services\Classroom\QuizAnswer;
use App\Services\Classroom\QuizReport;
use Database\Seeders\CurriculumSubjectsSeeder;
use Tests\Concerns\CreatesTopicQuestions;
use Tests\TestCase;

/** Class quizzes with true/false and fill-in-the-blank questions, written by the teacher or taken from the bank. */
class QuizQuestionTypesTest extends TestCase
{
    use CreatesTopicQuestions;

    private User $teacher;

    private Subject $maths;

    private Assignment $quiz;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CurriculumSubjectsSeeder::class);
        $this->teacher = User::factory()->teacher(TeacherVerificationStatus::Approved)->create();
        $this->maths = Subject::where('slug', 'jhs-mathematics')->firstOrFail();

        $this->actingAs($this->teacher)->post(route('teach.classes.store'), ['name' => 'JHS 1A', 'subject_id' => $this->maths->id, 'joining_open' => '1']);
        $this->post(route('teach.assignments.store', Classroom::firstOrFail()), ['type' => 'quiz', 'title' => 'Mixed test', 'shuffle_options' => '1', 'show_answers' => '1']);
        $this->quiz = Assignment::firstOrFail();
    }

    private function write(array $fields): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->teacher)->post(route('teach.assignments.questions.store', $this->quiz), $fields + ['subject_id' => $this->maths->id]);
    }

    private function keyOf(Question $question): array
    {
        return QuestionKey::where('question_revision_id', $question->current_revision_id)->value('key');
    }

    /** A teacher's quiz with one question of each type: 2 + 2 = 4 (B), "The sun is a star" (True), "A triangle has ____ sides" (3 / three). */
    private function mixedQuiz(): void
    {
        $this->write(['type' => 'mcq', 'stem' => 'What is 2 + 2?', 'options' => ['3', '4', '5', '6'], 'correct' => 'B']);
        $this->write(['type' => 'true_false', 'stem' => 'The sun is a star.', 'tf_correct' => 'A']);
        $this->write(['type' => 'fill_in', 'stem' => 'A triangle has ____ sides.', 'accepted' => ['3', 'Three', '']]);
        $this->post(route('teach.assignments.publish', $this->quiz));
    }

    private function student(): User
    {
        $student = User::factory()->student()->create();
        Classroom::firstOrFail()->students()->attach($student->id, ['joined_at' => now()]);

        return $student;
    }

    private function ulidOf(string $type): string
    {
        return $this->quiz->questions()->where('type', $type)->value('ulid');
    }

    public function test_teacher_writes_a_true_false_question(): void
    {
        $this->write(['type' => 'true_false', 'stem' => 'The sun is a star.', 'tf_correct' => 'A'])
            ->assertSessionHas('success', 'True or false question added.');

        $question = $this->quiz->questions()->firstOrFail();
        $this->assertSame('true_false', $question->type);
        $this->assertSame([['id' => 'A', 'text' => 'True'], ['id' => 'B', 'text' => 'False']], $question->currentRevision->payload['options']);
        $this->assertSame(['correct' => 'A'], $this->keyOf($question));

        $this->get(route('teach.assignments.show', $this->quiz))->assertOk()->assertSee('True or false')->assertSee('The sun is a star.');
    }

    public function test_teacher_writes_a_fill_in_question_with_several_accepted_answers(): void
    {
        $this->write(['type' => 'fill_in', 'stem' => 'A triangle has ____ sides.', 'accepted' => [' 3 ', 'three', '']])
            ->assertSessionHas('success', 'Fill in the blank question added.');

        $question = $this->quiz->questions()->firstOrFail();
        $this->assertSame('fill_in', $question->type);
        $this->assertSame(['accepted' => ['3', 'three']], $this->keyOf($question));
        $this->get(route('teach.assignments.show', $this->quiz))->assertSee('Answer: 3 / three');
    }

    public function test_each_type_needs_its_answer(): void
    {
        $this->write(['type' => 'true_false', 'stem' => 'The sun is a star.'])->assertSessionHasErrors('tf_correct');
        $this->write(['type' => 'fill_in', 'stem' => 'A triangle has ____ sides.', 'accepted' => ['', '  ']])->assertSessionHasErrors('accepted');
        $this->write(['type' => 'fill_in', 'stem' => 'A triangle has ____ sides.', 'accepted' => ['three', 'THREE']])->assertSessionHasErrors('accepted.1');
        $this->write(['type' => 'essay', 'stem' => 'Discuss.'])->assertSessionHasErrors('type');
        // Without a type it is multiple choice, as before.
        $this->write(['stem' => 'What is 2 + 2?', 'options' => ['3', '4', '5', '6'], 'correct' => 'B'])->assertSessionHasNoErrors();

        $this->assertSame(['mcq'], $this->quiz->questions()->pluck('type')->all());
    }

    public function test_the_quiz_page_offers_all_three_types(): void
    {
        $page = $this->get(route('teach.assignments.show', $this->quiz))->assertOk();

        foreach (['mcq', 'true_false', 'fill_in'] as $type) {
            $page->assertSee('name="type" value="'.$type.'"', false)->assertSee('data-type-panel="'.$type.'"', false);
        }
        $page->assertSee('name="tf_correct"', false)->assertSee('name="accepted[]"', false);
    }

    public function test_student_answers_and_is_marked_for_every_type(): void
    {
        $this->mixedQuiz();
        $student = $this->student();

        $page = $this->actingAs($student)->get(route('learn.assignments.take', $this->quiz))->assertOk();
        $page->assertSee('name="answers['.$this->ulidOf('fill_in').']"', false)->assertSee('type="text"', false)->assertSee('Type your answer');
        // True/false stays True then False, without letters, even when options are shuffled.
        $this->assertMatchesRegularExpression('~<span>\s*True</span>.*<span>\s*False</span>~s', $page->getContent());

        $this->post(route('learn.assignments.submit-quiz', $this->quiz), ['answers' => [
            $this->ulidOf('mcq') => 'B',
            $this->ulidOf('true_false') => 'A',
            $this->ulidOf('fill_in') => '  THREE. ',
        ]])->assertRedirect(route('learn.assignments.show', $this->quiz));

        $submission = Submission::where('student_id', $student->id)->firstOrFail();
        $this->assertSame(3.0, (float) $submission->score);
        $this->assertSame('THREE.', $submission->answers[$this->ulidOf('fill_in')]);
        $this->get(route('learn.assignments.show', $this->quiz))->assertOk()->assertSee('Your answer: <strong>THREE.</strong>', false);
    }

    public function test_wrong_answers_get_no_marks_and_show_the_right_answer(): void
    {
        $this->mixedQuiz();
        $this->actingAs($this->student())->get(route('learn.assignments.take', $this->quiz));
        $this->post(route('learn.assignments.submit-quiz', $this->quiz), ['answers' => [
            $this->ulidOf('true_false') => 'B',
            $this->ulidOf('fill_in') => 'four',
        ]]);

        $this->assertSame(0.0, (float) Submission::firstOrFail()->score);
        $this->get(route('learn.assignments.show', $this->quiz))->assertSee('Your answer: <strong>four</strong>', false)->assertSee('Correct answer: <strong>3 / Three</strong>', false);
    }

    public function test_report_groups_typed_wrong_answers(): void
    {
        $this->mixedQuiz();
        foreach (['four', 'Four ', '3', 'five'] as $typed) {
            $this->actingAs($this->student())->get(route('learn.assignments.take', $this->quiz));
            $this->post(route('learn.assignments.submit-quiz', $this->quiz), ['answers' => [$this->ulidOf('fill_in') => $typed, $this->ulidOf('true_false') => 'B']]);
        }

        $rows = collect(app(QuizReport::class)->build($this->quiz->fresh())['questions'])->keyBy('type');
        $this->assertSame([1, 'four', 2, '3 / Three'], [$rows['fill_in']['right'], $rows['fill_in']['common_wrong'], $rows['fill_in']['common_wrong_count'], $rows['fill_in']['correct_text']]);
        $this->assertSame([0, 'False', 4, 'True'], [$rows['true_false']['right'], $rows['true_false']['common_wrong'], $rows['true_false']['common_wrong_count'], $rows['true_false']['correct_text']]);
        // The quiz shuffles options, so the answer is shown by its text, not by a letter.
        $this->assertSame('4', $rows['mcq']['correct_text']);

        $this->actingAs($this->teacher)->get(route('teach.assignments.report', $this->quiz))->assertOk()->assertSee('Correct: <strong>3 / Three</strong>', false);
    }

    public function test_bank_true_false_and_fill_in_questions_can_be_picked(): void
    {
        $tf = $this->bankQuestion($this->maths, 'Zero is an even number.', ['type' => 'true_false']);
        $tf->currentRevision->forceFill(['payload' => ['options' => [['id' => 'A', 'text' => 'True'], ['id' => 'B', 'text' => 'False']]]])->save();
        QuestionKey::where('question_revision_id', $tf->current_revision_id)->update(['key' => json_encode(['correct' => 'A'])]);
        $fill = $this->bankQuestion($this->maths, 'Half of 10 is ____.', ['type' => 'fill_in']);
        $fill->currentRevision->forceFill(['payload' => ['blanks' => 1]])->save();
        QuestionKey::where('question_revision_id', $fill->current_revision_id)->update(['key' => json_encode(['accepted' => ['5', 'five']])]);
        $this->bankQuestion($this->maths, 'Which is prime?');
        $this->bankQuestion($this->maths, 'Explain long division.', ['type' => 'theory']);

        $this->get(route('teach.assignments.bank', $this->quiz))->assertOk()
            ->assertSee('Zero is an even number.')->assertSee('Half of 10 is ____.')->assertSee('Answer: 5 / five')->assertSee('Which is prime?')
            ->assertDontSee('Explain long division.');
        $this->get(route('teach.assignments.bank', [$this->quiz, 'subject_id' => $this->maths->id, 'type' => 'fill_in']))->assertOk()
            ->assertSee('Half of 10 is ____.')->assertDontSee('Zero is an even number.')->assertDontSee('Which is prime?');

        $this->post(route('teach.assignments.questions.selected', $this->quiz), ['question_ids' => [$tf->id, $fill->id]])->assertSessionHas('success');
        $this->assertSame(['true_false', 'fill_in'], $this->quiz->questions()->pluck('type')->all());
    }

    public function test_editing_a_fill_in_question_changes_its_accepted_answers(): void
    {
        $this->write(['type' => 'fill_in', 'stem' => 'A triangle has ____ sides.', 'accepted' => ['3']]);
        $question = $this->quiz->questions()->firstOrFail();

        $this->get(route('teach.assignments.questions.edit', [$this->quiz, $question]))->assertOk()
            ->assertSee('Accepted answers')->assertSee('value="3"', false)->assertDontSee('name="options[]"', false);
        $this->put(route('teach.assignments.questions.update', [$this->quiz, $question]), ['stem' => 'A triangle has ____ sides.', 'accepted' => ['3', 'three'], 'marks' => 2])
            ->assertRedirect(route('teach.assignments.show', $this->quiz));

        $question = $this->quiz->questions()->firstOrFail();
        $this->assertSame(['accepted' => ['3', 'three']], QuestionKey::where('question_revision_id', $question->pivot->question_revision_id)->value('key'));
        $this->assertSame(2.0, (float) $question->pivot->marks);

        // Changing only the marks of a true/false question keeps its revision.
        $this->write(['type' => 'true_false', 'stem' => 'The sun is a star.', 'tf_correct' => 'A']);
        $tf = $this->quiz->questions()->where('type', 'true_false')->firstOrFail();
        $this->put(route('teach.assignments.questions.update', [$this->quiz, $tf]), ['stem' => 'The sun is a star.', 'tf_correct' => 'A', 'marks' => 3]);
        $this->assertSame($tf->pivot->question_revision_id, $this->quiz->questions()->where('type', 'true_false')->first()->pivot->question_revision_id);
    }

    public function test_answer_helper(): void
    {
        $this->assertTrue(QuizAnswer::isRight('fill_in', 'Central Processing Unit!', ['accepted' => ['central processing  unit', 'CPU']]));
        $this->assertFalse(QuizAnswer::isRight('fill_in', 'CPUs', ['accepted' => ['CPU']]));
        $this->assertNull(QuizAnswer::clean('fill_in', '   '));
        $this->assertNull(QuizAnswer::clean('true_false', 'True'));
        $this->assertSame('A', QuizAnswer::clean('true_false', 'A'));
        $this->assertSame(QuizAnswer::MAX_TYPED, mb_strlen(QuizAnswer::clean('fill_in', str_repeat('x', 400))));
    }
}
