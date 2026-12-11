<?php

use App\Services\TalentMigrationService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('role_type_migrations')) {
            Schema::create('role_type_migrations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
                $table->string('old_type', 32);
                $table->string('new_type', 32);
                $table->string('migration_name', 100);
                $table->timestamps();
                $table->unique(['role_id', 'old_type', 'new_type', 'migration_name'], 'role_type_migration_unique');
            });
        }

        app(TalentMigrationService::class)->migrate();

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE `roles` MODIFY `type` ENUM('venue','curator','talent','schedule','vendor') NOT NULL");
            DB::statement("ALTER TABLE `roles` MODIFY `type` ENUM('venue','curator','schedule','vendor') NOT NULL");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE `roles` MODIFY `type` ENUM('venue','curator','talent','schedule','vendor') NOT NULL");
        }

        app(TalentMigrationService::class)->rollback();

        if (Schema::hasTable('role_type_migrations')) {
            Schema::drop('role_type_migrations');
        }
    }
};
