<?php

namespace App\Http\Controllers\Learn;

use App\Http\Controllers\Controller;
use App\Models\Classroom\LessonSession;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The live lessons of the classes a student is in. The join link shows only near the start time. */
class LessonController extends Controller
{
    public function index(Request $request): View
    {
        $lessons = LessonSession::scheduled()
            ->whereHas('classroom.students', fn ($q) => $q->whereKey($request->user()->id))
            ->where('starts_at', '>', now()->subDay())->with('classroom:id,name', 'teacher:id,name')
            ->orderBy('starts_at')->get()
            ->reject(fn (LessonSession $s) => $s->hasEnded())->values();

        return view('learn.lessons', compact('lessons'));
    }
}
