<?php

namespace Tests\Feature;

use App\Enums\UserStatus;
use App\Mail\PlainNotificationMail;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class LoginAndPasswordTest extends TestCase
{
    public function test_each_account_type_lands_on_its_own_dashboard(): void
    {
        $student = User::factory()->student()->create();
        $teacher = User::factory()->teacher()->create();
        $staff = User::factory()->staff('Administrator')->create(['email' => 'admin@example.com']);

        $this->post(route('login.attempt'), ['login' => $student->phone, 'password' => 'password'])->assertRedirect(route('learn.dashboard'));
        $this->post(route('logout'));
        $this->post(route('login.attempt'), ['login' => $teacher->phone, 'password' => 'password'])->assertRedirect(route('teach.dashboard'));
        $this->post(route('logout'));
        $this->post(route('login.attempt'), ['login' => 'ADMIN@example.com', 'password' => 'password'])->assertRedirect(route('admin.dashboard'));
    }

    public function test_login_is_throttled_after_five_failures(): void
    {
        $user = User::factory()->student()->create();

        foreach (range(1, 5) as $i) {
            $this->post(route('login.attempt'), ['login' => $user->phone, 'password' => 'wrong'])->assertSessionHasErrors('login');
        }

        $this->post(route('login.attempt'), ['login' => $user->phone, 'password' => 'password'])
            ->assertSessionHasErrors(['login' => 'Too many sign-in attempts. Try again in 60 seconds.']);
        $this->assertGuest();
    }

    public function test_suspended_accounts_cannot_sign_in_and_are_signed_out(): void
    {
        $user = User::factory()->student()->suspended()->create();

        $this->post(route('login.attempt'), ['login' => $user->phone, 'password' => 'password'])->assertSessionHasErrors('login');
        $this->assertGuest();

        $active = User::factory()->student()->create();
        $this->actingAs($active)->get(route('learn.dashboard'))->assertOk();
        $active->forceFill(['status' => 'suspended'])->save();
        $this->get(route('learn.dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_password_reset_by_sms_code(): void
    {
        $user = User::factory()->student()->create(['phone' => '0551234567']);

        $this->post(route('password.send'), ['phone' => '055 123 4567'])->assertRedirect(route('password.reset'));
        $code = $this->lastCodeSentTo('0551234567');
        $this->assertNotNull($code);

        $this->post(route('password.update'), ['code' => '123123', 'password' => 'newpass99', 'password_confirmation' => 'newpass99'])
            ->assertSessionHasErrors('code');
        $this->post(route('password.update'), ['code' => $code, 'password' => 'newpass99', 'password_confirmation' => 'newpass99'])
            ->assertRedirect(route('login'));

        $this->post(route('login.attempt'), ['login' => '0551234567', 'password' => 'newpass99'])->assertRedirect(route('learn.dashboard'));
    }

    public function test_reset_form_does_not_reveal_whether_a_number_is_registered(): void
    {
        $response = $this->post(route('password.send'), ['phone' => '0209999999']);

        $response->assertRedirect(route('password.reset'))->assertSessionHas('status');
        $this->assertNull($this->lastCodeSentTo('0209999999'));
    }

    private function emailedResetLink(string $email): string
    {
        $link = null;
        Mail::assertSent(PlainNotificationMail::class, function (PlainNotificationMail $mail) use ($email, &$link) {
            preg_match('~https?://\S+~', $mail->text, $m);
            $link = $m[0] ?? null;

            return $mail->hasTo($email);
        });

        return $link;
    }

    public function test_password_reset_by_email_link(): void
    {
        Mail::fake();
        $user = User::factory()->student()->create(['email' => 'esi@example.com', 'must_change_password' => true]);

        $this->post(route('password.send'), ['phone' => ' Esi@Example.com '])
            ->assertRedirect(route('password.request'))->assertSessionHas('status', 'If esi@example.com has an account, we have emailed a link to reset the password.');
        $link = $this->emailedResetLink('esi@example.com');
        $this->assertStringContainsString('/reset-password/', $link);

        // Asking again straight away is refused rather than sending a second email.
        $this->post(route('password.send'), ['phone' => 'esi@example.com'])->assertSessionHasErrors('phone');
        Mail::assertSentCount(1);

        $this->get($link)->assertOk()->assertSee('value="esi@example.com"', false);
        $token = Str::between($link, '/reset-password/', '?');

        $this->post(route('password.update.email'), ['token' => 'wrong', 'email' => 'esi@example.com', 'password' => 'newpass99', 'password_confirmation' => 'newpass99'])
            ->assertSessionHasErrors('email');
        $this->post(route('password.update.email'), ['token' => $token, 'email' => 'esi@example.com', 'password' => 'newpass99', 'password_confirmation' => 'newpass99'])
            ->assertRedirect(route('login'));

        $this->assertFalse($user->fresh()->must_change_password);
        $this->post(route('login.attempt'), ['login' => 'esi@example.com', 'password' => 'newpass99'])->assertRedirect(route('learn.dashboard'));
        $this->post(route('logout'));

        // The link works once only.
        $this->post(route('password.update.email'), ['token' => $token, 'email' => 'esi@example.com', 'password' => 'other999', 'password_confirmation' => 'other999'])
            ->assertSessionHasErrors('email');
    }

    public function test_email_reset_does_not_reveal_whether_an_email_is_registered(): void
    {
        Mail::fake();
        User::factory()->student()->create(['email' => 'gone@example.com', 'status' => UserStatus::Suspended]);

        foreach (['nobody@example.com', 'gone@example.com'] as $email) {
            $this->post(route('password.send'), ['phone' => $email])->assertRedirect(route('password.request'))->assertSessionHas('status');
        }
        $this->post(route('password.send'), ['phone' => 'not@an@email'])->assertSessionHasErrors('phone');

        Mail::assertNothingSent();
    }

    public function test_an_expired_email_link_is_refused(): void
    {
        Mail::fake();
        User::factory()->student()->create(['email' => 'kofi@example.com']);
        $this->post(route('password.send'), ['phone' => 'kofi@example.com']);
        $token = Str::between($this->emailedResetLink('kofi@example.com'), '/reset-password/', '?');

        $this->travel(61)->minutes();

        $this->post(route('password.update.email'), ['token' => $token, 'email' => 'kofi@example.com', 'password' => 'newpass99', 'password_confirmation' => 'newpass99'])
            ->assertSessionHasErrors('email');
    }

    public function test_staff_with_temporary_password_must_change_it_first(): void
    {
        $staff = User::factory()->staff('Administrator')->create(['must_change_password' => true]);

        $this->actingAs($staff)->get(route('admin.dashboard'))->assertRedirect(route('password.change'));

        $this->put(route('password.change.update'), [
            'current_password' => 'password',
            'password' => 'BrandNew2026',
            'password_confirmation' => 'BrandNew2026',
        ])->assertRedirect(route('admin.dashboard'));

        $this->get(route('admin.dashboard'))->assertOk();
    }
}
