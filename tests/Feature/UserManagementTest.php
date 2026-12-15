<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\SystemRole;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        
        // Ensure user_roles table is not empty so new users don't auto-get superadmin role
        $existingRole = SystemRole::firstOrCreate(['slug' => 'existing'], ['name' => 'Existing']);
        User::factory()->create()->systemRoles()->attach($existingRole);
    }

    protected function createManagerWithPermission(string $permissionKey = 'users.manage'): User
    {
        // Ensure permission exists (avoid duplicate inserts on MySQL where seed ran)
        $permission = Permission::query()->firstOrCreate([
            'key' => $permissionKey
        ], [
            'description' => 'User management permission',
        ]);

        // Ensure system role exists (avoid duplicate slug on MySQL where seed ran)
        $role = SystemRole::query()->firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
        $role->permissions()->attach($permission);

        $user = User::factory()->create();
        $user->systemRoles()->attach($role);

        // Ensure cached permissions are populated for middleware checks
        app(AuthorizationService::class)->warmUserPermissions($user);

        return $user;
    }

    public function test_admin_can_create_user_through_management_endpoints(): void
    {
        $admin = $this->createManagerWithPermission();

        // Use postJson to bypass CSRF token requirement or manually provide it
        $response = $this->actingAs($admin)->post(
            route('settings.users.store'),
            [
                'name' => 'Managed User',
                'email' => 'managed@example.com',
                'password_mode' => 'set',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'timezone' => 'America/New_York',
                'language_code' => 'en',
                'status' => 'active',
                'roles' => [$admin->systemRoles->first()->id],
                'venue_scope' => 'all',
                'curator_scope' => 'all',
                'talent_scope' => 'all',
            ],
            ['X-CSRF-TOKEN' => csrf_token()]  // Provide CSRF token in header
        );

        $response->assertRedirect(route('settings.users.index'));

        $this->assertDatabaseHas('users', [
            'email' => 'managed@example.com',
            'status' => 'active',
        ]);

        $managedUser = User::where('email', 'managed@example.com')->first();
        $this->assertNotNull($managedUser);
        $this->assertTrue($managedUser->systemRoles()->where('auth_roles.id', $admin->systemRoles->first()->id)->exists());
    }

    public function test_unauthorized_users_cannot_access_user_management(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('settings.users.index'));

        $response->assertForbidden();
    }

    public function test_manager_can_select_and_persist_scanner_role_in_user_forms(): void
    {
        $admin = $this->createManagerWithPermission();
        $managedUser = User::factory()->create();
        $scannerRole = SystemRole::where('slug', 'scanner')->sole();
        $this->actingAs($admin);

        foreach ([
            route('settings.users.create'),
            route('settings.users.edit', $managedUser),
        ] as $url) {
            $response = $this->get($url)->assertOk();
            $document = new \DOMDocument();
            $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
            $checkboxes = (new \DOMXPath($document))->query(
                '//input[@type="checkbox" and @name="roles[]" and @value="' . $scannerRole->id . '"]'
            );
            $this->assertSame(1, $checkboxes->length);
        }

        $this->patch(route('settings.users.update', $managedUser), [
            'name' => $managedUser->name,
            'email' => $managedUser->email,
            'password_mode' => 'defer',
            'timezone' => 'UTC',
            'language_code' => 'en',
            'status' => 'active',
            'roles' => [$scannerRole->id],
            'venue_scope' => 'selected',
            'curator_scope' => 'selected',
            'talent_scope' => 'selected',
        ])->assertRedirect(route('settings.users.index'))->assertSessionHasNoErrors();

        $this->assertTrue($managedUser->fresh()->hasPermission('tickets.scan'));
        $this->assertFalse($managedUser->fresh()->isAdmin());
        $response = $this->get(route('settings.users.edit', $managedUser))->assertOk();
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $checked = (new \DOMXPath($document))->query(
            '//input[@name="roles[]" and @value="' . $scannerRole->id . '" and @checked]'
        );
        $this->assertSame(1, $checked->length);
    }
}
