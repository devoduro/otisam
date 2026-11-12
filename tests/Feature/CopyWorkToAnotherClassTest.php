<?php

namespace Tests\Feature;

use App\Enums\TeacherVerificationStatus;
use App\Models\Classroom\Assignment;
use App\Models\Classroom\Classroom;
use App\Models\Curriculum\Subject;
use App\Models\QuestionBank\Question;
use App\Models\User;
use App\Services\Classroom\AssignmentService;
use Database\Seeders\CurriculumSubjectsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesTopicQuestions;
use Tests\TestCase;

/** A teacher gives the same quiz or assignment to another of their classes. */
class CopyWorkToAnotherClassTest extends TestCase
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

        $this->actingAs($this->teacher);
        foreach (['JHS 1A', 'JHS 1B', 'JHS 1C'] as $name) {
            $this->post(route('teach.classes.store'), ['name' => $name, 'subject_id' => $this->maths->id, 'joining_open' => '1']);
        }
        $this->post(route('teach.assignments.store', $this->classNamed('JHS 1A')), [
            'type' => 'quiz', 'title' => 'Fractions test', 'time_limit_minutes' => 20, 'shuffle_options' => '1', 'block_copy' => '1',
            'due_at' => now()->addDay()->format('Y-m-d\TH:i'),
        ]);
        $this->quiz = Assignment::firstOrFail();
        $this->topicWithQuestions($this->maths, 'Fractions', 3);
        $this->service()->addSelected($this->quiz, Question::orderBy('id')->pluck('id')->all());
        $this->quiz->questions()->updateExistingPivot($this->quiz->questions()->first()->id, ['marks' => 3]);
        $this->post(route('teach.assignments.publish', $this->quiz));
    }

    private function classNamed(string $name): Classroom
    {
        return Classroom::where('name', $name)->firstOrFail();
    }

    private function service(): AssignmentService
    {
        return app(AssignmentService::class);
    }

    /** @return array<int, array{int, string, float}> question id, revision id and marks, in order */
    private function questionsOf(Assignment $quiz): array
    {
        return $quiz->questions()->get()->map(fn ($q) => [$q->id, $q->pivot->question_revision_id, (float) $q->pivot->marks])->all();
    }

    public function test_the_quiz_page_lists_the_teachers_other_classes(): void
    {
        $this->get(route('teach.assignments.show', $this->quiz))->assertOk()
            ->assertSee('Use in another class')->assertSee('JHS 1B')->assertSee('JHS 1C')
            ->assertSee(route('teach.assignments.copy', $this->quiz));
    }

    public function test_copying_to_one_class_makes_a_draft_with_the_same_questions(): void
    {
        $target = $this->classNamed('JHS 1B');

        $response = $this->post(route('teach.assignments.copy', $this->quiz), ['classroom_ids' => [$target->id]]);

        $copy = Assignment::where('classroom_id', $target->id)->firstOrFail();
        $response->assertRedirect(route('teach.assignments.show', $copy))->assertSessionHas('success');
        $this->assertSame('draft', $copy->status);
        $this->assertNull($copy->due_at);
        $this->assertNull($copy->published_at);
        $this->assertSame(['Fractions test', 20, true, true], [$copy->title, $copy->time_limit_minutes, $copy->shuffle_options, $copy->block_copy]);
        $this->assertNotSame($this->quiz->ulid, $copy->ulid);
        $this->assertSame($this->questionsOf($this->quiz), $this->questionsOf($copy));
        $this->assertSame(5.0, $copy->totalMarks());

        // The original is unchanged and still published.
        $this->assertSame('published', $this->quiz->fresh()->status);
        $this->get(route('teach.assignments.show', $copy))->assertOk()->assertSee('Fractions question 1');
    }

    public function test_copying_to_several_classes_at_once(): void
    {
        $this->post(route('teach.assignments.copy', $this->quiz), ['classroom_ids' => [$this->classNamed('JHS 1B')->id, $this->classNamed('JHS 1C')->id]])
            ->assertSessionHas('success', 'Copied to 2 classes as drafts: JHS 1B, JHS 1C. Open each class to publish it.');

        $this->assertSame(3, Assignment::count());
        $this->assertSame(1, Assignment::where('classroom_id', $this->classNamed('JHS 1C')->id)->count());
    }

    public function test_editing_a_question_in_the_copy_leaves_the_original_alone(): void
    {
        $this->post(route('teach.assignments.copy', $this->quiz), ['classroom_ids' => [$this->classNamed('JHS 1B')->id]]);
        $copy = Assignment::where('classroom_id', $this->classNamed('JHS 1B')->id)->firstOrFail();
        $before = $this->questionsOf($this->quiz);
        $first = $copy->questions()->first();

        $this->service()->editQuestion($copy, $first, $this->teacher, 'What is 1/2 + 1/4?', ['1/4', '3/4', '2/6', '1/8'], 'B', null, 2);

        $this->assertSame($before, $this->questionsOf($this->quiz));
        $this->assertNotSame($before, $this->questionsOf($copy->fresh()));
    }

    public function test_the_handout_is_copied_as_its_own_file(): void
    {
        Storage::fake('library');
        $this->post(route('teach.assignments.store', $this->classNamed('JHS 1A')), [
            'type' => 'assignment', 'title' => 'Essay', 'instructions' => 'Write 200 words.',
            'handout' => UploadedFile::fake()->createWithContent('notes.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF"),
        ]);
        $essay = Assignment::where('title', 'Essay')->firstOrFail();
        $this->assertNotNull($essay->file_path);

        $this->post(route('teach.assignments.copy', $essay), ['classroom_ids' => [$this->classNamed('JHS 1C')->id]]);

        $copy = Assignment::where('title', 'Essay')->where('classroom_id', $this->classNamed('JHS 1C')->id)->firstOrFail();
        $this->assertSame(['notes.pdf', 'Write 200 words.'], [$copy->file_name, $copy->instructions]);
        $this->assertNotSame($essay->file_path, $copy->file_path);
        Storage::disk('library')->assertExists([$essay->file_path, $copy->file_path]);
    }

    public function test_reuse_page_copies_another_classes_quiz_into_this_class(): void
    {
        $target = $this->classNamed('JHS 1C');

        $this->get(route('teach.classes.show', $target))->assertOk()->assertSee('Reuse from another class');
        $this->get(route('teach.assignments.reuse', $target))->assertOk()
            ->assertSee('JHS 1A')->assertSee('Fractions test')->assertSee('3 questions')->assertSee('Copy here');

        $this->post(route('teach.assignments.copy', $this->quiz), ['classroom_ids' => [$target->id]])->assertRedirect();
        $this->assertSame(1, $target->assignments()->count());
    }

    public function test_cannot_copy_into_another_teachers_class_or_an_archived_class(): void
    {
        $other = User::factory()->teacher(TeacherVerificationStatus::Approved)->create();
        $theirs = new Classroom(['name' => 'Their class']);
        $theirs->forceFill(['teacher_id' => $other->id, 'subject_id' => $this->maths->id])->save();
        $archived = $this->classNamed('JHS 1C');
        $this->post(route('teach.classes.archive', $archived));

        $this->post(route('teach.assignments.copy', $this->quiz), ['classroom_ids' => [$theirs->id, $archived->id]])->assertSessionHasErrors('classroom_ids');
        $this->assertSame(1, Assignment::count());

        // Nor copy someone else's quiz, or open the reuse page for their class.
        $this->actingAs($other)->post(route('teach.assignments.copy', $this->quiz), ['classroom_ids' => [$theirs->id]])->assertNotFound();
        $this->actingAs($this->teacher)->get(route('teach.assignments.reuse', $theirs))->assertNotFound();
    }

    private function takenBy(Assignment $quiz): void
    {
        $student = User::factory()->student()->create();
        $quiz->classroom->students()->attach($student->id, ['joined_at' => now()]);
        $this->actingAs($student)->get(route('learn.assignments.take', $quiz));
        $this->post(route('learn.assignments.submit-quiz', $quiz), ['answers' => []]);
        $this->actingAs($this->teacher);
    }

    public function test_a_locked_quiz_offers_an_editable_copy_in_the_same_class(): void
    {
        $this->takenBy($this->quiz);

        $this->get(route('teach.assignments.show', $this->quiz))->assertOk()
            ->assertSee('Locked: students have taken it')->assertSee('Make an editable copy')->assertDontSee('name="tf_correct"', false);

        $this->post(route('teach.assignments.copy', $this->quiz), ['classroom_ids' => [$this->quiz->classroom_id]])
            ->assertSessionHas('success', 'This is a new draft copy. Add, change or remove questions, then publish it. The original and its results are not touched.');

        $copy = Assignment::where('classroom_id', $this->quiz->classroom_id)->whereKeyNot($this->quiz->id)->firstOrFail();
        $this->assertSame(['Fractions test (copy)', 'draft'], [$copy->title, $copy->status]);
        $this->assertSame($this->questionsOf($this->quiz), $this->questionsOf($copy));

        // The copy can take new questions; the original keeps its three.
        $this->post(route('teach.assignments.questions.store', $copy), ['subject_id' => $this->maths->id, 'type' => 'true_false', 'stem' => 'Half of 8 is 4.', 'tf_correct' => 'A'])
            ->assertSessionHasNoErrors();
        $this->assertSame([4, 3], [$copy->questions()->count(), $this->quiz->questions()->count()]);
        $this->get(route('teach.assignments.show', $copy))->assertSee('name="tf_correct"', false)->assertDontSee('Make an editable copy');
    }

    public function test_questions_can_be_added_from_another_quiz(): void
    {
        $this->post(route('teach.assignments.store', $this->classNamed('JHS 1B')), ['type' => 'quiz', 'title' => 'Revision quiz']);
        $revision = Assignment::where('title', 'Revision quiz')->firstOrFail();
        $this->takenBy($this->quiz); // A locked quiz can still be a source.

        $this->get(route('teach.assignments.show', $revision))->assertOk()
            ->assertSee('Add questions from another of your quizzes')->assertSee('Fractions test · 3 questions');

        $this->post(route('teach.assignments.questions.from-quiz', $revision), ['source_id' => $this->quiz->id])
            ->assertSessionHas('success', '3 question(s) added from "Fractions test". Edit or remove any you do not want.');
        $this->assertSame($this->questionsOf($this->quiz), $this->questionsOf($revision));

        // Again: nothing new to add.
        $this->post(route('teach.assignments.questions.from-quiz', $revision), ['source_id' => $this->quiz->id])
            ->assertSessionHas('error', 'Every question in that quiz is already in this one.');

        // Not into a locked quiz, and not from another teacher's quiz.
        $this->post(route('teach.assignments.questions.from-quiz', $this->quiz), ['source_id' => $revision->id])->assertSessionHasErrors('stem');
        $other = User::factory()->teacher(TeacherVerificationStatus::Approved)->create();
        $theirs = new Assignment(['type' => 'quiz', 'title' => 'Theirs']);
        $theirs->forceFill(['classroom_id' => $this->quiz->classroom_id, 'teacher_id' => $other->id, 'status' => 'draft'])->save();
        $this->post(route('teach.assignments.questions.from-quiz', $revision), ['source_id' => $theirs->id])->assertSessionHasErrors('source_id');
    }
}
