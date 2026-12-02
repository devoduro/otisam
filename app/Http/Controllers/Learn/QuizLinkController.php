<?php

namespace App\Http\Controllers\Learn;

use App\Http\Controllers\Controller;
use App\Models\Classroom\Assignment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The short link a teacher shares with a class (/q/{quiz}). A signed-out student goes to the
 * sign-in page, which names the quiz, and comes back here after signing in with their username
 * and PIN (or phone/email); a signed-in student in the class goes straight to the quiz.
 */
class QuizLinkController extends Controller
{
    public function __invoke(Request $request, Assignment $assignment): RedirectResponse
    {
        $user = $request->user();

        if (! $user) {
            // Only name work the class can already see.
            $what = $assignment->isPublished() ? '"'.$assignment->title.'"' : 'your class work';

            return redirect()->guest(route('login'))->with('status', "Sign in to open {$what}. Use the username and PIN your teacher gave you.");
        }

        if (! $user->isStudent()) {
            return redirect()->route($user->homeRoute())->with('status', 'That link is for students. Sign out and sign in with a student account to open it.');
        }

        if (! $assignment->isPublished()) {
            return redirect()->route('learn.classes.index')->with('error', 'This work has not been given to your class yet. Ask your teacher.');
        }

        if (! $assignment->classroom->hasStudent($user)) {
            return redirect()->route('learn.classes.index')->with('error', "This work is for the class {$assignment->classroom->name}, and you are not in it. Ask your teacher to add you, or join with the class code.");
        }

        return redirect()->route('learn.assignments.show', $assignment);
    }

    /** The link a teacher shares. */
    public static function url(Assignment $assignment): string
    {
        return route('quiz.link', $assignment);
    }
}
