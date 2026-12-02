<?php

namespace App\Services\Classroom;

use App\Http\Controllers\Public\PracticeController;

/**
 * How a class quiz stores, marks and shows answers for each question type.
 *
 * Multiple choice and true/false answers are an option id (true/false is A = True, B = False).
 * A fill-in-the-blank answer is the text the student typed; it is right when it matches one of
 * the accepted answers, ignoring case, extra spaces and trailing punctuation.
 */
final class QuizAnswer
{
    public const TYPES = ['mcq' => 'Multiple choice', 'true_false' => 'True or false', 'fill_in' => 'Fill in the blank'];

    public const MAX_TYPED = 200;

    /** Most accepted answers a fill-in question can have (the editor and re-marking both use it). */
    public const MAX_ACCEPTED = 10;

    /** The stored payload and answer key for a question the teacher writes. */
    public static function content(string $type, array $options, string $correct): array
    {
        return match ($type) {
            'true_false' => [['options' => [['id' => 'A', 'text' => 'True'], ['id' => 'B', 'text' => 'False']]], ['correct' => $correct]],
            'fill_in' => [['blanks' => 1], ['accepted' => self::accepted($options)]],
            default => [['options' => self::choices($options)], ['correct' => $correct]],
        };
    }

    /** What a student submitted for one question, or null when it is blank or not a valid answer. */
    public static function clean(string $type, mixed $given): ?string
    {
        if (! is_string($given)) {
            return null;
        }
        if ($type === 'fill_in') {
            $given = trim(preg_replace('/\s+/', ' ', $given));

            return $given === '' ? null : mb_substr($given, 0, self::MAX_TYPED);
        }

        return preg_match('/^[A-E]$/', $given) ? $given : null;
    }

    public static function isRight(string $type, ?string $given, ?array $key): bool
    {
        if ($given === null) {
            return false;
        }
        if ($type === 'fill_in') {
            $accepted = array_map(fn ($a) => PracticeController::normalise((string) $a), $key['accepted'] ?? []);

            return in_array(PracticeController::normalise($given), $accepted, true);
        }

        return $given === ($key['correct'] ?? null);
    }

    /**
     * The correct answer as the teacher or student should read it, e.g. "B. Cache", "True" or "71 / 71₈".
     * $letters = false leaves out the option letter: when options are shuffled each student saw a
     * different letter, so "B" would not match what they had on screen.
     */
    public static function correctText(string $type, ?array $payload, ?array $key, bool $letters = true): ?string
    {
        if ($type === 'fill_in') {
            return ($key['accepted'] ?? []) ? implode(' / ', $key['accepted']) : null;
        }
        $correct = $key['correct'] ?? null;
        $text = collect($payload['options'] ?? [])->pluck('text', 'id')[$correct] ?? null;

        return $correct === null ? null : ($type === 'true_false' || ! $letters ? $text : $correct.'. '.$text);
    }

    /** A student's answer as text, e.g. "C. Registers", "False" or what they typed. $letters as for correctText(). */
    public static function givenText(string $type, ?array $payload, ?string $given, bool $letters = true): ?string
    {
        if ($given === null || $type === 'fill_in') {
            return $given;
        }
        $text = collect($payload['options'] ?? [])->pluck('text', 'id')[$given] ?? '';

        return $type === 'true_false' || ! $letters ? $text : $given.'. '.$text;
    }

    /**
     * @param  list<string>  $options
     * @return list<array{id: string, text: string}>
     */
    private static function choices(array $options): array
    {
        $choices = [];
        foreach (array_values($options) as $i => $text) {
            $choices[] = ['id' => ['A', 'B', 'C', 'D', 'E'][$i], 'text' => trim($text)];
        }

        return $choices;
    }

    /** @return list<string> the accepted answers, trimmed, without blanks or repeats */
    private static function accepted(array $answers): array
    {
        $kept = [];
        foreach ($answers as $answer) {
            $answer = trim(preg_replace('/\s+/', ' ', (string) $answer));
            if ($answer !== '' && ! in_array(PracticeController::normalise($answer), array_map([PracticeController::class, 'normalise'], $kept), true)) {
                $kept[] = $answer;
            }
        }

        return $kept;
    }
}
