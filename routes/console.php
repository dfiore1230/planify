<?php

use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Artisan;
use App\Models\Setting;
use App\Services\BackupService;
use App\Services\OrganizationLicenseService;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

Artisan::command('license:import {file : Path to a signed license file}', function (OrganizationLicenseService $licenses) {
    $path = $this->argument('file');
    if (! is_file($path) || ! is_readable($path) || filesize($path) > 16384) {
        $this->error('License file is missing, unreadable, or too large.');
        return 1;
    }
    $content = file_get_contents($path);
    if ($content === false) {
        $this->error('Could not read the license file.');
        return 1;
    }
    try {
        $license = $licenses->import($content);
    } catch (ValidationException $exception) {
        $this->error(implode(' ', $exception->errors()['license'] ?? ['Invalid license.']));
        return 1;
    } catch (RuntimeException $exception) {
        $this->error($exception->getMessage());
        return 1;
    }
    $this->info("Imported license {$license->license_id} for organization {$license->role_id}.");
    return 0;
})->purpose('Import a signed organization license');

Artisan::command('email:deployment-check', function () {
    $issues = [];
    $warnings = [];

    try {
        DB::connection()->getPdo();
        $requiredTables = [
            'email_campaign_recipient_stats',
            'email_webhook_receipts',
            'email_campaign_recipients',
            'email_campaigns',
        ];
        foreach ($requiredTables as $table) {
            if (! Schema::hasTable($table)) {
                $issues[] = "Missing database table: {$table}";
            }
        }

        if (Schema::hasTable('email_campaign_recipient_stats')) {
            $duplicateStats = DB::table('email_campaign_recipient_stats')
                ->select('campaign_id')
                ->groupBy('campaign_id')
                ->havingRaw('COUNT(*) > 1')
                ->count();
            if ($duplicateStats > 0) {
                $issues[] = "{$duplicateStats} campaign(s) have duplicate recipient statistics rows.";
            }
        }

        if (Schema::hasTable('email_campaigns')) {
            $sending = DB::table('email_campaigns')->where('status', 'sending')->count();
            if ($sending > 0) {
                $issues[] = "{$sending} campaign(s) remain in sending status and need reconciliation.";
            }
        }
    } catch (\Throwable $exception) {
        $issues[] = 'Database is unavailable: '.$exception->getMessage();
    }

    $provider = (string) config('mass_email.provider', 'laravel_mail');
    $this->line("Campaign provider: {$provider}");
    if (! in_array($provider, ['laravel_mail', 'sendgrid', 'mailgun', 'mailchimp'], true)) {
        $issues[] = "Unknown campaign provider: {$provider}";
    }

    if ($provider === 'sendgrid' && ! config('mass_email.webhook_public_key')) {
        $issues[] = 'SendGrid signed webhook public key is not configured.';
    }
    if ($provider === 'mailgun' && ! config('mass_email.webhook_secret')) {
        $issues[] = 'Mailgun webhook signing secret is not configured.';
    }
    if ($provider === 'mailchimp' && ! config('mass_email.webhook_secret')) {
        $issues[] = 'Mailchimp Transactional webhook signing secret is not configured.';
    }
    if ($provider !== 'laravel_mail' && ! config('mass_email.api_key')) {
        $issues[] = "API key is not configured for {$provider}.";
    }
    if (! config('mass_email.default_from_email')) {
        $issues[] = 'Campaign default from address is not configured.';
    }
    if (! config('mass_email.sending_domain')) {
        $warnings[] = 'Campaign sending domain is not configured.';
    }

    $queue = (string) config('queue.default', '');
    $this->line("Queue connection: {$queue}");
    if (in_array($queue, ['', 'sync', 'null'], true)) {
        $issues[] = 'Campaign queue must use a persistent, worker-backed queue; sync/null is unsafe.';
    }

    if ((bool) config('mail.disable_delivery')) {
        $warnings[] = 'Transactional mail delivery is disabled.';
    }

    foreach ($warnings as $warning) {
        $this->warn('WARNING: '.$warning);
    }
    foreach ($issues as $issue) {
        $this->error('BLOCKED: '.$issue);
    }

    if ($issues === []) {
        $this->info('Email deployment configuration has no detected blockers.');
        return 0;
    }

    $this->line('Live delivery, DNS authentication, owned-inbox testing and provider sign-off still require authorization.');
    return 1;
})->purpose('Check local email deployment prerequisites without sending mail');

Schedule::call(function () {
    Artisan::call('app:release-tickets');
})->hourly()->appendOutputTo(storage_path('logs/scheduler.log'));

Schedule::call(function () {
    Artisan::call('app:remind-unpaid-tickets');
})->hourly()->appendOutputTo(storage_path('logs/scheduler.log'));

Schedule::call(function () {
    Artisan::call('app:translate');
})->hourly()->appendOutputTo(storage_path('logs/scheduler.log'));

try {
    $backupSettings = Setting::forGroup('backups');
    $schedule = $backupSettings['schedule'] ?? 'disabled';
    $retentionDays = isset($backupSettings['retention_days']) && $backupSettings['retention_days'] !== ''
        ? (int) $backupSettings['retention_days']
        : null;

    $backupCron = match ($schedule) {
        'daily' => '0 2 * * *',
        'weekly' => '0 2 * * 0',
        'monthly' => '0 2 1 * *',
        default => null,
    };

    if ($backupCron) {
        Schedule::call(function () use ($retentionDays) {
            app(BackupService::class)->createBackup($retentionDays);
        })->cron($backupCron)->timezone(config('app.timezone'))->appendOutputTo(storage_path('logs/scheduler.log'));
    }
} catch (\Throwable $e) {
    // Skip scheduling when settings/cache tables are unavailable during bootstrap.
}
