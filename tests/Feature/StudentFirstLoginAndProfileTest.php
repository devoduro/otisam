<?php

namespace Tests\Feature;

use App\Enums\TeacherVerificationStatus;
use App\Models\User;
use Database\Seeders\CurriculumSubjectsSeeder;
use Tests\TestCase;

class StudentFirstLoginAndProfileTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CurriculumSubjectsSeeder::class);
    }

    /** A student a teacher created from a class list: username + PIN, no phone, never signed in. */
    private function classListStudent(array $attributes = []): User
    {
        $teacher = User::factory()->teacher(TeacherVerificationStatus::Approved)->create();
        $student = User::factory()->student()->create(['name' => 'Ama Owusu', 'phone' => null, 'phone_verified_at' => null]);
        $student->forceFill($attributes + ['username' => 'ama.owusu', 'managed_by_id' => $teacher->id, 'last_login_at' => null])->save();

        return $student;
    }

    public function test_first_sign_in_asks_for_a_phone_number_not_a_new_password(): void
    {
        $student = $this->classListStudent();

        $this->post(route('login.attempt'), ['login' => 'ama.owusu', 'password' => 'password'])->assertRedirect(route('learn.phone'));
        $this->get(route('learn.phone'))->assertOk()->assertSee('Welcome, Ama')->assertSee('Skip for now');

        $this->post(route('learn.phone.store'), ['phone' => '024 123'])->assertSessionHasErrors('phone');
        $this->post(route('learn.phone.store'), ['phone' => '+233 24 123 4567'])->assertRedirect(route('learn.dashboard'));
        $this->assertSame('0241234567', $student->fresh()->phone);
        $this->get(route('learn.dashboard'))->assertOk();
        $this->get(route('learn.phone'))->assertRedirect(route('learn.dashboard'));
    }

    public function test_skipping_goes_straight_to_the_dashboard_and_is_not_asked_again(): void
    {
        $this->classListStudent();

        $this->post(route('login.attempt'), ['login' => 'ama.owusu', 'password' => 'password'])->assertRedirect(route('learn.phone'));
        $this->get(route('learn.dashboard'))->assertOk();
        $this->post(route('logout'));

        $this->post(route('login.attempt'), ['login' => 'ama.owusu', 'password' => 'password'])->assertRedirect(route('learn.dashboard'));
    }

    public function test_a_number_already_in_use_is_refused(): void
    {
        User::factory()->student()->create(['phone' => '0241234567']);
        $student = $this->classListStudent();

        $this->actingAs($student)->post(route('learn.phone.store'), ['phone' => '0241234567'])
            ->assertSessionHasErrors(['phone' => 'This number is already used by another account. Use a different number, or skip for now.']);
        $this->assertNull($student->fresh()->phone);
    }

    public function test_self_registered_students_are_not_asked(): void
    {
        $student = User::factory()->student()->create(['email' => 'kojo@example.com', 'last_login_at' => null]);

        $this->post(route('login.attempt'), ['login' => 'kojo@example.com', 'password' => 'password'])->assertRedirect(route('learn.dashboard'));
        $this->actingAs($student)->get(route('learn.phone'))->assertRedirect(route('learn.dashboard'));
        $this->post(route('learn.phone.store'), ['phone' => '0551234567'])->assertNotFound();
    }

    public function test_class_list_student_edits_their_profile(): void
    {
        $student = $this->classListStudent();

        $this->actingAs($student)->get(route('learn.profile.edit'))->assertOk()
            ->assertSee('You sign in with your username ama.owusu')->assertSee('Ama Owusu');
        $this->put(route('learn.profile.update'), [
            'phone' => '0551234567', 'email' => 'Ama@Example.com', 'school_name' => 'Accra Girls SHS',
            'region' => 'Greater Accra', 'guardian_name' => 'Akosua Owusu', 'guardian_phone' => '0209876543',
        ])->assertRedirect(route('learn.profile.edit'));

        $student->refresh();
        $this->assertSame(['0551234567', 'ama@example.com', 'Ama Owusu'], [$student->phone, $student->email, $student->name]);
        $this->assertSame(['Accra Girls SHS', 'Greater Accra', 'Akosua Owusu', '0209876543'],
            [$student->studentProfile->school_name, $student->studentProfile->region, $student->studentProfile->guardian_name, $student->studentProfile->guardian_phone]);

        // Clearing the phone is allowed; a bad guardian number is not.
        $this->put(route('learn.profile.update'), ['phone' => '', 'email' => 'ama@example.com'])->assertSessionHasNoErrors();
        $this->assertNull($student->fresh()->phone);
        $this->put(route('learn.profile.update'), ['guardian_phone' => '12345'])->assertSessionHasErrors('guardian_phone');
    }

    public function test_self_registered_student_keeps_their_verified_phone_and_email(): void
    {
        $student = User::factory()->student()->create(['phone' => '0241112222', 'email' => 'kojo@example.com']);

        $this->actingAs($student)->get(route('learn.profile.edit'))->assertOk()->assertSee('0241112222')->assertDontSee('name="phone"', false);
        $this->put(route('learn.profile.update'), ['phone' => '0559999999', 'email' => '', 'school_name' => 'Prempeh College'])->assertRedirect();

        $student->refresh();
        $this->assertSame(['0241112222', 'kojo@example.com', 'Prempeh College'], [$student->phone, $student->email, $student->studentProfile->school_name]);
    }
}
