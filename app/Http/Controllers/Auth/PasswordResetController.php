<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Mail\PlainNotificationMail;
use App\Models\User;
use App\Services\Audit;
use App\Services\Auth\PhoneOtpService;
use App\Support\Phone;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password as Passwords;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Password reset by SMS code, or by an emailed link for accounts with an email address (such as
 * students a teacher added with their email). The response is the same whether or not the number
 * or email has an account, so the form cannot be used to find out who is registered.
 */
class PasswordResetController extends Controller
{
    public function request(): View
    {
        return view('auth.forgot-password');
    }

    public function send(Request $request, PhoneOtpService $otp): RedirectResponse
    {
        if (str_contains((string) $request->input('phone'), '@')) {
            return $this->sendEmailLink($request);
        }

        $request->merge(['phone' => Phone::clean($request->input('phone'))]);
        $data = $request->validate(['phone' => ['required', 'regex:'.Phone::GHANA_MOBILE]], [
            'phone.regex' => 'Enter a Ghana mobile number (e.g. 024 123 4567) or your email address.',
        ]);

        $user = User::where('phone', $data['phone'])->first();

        if ($user && $user->isActive()) {
            $result = $otp->send($user->phone, PhoneOtpService::PURPOSE_RESET, $user->id);

            if (! $result['sent'] && $result['error'] === 'too_many') {
                throw ValidationException::withMessages(['phone' => 'Please wait '.$result['retry_after'].' seconds before asking for another code.']);
            }
        }

        $request->session()->put('password_reset_phone', $data['phone']);

        return redirect()->route('password.reset')->with('status', 'If '.Phone::mask($data['phone']).' has an account, a reset code has been sent to it.');
    }

    public function edit(Request $request): View|RedirectResponse
    {
        if (! $request->session()->has('password_reset_phone')) {
            return redirect()->route('password.request');
        }

        return view('auth.reset-password', ['maskedPhone' => Phone::mask($request->session()->get('password_reset_phone'))]);
    }

    public function update(Request $request, PhoneOtpService $otp): RedirectResponse
    {
        $phone = $request->session()->get('password_reset_phone');
        if (! $phone) {
            return redirect()->route('password.request');
        }

        $data = $request->validate([
            'code' => ['required', 'string', 'max:10'],
            'password' => ['required', 'confirmed', Password::min(8)->letters()->numbers()],
        ]);

        $user = User::where('phone', $phone)->first();

        if (! $user || ! $otp->verify($phone, PhoneOtpService::PURPOSE_RESET, $data['code'])) {
            throw ValidationException::withMessages(['code' => 'That code is wrong or has expired. Request a new one.']);
        }

        // Receiving the code proves the number belongs to them.
        $this->changePassword($user, $data['password'], ['phone_verified_at' => $user->phone_verified_at ?? now()], 'Password reset by SMS code');

        $request->session()->forget('password_reset_phone');

        return redirect()->route('login')->with('status', 'Your password has been changed. Please sign in.');
    }

    public function editByEmail(Request $request, string $token): View
    {
        return view('auth.reset-password-email', ['token' => $token, 'email' => (string) $request->query('email')]);
    }

    public function updateByEmail(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', Password::min(8)->letters()->numbers()],
        ]);

        $user = User::where('email', Str::lower(trim($data['email'])))->first();

        if (! $user || ! $user->isActive() || ! $this->broker()->tokenExists($user, $data['token'])) {
            throw ValidationException::withMessages(['email' => 'This reset link is wrong or has expired. Request a new one.']);
        }

        $this->broker()->deleteToken($user);
        $this->changePassword($user, $data['password'], [], 'Password reset by email link');

        return redirect()->route('login')->with('status', 'Your password has been changed. Please sign in.');
    }

    private function sendEmailLink(Request $request): RedirectResponse
    {
        $request->merge(['phone' => Str::lower(trim((string) $request->input('phone')))]);
        $data = $request->validate(['phone' => ['required', 'email', 'max:255']], [
            'phone.email' => 'Enter a valid email address.',
        ]);
        $email = $data['phone'];

        $user = User::where('email', $email)->first();

        if ($user && $user->isActive()) {
            if ($this->broker()->getRepository()->recentlyCreatedToken($user)) {
                throw ValidationException::withMessages(['phone' => 'A reset link was sent a moment ago. Please check your email or wait a minute before asking again.']);
            }

            $link = route('password.reset.email', ['token' => $this->broker()->createToken($user), 'email' => $email]);
            Mail::to($email)->send(new PlainNotificationMail(
                'Reset your '.config('app.name').' password',
                "Hello {$user->name},\n\nUse this link to choose a new password. It works for ".config('auth.passwords.users.expire')." minutes:\n{$link}\n\nIf you did not ask for this, you can ignore this email.",
            ));
        }

        return redirect()->route('password.request')->with('status', "If {$email} has an account, we have emailed a link to reset the password.");
    }

    private function changePassword(User $user, string $password, array $extra, string $auditLine): void
    {
        DB::transaction(function () use ($user, $password, $extra, $auditLine) {
            $user->forceFill([
                'password' => $password,
                'remember_token' => Str::random(60),
                'must_change_password' => false,
                ...$extra,
            ])->save();

            // Sign the account out everywhere else.
            DB::table('sessions')->where('user_id', $user->id)->delete();

            Audit::record('security', 'password.reset', "{$auditLine}: {$user->name}", $user);
        });
    }

    private function broker(): PasswordBroker
    {
        return Passwords::broker();
    }
}
