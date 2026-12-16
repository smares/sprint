<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * On the users page everything that could take over an account needs the administrator's password confirmed: making
 * administrators, a new password, resetting the second factors, deactivating.
 */
final class UserAdminConfirmationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $person;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create(['password' => 'geheim123']);
        $this->person = User::factory()->create(['email' => 'anna@example.com']);
        $this->actingAs($this->admin);
    }

    public function test_the_actions_are_refused_until_the_password_is_confirmed(): void
    {
        $page = Livewire::test('pages::admin.users')->assertSee('Gesperrt – Passwort bestätigen');
        $password = $this->person->password;

        $page->set("admins.{$this->person->id}", true)->assertStatus(423);
        Livewire::test('pages::admin.users')->call('resetPassword', $this->person->id)->assertStatus(423);
        Livewire::test('pages::admin.users')->call('resetSecondFactors', $this->person->id)->assertStatus(423);
        Livewire::test('pages::admin.users')->call('deactivate', $this->person->id)->assertStatus(423);
        Livewire::test('pages::admin.users')->set('name', 'Ben')->set('email', 'ben@example.com')->set('makeAdmin', true)->call('create')->assertStatus(423);

        $this->person->refresh();
        $this->assertFalse($this->person->is_admin);
        $this->assertSame($password, $this->person->password);
        $this->assertTrue($this->person->isActive());
        $this->assertNull(User::where('email', 'ben@example.com')->first());
    }

    public function test_a_person_without_administrator_rights_is_created_without_a_confirmation(): void
    {
        Livewire::test('pages::admin.users')->set('name', 'Ben')->set('email', 'ben@example.com')->call('create')->assertHasNoErrors();

        $this->assertFalse(User::where('email', 'ben@example.com')->sole()->is_admin);
    }

    public function test_confirming_the_password_unlocks_the_actions(): void
    {
        Livewire::test('pages::admin.users')
            ->set('password', 'falsch')->call('confirmPassword')->assertHasErrors('password')
            ->set('password', 'geheim123')->call('confirmPassword')->assertHasNoErrors()
            ->assertSee('Freigeschaltet bis')
            ->set("admins.{$this->person->id}", true);

        $this->assertTrue($this->person->fresh()->is_admin);
    }
}
