<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organization_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->enum('provider', ['stripe', 'invoiceninja']);
            $table->string('provider_customer_id')->nullable();
            $table->string('provider_subscription_id')->nullable();
            $table->enum('status', ['trialing', 'active', 'past_due', 'canceled', 'expired'])->default('active');
            $table->string('plan_key')->default('management');
            $table->enum('billing_term', ['year'])->default('year');
            $table->timestamp('current_period_end')->nullable();
            $table->timestamp('grace_ends_at')->nullable();
            $table->timestamp('canceled_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_subscription_id'], 'org_subscriptions_provider_subscription_unique');
            $table->index(['role_id', 'status']);
        });

        Schema::create('organization_entitlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->string('feature_key');
            $table->enum('source', ['stripe', 'invoiceninja', 'legacy', 'manual'])->default('manual');
            $table->enum('status', ['active', 'revoked'])->default('active');
            $table->timestamp('expires_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['role_id', 'feature_key']);
            $table->index(['feature_key', 'status', 'expires_at']);
        });

        Schema::create('billing_webhook_receipts', function (Blueprint $table) {
            $table->id();
            $table->enum('provider', ['stripe', 'invoiceninja']);
            $table->string('provider_event_id');
            $table->timestamp('processed_at');
            $table->timestamps();

            $table->unique(['provider', 'provider_event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_webhook_receipts');
        Schema::dropIfExists('organization_entitlements');
        Schema::dropIfExists('organization_subscriptions');
    }
};
