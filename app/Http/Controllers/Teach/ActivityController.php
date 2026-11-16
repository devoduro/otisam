<?php

namespace App\Http\Controllers\Teach;

use App\Http\Controllers\Controller;
use App\Models\Classroom\Classroom;
use App\Services\Classroom\ClassActivity;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Student activity for the teacher's own classes: a summary per student and a log of events. */
class ActivityController extends Controller
{
    public const PERIODS = ['7' => 'Last 7 days', '30' => 'Last 30 days', '90' => 'Last 90 days', 'all' => 'Everything kept'];

    public function __construct(private readonly ClassActivity $activity) {}

    public function index(Request $request): View
    {
        [$classrooms, $days, $student, $filters] = $this->scope($request);
        $report = $this->activity->build($classrooms, $days, $student);

        return view('teach.activity.index', [
            'myClasses' => Classroom::where('teacher_id', $request->user()->id)->orderByRaw('archived_at is not null')->orderBy('name')->get(['id', 'ulid', 'name', 'archived_at']),
            'classes' => $report['classes'],
            'events' => $report['events']->take(300),
            'eventTotal' => $report['events']->count(),
            'filters' => $filters,
            'periods' => self::PERIODS,
            'student' => $student,
        ]);
    }

    /** ?type=summary (one row per student) or ?type=log (every event) as a spreadsheet. */
    public function download(Request $request): StreamedResponse
    {
        [$classrooms, $days, $student] = $this->scope($request);
        $report = $this->activity->build($classrooms, $days, $student);
        $summary = $request->query('type') !== 'log';

        return response()->streamDownload(function () use ($report, $summary) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            if ($summary) {
                fputcsv($out, ['Class', 'Student', 'Username', 'Last sign-in', 'Last active', 'Sign-ins in period', 'Quizzes and work done', 'Out of', 'Average quiz %', 'Times left a quiz page', 'Practice sets in period']);
                foreach ($report['classes'] as $c) {
                    foreach ($c['rows'] as $r) {
                        fputcsv($out, array_map([self::class, 'safe'], [$c['classroom']->name, $r['name'], $r['username'], $r['last_login']?->format('Y-m-d H:i'), $r['last_active']?->format('Y-m-d H:i'), $r['signins'], $r['submitted'], $r['published'], $r['average'], $r['left_page'], $r['practice']]));
                    }
                }
            } else {
                fputcsv($out, ['When', 'Student', 'Class', 'What', 'Details']);
                foreach ($report['events'] as $e) {
                    fputcsv($out, array_map([self::class, 'safe'], [$e['at']->format('Y-m-d H:i'), $e['student'], $e['class'], $e['type'], $e['detail']]));
                }
            }
            fclose($out);
        }, 'student-activity-'.($summary ? 'summary' : 'log').'-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    /** Stops a cell that starts with = + - @ from running as a formula when opened in a spreadsheet. */
    public static function safe(mixed $value): mixed
    {
        return is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }

    /** @return array{0: Collection<int, Classroom>, 1: ?int, 2: ?int, 3: array<string, mixed>} */
    private function scope(Request $request): array
    {
        $filters = $request->validate([
            'class' => ['nullable', 'string', 'size:26'],
            'period' => ['nullable', Rule::in(array_keys(self::PERIODS))],
            'student' => ['nullable', 'integer'],
        ]);
        $classrooms = Classroom::where('teacher_id', $request->user()->id)
            ->when($filters['class'] ?? null, fn ($q, $ulid) => $q->where('ulid', $ulid))
            ->orderByRaw('archived_at is not null')->orderBy('name')
            ->with(['students', 'assignments'])->get();
        abort_if(! empty($filters['class']) && $classrooms->isEmpty(), 404);

        $period = $filters['period'] ?? '30';
        $student = ! empty($filters['student']) && $classrooms->contains(fn ($c) => $c->students->contains('id', (int) $filters['student'])) ? (int) $filters['student'] : null;

        return [$classrooms, $period === 'all' ? null : (int) $period, $student, ['class' => $filters['class'] ?? '', 'period' => $period, 'student' => $student]];
    }
}
