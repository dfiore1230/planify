<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Role;
use App\Models\User;
use App\Services\TalentMigrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TalentMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_talent_role_is_migrated_to_host_without_losing_event_associations()
    {
        $user = User::factory()->create();
        $talent = Role::factory()->create([
            'user_id' => $user->id,
            'type' => 'talent',
        ]);
        $event = Event::factory()->create();
        $event->roles()->attach($talent->id, ['is_accepted' => true]);

        $count = app(TalentMigrationService::class)->migrate();

        $this->assertSame(1, $count);
        $this->assertSame('curator', $talent->fresh()->type);
        $this->assertTrue($event->fresh()->roles()->whereKey($talent->id)->exists());
        $this->assertDatabaseHas('role_type_migrations', [
            'role_id' => $talent->id,
            'old_type' => 'talent',
            'new_type' => 'curator',
            'migration_name' => 'migrate_talent_roles_to_hosts',
        ]);
    }

    public function test_migration_rolls_back_only_migrated_role_ids()
    {
        $talent = Role::factory()->create(['type' => 'talent']);
        $existingCurator = Role::factory()->create(['type' => 'curator']);

        app(TalentMigrationService::class)->migrate();
        $this->assertSame('curator', $talent->fresh()->type);
        $this->assertSame('curator', $existingCurator->fresh()->type);

        $count = app(TalentMigrationService::class)->rollback();

        $this->assertSame(1, $count);
        $this->assertSame('talent', $talent->fresh()->type);
        $this->assertSame('curator', $existingCurator->fresh()->type);
        $this->assertSame(0, DB::table('role_type_migrations')->count());
    }
}
