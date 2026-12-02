<?php

namespace App\Http\Controllers\Learn;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Phone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * A student's own details. Students a teacher created from a class list are asked once for a phone
 * number on their first sign-in (they can skip it, so nobody is held up before a test); there is no
 * SMS check for them. Self-registered students verified their phone by SMS, so it is not edited here.
 */
class ProfileController extends Controller
{
    public function phone(Request $request): View|RedirectResponse
    {
        if (! $request->user()->isClassManaged() || $request->user()->phone) {
            return redirect()->route('learn.dashboard');
        }
        // "Skip for now" carries on to where the student was going, e.g. a quiz link from the teacher.
        if ($request->boolean('skip')) {
            return redirect()->intended(route('learn.dashboard'));
        }

        return view('learn.phone');
    }

    public function savePhone(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->isClassManaged(), 404);
        $user->forceFill(['phone' => $this->validPhone($request, $user)])->save();

        return redirect()->intended(route('learn.dashboard'))->with('success', 'Thank you. Your phone number is saved.');
    }

    public function edit(Request $request): View
    {
        $user = $request->user();

        return view('learn.profile', ['user' => $user, 'profile' => $user->studentProfile()->firstOrNew()]);
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'email' => ['nullable', 'email', 'max:150', Rule::unique('users', 'email')->ignore($user->id)],
            'school_name' => ['nullable', 'string', 'max:150'],
            'region' => ['nullable', Rule::in(config('platform.regions'))],
            'guardian_name' => ['nullable', 'string', 'max:120'],
            'guardian_phone' => ['nullable', 'string', 'max:20', fn ($attribute, $value, $fail) => Phone::isGhanaMobile($value) ? null : $fail('Enter a Ghana mobile number, e.g. 024 123 4567.')],
        ], [], ['school_name' => 'school', 'guardian_phone' => "parent or guardian's phone"]);

        // Self-registered students sign in with their email or phone, so neither can be emptied here.
        $email = $data['email'] ?? null;
        if ($email !== null || $user->isClassManaged()) {
            $user->email = $email !== null ? mb_strtolower(trim($email)) : null;
        }
        if ($user->isClassManaged()) {
            $user->phone = $request->filled('phone') ? $this->validPhone($request, $user) : null;
        }
        $user->save();

        $user->studentProfile()->updateOrCreate([], [
            'school_name' => $data['school_name'] ?? null,
            'region' => $data['region'] ?? null,
            'guardian_name' => $data['guardian_name'] ?? null,
            'guardian_phone' => Phone::clean($data['guardian_phone'] ?? null),
        ]);

        return redirect()->route('learn.profile.edit')->with('success', 'Your profile is saved.');
    }

    private function validPhone(Request $request, User $user): string
    {
        $request->merge(['phone' => Phone::clean($request->input('phone'))]);

        return $request->validate([
            'phone' => ['required', 'regex:'.Phone::GHANA_MOBILE, Rule::unique('users', 'phone')->ignore($user->id)],
        ], [
            'phone.regex' => 'Enter a Ghana mobile number, e.g. 024 123 4567.',
            'phone.unique' => 'This number is already used by another account. Use a different number, or skip for now.',
        ])['phone'];
    }
}
