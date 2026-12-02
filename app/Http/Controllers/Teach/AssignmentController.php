<?php

namespace App\Http\Controllers\Teach;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Public\PracticeController;
use App\Models\Classroom\Assignment;
use App\Models\Classroom\Classroom;
use App\Models\Classroom\Submission;
use App\Models\Curriculum\CurriculumNode;
use App\Models\Curriculum\EducationLevel;
use App\Models\Curriculum\Subject;
use App\Models\QuestionBank\Question;
use App\Models\QuestionBank\QuestionKey;
use App\Models\QuestionBank\QuestionRevision;
use App\Services\Audit;
use App\Services\Classroom\AssignmentService;
use App\Services\Classroom\PrivateFiles;
use App\Services\Classroom\QuizAnswer;
use App\Services\Classroom\QuizRemarker;
use App\Services\Classroom\QuizReport;
use App\Services\Notifications\Notifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AssignmentController extends Controller
{
    public function __construct(private readonly AssignmentService $service, private readonly PrivateFiles $files) {}

    public function create(Request $request, Classroom $classroom): View
    {
        ClassroomController::authorizeOwner($request, $classroom);
        $type = $request->query('type') === 'quiz' ? 'quiz' : 'assignment';

        return view('teach.assignments.form', [
            'classroom' => $classroom,
            'assignment' => new Assignment(['type' => $type, 'show_answers' => true]),
        ]);
    }

    public function store(Request $request, Classroom $classroom): RedirectResponse
    {
        ClassroomController::authorizeOwner($request, $classroom);
        abort_if($classroom->isArchived(), 403, 'This class is archived.');

        $assignment = new Assignment($this->validated($request));
        $assignment->classroom_id = $classroom->id;
        $assignment->teacher_id = $request->user()->id;
        $assignment->status = 'draft';
        $this->attachHandout($request, $assignment);
        $assignment->save();

        return redirect()->route('teach.assignments.show', $assignment)->with('success', $assignment->isQuiz()
            ? 'Quiz saved as a draft. Add questions, then publish it to the class.'
            : 'Assignment saved as a draft. Check it, then publish it to the class.');
    }

    public function show(Request $request, Assignment $assignment): View
    {
        $this->authorizeOwner($request, $assignment);
        $assignment->load(['classroom.students', 'classroom.subject', 'questions.currentRevision']);

        $submissions = $assignment->submissions()->with('student')->get()->keyBy('student_id');
        $revisions = QuestionRevision::whereIn('id', $assignment->questions->pluck('pivot.question_revision_id'))->get()->keyBy('id');
        $keys = QuestionKey::whereIn('question_revision_id', $revisions->keys())->pluck('key', 'question_revision_id');

        return view('teach.assignments.show', [
            'assignment' => $assignment,
            'otherClasses' => Classroom::where('teacher_id', $request->user()->id)->whereNull('archived_at')
                ->where('id', '!=', $assignment->classroom_id)->orderBy('name')->get(['id', 'name']),
            'otherQuizzes' => $assignment->isQuiz() ? Assignment::where('teacher_id', $request->user()->id)->where('type', 'quiz')
                ->where('id', '!=', $assignment->id)->whereHas('questions')->withCount('questions')->with('classroom:id,name')->latest()->get() : collect(),
            'submissions' => $submissions,
            'revisions' => $revisions,
            'keys' => $keys,
            'levels' => EducationLevel::active()->ordered()->with(['subjects' => fn ($q) => $q->where('is_active', true)->orderBy('sort')])->get(),
            'locked' => $submissions->contains(fn ($s) => $s->isSubmitted()),
            'bankTopics' => $assignment->classroom->subject ? $this->service->bankTopics($assignment->classroom->subject) : collect(),
        ]);
    }

    public function edit(Request $request, Assignment $assignment): View
    {
        $this->authorizeOwner($request, $assignment);

        return view('teach.assignments.form', ['classroom' => $assignment->classroom, 'assignment' => $assignment]);
    }

    public function update(Request $request, Assignment $assignment): RedirectResponse
    {
        $this->authorizeOwner($request, $assignment);
        $assignment->fill($this->validated($request, $assignment));
        $this->attachHandout($request, $assignment);
        $assignment->save();

        return redirect()->route('teach.assignments.show', $assignment)->with('success', 'Saved.');
    }

    public function publish(Request $request, Assignment $assignment, Notifier $notifier): RedirectResponse
    {
        $this->authorizeOwner($request, $assignment);
        $first = $assignment->published_at === null;

        try {
            $this->service->publish($assignment);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        if ($first) {
            $classroom = $assignment->classroom()->with('students')->first();
            $due = $assignment->due_at ? ' Due '.$assignment->due_at->format('j M, g:ia').'.' : '';
            foreach ($classroom->students as $student) {
                $kind = strtolower(Assignment::TYPES[$assignment->type]);
                $notifier->toUser($student, 'assignment.published', 'classroom', "New {$kind}: {$assignment->title}",
                    "{$classroom->name}: new {$kind} \"{$assignment->title}\".{$due} Open ".route('learn.assignments.show', $assignment),
                    "assignment.published.{$assignment->id}.{$student->id}");
            }
        }
        Audit::record('classroom', 'assignment.published', "Published {$assignment->type}: {$assignment->title}", $assignment);

        return back()->with('success', 'Published. Students in the class can see it now.');
    }

    public function close(Request $request, Assignment $assignment): RedirectResponse
    {
        $this->authorizeOwner($request, $assignment);
        $assignment->forceFill(['status' => $assignment->status === 'closed' ? 'published' : 'closed'])->save();

        return back()->with('success', $assignment->status === 'closed' ? 'Closed. Students can no longer hand in work.' : 'Re-opened for submissions.');
    }

    public function destroy(Request $request, Assignment $assignment): RedirectResponse
    {
        $this->authorizeOwner($request, $assignment);
        $classroom = $assignment->classroom;
        $assignment->delete();

        return redirect()->route('teach.classes.show', $classroom)->with('success', 'Deleted.');
    }

    /** Copy an assignment or quiz into one or more of the teacher's other classes, as drafts. */
    public function copy(Request $request, Assignment $assignment): RedirectResponse
    {
        $this->authorizeOwner($request, $assignment);
        $data = $request->validate(['classroom_ids' => ['required', 'array', 'min:1', 'max:30'], 'classroom_ids.*' => ['integer']], [
            'classroom_ids.required' => 'Tick at least one class to copy it to.',
        ]);

        $targets = Classroom::where('teacher_id', $request->user()->id)->whereNull('archived_at')
            ->whereIn('id', $data['classroom_ids'])->orderBy('name')->get();
        if ($targets->isEmpty()) {
            return back()->withErrors(['classroom_ids' => 'Tick at least one of your classes to copy it to.']);
        }

        $copies = $targets->map(fn (Classroom $target) => $this->service->copyTo($assignment, $target, $this->files));
        Audit::record('classroom', 'assignment.copied', "Copied \"{$assignment->title}\" to ".$targets->pluck('name')->implode(', '), $assignment);

        if ($copies->count() === 1) {
            return redirect()->route('teach.assignments.show', $copies->first())->with('success', $targets->first()->id === $assignment->classroom_id
                ? 'This is a new draft copy. Add, change or remove questions, then publish it. The original and its results are not touched.'
                : "Copied to {$targets->first()->name} as a draft. Set a due date if you need one, then publish it to the class.");
        }

        return back()->with('success', 'Copied to '.$copies->count().' classes as drafts: '.$targets->pluck('name')->implode(', ').'. Open each class to publish it.');
    }

    /** The teacher's work in their other classes, to copy into this one. */
    public function reuse(Request $request, Classroom $classroom): View
    {
        ClassroomController::authorizeOwner($request, $classroom);
        abort_if($classroom->isArchived(), 403, 'This class is archived.');

        $others = Classroom::where('teacher_id', $request->user()->id)->where('id', '!=', $classroom->id)
            ->with(['assignments' => fn ($q) => $q->withCount('questions')->latest()])
            ->orderByRaw('archived_at is not null')->orderBy('name')->get()
            ->filter(fn ($c) => $c->assignments->isNotEmpty());

        return view('teach.assignments.reuse', ['classroom' => $classroom, 'others' => $others]);
    }

    /** Adds all the questions of another of the teacher's quizzes. */
    public function addFromQuiz(Request $request, Assignment $assignment): RedirectResponse
    {
        $this->authorizeOwner($request, $assignment);
        $data = $request->validate(['source_id' => ['required', 'integer']], ['source_id.required' => 'Choose a quiz to take questions from.']);
        $source = Assignment::where('teacher_id', $request->user()->id)->where('type', 'quiz')->whereKeyNot($assignment->id)->find($data['source_id']);
        if (! $source) {
            return back()->withErrors(['source_id' => 'Choose one of your own quizzes.']);
        }

        $added = $this->service->addFromQuiz($assignment, $source);

        return back()->with($added ? 'success' : 'error', $added
            ? "{$added} question(s) added from \"{$source->title}\". Edit or remove any you do not want."
            : 'Every question in that quiz is already in this one.');
    }

    public function addFromBank(Request $request, Assignment $assignment): RedirectResponse
    {
        $this->authorizeOwner($request, $assignment);
        $data = $request->validate([
            'subject_id' => ['required', 'integer', 'exists:subjects,id'],
            'count' => ['required', 'integer', 'min:1', 'max:'.AssignmentService::MAX_QUIZ_QUESTIONS],
            'difficulty' => ['nullable', Rule::in(array_keys(PracticeController::DIFFICULTIES))],
            'topic_id' => ['nullable', 'integer'],
        ]);
        $subject = Subject::findOrFail($data['subject_id']);
        $topic = ! empty($data['topic_id']) ? CurriculumNode::where('subject_id', $subject->id)->findOrFail($data['topic_id']) : null;

        $added = $this->service->addFromBank($assignment, $subject, (int) $data['count'], PracticeController::DIFFICULTIES[$data['difficulty'] ?? ''] ?? null, $topic);
        $where = $topic ? "the topic \"{$topic->title}\"" : 'that subject';

        return back()->with($added ? 'success' : 'error', $added ? "{$added} question(s) added from the question bank." : "No more matching questions in the bank for {$where}.");
    }

    /** Assessment details for a quiz: summary, every student's result and how each question went. */
    /**
     * The quiz as a paper test to print: header with name and index lines, the questions in their
     * set order (so every copy is the same), and optionally an answer grid and the marking key.
     */
    public function printPaper(Request $request, Assignment $assignment): View
    {
        $this->authorizeOwner($request, $assignment);
        abort_unless($assignment->isQuiz(), 404);
        $options = $request->validate([
            'part' => ['nullable', Rule::in(['paper', 'key', 'both'])],
            'columns' => ['nullable', Rule::in(['1', '2'])],
            'grid' => ['nullable', 'boolean'],
            'size' => ['nullable', Rule::in(['small', 'normal', 'large'])],
        ]);

        $assignment->load(['classroom.subject', 'classroom.classLevel', 'questions', 'teacher.teacherProfile']);
        $revisions = QuestionRevision::whereIn('id', $assignment->questions->pluck('pivot.question_revision_id'))->get()->keyBy('id');
        $keys = QuestionKey::whereIn('question_revision_id', $revisions->keys())->pluck('key', 'question_revision_id');

        $items = $assignment->questions->values()->map(fn ($q, $i) => [
            'number' => $i + 1,
            'type' => $q->type,
            'marks' => (float) $q->pivot->marks,
            'revision' => $revisions[$q->pivot->question_revision_id] ?? null,
            'key' => $keys[$q->pivot->question_revision_id] ?? [],
        ])->filter(fn ($item) => $item['revision'] !== null)->values();

        return view('teach.assignments.print', [
            'assignment' => $assignment,
            'items' => $items,
            'part' => $options['part'] ?? 'paper',
            'columns' => (int) ($options['columns'] ?? 1),
            'grid' => $request->boolean('grid'),
            'size' => $options['size'] ?? 'normal',
            'school' => $assignment->teacher?->teacherProfile?->school_name,
        ]);
    }

    /**
     * A printable list of who took part in a quiz and who did not (not started, or started but
     * never submitted), for the class register or to follow students up.
     */
    public function participation(Request $request, Assignment $assignment, QuizReport $reports): View
    {
        $this->authorizeOwner($request, $assignment);
        abort_unless($assignment->isQuiz(), 404);
        $options = $request->validate([
            'show' => ['nullable', Rule::in(['both', 'took', 'missed'])],
            'order' => ['nullable', Rule::in(['name', 'score'])],
            'phones' => ['nullable', 'boolean'],
        ]);

        $assignment->load(['classroom.subject', 'teacher.teacherProfile']);
        $rows = collect($reports->build($assignment)['students']);
        $took = $rows->where('status', 'Submitted');
        $took = ($options['order'] ?? 'name') === 'score' ? $took->values() : $took->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();

        return view('teach.assignments.participation', [
            'assignment' => $assignment,
            'took' => $took,
            'missed' => $rows->where('status', '!=', 'Submitted')->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values(),
            'show' => $options['show'] ?? 'both',
            'order' => $options['order'] ?? 'name',
            'phones' => $request->boolean('phones'),
            'school' => $assignment->teacher?->teacherProfile?->school_name,
        ]);
    }

    public function report(Request $request, Assignment $assignment, QuizReport $reports): View
    {
        $this->authorizeOwner($request, $assignment);
        abort_unless($assignment->isQuiz(), 404);
        $passMark = (int) ($request->validate(['pass' => ['nullable', 'integer', 'min:1', 'max:100']])['pass'] ?? 50);

        return view('teach.assignments.report', ['assignment' => $assignment->load('classroom'), 'report' => $reports->build($assignment, $passMark)]);
    }

    public function reportCsv(Request $request, Assignment $assignment, QuizReport $reports): StreamedResponse
    {
        $this->authorizeOwner($request, $assignment);
        abort_unless($assignment->isQuiz(), 404);
        $report = $reports->build($assignment->load('classroom'));

        return response()->streamDownload(function () use ($report) {
            $out = fopen('php://output', 'w');
            fwrite($out, 'ï»¿');
            fputcsv($out, ['Name', 'Username', 'Status', 'Score', 'Out of', 'Percent', 'Time taken (min:sec)', 'Submitted', 'Late', 'Times left the page']);
            foreach ($report['students'] as $r) {
                fputcsv($out, [$r['name'], $r['username'], $r['status'], $r['score'], $r['max'], $r['percent'] !== null ? $r['percent'].'%' : '', $r['seconds'] !== null ? QuizReport::duration($r['seconds']) : '', $r['submitted_at']?->format('Y-m-d H:i'), $r['late'] ? 'Yes' : 'No', $r['tab_leaves']]);
            }
            fputcsv($out, []);
            fputcsv($out, ['Question', 'Correct answer', 'Answered', 'Got it right', 'Percent right', 'Most common wrong answer']);
            foreach ($report['questions'] as $q) {
                fputcsv($out, [$q['number'].'. '.$q['stem'], (string) $q['correct_text'], $q['answered'], $q['right'], $q['percent'] !== null ? $q['percent'].'%' : '', $q['common_wrong'] ? $q['common_wrong'].' ('.$q['common_wrong_count'].')' : '']);
            }
            fclose($out);
        }, Str::slug($assignment->title).'-results.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    /**
     * Browse the question bank by level, class year, subject and topic, and tick the questions to
     * put in the quiz. It opens on the class's own subject and year.
     */
    public function bank(Request $request, Assignment $assignment): View|RedirectResponse
    {
        $this->authorizeOwner($request, $assignment);
        abort_unless($assignment->isQuiz(), 404);
        $filters = $request->validate([
            'level' => ['nullable', 'string', 'max:10'],
            'year' => ['nullable', 'integer'],
            'subject_id' => ['nullable', 'integer'],
            'topic_id' => ['nullable', 'integer'],
            'difficulty' => ['nullable', Rule::in(array_keys(PracticeController::DIFFICULTIES))],
            'q' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::in(array_keys(QuizAnswer::TYPES))],
        ]);
        $assignment->load('classroom.subject', 'classroom.classLevel');
        $classroom = $assignment->classroom;
        $levels = EducationLevel::active()->ordered()
            ->with(['subjects' => fn ($q) => $q->where('is_active', true)->orderBy('sort')->orderBy('name'), 'classLevels'])->get();

        // With no filters chosen yet, start from the class's subject and year.
        $fresh = ! $request->hasAny(['level', 'year', 'subject_id']);
        $subject = Subject::find($filters['subject_id'] ?? ($fresh ? $classroom->subject_id : null));
        $level = $levels->firstWhere('code', strtoupper($filters['level'] ?? ''))
            ?? $levels->firstWhere('id', $subject?->education_level_id ?? $classroom->classLevel?->education_level_id)
            ?? $levels->first();
        if ($subject && $subject->education_level_id !== $level?->id) {
            $subject = null;
        }
        $year = $level?->classLevels->firstWhere('id', (int) ($filters['year'] ?? ($fresh ? $classroom->class_level_id : 0)));
        $topic = $subject && ! empty($filters['topic_id']) ? CurriculumNode::where('subject_id', $subject->id)->find($filters['topic_id']) : null;

        $questions = $subject
            ? $this->service->bankQuestions($subject, PracticeController::DIFFICULTIES[$filters['difficulty'] ?? ''] ?? null, $topic, $filters['q'] ?? null, $year, $filters['type'] ?? null)
                ->with('currentRevision', 'classLevel:id,name')->orderBy('difficulty')->orderBy('id')->paginate(20)->withQueryString()
            : null;
        $keys = $questions ? QuestionKey::whereIn('question_revision_id', $questions->pluck('current_revision_id'))->pluck('key', 'question_revision_id') : collect();

        return view('teach.assignments.bank', [
            'assignment' => $assignment,
            'levels' => $levels,
            'level' => $level,
            'year' => $year,
            'subject' => $subject,
            'topic' => $topic,
            'filters' => $filters,
            'questions' => $questions,
            'keys' => $keys,
            'inQuiz' => $assignment->questions()->pluck('questions.id')->flip(),
            'quizCount' => $assignment->questions()->count(),
            'locked' => $assignment->submissions()->whereNotNull('submitted_at')->exists(),
            'topics' => $subject ? $this->service->bankTopics($subject, $year) : collect(),
        ]);
    }

    /** Adds the bank questions the teacher ticked on the browse page. */
    public function addSelected(Request $request, Assignment $assignment): RedirectResponse
    {
        $this->authorizeOwner($request, $assignment);
        $ids = $request->validate([
            'question_ids' => ['required', 'array', 'max:'.AssignmentService::MAX_QUIZ_QUESTIONS],
            'question_ids.*' => ['integer'],
        ], ['question_ids.required' => 'Tick at least one question to add.'])['question_ids'];

        $added = $this->service->addSelected($assignment, $ids);

        return back()->with($added ? 'success' : 'error', $added ? "{$added} question(s) added to the quiz." : 'Those questions are already in the quiz.');
    }

    /** The form for changing one question in the quiz. */
    public function editQuestion(Request $request, Assignment $assignment, Question $question): View
    {
        $this->authorizeOwner($request, $assignment);
        $current = $assignment->questions()->whereKey($question->id)->firstOrFail();
        $revision = QuestionRevision::findOrFail($current->pivot->question_revision_id);

        return view('teach.assignments.question-form', [
            'assignment' => $assignment,
            'question' => $question,
            'revision' => $revision,
            'key' => QuestionKey::where('question_revision_id', $revision->id)->value('key') ?? [],
            'marks' => (float) $current->pivot->marks,
            'number' => $assignment->questions()->wherePivot('sort', '<=', $current->pivot->sort)->count(),
            'isCopy' => ! ($question->owner_scope === 'teacher' && $question->author_id === $request->user()->id),
            'locked' => $assignment->submissions()->whereNotNull('submitted_at')->exists(),
        ]);
    }

    public function updateQuestion(Request $request, Assignment $assignment, Question $question): RedirectResponse
    {
        $this->authorizeOwner($request, $assignment);
        abort_unless(isset(QuizAnswer::TYPES[$question->type]), 404);
        $data = $this->validatedQuestion($request, $question->type, [
            'marks' => ['required', 'numeric', 'min:0.5', 'max:20', 'multiple_of:0.5'],
        ]);

        $this->service->editQuestion($assignment, $question, $request->user(), $data['stem'], $data['options'], $data['correct'], $data['explanation'] ?? null, (float) $data['marks']);

        return redirect()->route('teach.assignments.show', $assignment)->with('success', 'Question saved.');
    }

    /** Topics with bank questions for a subject, for the "Add from the question bank" form. */
    public function bankTopics(Request $request): JsonResponse
    {
        $subject = Subject::findOrFail($request->validate(['subject_id' => ['required', 'integer']])['subject_id']);

        return response()->json($this->service->bankTopics($subject)->values());
    }

    public function addOwnQuestion(Request $request, Assignment $assignment): RedirectResponse
    {
        $this->authorizeOwner($request, $assignment);
        $type = $request->validate(['type' => ['nullable', Rule::in(array_keys(QuizAnswer::TYPES))]])['type'] ?? 'mcq';
        $data = $this->validatedQuestion($request, $type, [
            'subject_id' => ['required', 'integer', 'exists:subjects,id'],
        ]);

        $this->service->addOwnQuestion($assignment, $request->user(), Subject::findOrFail($data['subject_id']), $data['stem'], $data['options'], $data['correct'], $data['explanation'] ?? null, $type);

        return back()->with('success', QuizAnswer::TYPES[$type].' question added.');
    }

    /**
     * A question's wording and answer, by type. Multiple choice: 4 or 5 different options and the
     * right letter. True/false: tf_correct A (True) or B (False). Fill in the blank: 1 to 5
     * accepted answers, and the question should show the gap as ____.
     *
     * @return array{stem: string, options: list<string>, correct: string, explanation: ?string}
     */
    private function validatedQuestion(Request $request, string $type, array $extra): array
    {
        $rules = ['stem' => ['required', 'string', 'max:2000'], 'explanation' => ['nullable', 'string', 'max:2000']] + $extra;

        if ($type === 'true_false') {
            $data = $request->validate($rules + ['tf_correct' => ['required', Rule::in(['A', 'B'])]], ['tf_correct.required' => 'Choose whether the statement is true or false.']);

            return ['options' => [], 'correct' => $data['tf_correct']] + $data;
        }
        if ($type === 'fill_in') {
            $request->merge(['accepted' => array_values(array_filter((array) $request->input('accepted', []), fn ($a) => is_string($a) && trim($a) !== ''))]);
            $data = $request->validate($rules + [
                'accepted' => ['required', 'array', 'min:1', 'max:'.QuizAnswer::MAX_ACCEPTED],
                'accepted.*' => ['string', 'max:'.QuizAnswer::MAX_TYPED, 'distinct:ignore_case'],
            ], ['accepted.required' => 'Type at least one accepted answer.', 'accepted.*.distinct' => 'Two accepted answers are the same.'], ['accepted.*' => 'accepted answer']);

            return ['options' => $data['accepted'], 'correct' => ''] + $data;
        }

        $count = count((array) $request->input('options', []));
        $data = $request->validate($rules + [
            'options' => ['required', 'array', 'min:4', 'max:5'],
            'options.*' => ['required', 'string', 'max:500', 'distinct:ignore_case'],
            'correct' => ['required', Rule::in(array_slice(['A', 'B', 'C', 'D', 'E'], 0, max(4, min(5, $count))))],
        ], ['options.*.distinct' => 'Two options are the same.'], ['options.*' => 'option']);

        return ['options' => array_values($data['options'])] + $data;
    }

    public function removeQuestion(Request $request, Assignment $assignment, Question $question): RedirectResponse
    {
        $this->authorizeOwner($request, $assignment);
        $this->service->removeQuestion($assignment, $question);

        return back()->with('success', 'Question removed.');
    }

    /** One student's quiz paper: every question, what they answered, and where they lost marks. */
    public function answers(Request $request, Assignment $assignment, Submission $submission, QuizReport $reports): View
    {
        $this->authorizeOwner($request, $assignment);
        abort_unless($assignment->isQuiz() && $submission->assignment_id === $assignment->id && $submission->isSubmitted(), 404);
        $assignment->load('classroom');

        return view('teach.assignments.answers', [
            'assignment' => $assignment,
            'submission' => $submission->load('student'),
            'rows' => $reports->sheet($assignment, $submission),
        ]);
    }

    /** Re-marking: accept another typed answer for a fill-in question, then mark every paper again. */
    public function remarkAccept(Request $request, Assignment $assignment, Question $question, QuizRemarker $remarker): RedirectResponse
    {
        $this->authorizeOwner($request, $assignment);
        $answer = $request->validate(['answer' => ['required', 'string', 'max:'.QuizAnswer::MAX_TYPED]])['answer'];

        return $this->remarked($assignment, $question, $remarker->acceptAnswer($assignment, $question, $request->user(), $answer), "\"{$answer}\" is now accepted.");
    }

    public function remarkUnaccept(Request $request, Assignment $assignment, Question $question, QuizRemarker $remarker): RedirectResponse
    {
        $this->authorizeOwner($request, $assignment);
        $answer = $request->validate(['answer' => ['required', 'string', 'max:'.QuizAnswer::MAX_TYPED]])['answer'];

        return $this->remarked($assignment, $question, $remarker->stopAccepting($assignment, $question, $request->user(), $answer), "\"{$answer}\" is no longer accepted.");
    }

    /** Re-marking: change which option is correct (when the answer key was wrong). */
    public function remarkCorrect(Request $request, Assignment $assignment, Question $question, QuizRemarker $remarker): RedirectResponse
    {
        $this->authorizeOwner($request, $assignment);
        $option = $request->validate(['option' => ['required', 'string', 'max:2']])['option'];

        return $this->remarked($assignment, $question, $remarker->setCorrectOption($assignment, $question, $request->user(), $option), 'The correct answer is changed.');
    }

    /** @param list<array{name: string, from: float, to: float, max: float}> $changes */
    private function remarked(Assignment $assignment, Question $question, array $changes, string $what): RedirectResponse
    {
        $fmt = fn ($n) => rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
        $list = collect($changes)->map(fn ($c) => "{$c['name']} {$fmt($c['from'])} → {$fmt($c['to'])}")->implode('; ');

        return redirect()->to(route('teach.assignments.report', $assignment).'#q-'.$question->ulid)
            ->with('success', "{$what} All papers were marked again: ".($changes ? count($changes).' score(s) changed ('.$list.').' : 'no score changed.'));
    }

    public function grade(Request $request, Assignment $assignment, Submission $submission): RedirectResponse
    {
        $this->authorizeOwner($request, $assignment);
        abort_unless($submission->assignment_id === $assignment->id, 404);
        $data = $request->validate([
            'score' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'feedback' => ['nullable', 'string', 'max:3000'],
        ]);

        $this->service->grade($assignment, $submission, isset($data['score']) ? (float) $data['score'] : null, $data['feedback'] ?? null);

        return back()->with('success', "Marked {$submission->student->name}'s work.");
    }

    public function handout(Request $request, Assignment $assignment): StreamedResponse
    {
        $this->authorizeOwner($request, $assignment);
        abort_unless($assignment->file_path, 404);

        return $this->files->download($assignment->file_path, $assignment->file_name, $assignment->file_mime);
    }

    public function submissionFile(Request $request, Assignment $assignment, Submission $submission): StreamedResponse
    {
        $this->authorizeOwner($request, $assignment);
        abort_unless($submission->assignment_id === $assignment->id && $submission->file_path, 404);

        return $this->files->download($submission->file_path, $submission->file_name, $submission->file_mime);
    }

    private function authorizeOwner(Request $request, Assignment $assignment): void
    {
        abort_unless($assignment->teacher_id === $request->user()->id, 404);
    }

    private function validated(Request $request, ?Assignment $existing = null): array
    {
        $data = $request->validate([
            'type' => [$existing ? 'prohibited' : 'required', Rule::in(array_keys(Assignment::TYPES))],
            'title' => ['required', 'string', 'max:150'],
            'instructions' => ['nullable', 'string', 'max:10000'],
            'due_at' => ['nullable', 'date'],
            'time_limit_minutes' => ['nullable', 'integer', 'min:1', 'max:300'],
            'max_marks' => ['nullable', 'numeric', 'min:1', 'max:1000'],
            'show_answers' => ['nullable', 'boolean'],
            'shuffle_options' => ['nullable', 'boolean'],
            'shuffle_questions' => ['nullable', 'boolean'],
            'block_copy' => ['nullable', 'boolean'],
            'handout' => ['nullable', 'file', 'max:'.(config('platform.library.max_upload_mb') * 1024)],
        ]);
        $data['show_answers'] = $request->boolean('show_answers');
        $data['shuffle_options'] = $request->boolean('shuffle_options');
        $data['shuffle_questions'] = $request->boolean('shuffle_questions');
        $data['block_copy'] = $request->boolean('block_copy');
        unset($data['handout']);

        return $data;
    }

    private function attachHandout(Request $request, Assignment $assignment): void
    {
        if ($request->hasFile('handout')) {
            $old = $assignment->file_path;
            $assignment->forceFill($this->files->store($request->file('handout'), 'classrooms/handouts', 'handout'));
            $this->files->delete($old);
        }
    }
}
