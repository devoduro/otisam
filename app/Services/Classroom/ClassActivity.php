<?php

namespace App\Services\Classroom;

use App\Models\Classroom\Classroom;
use App\Models\Classroom\Submission;
use App\Models\LoginEvent;
use App\Models\QuestionBank\QuizAttempt;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * What the students of a teacher's classes have been doing: when they signed in, which quizzes and
 * assignments they started or handed in, and the practice they did. Sign-in addresses are never
 * shown to teachers; only the kind of device.
 */
class ClassActivity
{
    /** Longest log the page and download build; older events in a wide period are left out. */
    public const MAX_EVENTS = 5000;

    /**
     * @param  Collection<int, Classroom>  $classrooms  the teacher's classes, with students loaded
     * @return array{
     *   classes: list<array{classroom: Classroom, rows: list<array<string, mixed>>}>,
     *   events: Collection<int, array{at: CarbonInterface, student_id: int, student: string, class: string, type: string, icon: string, detail: string}>
     * }
     */
    public function build(Collection $classrooms, ?int $days = 30, ?int $onlyStudent = null): array
    {
        $since = $days ? now()->subDays($days) : null;
        $studentIds = $classrooms->flatMap(fn ($c) => $c->students->pluck('id'))->unique()->values();
        $names = $classrooms->flatMap->students->unique('id')->keyBy('id');

        $logins = LoginEvent::whereIn('user_id', $studentIds)->where('success', true)
            ->when($since, fn ($q) => $q->where('created_at', '>=', $since))
            ->latest('created_at')->limit(self::MAX_EVENTS)->get(['user_id', 'user_agent', 'created_at']);

        $attempts = QuizAttempt::whereIn('user_id', $studentIds)
            ->when($since, fn ($q) => $q->where('created_at', '>=', $since))
            ->with('subject:id,name')->latest('created_at')->limit(self::MAX_EVENTS)->get();

        $assignmentIds = $classrooms->flatMap(fn ($c) => $c->assignments->pluck('id'));
        $submissions = Submission::whereIn('assignment_id', $assignmentIds)->whereIn('student_id', $studentIds)
            ->whereNotNull('started_at')->get()->keyBy(fn ($s) => $s->assignment_id.':'.$s->student_id);

        $classOfAssignment = [];
        foreach ($classrooms as $classroom) {
            foreach ($classroom->assignments as $a) {
                $classOfAssignment[$a->id] = $classroom;
            }
        }

        $classes = [];
        foreach ($classrooms as $classroom) {
            $published = $classroom->assignments->whereIn('status', ['published', 'closed']);
            $rows = [];
            foreach ($classroom->students as $student) {
                $mine = $published->map(fn ($a) => $submissions[$a->id.':'.$student->id] ?? null)->filter();
                $done = $mine->filter(fn ($s) => $s->submitted_at !== null);
                $percents = $done->map(fn ($s) => $s->percent())->filter(fn ($p) => $p !== null);
                $studentLogins = $logins->where('user_id', $student->id);
                $studentAttempts = $attempts->where('user_id', $student->id);

                $last = collect([$student->last_login_at, $mine->max('started_at'), $done->max('submitted_at'), $studentAttempts->max('created_at')])->filter()->max();
                $rows[] = [
                    'id' => $student->id,
                    'name' => $student->name,
                    'username' => $student->username,
                    'last_login' => $student->last_login_at,
                    'last_active' => $last,
                    'signins' => $studentLogins->count(),
                    'submitted' => $done->count(),
                    'published' => $published->count(),
                    'average' => $percents->isNotEmpty() ? (int) round($percents->avg()) : null,
                    'left_page' => (int) $mine->sum('tab_leaves'),
                    'practice' => $studentAttempts->count(),
                ];
            }
            usort($rows, fn ($a, $b) => strcasecmp($a['name'], $b['name']));
            $classes[] = ['classroom' => $classroom, 'rows' => $rows];
        }

        $events = collect();
        foreach ($logins as $login) {
            $events->push($this->event($login->created_at, $login->user_id, $names, $classrooms, 'Signed in', 'fa-right-to-bracket', 'on a '.self::device($login->user_agent)));
        }
        foreach ($attempts as $attempt) {
            $what = $attempt->subject?->name ?? 'Practice';
            $events->push($this->event($attempt->created_at, $attempt->user_id, $names, $classrooms, 'Practised', 'fa-list-check', "{$what}: {$attempt->score}/{$attempt->total}".($attempt->seconds ? ', '.QuizReport::duration($attempt->seconds) : '')));
        }
        foreach ($submissions as $s) {
            $classroom = $classOfAssignment[$s->assignment_id] ?? null;
            $assignment = $classroom?->assignments->firstWhere('id', $s->assignment_id);
            if (! $assignment || ! in_array($assignment->status, ['published', 'closed'], true)) {
                continue;
            }
            if ($s->started_at && (! $since || $s->started_at >= $since)) {
                $events->push($this->event($s->started_at, $s->student_id, $names, collect([$classroom]), $assignment->isQuiz() ? 'Started quiz' : 'Opened assignment', 'fa-play', $assignment->title));
            }
            if ($s->submitted_at && (! $since || $s->submitted_at >= $since)) {
                $detail = $assignment->title;
                if ($assignment->isQuiz()) {
                    $detail .= ': '.(float) $s->score.'/'.(float) $s->max_score.($s->tab_leaves ? ', left the page '.$s->tab_leaves.'×' : '');
                }
                $events->push($this->event($s->submitted_at, $s->student_id, $names, collect([$classroom]), $assignment->isQuiz() ? 'Submitted quiz' : 'Handed in', 'fa-paper-plane', $detail.($s->is_late ? ' (late)' : '')));
            }
        }

        $events = $events->when($onlyStudent, fn ($c) => $c->where('student_id', $onlyStudent))
            ->sortByDesc(fn ($e) => $e['at']->timestamp)->values()->take(self::MAX_EVENTS);

        return ['classes' => $classes, 'events' => $events];
    }

    /** @return array{at: CarbonInterface, student_id: int, student: string, class: string, type: string, icon: string, detail: string} */
    private function event(CarbonInterface $at, int $studentId, Collection $names, Collection $classrooms, string $type, string $icon, string $detail): array
    {
        $classes = $classrooms->filter(fn ($c) => $c->students->contains('id', $studentId))->pluck('name')->implode(', ');

        return ['at' => $at, 'student_id' => $studentId, 'student' => $names[$studentId]?->name ?? 'Former student', 'class' => $classes, 'type' => $type, 'icon' => $icon, 'detail' => $detail];
    }

    public static function device(?string $userAgent): string
    {
        $ua = (string) $userAgent;

        return match (true) {
            (bool) preg_match('/iPad|Tablet/i', $ua) => 'tablet',
            (bool) preg_match('/Mobile|Android|iPhone/i', $ua) => 'phone',
            default => 'computer',
        };
    }
}
