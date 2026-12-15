<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('mobile_auth_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('challenge', 43);
            $table->string('device_name', 100);
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamp('expires_at')->index();
        });
        Schema::create('mobile_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->string('credential_version', 64);
            $table->string('device_name', 100);
            $table->timestamp('expires_at')->index();
        });
        Schema::create('user_identities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 20);
            $table->string('issuer');
            $table->string('subject');
            $table->unique(['provider', 'issuer', 'subject']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_identities');
        Schema::dropIfExists('mobile_tokens');
        Schema::dropIfExists('mobile_auth_requests');
    }
};
