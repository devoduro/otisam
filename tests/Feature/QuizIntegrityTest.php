<?php

namespace Tests\Feature;

use App\Enums\TeacherVerificationStatus;
use App\Models\Classroom\Assignment;
use App\Models\Classroom\Classroom;
use App\Models\Classroom\Submission;
use App\Models\Curriculum\Subject;
use App\Models\QuestionBank\Question;
use App\Models\User;
use Database\Seeders\CurriculumSubjectsSeeder;
use Tests\TestCase;

class QuizIntegrityTest extends TestCase
{
    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CurriculumSubjectsSeeder::class);
        $this->teacher = User::factory()->teacher(TeacherVerificationStatus::Approved)->create();
    }

    /** A published one-question quiz ("What is 7 × 8?", correct option B) with the given settings. */
    private function quiz(array $settings = []): Assignment
    {
        $maths = Subject::where('slug', 'core-mathematics')->value('id');
        $this->actingAs($this->teacher)->post(route('teach.classes.store'), ['name' => 'JHS 2 A', 'subject_id' => $maths, 'joining_open' => '1']);
        $this->post(route('teach.assignments.store', Classroom::firstOrFail()), ['type' => 'quiz', 'title' => 'Quiz 1'] + $settings)->assertSessionHasNoErrors();
        $quiz = Assignment::firstOrFail();
        $this->post(route('teach.assignments.questions.store', $quiz), [
            'subject_id' => $maths, 'stem' => 'What is 7 × 8?', 'options' => ['54', '56', '58', '64'], 'correct' => 'B',
        ])->assertSessionHas('success');
        $this->post(route('teach.assignments.publish', $quiz))->assertSessionHas('success');
        auth()->logout();

        return $quiz->fresh();
    }

    private function student(Assignment $quiz): User
    {
        $student = User::factory()->student()->create();
        $this->actingAs($student)->post(route('learn.classes.join'), ['code' => $quiz->classroom->join_code]);

        return $student;
    }

    /** The option ids in the order they appear on the student's paper. */
    private function optionOrder(string $html): string
    {
        preg_match_all('/name="answers\[[^\]]+\]" value="([A-E])"/', $html, $m);

        return implode('', $m[1]);
    }

    public function test_teacher_turns_on_shuffled_options_and_copy_blocking(): void
    {
        $quiz = $this->quiz(['shuffle_options' => '1', 'block_copy' => '1']);
        $this->assertTrue($quiz->shuffle_options);
        $this->assertTrue($quiz->block_copy);

        $orders = [];
        for ($i = 0; $i < 4; $i++) {
            $this->student($quiz);
            $paper = $this->get(route('learn.assignments.take', $quiz))->assertOk()
                ->assertSee('data-block-copy style=', false)->assertSee('Copying the questions is turned off')
                // Letters on screen always run A, B, C, D whatever the order underneath.
                ->assertSeeInOrder(['<strong class="mr-1">A.</strong>', '<strong class="mr-1">B.</strong>', '<strong class="mr-1">C.</strong>', '<strong class="mr-1">D.</strong>'], false);
            $order = $this->optionOrder($paper->getContent());
            $this->assertEqualsCanonicalizing(['A', 'B', 'C', 'D'], str_split($order));

            // Reloading keeps the same order for this student.
            $this->assertSame($order, $this->optionOrder($this->get(route('learn.assignments.take', $quiz))->getContent()));
            $orders[] = $order;
        }
        $this->assertNotSame(['ABCD', 'ABCD', 'ABCD', 'ABCD'], $orders);

        // Marking still uses the real option: "56" is B whatever letter the student saw.
        $question = Question::firstOrFail();
        $this->post(route('learn.assignments.submit-quiz', $quiz), ['answers' => [$question->ulid => 'B']]);
        $this->assertSame(1.0, (float) Submission::latest('id')->first()->score);

        $this->actingAs($this->teacher)->get(route('teach.assignments.show', $quiz))->assertSee('Shuffled')->assertSee('Copying off')
            ->assertSee('the letters below are not the letters students see');
        $this->actingAs($this->teacher)->get(route('teach.assignments.report', $quiz))->assertOk()
            ->assertSee('Go over answers by what the option says, not by its letter.');
    }

    public function test_each_student_gets_the_questions_in_their_own_order(): void
    {
        // Six questions "What is n + n?", answer B each time, in the teacher's order 1..6.
        $maths = Subject::where('slug', 'core-mathematics')->value('id');
        $this->actingAs($this->teacher)->post(route('teach.classes.store'), ['name' => 'JHS 2 A', 'subject_id' => $maths, 'joining_open' => '1']);
        $this->post(route('teach.assignments.store', Classroom::firstOrFail()), ['type' => 'quiz', 'title' => 'Quiz 1', 'shuffle_questions' => '1', 'show_answers' => '1'])->assertSessionHasNoErrors();
        $quiz = Assignment::firstOrFail();
        $this->assertTrue($quiz->shuffle_questions);
        foreach (range(1, 6) as $n) {
            $this->post(route('teach.assignments.questions.store', $quiz), [
                'subject_id' => $maths, 'stem' => "What is {$n} + {$n}?", 'options' => ['0', (string) ($n * 2), '1', '99'], 'correct' => 'B',
            ])->assertSessionHas('success');
        }
        $this->post(route('teach.assignments.publish', $quiz));
        $this->get(route('teach.assignments.show', $quiz))->assertSee('Questions shuffled');
        auth()->logout();

        $stems = fn (string $html) => preg_match_all('/What is (\d) \+ \d\?/', $html, $m) ? implode('', $m[1]) : '';
        $orders = [];
        foreach (range(1, 4) as $i) {
            $student = $this->student($quiz);
            $order = $stems($this->get(route('learn.assignments.take', $quiz))->assertOk()->getContent());
            $this->assertEqualsCanonicalizing(str_split('123456'), str_split($order));
            // Reloading keeps the same order.
            $this->assertSame($order, $stems($this->get(route('learn.assignments.take', $quiz))->getContent()));
            $orders[$student->id] = $order;
        }
        $this->assertGreaterThan(1, count(array_unique($orders)), 'Students should not all get the same order.');

        // Signing out and in again goes straight back to the unfinished quiz, in the same order.
        $this->post(route('logout'));
        $this->post(route('login.attempt'), ['login' => $student->phone, 'password' => 'password'])->assertRedirect(route('learn.assignments.take', $quiz));
        $this->assertSame(end($orders), $stems($this->get(route('learn.assignments.take', $quiz))->getContent()));

        // Marking follows the question, not its position; the results page uses the student's order.
        $answers = $quiz->questions()->get()->mapWithKeys(fn ($q) => [$q->ulid => 'B'])->all();
        $this->post(route('learn.assignments.submit-quiz', $quiz), ['answers' => $answers]);
        $this->assertSame(6.0, (float) Submission::latest('id')->first()->score);
        $this->assertSame(end($orders), $stems($this->get(route('learn.assignments.show', $quiz))->getContent()));
    }

    /**
     * Picks options the way a student does, by what is written on their screen, with questions and
     * options both shuffled, and checks the mark and the results page agree with what they picked.
     */
    public function test_options_picked_on_screen_are_marked_correctly_when_everything_is_shuffled(): void
    {
        $maths = Subject::where('slug', 'core-mathematics')->value('id');
        $this->actingAs($this->teacher)->post(route('teach.classes.store'), ['name' => 'SHS 1 S12', 'subject_id' => $maths, 'joining_open' => '1']);
        $this->post(route('teach.assignments.store', Classroom::firstOrFail()), ['type' => 'quiz', 'title' => 'Mid-sem', 'shuffle_options' => '1', 'shuffle_questions' => '1', 'show_answers' => '1']);
        $quiz = Assignment::firstOrFail();
        // "What is n + n?": the right answer is the text 2n, stored under a different letter each time.
        foreach (range(1, 8) as $n) {
            $options = ['0', '1', '99', '77'];
            $correct = ['A', 'B', 'C', 'D'][$n % 4];
            $options[$n % 4] = (string) ($n * 2);
            $this->post(route('teach.assignments.questions.store', $quiz), ['subject_id' => $maths, 'stem' => "What is {$n} + {$n}?", 'options' => $options, 'correct' => $correct]);
        }
        $this->post(route('teach.assignments.publish', $quiz));
        auth()->logout();

        foreach (range(1, 5) as $i) {
            $this->student($quiz);
            $html = $this->get(route('learn.assignments.take', $quiz))->assertOk()->getContent();

            // Each question as the student sees it: its number n, then [option id => text shown].
            $picked = [];
            $expectedRight = 0;
            foreach (array_slice(explode('<fieldset', $html), 1) as $fieldset) {
                preg_match('/What is (\d) \+ \d\?/', $fieldset, $stem);
                preg_match('/name="answers\[([^\]]+)\]"/', $fieldset, $ulid);
                preg_match_all('/value="([A-E])"[^>]*>\s*<span><strong class="mr-1">[A-E]\.<\/strong>\s*([^<]+)<\/span>/', $fieldset, $m, PREG_SET_ORDER);
                $shown = collect($m)->mapWithKeys(fn ($o) => [$o[1] => trim($o[2])]);
                $this->assertCount(4, $shown);
                $n = (int) $stem[1];
                // Odd-numbered sums: pick the right text; even: pick the first wrong text shown.
                $want = $n % 2 ? (string) ($n * 2) : $shown->first(fn ($text) => $text !== (string) ($n * 2));
                $picked[$ulid[1]] = [$shown->search($want), $want];
                $expectedRight += $n % 2;
            }
            $this->assertCount(8, $picked);

            $this->post(route('learn.assignments.submit-quiz', $quiz), ['answers' => array_map(fn ($p) => $p[0], $picked)]);
            $this->assertSame((float) $expectedRight, (float) Submission::latest('id')->first()->score, "Student {$i}'s mark");

            // The results page marks as "your answer" exactly the text the student picked.
            $results = $this->get(route('learn.assignments.show', $quiz))->getContent();
            preg_match_all('/([^>]+?) <span class="text-xs">\(your answer\)<\/span>/', $results, $yours);
            $this->assertEqualsCanonicalizing(array_column($picked, 1), array_map(fn ($t) => trim(preg_replace('/^[A-E]\.\s*/', '', $t)), $yours[1]));
            auth()->logout();
        }
    }

    public function test_student_signs_out_mid_quiz_and_carries_on_with_the_saved_answers(): void
    {
        $this->freezeTime();
        $quiz = $this->quiz(['time_limit_minutes' => 30]);
        $student = $this->student($quiz);
        $question = Question::firstOrFail();

        $this->get(route('learn.assignments.take', $quiz))->assertOk()
            ->assertSee('Save and sign out')->assertSee('The timer keeps running while you are away.')
            ->assertSee('Time is not up yet', false);
        $this->post(route('learn.assignments.save', $quiz), ['answers' => [$question->ulid => 'B', 'not-a-question' => 'A']])->assertNoContent();
        $this->assertSame([$question->ulid => 'B'], Submission::firstOrFail()->answers);
        $this->assertNull(Submission::firstOrFail()->submitted_at);
        $this->post(route('logout'));

        // Back again (any computer): the saved answer is ticked and the timer has kept running.
        $this->travel(10)->minutes();
        $paper = $this->actingAs($student)->get(route('learn.assignments.take', $quiz))->assertOk();
        $this->assertMatchesRegularExpression('/value="B"\s+checked/', $paper->getContent());
        $this->assertSame(20 * 60, $paper->viewData('secondsLeft'));

        // Time runs out while signed out: the saved answers are marked, not an empty paper.
        $this->travel(25)->minutes();
        $this->get(route('learn.assignments.take', $quiz))->assertRedirect(route('learn.assignments.show', $quiz));
        $submission = Submission::firstOrFail();
        $this->assertNotNull($submission->submitted_at);
        $this->assertSame(1.0, (float) $submission->score);

        // Nothing more is saved after submitting.
        $this->post(route('learn.assignments.save', $quiz), ['answers' => [$question->ulid => 'A']])->assertNoContent();
        $this->assertSame([$question->ulid => 'B'], $submission->fresh()->answers);
    }

    public function test_the_quiz_page_keeps_choices_in_the_browser_until_submitted(): void
    {
        $quiz = $this->quiz();
        $this->student($quiz);
        $this->get(route('learn.assignments.take', $quiz))->assertOk()
            ->assertSee('data-save-key="otisam-quiz-'.Submission::firstOrFail()->id.'"', false)
            // The screen is kept on so working on paper does not count as leaving the page.
            ->assertSee("navigator.wakeLock.request('screen')", false);
    }

    public function test_quiz_options_stay_in_order_by_default_and_students_are_warned_about_leaving(): void
    {
        $quiz = $this->quiz();
        $this->assertFalse($quiz->shuffle_options);

        $student = $this->student($quiz);
        $paper = $this->get(route('learn.assignments.take', $quiz))->assertOk()
            ->assertSee('Stay on this page until you submit.')->assertSee('your teacher can see it')
            ->assertDontSee('data-block-copy style=', false);
        $this->assertSame('ABCD', $this->optionOrder($paper->getContent()));

        // Each switch away from the page is counted.
        $this->post(route('learn.assignments.left', $quiz))->assertNoContent();
        $this->post(route('learn.assignments.left', $quiz))->assertNoContent();
        $this->assertSame(2, Submission::firstOrFail()->tab_leaves);
        $this->get(route('learn.assignments.take', $quiz))->assertSee('(so far: 2)');

        $this->post(route('learn.assignments.submit-quiz', $quiz), ['answers' => []]);
        $this->post(route('learn.assignments.left', $quiz))->assertNoContent();
        $this->assertSame(2, Submission::firstOrFail()->tab_leaves);

        // Students outside the class cannot report anything.
        $outsider = User::factory()->student()->create();
        $this->actingAs($outsider)->post(route('learn.assignments.left', $quiz))->assertNotFound();

        $this->actingAs($this->teacher)->get(route('teach.assignments.show', $quiz))->assertSee('Left page 2&times;', false)->assertSee('Fixed order');
        $this->assertSame($student->id, Submission::firstOrFail()->student_id);
    }
}
