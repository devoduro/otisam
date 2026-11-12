<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Classroom\Assignment;
use App\Models\Classroom\Submission;
use App\Models\LoginEvent;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** One sign-in page for every account type: phone number, email or class-list username + password. */
class LoginController extends Controller
{
    /** Hash of a random string nobody knows; checked when no account matches. */
    private const DUMMY_HASH = '$2y$12$tsZYAch7gK8VAr4KBiQBJu2bcHbOs5A52XhQt5ve1SBYzoRt3DlfO';

    public function show(): View
    {
        return view('auth.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'login' => ['required', 'string', 'max:120'],
            'password' => ['required', 'string', 'max:200'],
        ]);

        $identifier = Str::lower(trim($data['login']));
        $throttleKey = 'login:'.sha1($identifier).'|'.$request->ip();

        // Class-list accounts use 6-digit PINs, so they also get a limit per account across all
        // addresses: 10 wrong PINs locks the username for 15 minutes.
        $accountKey = self::isUsername($identifier) ? 'login-account:'.sha1($identifier) : null;

        foreach (array_filter([$throttleKey => 5, $accountKey => 10]) as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                throw ValidationException::withMessages([
                    'login' => 'Too many sign-in attempts. Try again in '.RateLimiter::availableIn($key).' seconds.',
                ]);
            }
        }

        $user = User::findByLogin($identifier);
        // Hash even when no account matches, so response time does not reveal which numbers exist.
        $valid = $user
            ? Hash::check($data['password'], $user->password)
            : Hash::check($data['password'], self::DUMMY_HASH) && false;

        LoginEvent::create([
            'user_id' => $valid ? $user->id : null,
            'identifier_hash' => hash('sha256', $identifier),
            'success' => $valid,
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
        ]);

        if (! $valid) {
            RateLimiter::hit($throttleKey, 60);
            if ($accountKey) {
                RateLimiter::hit($accountKey, 15 * 60);
            }

            throw ValidationException::withMessages(['login' => 'The phone number, email, username or password is incorrect.']);
        }

        if (! $user->isActive()) {
            throw ValidationException::withMessages(['login' => 'This account is not active. Please contact support.']);
        }

        RateLimiter::clear($throttleKey);
        if ($accountKey) {
            RateLimiter::clear($accountKey);
        }
        Auth::login($user, $request->boolean('remember'));
        $request->session()->regenerate();

        $firstLogin = $user->last_login_at === null;
        $user->forceFill(['last_login_at' => now()])->save();

        // Class-list students are asked for a phone number on their first sign-in (they may skip it).
        if ($firstLogin && $user->isClassManaged() && ! $user->phone) {
            return redirect()->route('learn.phone');
        }

        // A student who signed out (or was cut off) in the middle of a quiz goes straight back to it,
        // with their saved answers, the same question order and the timer still running.
        if ($user->isStudent() && ($quiz = $this->unfinishedQuiz($user))) {
            return redirect()->route('learn.assignments.take', $quiz);
        }

        return redirect()->intended(route($user->homeRoute()));
    }

    /** The open quiz this student started and has not submitted, if any (the most recent one). */
    private function unfinishedQuiz(User $user): ?Assignment
    {
        return Submission::where('student_id', $user->id)->whereNotNull('started_at')->whereNull('submitted_at')
            ->whereHas('assignment', fn ($q) => $q->where('type', 'quiz')->where('status', 'published')
                ->whereHas('classroom.students', fn ($s) => $s->whereKey($user->id)))
            ->with('assignment')->latest('started_at')->first()?->assignment;
    }

    private static function isUsername(string $identifier): bool
    {
        return ! str_contains($identifier, '@') && preg_match('/[a-z]/', $identifier) === 1;
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home');
    }
}
