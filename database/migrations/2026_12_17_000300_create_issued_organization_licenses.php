<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('issued_organization_licenses', function (Blueprint $table) {
            $table->id();
            $table->uuid('license_id')->unique();
            $table->foreignId('role_id')->constrained()->restrictOnDelete();
            $table->char('payload_hash', 64);
            $table->dateTime('issued_at');
            $table->dateTime('expires_at')->nullable();
            $table->timestamps();
            $table->index(['role_id', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('issued_organization_licenses');
    }
};
