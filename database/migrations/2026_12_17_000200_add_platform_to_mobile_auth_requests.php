<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mobile_auth_requests', function (Blueprint $table) {
            $table->enum('platform', ['web', 'ios', 'android'])->default('web')->after('device_name');
        });
    }

    public function down(): void
    {
        Schema::table('mobile_auth_requests', function (Blueprint $table) {
            $table->dropColumn('platform');
        });
    }
};
