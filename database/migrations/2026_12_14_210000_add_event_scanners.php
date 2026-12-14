<?php

use App\Models\Permission;
use App\Models\SystemRole;
use App\Services\Authorization\AuthorizationService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_scanners', function (Blueprint $table) {
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->primary(['event_id', 'user_id']);
        });

        $permission = Permission::firstOrCreate(
            ['key' => 'tickets.scan'],
            ['description' => 'Scan tickets for assigned events']
        );
        $role = SystemRole::firstOrCreate(['slug' => 'scanner'], ['name' => 'Scanner']);
        $role->permissions()->syncWithoutDetaching([$permission->id]);
        app(AuthorizationService::class)->forgetRolePermissions($role->id);
        $role->users()->each(fn ($user) => app(AuthorizationService::class)->forgetUserPermissions($user));
    }

    public function down(): void
    {
        Schema::dropIfExists('event_scanners');
    }
};
