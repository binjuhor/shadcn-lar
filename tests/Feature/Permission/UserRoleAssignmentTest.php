<?php

namespace Tests\Feature\Permission;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\{Permission, Role};
use Tests\TestCase;

class UserRoleAssignmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['users.view', 'users.create', 'users.edit', 'users.delete'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        Role::findOrCreate('Super Admin', 'web');
        Role::findOrCreate('Editor', 'web');
    }

    #[Test]
    public function a_user_without_permissions_cannot_bulk_assign_roles(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('dashboard.users.bulk-assign-roles'), [
                'user_ids' => [$user->id],
                'roles' => ['Super Admin'],
            ])
            ->assertForbidden();

        $this->assertFalse($user->fresh()->hasRole('Super Admin'));
    }

    #[Test]
    public function a_user_with_users_edit_can_bulk_assign_regular_roles(): void
    {
        $editor = User::factory()->create();
        $editor->givePermissionTo('users.edit');
        $target = User::factory()->create();

        $this->actingAs($editor)
            ->post(route('dashboard.users.bulk-assign-roles'), [
                'user_ids' => [$target->id],
                'roles' => ['Editor'],
            ])
            ->assertRedirect();

        $this->assertTrue($target->fresh()->hasRole('Editor'));
    }

    #[Test]
    public function a_user_with_users_edit_cannot_bulk_assign_super_admin(): void
    {
        $editor = User::factory()->create();
        $editor->givePermissionTo('users.edit');

        $this->actingAs($editor)
            ->post(route('dashboard.users.bulk-assign-roles'), [
                'user_ids' => [$editor->id],
                'roles' => ['Super Admin'],
            ])
            ->assertForbidden();

        $this->assertFalse($editor->fresh()->hasRole('Super Admin'));
    }

    #[Test]
    public function a_user_with_users_edit_cannot_strip_roles_from_a_super_admin(): void
    {
        $editor = User::factory()->create();
        $editor->givePermissionTo('users.edit');
        $superAdmin = User::factory()->create();
        $superAdmin->assignRole('Super Admin');

        $this->actingAs($editor)
            ->post(route('dashboard.users.bulk-assign-roles'), [
                'user_ids' => [$superAdmin->id],
                'roles' => ['Editor'],
            ])
            ->assertForbidden();

        $this->assertTrue($superAdmin->fresh()->hasRole('Super Admin'));
    }

    #[Test]
    public function a_user_with_users_edit_cannot_take_over_a_super_admin_account(): void
    {
        $editor = User::factory()->create();
        $editor->givePermissionTo('users.edit');
        $superAdmin = User::factory()->create(['email' => 'root@example.com']);
        $superAdmin->assignRole('Super Admin');

        $this->actingAs($editor)
            ->put(route('dashboard.users.update', $superAdmin), [
                'name' => $superAdmin->name,
                'email' => 'attacker@example.com',
                'password' => 'new-password-123',
                'password_confirmation' => 'new-password-123',
            ])
            ->assertForbidden();

        $this->assertSame('root@example.com', $superAdmin->fresh()->email);
    }

    #[Test]
    public function a_user_with_users_edit_cannot_grant_super_admin_via_update(): void
    {
        $editor = User::factory()->create();
        $editor->givePermissionTo('users.edit');

        $this->actingAs($editor)
            ->put(route('dashboard.users.update', $editor), [
                'name' => $editor->name,
                'email' => $editor->email,
                'roles' => ['Super Admin'],
            ])
            ->assertForbidden();

        $this->assertFalse($editor->fresh()->hasRole('Super Admin'));
    }

    #[Test]
    public function a_user_with_users_create_cannot_create_a_super_admin(): void
    {
        $creator = User::factory()->create();
        $creator->givePermissionTo('users.create');

        $this->actingAs($creator)
            ->post(route('dashboard.users.store'), [
                'name' => 'Sock Puppet',
                'email' => 'puppet@example.com',
                'password' => 'password-123',
                'password_confirmation' => 'password-123',
                'roles' => ['Super Admin'],
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'puppet@example.com']);
    }

    #[Test]
    public function a_super_admin_can_grant_super_admin(): void
    {
        $superAdmin = User::factory()->create();
        $superAdmin->assignRole('Super Admin');
        $target = User::factory()->create();

        $this->actingAs($superAdmin)
            ->post(route('dashboard.users.bulk-assign-roles'), [
                'user_ids' => [$target->id],
                'roles' => ['Super Admin'],
            ])
            ->assertRedirect();

        $this->assertTrue($target->fresh()->hasRole('Super Admin'));
    }
}
