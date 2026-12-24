<?php

namespace Tests\Feature;

use App\Models\OrganizationSubscription;
use App\Models\Role;
use App\Services\OrganizationEntitlementService;
use App\Models\Event;
use App\Models\OrganizationEntitlement;
use App\Models\SystemRole;
use App\Models\User;
use App\Services\OrganizationLicenseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OrganizationLicensingTest extends TestCase
{
    use RefreshDatabase;

    public function test_subscription_provider_identity_has_portable_unique_index(): void
    {
        $indexes = collect(Schema::getIndexes('organization_subscriptions'));
        $index = $indexes->first(fn ($item) => $item['columns'] === ['provider', 'provider_subscription_id'] && $item['unique']);

        $this->assertNotNull($index);
        $this->assertLessThanOrEqual(64, strlen($index['name']));
    }

    private function sendStripeBillingEvent(string $id, string $type, array $object): \Illuminate\Testing\TestResponse
    {
        $secret = 'whsec_test_billing';
        config(['services.stripe.webhook_secret' => $secret]);
        $payload = json_encode([
            'id' => $id,
            'object' => 'event',
            'type' => $type,
            'data' => ['object' => $object],
        ], JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);

        return $this->call('POST', route('stripe.webhook'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
        ], $payload);
    }

    private function signedLicense(Role $role, array $overrides = []): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $public = openssl_pkey_get_details($key)['key'];
        config(['licensing.installation_id' => 'test-installation', 'licensing.public_key' => $public]);
        $data = array_merge([
            'version' => 1,
            'installation' => 'test-installation',
            'license_id' => (string) Str::uuid(),
            'role_id' => $role->id,
            'plan' => 'management',
            'issued_at' => now()->timestamp,
            'expires_at' => null,
        ], $overrides);
        $encode = fn ($bytes) => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        $payload = $encode(json_encode($data, JSON_THROW_ON_ERROR));
        openssl_sign($payload, $signature, $key, OPENSSL_ALGO_SHA256);
        return $payload.'.'.$encode($signature);
    }

    public function test_failed_stripe_billing_event_can_be_retried_without_partial_changes(): void
    {
        $role = Role::factory()->create();
        $secret = 'whsec_test_billing';
        config(['services.stripe.webhook_secret' => $secret]);
        $payload = json_encode([
            'id' => 'evt_billing_retry',
            'object' => 'event',
            'type' => 'customer.subscription.updated',
            'data' => ['object' => [
                'id' => 'sub_billing_retry',
                'object' => 'subscription',
                'customer' => 'cus_billing_retry',
                'status' => 'active',
                'current_period_end' => now()->addYear()->timestamp,
                'metadata' => ['role_id' => (string) $role->id],
            ]],
        ], JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
        $send = fn () => $this->call('POST', route('stripe.webhook'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
        ], $payload);

        $service = new OrganizationEntitlementService();
        $grants = 0;
        $mock = \Mockery::mock(OrganizationEntitlementService::class)->makePartial();
        $mock->shouldReceive('grant')->twice()->andReturnUsing(
            function (...$arguments) use ($service, &$grants) {
                if (++$grants === 2) {
                    throw new \RuntimeException('Simulated failure');
                }

                return $service->grant(...$arguments);
            }
        );
        $this->app->instance(OrganizationEntitlementService::class, $mock);

        $send()->assertStatus(500);
        $this->assertDatabaseMissing('billing_webhook_receipts', ['provider_event_id' => 'evt_billing_retry']);
        $this->assertDatabaseMissing('organization_subscriptions', ['provider_subscription_id' => 'sub_billing_retry']);
        $this->assertDatabaseMissing('organization_entitlements', ['role_id' => $role->id]);

        $this->app->forgetInstance(OrganizationEntitlementService::class);
        $send()->assertOk()->assertJson(['status' => 'success']);
        $this->assertDatabaseHas('billing_webhook_receipts', ['provider_event_id' => 'evt_billing_retry']);
        $this->assertDatabaseHas('organization_subscriptions', ['provider_subscription_id' => 'sub_billing_retry']);
        $this->assertSame(3, OrganizationEntitlement::where('role_id', $role->id)->count());

        $send()->assertOk()->assertJson(['status' => 'already_processed']);
        $this->assertSame(3, OrganizationEntitlement::where('role_id', $role->id)->count());
    }

    public function test_stripe_grace_period_is_preserved_across_failures_and_past_due_updates(): void
    {
        config(['app.hosted' => true]);
        $role = Role::factory()->create();
        $periodEnd = now()->subDay();
        $subscription = OrganizationSubscription::create([
            'role_id' => $role->id,
            'provider' => 'stripe',
            'provider_customer_id' => 'cus_grace',
            'provider_subscription_id' => 'sub_grace',
            'status' => 'active',
            'plan_key' => 'management',
            'billing_term' => 'year',
            'current_period_end' => $periodEnd,
        ]);
        $service = app(OrganizationEntitlementService::class);
        $service->grant($role, 'payment_collection', 'stripe', $periodEnd);
        $invoice = ['id' => 'in_grace', 'object' => 'invoice', 'subscription' => 'sub_grace', 'status' => 'open'];

        $this->sendStripeBillingEvent('evt_grace_first', 'invoice.payment_failed', $invoice)->assertOk();
        $graceEnd = $subscription->fresh()->grace_ends_at;
        $this->assertTrue($service->hasFeature($role, 'payment_collection'));
        $this->assertSame(now()->addDays(14)->timestamp, $graceEnd->timestamp);

        $this->travel(3)->days();
        $this->sendStripeBillingEvent('evt_grace_second', 'invoice.payment_failed', $invoice)->assertOk();
        $this->sendStripeBillingEvent('evt_grace_update', 'customer.subscription.updated', [
            'id' => 'sub_grace',
            'object' => 'subscription',
            'customer' => 'cus_grace',
            'status' => 'past_due',
            'current_period_end' => $periodEnd->timestamp,
            'metadata' => ['role_id' => (string) $role->id],
        ])->assertOk();
        $this->assertSame($graceEnd->timestamp, $subscription->fresh()->grace_ends_at->timestamp);
        $this->assertTrue($service->hasFeature($role, 'payment_collection'));

        $this->travel(12)->days();
        $this->sendStripeBillingEvent('evt_grace_late', 'invoice.payment_failed', $invoice)->assertOk();
        $this->assertSame($graceEnd->timestamp, $subscription->fresh()->grace_ends_at->timestamp);
        $this->assertFalse($service->hasFeature($role, 'payment_collection'));

        $newPeriodEnd = now()->addYear();
        $subscription->update(['current_period_end' => $newPeriodEnd]);
        $invoice['status'] = 'paid';
        $this->sendStripeBillingEvent('evt_grace_paid', 'invoice.paid', $invoice)->assertOk();
        $this->assertNull($subscription->fresh()->grace_ends_at);
        $this->assertTrue($service->hasFeature($role, 'payment_collection'));
        $this->assertSame($newPeriodEnd->timestamp, $role->entitlements()->where('feature_key', 'payment_collection')->firstOrFail()->expires_at->timestamp);
    }

    public function test_signed_license_grants_management_features_without_billing_and_is_idempotent(): void
    {
        config(['app.hosted' => true]);
        $role = Role::factory()->create();
        $token = $this->signedLicense($role);
        $licenses = app(OrganizationLicenseService::class);
        $licenses->import($token);
        $licenses->import($token);

        $service = app(OrganizationEntitlementService::class);
        foreach (['event_management', 'payment_collection', 'plugins'] as $feature) {
            $this->assertTrue($service->hasFeature($role, $feature));
        }
        $this->assertFalse($service->hasFeature($role, 'unknown'));
        $this->assertDatabaseCount('issued_organization_licenses', 1);
        $this->assertFalse($service->hasFeature(Role::factory()->create(), 'plugins'));
    }

    public function test_license_expires_and_subscription_remains_independent(): void
    {
        config(['app.hosted' => true]);
        $role = Role::factory()->create();
        $token = $this->signedLicense($role, ['expires_at' => now()->addDay()->timestamp]);
        app(OrganizationLicenseService::class)->import($token);
        $entitlements = app(OrganizationEntitlementService::class);
        $entitlements->grant($role, 'plugins', 'stripe', now()->addDays(3));
        OrganizationSubscription::create([
            'role_id' => $role->id, 'provider' => 'stripe', 'provider_subscription_id' => 'sub_license',
            'status' => 'expired', 'plan_key' => 'management', 'billing_term' => 'year',
        ]);
        $entitlements->revoke($role, 'plugins');
        $this->assertTrue($entitlements->hasFeature($role, 'plugins'));

        OrganizationSubscription::where('role_id', $role->id)->update(['status' => 'active']);
        $entitlements->grant($role, 'plugins', 'stripe', now()->addDays(3));
        $this->travel(2)->days();
        $this->assertTrue($entitlements->hasFeature($role, 'plugins'));
        OrganizationSubscription::where('role_id', $role->id)->update(['status' => 'expired']);
        $this->assertFalse($entitlements->hasFeature($role, 'plugins'));
    }

    public function test_invalid_expired_and_wrong_installation_licenses_are_rejected(): void
    {
        $role = Role::factory()->create();
        foreach ([
            ['installation' => 'other-installation'],
            ['expires_at' => now()->subSecond()->timestamp, 'issued_at' => now()->subDay()->timestamp],
            ['role_id' => 999999],
            ['plan' => 'other'],
        ] as $values) {
            try {
                app(OrganizationLicenseService::class)->import($this->signedLicense($role, $values));
                $this->fail('Invalid license accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('license', $exception->errors());
            }
        }
        $token = $this->signedLicense($role);
        [$payload, $signature] = explode('.', $token);
        try {
            app(OrganizationLicenseService::class)->import(($payload[0] === 'A' ? 'B' : 'A').substr($payload, 1).'.'.$signature);
            $this->fail('Tampered license accepted.');
        } catch (ValidationException $exception) {
            $this->assertDatabaseCount('issued_organization_licenses', 0);
        }
    }

    public function test_only_superadmins_can_access_and_import_licenses(): void
    {
        $role = Role::factory()->create();
        $token = $this->signedLicense($role);
        $user = User::factory()->create();
        $this->actingAs($user)->get(route('licenses.index'))->assertForbidden();
        $this->post(route('licenses.store'), ['license' => $token])->assertForbidden();
        $this->assertDatabaseCount('issued_organization_licenses', 0);

        $user->systemRoles()->sync([SystemRole::where('slug', 'superadmin')->sole()->id]);
        $user->unsetRelation('systemRoles');
        $this->get(route('home'))->assertOk()
            ->assertDontSee('href="'.route('licenses.index').'"', false);
        $this->get(route('settings.index'))->assertOk()
            ->assertSee('href="'.route('licenses.index').'"', false)
            ->assertSee('Organization licenses');
        $this->get(route('licenses.index'))->assertOk()
            ->assertSee((string) $role->id)
            ->assertSee('href="'.route('settings.index').'"', false)
            ->assertSee('id="desktop-sidebar"', false)
            ->assertSee('No licenses imported yet.');
        $this->post(route('licenses.store'), ['license' => $token])
            ->assertRedirect(route('licenses.index'))->assertSessionHas('status');
        $this->assertDatabaseHas('issued_organization_licenses', ['role_id' => $role->id]);
    }

    public function test_superadmin_can_remove_and_reimport_a_license_without_affecting_other_grants(): void
    {
        config(['app.hosted' => true]);
        $role = Role::factory()->create();
        $token = $this->signedLicense($role);
        $licenses = app(OrganizationLicenseService::class);
        $license = $licenses->import($token);
        $user = User::factory()->create();
        $user->systemRoles()->sync([SystemRole::where('slug', 'superadmin')->sole()->id]);
        $this->actingAs($user);

        $this->get(route('licenses.index'))->assertOk()
            ->assertSee(route('licenses.destroy', $license->license_id));
        $this->delete(route('licenses.destroy', $license->license_id))
            ->assertRedirect(route('licenses.index'))->assertSessionHas('status');
        $this->assertNotNull(\DB::table('issued_organization_licenses')->where('id', $license->id)->value('removed_at'));
        $this->assertFalse(app(OrganizationEntitlementService::class)->hasFeature($role, 'plugins'));
        $this->get(route('licenses.index'))->assertOk()->assertSee('Removed')
            ->assertDontSee(route('licenses.destroy', $license->license_id));
        $this->delete(route('licenses.destroy', $license->license_id))->assertNotFound();

        $licenses->import($token);
        $this->assertTrue(app(OrganizationEntitlementService::class)->hasFeature($role, 'plugins'));
        $this->assertDatabaseCount('issued_organization_licenses', 1);

        $otherLicense = $licenses->import($this->signedLicense($role));
        $this->delete(route('licenses.destroy', $license->license_id))->assertRedirect();
        $this->assertTrue(app(OrganizationEntitlementService::class)->hasFeature($role, 'plugins'));
        $this->assertDatabaseHas('issued_organization_licenses', ['id' => $otherLicense->id, 'removed_at' => null]);

        $entitlements = app(OrganizationEntitlementService::class);
        $entitlements->grant($role, 'plugins', 'stripe', now()->addYear());
        OrganizationSubscription::create([
            'role_id' => $role->id, 'provider' => 'stripe', 'provider_subscription_id' => 'sub_removed_license',
            'status' => 'active', 'plan_key' => 'management', 'billing_term' => 'year',
        ]);
        $this->delete(route('licenses.destroy', $otherLicense->license_id))->assertRedirect();
        $this->assertTrue($entitlements->hasFeature($role, 'plugins'));
    }

    public function test_license_removal_requires_a_superadmin_and_preserves_license_identity(): void
    {
        $role = Role::factory()->create();
        $token = $this->signedLicense($role);
        $license = app(OrganizationLicenseService::class)->import($token);
        $url = route('licenses.destroy', $license->license_id);
        $this->delete($url)->assertRedirect(route('login'));
        $user = User::factory()->create();
        $this->actingAs($user)->delete($url)->assertForbidden();
        $this->assertDatabaseHas('issued_organization_licenses', ['id' => $license->id, 'removed_at' => null]);

        $user->systemRoles()->sync([SystemRole::where('slug', 'superadmin')->sole()->id]);
        $user->unsetRelation('systemRoles');
        $this->delete(route('licenses.destroy', (string) Str::uuid()))->assertNotFound();
        $this->delete($url)->assertRedirect();

        $differentLicense = $this->signedLicense($role, ['license_id' => $license->license_id, 'issued_at' => now()->subMinute()->timestamp]);
        $this->post(route('licenses.store'), ['license' => $differentLicense])->assertSessionHasErrors('license');
        $this->assertNotNull(\DB::table('issued_organization_licenses')->where('id', $license->id)->value('removed_at'));
    }

    public function test_settings_managers_without_superadmin_do_not_see_licenses(): void
    {
        $user = User::factory()->create();
        $admin = SystemRole::where('slug', 'admin')->sole();
        $permission = \App\Models\Permission::where('key', 'settings.manage')->sole();
        $admin->permissions()->syncWithoutDetaching([$permission->id]);
        $user->systemRoles()->sync([$admin->id]);

        $this->actingAs($user)->get(route('settings.index'))->assertOk()
            ->assertDontSee('href="'.route('licenses.index').'"', false);
        $this->get(route('licenses.index'))->assertForbidden();
    }

    public function test_command_imports_a_signed_file(): void
    {
        $role = Role::factory()->create();
        $token = $this->signedLicense($role);
        $file = tmpfile();
        fwrite($file, $token);
        $path = stream_get_meta_data($file)['uri'];

        $this->artisan('license:import', ['file' => $path])->assertSuccessful();
        $this->assertDatabaseHas('issued_organization_licenses', ['role_id' => $role->id]);
        fclose($file);
    }

    public function test_paid_features_require_a_valid_subscription_entitlement(): void
    {
        config(['app.hosted' => true]);
        $role = Role::factory()->create([
            'plan_type' => 'pro',
            'plan_expires' => now()->addYear()->format('Y-m-d'),
        ]);
        $service = app(OrganizationEntitlementService::class);

        $this->assertFalse($service->hasFeature($role, OrganizationEntitlementService::PAYMENT_COLLECTION));

        OrganizationSubscription::create([
            'role_id' => $role->id,
            'provider' => 'stripe',
            'provider_subscription_id' => 'sub_test',
            'status' => 'active',
            'plan_key' => 'management',
            'billing_term' => 'year',
            'current_period_end' => now()->addYear(),
        ]);
        $service->grant($role, OrganizationEntitlementService::PAYMENT_COLLECTION, 'stripe', now()->addYear());

        $this->assertTrue($service->hasFeature($role, OrganizationEntitlementService::PAYMENT_COLLECTION));

        OrganizationSubscription::where('role_id', $role->id)->update([
            'status' => 'past_due',
            'grace_ends_at' => now()->addDay(),
        ]);

        $this->assertTrue($service->hasFeature($role, OrganizationEntitlementService::PAYMENT_COLLECTION));

        OrganizationSubscription::where('role_id', $role->id)->update([
            'grace_ends_at' => now()->subMinute(),
        ]);

        $this->assertFalse($service->hasFeature($role, OrganizationEntitlementService::PAYMENT_COLLECTION));
    }

    public function test_existing_hosted_organizations_convert_to_free(): void
    {
        config(['app.hosted' => true]);
        $role = Role::factory()->create([
            'plan_type' => 'pro',
            'plan_expires' => now()->addYear()->format('Y-m-d'),
        ]);

        OrganizationSubscription::create([
            'role_id' => $role->id,
            'provider' => 'invoiceninja',
            'provider_subscription_id' => 'invoice_test',
            'status' => 'active',
            'plan_key' => 'management',
            'billing_term' => 'year',
        ]);

        $count = app(OrganizationEntitlementService::class)
            ->convertExistingHostedOrganizationsToFree();

        $this->assertGreaterThanOrEqual(1, $count);
        $this->assertSame('free', $role->fresh()->plan_type);
        $this->assertNull($role->fresh()->plan_expires);
        $this->assertSame('expired', OrganizationSubscription::where('role_id', $role->id)->first()->status);
    }

    public function test_paid_checkout_is_gated_only_when_enforcement_is_enabled(): void
    {
        config([
            'app.hosted' => true,
            'licensing.enforce_event_payment' => true,
        ]);
        $owner = \App\Models\User::factory()->create();
        $role = Role::factory()->create([
            'user_id' => $owner->id,
            'plan_type' => 'free',
            'plan_expires' => null,
        ]);
        $event = Event::factory()->create([
            'user_id' => $owner->id,
            'creator_role_id' => $role->id,
            'payment_method' => 'stripe',
        ]);

        $this->assertFalse(app(OrganizationEntitlementService::class)->canCollectPayments($event));

        app(OrganizationEntitlementService::class)->grant(
            $role,
            OrganizationEntitlementService::PAYMENT_COLLECTION,
            'stripe',
            now()->addYear()
        );
        OrganizationSubscription::create([
            'role_id' => $role->id,
            'provider' => 'stripe',
            'provider_subscription_id' => 'sub_paywall_test',
            'status' => 'active',
            'plan_key' => 'management',
            'billing_term' => 'year',
            'current_period_end' => now()->addYear(),
        ]);

        $this->assertTrue(app(OrganizationEntitlementService::class)->canCollectPayments($event));
    }

    public function test_self_hosted_installation_keeps_all_features_free(): void
    {
        config(['app.hosted' => false]);
        $role = Role::factory()->create();

        $this->assertTrue(app(OrganizationEntitlementService::class)
            ->hasFeature($role, OrganizationEntitlementService::PAYMENT_COLLECTION));
    }

    public function test_plugin_inventory_is_safe_until_plugin_entitlement_enforcement_is_enabled(): void
    {
        config([
            'app.hosted' => true,
            'plugin-entitlements.enforce' => false,
        ]);
        $role = Role::factory()->create();
        $service = app(OrganizationEntitlementService::class);
        $inventory = $service->pluginInventory();

        $this->assertArrayHasKey('google_calendar', $inventory);
        $this->assertArrayHasKey('squarespace', $inventory);
        $this->assertTrue($inventory['squarespace']['deferred']);
        $this->assertTrue($service->canUsePlugin($role, 'google_calendar'));
        $this->assertTrue($service->canUsePlugin($role, 'stripe_connect'));

        config(['plugin-entitlements.enforce' => true]);
        $this->assertTrue($service->canUsePlugin($role, 'api_access'));
        $this->assertFalse($service->canUsePlugin($role, 'google_calendar'));
        $this->assertFalse($service->canUsePlugin($role, 'unknown_plugin'));

        $service->grant($role, OrganizationEntitlementService::PLUGINS, 'stripe', now()->addYear());
        OrganizationSubscription::create([
            'role_id' => $role->id,
            'provider' => 'stripe',
            'provider_subscription_id' => 'sub_plugins',
            'status' => 'active',
            'plan_key' => 'management',
            'billing_term' => 'year',
        ]);
        $this->assertTrue($service->canUsePlugin($role, 'google_calendar'));
        $this->assertFalse($service->canUsePlugin($role, 'unknown_plugin'));
    }
}
