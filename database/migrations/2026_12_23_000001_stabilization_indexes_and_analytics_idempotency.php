<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('analytics_events', function (Blueprint $table) {
            if (! Schema::hasColumn('analytics_events', 'idempotency_key')) {
                $table->string('idempotency_key', 64)->nullable()->unique()->after('meta');
            }
            $table->index(['created_at', 'user_id'], 'analytics_events_created_user_idx');
        });

        Schema::table('matches', function (Blueprint $table) {
            if (! Schema::hasColumn('matches', 'connected_at')) {
                $table->timestamp('connected_at')->nullable()->after('user_two_seen_at');
            }
            $table->index(['status', 'user_two_id', 'user_one_seen_at', 'id'], 'matches_queue_seen_idx');
        });

        Schema::table('match_messages', function (Blueprint $table) {
            $table->index('created_at', 'match_messages_created_at_idx');
        });

        Schema::table('page_views', function (Blueprint $table) {
            $table->index(['visit_id', 'path', 'id'], 'page_views_visit_path_id_idx');
        });

        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'terms_accepted_at')) {
                $table->timestamp('terms_accepted_at')->nullable()->after('email_verified_at');
            }
            if (! Schema::hasColumn('users', 'age_confirmed_at')) {
                $table->timestamp('age_confirmed_at')->nullable()->after('terms_accepted_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $drop = array_filter(['terms_accepted_at', 'age_confirmed_at'], fn ($col) => Schema::hasColumn('users', $col));
            if ($drop !== []) {
                $table->dropColumn($drop);
            }
        });

        Schema::table('page_views', function (Blueprint $table) {
            $table->dropIndex('page_views_visit_path_id_idx');
        });

        Schema::table('match_messages', function (Blueprint $table) {
            $table->dropIndex('match_messages_created_at_idx');
        });

        Schema::table('matches', function (Blueprint $table) {
            $table->dropIndex('matches_queue_seen_idx');
            if (Schema::hasColumn('matches', 'connected_at')) {
                $table->dropColumn('connected_at');
            }
        });

        Schema::table('analytics_events', function (Blueprint $table) {
            $table->dropIndex('analytics_events_created_user_idx');
            if (Schema::hasColumn('analytics_events', 'idempotency_key')) {
                $table->dropUnique(['idempotency_key']);
                $table->dropColumn('idempotency_key');
            }
        });
    }
};
