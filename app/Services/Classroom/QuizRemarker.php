<?php

namespace App\Services\Classroom;

use App\Http\Controllers\Public\PracticeController;
use App\Models\Classroom\Assignment;
use App\Models\Classroom\Submission;
use App\Models\QuestionBank\Question;
use App\Models\QuestionBank\QuestionKey;
use App\Models\QuestionBank\QuestionRevision;
use App\Models\User;
use App\Services\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Changes the marking of a quiz after students have submitted it, and re-marks every paper.
 *
 * - Fill-in: accept another answer (e.g. "application software"), or stop accepting one.
 * - Multiple choice / true-false: change which option is correct, when the key was wrong.
 *
 * The change applies to this quiz only. The quiz gets its own new revision of the question with
 * the new answer key; the question bank and other quizzes keep the version they had. Students'
 * answers are kept by question, so nothing they wrote changes, only how it is marked.
 */
class QuizRemarker
{
    /** @return list<array{name: string, from: float, to: float, max: float}> scores that changed */
    public function acceptAnswer(Assignment $quiz, Question $question, User $teacher, string $answer): array
    {
        [$revision, $key] = $this->current($quiz, $question);
        if ($question->type !== 'fill_in') {
            throw ValidationException::withMessages(['answer' => 'Only fill-in questions have typed answers to accept.']);
        }
        $answer = trim(preg_replace('/\s+/', ' ', $answer));
        if ($answer === '') {
            throw ValidationException::withMessages(['answer' => 'There is no answer to accept.']);
        }
        if (QuizAnswer::isRight('fill_in', $answer, $key)) {
            throw ValidationException::withMessages(['answer' => "\"{$answer}\" is already accepted."]);
        }
        $accepted = $key['accepted'] ?? [];
        if (count($accepted) >= QuizAnswer::MAX_ACCEPTED) {
            throw ValidationException::withMessages(['answer' => 'A question can have at most '.QuizAnswer::MAX_ACCEPTED.' accepted answers. Stop accepting one first.']);
        }

        return $this->apply($quiz, $question, $teacher, $revision, ['accepted' => [...$accepted, $answer]] + $key,
            "accepted \"{$answer}\" for: ".$this->short($revision->stem));
    }

    /** @return list<array{name: string, from: float, to: float, max: float}> */
    public function stopAccepting(Assignment $quiz, Question $question, User $teacher, string $answer): array
    {
        [$revision, $key] = $this->current($quiz, $question);
        $accepted = $key['accepted'] ?? [];
        $left = array_values(array_filter($accepted, fn ($a) => PracticeController::normalise($a) !== PracticeController::normalise($answer)));
        if ($question->type !== 'fill_in' || count($left) === count($accepted)) {
            throw ValidationException::withMessages(['answer' => "\"{$answer}\" is not one of the accepted answers."]);
        }
        if ($left === []) {
            throw ValidationException::withMessages(['answer' => 'A question needs at least one accepted answer.']);
        }

        return $this->apply($quiz, $question, $teacher, $revision, ['accepted' => $left] + $key,
            "stopped accepting \"{$answer}\" for: ".$this->short($revision->stem));
    }

    /** @return list<array{name: string, from: float, to: float, max: float}> */
    public function setCorrectOption(Assignment $quiz, Question $question, User $teacher, string $option): array
    {
        [$revision, $key] = $this->current($quiz, $question);
        $options = collect($revision->payload['options'] ?? [])->pluck('text', 'id');
        if (! in_array($question->type, ['mcq', 'true_false'], true) || ! $options->has($option)) {
            throw ValidationException::withMessages(['option' => 'Choose one of the question\'s options.']);
        }
        if (($key['correct'] ?? null) === $option) {
            throw ValidationException::withMessages(['option' => 'That is already the correct answer.']);
        }

        return $this->apply($quiz, $question, $teacher, $revision, ['correct' => $option] + $key,
            'correct answer changed to "'.$options[$option].'" for: '.$this->short($revision->stem));
    }

    /**
     * Marks every submitted paper again with the quiz's current answer keys and saves any score
     * that changed. Uses the same rule as submitting a quiz.
     *
     * @return list<array{name: string, from: float, to: float, max: float}>
     */
    public function rescore(Assignment $quiz): array
    {
        $questions = $quiz->questions()->get();
        $keys = QuestionKey::whereIn('question_revision_id', $questions->pluck('pivot.question_revision_id'))->pluck('key', 'question_revision_id');
        $max = (float) $questions->sum('pivot.marks');

        $changes = [];
        foreach (Submission::where('assignment_id', $quiz->id)->whereNotNull('submitted_at')->with('student:id,name')->get() as $submission) {
            $score = 0.0;
            foreach ($questions as $q) {
                $given = QuizAnswer::clean($q->type, $submission->answers[$q->ulid] ?? null);
                if (QuizAnswer::isRight($q->type, $given, $keys[$q->pivot->question_revision_id] ?? null)) {
                    $score += (float) $q->pivot->marks;
                }
            }
            if ($score !== (float) $submission->score || $max !== (float) $submission->max_score) {
                $changes[] = ['name' => (string) $submission->student?->name, 'from' => (float) $submission->score, 'to' => $score, 'max' => $max];
                $submission->forceFill(['score' => $score, 'max_score' => $max, 'graded_at' => now()])->save();
            }
        }

        return $changes;
    }

    /** The revision and key this quiz uses for the question. */
    private function current(Assignment $quiz, Question $question): array
    {
        $pivot = $quiz->questions()->whereKey($question->id)->first()?->pivot;
        if (! $pivot) {
            throw ValidationException::withMessages(['answer' => 'That question is not in this quiz.']);
        }
        $revision = QuestionRevision::findOrFail($pivot->question_revision_id);

        return [$revision, (array) QuestionKey::where('question_revision_id', $revision->id)->value('key')];
    }

    private function apply(Assignment $quiz, Question $question, User $teacher, QuestionRevision $from, array $key, string $what): array
    {
        return DB::transaction(function () use ($quiz, $question, $teacher, $from, $key, $what) {
            // A new revision for this quiz only, so the bank and other quizzes keep their key.
            $revision = new QuestionRevision;
            $revision->forceFill([
                'question_id' => $question->id,
                'revision_no' => (int) QuestionRevision::where('question_id', $question->id)->max('revision_no') + 1,
                'stem' => $from->stem,
                'payload' => $from->payload,
                'explanation' => $from->explanation,
                'created_by' => $teacher->id,
            ])->save();
            (new QuestionKey)->forceFill(['question_revision_id' => $revision->id, 'key' => $key])->save();
            $quiz->questions()->updateExistingPivot($question->id, ['question_revision_id' => $revision->id]);

            $changes = $this->rescore($quiz);
            Audit::record('classroom', 'quiz.remarked', "Re-marked \"{$quiz->title}\": {$what}; ".count($changes).' score(s) changed', $quiz, null, ['changes' => $changes]);

            return $changes;
        });
    }

    private function short(string $stem): string
    {
        return mb_strimwidth($stem, 0, 80, '…');
    }
}
