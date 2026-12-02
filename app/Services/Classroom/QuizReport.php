<?php

namespace App\Services\Classroom;

use App\Http\Controllers\Public\PracticeController;
use App\Models\Classroom\Assignment;
use App\Models\Classroom\Submission;
use App\Models\QuestionBank\QuestionKey;
use App\Models\QuestionBank\QuestionRevision;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * The teacher's assessment details for one quiz: a summary, one row per student (score, time taken,
 * times they left the page) and one row per question (how many got it right, the most common
 * wrong answer), so the teacher can see who needs help and which questions the class found hard.
 */
class QuizReport
{
    /**
     * @return array{
     *   summary: array{students: int, submitted: int, in_progress: int, not_started: int, average: ?int, highest: ?int, lowest: ?int, average_seconds: ?int, pass_mark: int, passed: int},
     *   students: list<array{name: string, username: ?string, status: string, score: ?float, max: ?float, percent: ?int, seconds: ?int, submitted_at: ?CarbonInterface, late: bool, tab_leaves: int}>,
     *   questions: list<array{number: int, stem: string, type: string, correct: ?string, correct_text: ?string, answered: int, right: int, percent: ?int, common_wrong: ?string, common_wrong_count: int}>
     * }
     */
    public function build(Assignment $quiz, int $passMark = 50): array
    {
        $quiz->loadMissing(['classroom.students.studentProfile', 'questions']);
        $submissions = Submission::where('assignment_id', $quiz->id)->get()->keyBy('student_id');
        $revisions = QuestionRevision::whereIn('id', $quiz->questions->pluck('pivot.question_revision_id'))->get()->keyBy('id');
        $keys = QuestionKey::whereIn('question_revision_id', $revisions->keys())->pluck('key', 'question_revision_id');

        // Shuffled options carry a different letter for each student, so answers are shown by their text.
        $letters = ! $quiz->shuffle_options;

        $students = [];
        foreach ($quiz->classroom->students as $student) {
            $s = $submissions[$student->id] ?? null;
            $done = $s?->isSubmitted();
            $students[] = [
                'name' => $student->name,
                'username' => $student->username,
                'phone' => $student->phone,
                'guardian_phone' => $student->studentProfile?->guardian_phone,
                'status' => $done ? 'Submitted' : ($s?->started_at ? 'Started, not submitted' : 'Not started'),
                'score' => $done ? (float) $s->score : null,
                'max' => $done ? (float) $s->max_score : null,
                'percent' => $done ? $s->percent() : null,
                'seconds' => $done && $s->started_at ? (int) $s->started_at->diffInSeconds($s->submitted_at) : null,
                'submitted_at' => $done ? $s->submitted_at : null,
                'late' => (bool) ($done && $s->is_late),
                'tab_leaves' => (int) ($s?->tab_leaves ?? 0),
                'submission_id' => $done ? $s->id : null,
                // One entry per question, in the quiz's order: what they answered and whether it was right.
                'answers' => $done ? $this->answerRows($quiz, $s, $revisions, $keys, $letters) : [],
            ];
        }
        // Best first; students who have not submitted go to the bottom.
        usort($students, fn ($a, $b) => [$b['percent'] ?? -1, $a['name']] <=> [$a['percent'] ?? -1, $b['name']]);

        $submitted = $submissions->filter->isSubmitted();
        $questions = [];
        foreach ($quiz->questions as $i => $question) {
            $revision = $revisions[$question->pivot->question_revision_id] ?? null;
            $key = $keys[$question->pivot->question_revision_id] ?? null;
            $payload = $revision?->payload;
            $given = $submitted->map(fn ($s) => $s->answers[$question->ulid] ?? null)->filter();
            $right = $given->filter(fn ($g) => QuizAnswer::isRight($question->type, $g, $key))->count();
            // Typed answers are grouped ignoring case and spacing, so "Cache" and "cache " count together.
            $wrong = $given->reject(fn ($g) => QuizAnswer::isRight($question->type, $g, $key))
                ->groupBy(fn ($g) => $question->type === 'fill_in' ? PracticeController::normalise($g) : $g)
                ->map(fn ($same) => ['text' => QuizAnswer::givenText($question->type, $payload, $same->first(), $letters), 'count' => $same->count()])
                ->sortByDesc('count');

            // Every different answer given, right ones first, for re-marking.
            $breakdown = $given->groupBy(fn ($g) => $question->type === 'fill_in' ? PracticeController::normalise($g) : $g)
                ->map(fn ($same) => [
                    'value' => $same->first(),
                    'text' => QuizAnswer::givenText($question->type, $payload, $same->first(), $letters),
                    'count' => $same->count(),
                    'right' => QuizAnswer::isRight($question->type, $same->first(), $key),
                ])->sortBy([['right', 'desc'], ['count', 'desc']])->values()->all();

            $questions[] = [
                'question_id' => $question->id,
                'ulid' => $question->ulid,
                'marks' => (float) $question->pivot->marks,
                'breakdown' => $breakdown,
                'options' => collect($payload['options'] ?? [])->map(fn ($o) => ['id' => $o['id'], 'text' => $o['text'], 'correct' => $o['id'] === ($key['correct'] ?? null)])->all(),
                'accepted' => $key['accepted'] ?? [],
                'number' => $i + 1,
                'stem' => (string) $revision?->stem,
                'type' => $question->type,
                'correct' => $key['correct'] ?? null,
                'correct_text' => QuizAnswer::correctText($question->type, $payload, $key, $letters),
                'answered' => $given->count(),
                'right' => $right,
                'percent' => $submitted->count() ? (int) round($right / $submitted->count() * 100) : null,
                'common_wrong' => $wrong->isNotEmpty() ? $wrong->first()['text'] : null,
                'common_wrong_count' => (int) ($wrong->first()['count'] ?? 0),
            ];
        }

        $percents = collect($students)->pluck('percent')->filter(fn ($p) => $p !== null);
        $times = collect($students)->pluck('seconds')->filter(fn ($t) => $t !== null);

        return [
            'summary' => [
                'students' => count($students),
                'submitted' => $submitted->count(),
                'in_progress' => collect($students)->where('status', 'Started, not submitted')->count(),
                'not_started' => collect($students)->where('status', 'Not started')->count(),
                'average' => $percents->isNotEmpty() ? (int) round($percents->avg()) : null,
                'highest' => $percents->max(),
                'lowest' => $percents->isNotEmpty() ? $percents->min() : null,
                'average_seconds' => $times->isNotEmpty() ? (int) round($times->avg()) : null,
                'pass_mark' => $passMark,
                'passed' => $percents->filter(fn ($p) => $p >= $passMark)->count(),
            ],
            'students' => $students,
            'questions' => $questions,
        ];
    }

    /**
     * One student's paper: every question in the quiz's order with what they answered, the right
     * answer, and the marks they got.
     *
     * @return list<array{number: int, question_id: int, stem: string, type: string, given: ?string, given_text: ?string, correct_text: ?string, right: bool, blank: bool, marks: float, earned: float}>
     */
    public function sheet(Assignment $quiz, Submission $submission): array
    {
        $quiz->loadMissing('questions');
        $revisions = QuestionRevision::whereIn('id', $quiz->questions->pluck('pivot.question_revision_id'))->get()->keyBy('id');
        $keys = QuestionKey::whereIn('question_revision_id', $revisions->keys())->pluck('key', 'question_revision_id');

        return $this->answerRows($quiz, $submission, $revisions, $keys, ! $quiz->shuffle_options);
    }

    private function answerRows(Assignment $quiz, Submission $submission, Collection $revisions, Collection $keys, bool $letters): array
    {
        $rows = [];
        foreach ($quiz->questions as $i => $question) {
            $revision = $revisions[$question->pivot->question_revision_id] ?? null;
            $key = $keys[$question->pivot->question_revision_id] ?? null;
            $given = QuizAnswer::clean($question->type, $submission->answers[$question->ulid] ?? null);
            $right = QuizAnswer::isRight($question->type, $given, $key);
            $rows[] = [
                'number' => $i + 1,
                'question_id' => $question->id,
                'stem' => (string) $revision?->stem,
                'type' => $question->type,
                'given' => $given,
                'given_text' => QuizAnswer::givenText($question->type, $revision?->payload, $given, $letters),
                'correct_text' => QuizAnswer::correctText($question->type, $revision?->payload, $key, $letters),
                'right' => $right,
                'blank' => $given === null,
                'marks' => (float) $question->pivot->marks,
                'earned' => $right ? (float) $question->pivot->marks : 0.0,
            ];
        }

        return $rows;
    }

    public static function duration(?int $seconds): string
    {
        return $seconds === null ? '—' : sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
    }

    /** @param Collection<int, mixed>|array $rows */
    public static function questionsSortedByDifficulty(array $rows): array
    {
        usort($rows, fn ($a, $b) => ($a['percent'] ?? 101) <=> ($b['percent'] ?? 101));

        return $rows;
    }
}
