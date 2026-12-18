<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('email_campaign_recipient_stats')->select('campaign_id')
            ->groupBy('campaign_id')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Reconcile duplicate email campaign statistics before applying the unique campaign constraint. No statistics have been deleted.');
        }

        Schema::table('email_campaign_recipient_stats', function (Blueprint $table) {
            $table->unique('campaign_id');
        });
    }

    public function down(): void
    {
        if (! Schema::hasIndex('email_campaign_recipient_stats', 'email_campaign_stats_campaign_id_index')) {
            Schema::table('email_campaign_recipient_stats', function (Blueprint $table) {
                $table->index('campaign_id', 'email_campaign_stats_campaign_id_index');
            });
        }
        Schema::table('email_campaign_recipient_stats', function (Blueprint $table) {
            $table->dropUnique(['campaign_id']);
        });
    }
};
