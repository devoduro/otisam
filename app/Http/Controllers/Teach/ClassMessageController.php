<?php

namespace App\Http\Controllers\Teach;

use App\Http\Controllers\Controller;
use App\Models\Classroom\ClassMessage;
use App\Models\Classroom\Classroom;
use App\Rules\PlainText;
use App\Services\Classroom\ClassMessenger;
use App\Support\Phone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** A teacher's bulk SMS or email to the students (or parents) of one of their classes. */
class ClassMessageController extends Controller
{
    public function __construct(private readonly ClassMessenger $messenger) {}

    public function create(Request $request, Classroom $classroom): View
    {
        ClassroomController::authorizeOwner($request, $classroom);
        $classroom->load('students.studentProfile');

        $history = ClassMessage::where('classroom_id', $classroom->id)->latest()->limit(15)->get();

        return view('teach.classes.message', [
            'classroom' => $classroom,
            'channels' => ClassMessenger::CHANNELS,
            'audiences' => ClassMessenger::AUDIENCES,
            'history' => $history->map(fn (ClassMessage $m) => ['message' => $m, 'delivery' => ClassMessenger::delivery($m)]),
            'reach' => [
                'phones' => $classroom->students->filter(fn ($s) => Phone::isGhanaMobile($s->phone))->count(),
                'emails' => $classroom->students->filter(fn ($s) => $s->email)->count(),
                'guardians' => $classroom->students->filter(fn ($s) => Phone::isGhanaMobile($s->studentProfile?->guardian_phone))->count(),
            ],
            'limit' => (int) config('platform.messaging.daily_limit'),
            'sentToday' => $this->messenger->sentToday($request->user()),
            // Text handed over from elsewhere, e.g. "Send to the class" on a quiz page.
            'prefill' => is_string($request->query('body')) ? Str::limit($request->query('body'), 1000, '') : '',
        ]);
    }

    public function store(Request $request, Classroom $classroom): RedirectResponse
    {
        ClassroomController::authorizeOwner($request, $classroom);
        abort_if($classroom->isArchived(), 404);

        $data = $request->validate([
            'channel' => ['required', Rule::in(array_keys(ClassMessenger::CHANNELS))],
            'audience' => ['required', Rule::in(array_keys(ClassMessenger::AUDIENCES))],
            'subject' => ['nullable', 'string', 'max:150', new PlainText],
            'body' => ['required', 'string', 'min:5', 'max:1000', new PlainText],
            'who' => ['required', Rule::in(['all', 'some'])],
            'students' => ['nullable', 'array'],
            'students.*' => ['integer'],
        ], [], ['body' => 'message']);

        $students = $classroom->students()->with('studentProfile')->get();
        if ($data['who'] === 'some') {
            $students = $students->whereIn('id', $data['students'] ?? [])->values();
            if ($students->isEmpty()) {
                throw ValidationException::withMessages(['students' => 'Tick at least one student, or choose the whole class.']);
            }
        }

        $reach = $this->messenger->audience($students, $data['channel'], $data['audience']);
        $total = count($reach['sms']) + count($reach['mail']);
        if ($total === 0) {
            throw ValidationException::withMessages(['audience' => 'None of these students can be reached this way: no phone number or email on their account'.($data['audience'] === 'students' ? '. Try sending to their parents or guardians if you have those numbers.' : '.')]);
        }
        $left = max(0, (int) config('platform.messaging.daily_limit') - $this->messenger->sentToday($request->user()));
        if ($total > $left) {
            throw ValidationException::withMessages(['body' => "This would reach {$total} people but you can send {$left} more today (limit ".config('platform.messaging.daily_limit').' a day). Choose fewer students or try again tomorrow.']);
        }

        $result = $this->messenger->send($classroom, $request->user(), $students, $data['channel'], $data['audience'], $data['subject'] ?? null, $data['body']);

        $note = $result['skipped'] ? " {$result['skipped']} student(s) could not be reached." : '';

        return redirect()->route('teach.classes.message', $classroom)->with('success', "Queued for {$result['queued']} ".Str::plural('recipient', $result['queued']).'. They go out within a minute or two.'.$note);
    }
}
