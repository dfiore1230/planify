<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmailDeploymentCheckTest extends TestCase
{
    use RefreshDatabase;

    public function test_deployment_check_blocks_sync_queue_and_reports_provider(): void
    {
        config([
            'queue.default' => 'sync',
            'mass_email.provider' => 'laravel_mail',
            'mass_email.default_from_email' => 'noreply@example.test',
            'mail.disable_delivery' => false,
        ]);

        $exitCode = $this->artisan('email:deployment-check')
            ->expectsOutputToContain('Campaign provider: laravel_mail')
            ->expectsOutputToContain('Queue connection: sync')
            ->assertExitCode(1)
            ->run();

        $this->assertSame(1, $exitCode);
    }

    public function test_deployment_check_passes_safe_provider_and_database_queue(): void
    {
        config([
            'queue.default' => 'database',
            'mass_email.provider' => 'laravel_mail',
            'mass_email.default_from_email' => 'noreply@example.test',
            'mail.disable_delivery' => false,
        ]);

        $this->artisan('email:deployment-check')
            ->expectsOutputToContain('no detected blockers')
            ->assertExitCode(0);
    }

    public function test_deployment_check_blocks_missing_sendgrid_webhook_key(): void
    {
        config([
            'queue.default' => 'database',
            'mass_email.provider' => 'sendgrid',
            'mass_email.api_key' => 'test-api-key',
            'mass_email.webhook_public_key' => null,
            'mass_email.default_from_email' => 'noreply@example.test',
        ]);

        $this->artisan('email:deployment-check')
            ->expectsOutputToContain('SendGrid signed webhook public key is not configured')
            ->assertExitCode(1);
    }
}
