<?php

namespace App\Services;

use App\Models\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class TalentMigrationService
{
    public function migrate(): int
    {
        if (! Schema::hasTable('role_type_migrations')) {
            return 0;
        }

        $count = 0;

        Role::where('type', 'talent')
            ->orderBy('id')
            ->chunkById(100, function ($roles) use (&$count) {
                foreach ($roles as $role) {
                    $alreadyRecorded = DB::table('role_type_migrations')
                        ->where('role_id', $role->id)
                        ->where('old_type', 'talent')
                        ->where('new_type', 'curator')
                        ->exists();

                    if (! $alreadyRecorded) {
                        DB::table('role_type_migrations')->insert([
                            'role_id' => $role->id,
                            'old_type' => 'talent',
                            'new_type' => 'curator',
                            'migration_name' => 'migrate_talent_roles_to_hosts',
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }

                    $role->type = 'curator';
                    $role->saveQuietly();
                    $count++;
                }
            });

        return $count;
    }

    public function rollback(): int
    {
        if (! Schema::hasTable('role_type_migrations')) {
            return 0;
        }

        $count = 0;
        DB::table('role_type_migrations')
            ->where('migration_name', 'migrate_talent_roles_to_hosts')
            ->where('old_type', 'talent')
            ->where('new_type', 'curator')
            ->orderBy('role_id')
            ->get()
            ->each(function ($record) use (&$count) {
                $role = Role::find($record->role_id);
                if (! $role) {
                    return;
                }

                $role->type = 'talent';
                $role->saveQuietly();
                $count++;
            });

        DB::table('role_type_migrations')
            ->where('migration_name', 'migrate_talent_roles_to_hosts')
            ->delete();

        return $count;
    }
}
