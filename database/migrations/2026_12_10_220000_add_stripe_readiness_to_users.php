<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('stripe_charges_enabled')->nullable()->after('stripe_completed_at');
            $table->boolean('stripe_payouts_enabled')->nullable()->after('stripe_charges_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['stripe_charges_enabled', 'stripe_payouts_enabled']);
        });
    }
};
