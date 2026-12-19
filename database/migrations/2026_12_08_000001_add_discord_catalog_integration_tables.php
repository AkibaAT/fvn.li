<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discord_server_custom_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('discord_server_id')->constrained()->cascadeOnDelete();
            $table->string('slug');
            $table->string('name');
            $table->string('url', 1000);
            $table->string('normalized_url', 1000);
            $table->text('description')->nullable();
            $table->string('author_name')->nullable();
            $table->string('thumbnail_url', 1000)->nullable();
            $table->string('status', 100)->default('In development');
            $table->boolean('has_android_support')->default(false);
            $table->string('content_type', 50)->default('visual_novel');
            $table->string('channel_id')->nullable();
            $table->string('discord_message_id')->nullable();
            $table->string('discord_payload_hash', 64)->nullable();
            $table->jsonb('abbreviations')->default('[]');
            $table->jsonb('discord_tags')->default('[]');
            $table->timestampTz('last_announced_at')->nullable();
            $table->timestampsTz();

            $table->unique(['discord_server_id', 'slug'], 'discord_server_custom_entries_server_slug_unique');
            $table->index(['discord_server_id', 'normalized_url'], 'discord_server_custom_entries_server_url_idx');
            $table->index(['discord_server_id', 'channel_id'], 'discord_server_custom_entries_server_channel_idx');
        });

        DB::statement("ALTER TABLE discord_server_custom_entries ADD CONSTRAINT discord_server_custom_entries_content_type_check CHECK (content_type IN ('visual_novel', 'adjacent', 'other'))");

        Schema::create('discord_server_game_votes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('discord_server_id')->constrained()->cascadeOnDelete();
            $table->foreignId('game_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('custom_entry_id')
                ->nullable()
                ->constrained('discord_server_custom_entries')
                ->cascadeOnDelete();
            $table->string('discord_user_id', 64);
            $table->smallInteger('vote');
            $table->timestampsTz();

            $table->index(['discord_server_id', 'discord_user_id'], 'discord_server_game_votes_server_user_idx');
            $table->index(['discord_server_id', 'game_id'], 'discord_server_game_votes_server_game_idx');
            $table->index(['discord_server_id', 'custom_entry_id'], 'discord_server_game_votes_server_custom_idx');
        });

        DB::statement('ALTER TABLE discord_server_game_votes ADD CONSTRAINT discord_server_game_votes_vote_check CHECK (vote IN (-1, 1))');
        DB::statement('ALTER TABLE discord_server_game_votes ADD CONSTRAINT discord_server_game_votes_target_check CHECK ((game_id IS NOT NULL AND custom_entry_id IS NULL) OR (game_id IS NULL AND custom_entry_id IS NOT NULL))');
        DB::statement('CREATE UNIQUE INDEX discord_server_game_votes_game_unique ON discord_server_game_votes (discord_server_id, game_id, discord_user_id) WHERE game_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX discord_server_game_votes_custom_unique ON discord_server_game_votes (discord_server_id, custom_entry_id, discord_user_id) WHERE custom_entry_id IS NOT NULL');

        Schema::create('discord_server_denied_urls', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('discord_server_id')->constrained()->cascadeOnDelete();
            $table->string('normalized_url', 1000);
            $table->string('original_url', 1000);
            $table->string('external_id')->nullable();
            $table->string('name')->nullable();
            $table->text('reason');
            $table->string('denied_by_discord_id', 64)->nullable();
            $table->string('requester_discord_id', 64)->nullable();
            $table->timestampTz('denied_at')->nullable();
            $table->timestampsTz();

            $table->unique(['discord_server_id', 'normalized_url'], 'discord_server_denied_urls_server_url_unique');
        });

        Schema::table('discord_server_configs', function (Blueprint $table): void {
            $table->string('subscription_mode', 32)->default('subscribed');
            $table->string('approval_channel_id')->nullable();
            $table->boolean('is_update_approval_required')->default(false);
            $table->boolean('is_stats_wait_required')->default(true);
            $table->boolean('is_no_text_update_auto_dismissed')->default(false);
            $table->unsignedInteger('update_cooldown_days')->default(0);
            $table->boolean('is_update_crosspost_enabled')->default(false);
            $table->boolean('has_catalog_buttons')->default(false);
            $table->string('edit_request_channel_id')->nullable();
            $table->string('add_request_channel_id')->nullable();
            $table->string('moderator_role_id')->nullable();
        });

        DB::statement("ALTER TABLE discord_server_configs ADD CONSTRAINT discord_server_configs_subscription_mode_check CHECK (subscription_mode IN ('subscribed', 'all'))");

        Schema::table('discord_server_games', function (Blueprint $table): void {
            $table->boolean('is_fvn_li_link_disabled')->default(false);
            $table->timestampTz('last_announced_at')->nullable();
        });

        Schema::table('discord_notification_history', function (Blueprint $table): void {
            $table->foreignId('custom_entry_id')
                ->nullable()
                ->constrained('discord_server_custom_entries')
                ->nullOnDelete();
            $table->boolean('is_crosspost')->default(false);
            $table->string('approval_channel_id')->nullable();
            $table->string('approval_message_id')->nullable();
            $table->string('reviewed_by_discord_id', 64)->nullable();
            $table->timestampTz('reviewed_at')->nullable();
        });

        DB::statement('ALTER TABLE discord_notification_history DROP CONSTRAINT IF EXISTS discord_notification_history_delivery_status_check');
        DB::statement("ALTER TABLE discord_notification_history ADD CONSTRAINT discord_notification_history_delivery_status_check CHECK (delivery_status IN ('pending', 'processing', 'awaiting_approval', 'sent', 'failed', 'dismissed'))");
        DB::statement('ALTER TABLE discord_notification_history DROP CONSTRAINT IF EXISTS discord_notification_history_delivery_mode_check');
        DB::statement("ALTER TABLE discord_notification_history ADD CONSTRAINT discord_notification_history_delivery_mode_check CHECK (delivery_mode IN ('send', 'edit', 'delete'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE discord_notification_history DROP CONSTRAINT IF EXISTS discord_notification_history_delivery_mode_check');
        DB::statement('ALTER TABLE discord_notification_history DROP CONSTRAINT IF EXISTS discord_notification_history_delivery_status_check');
        DB::table('discord_notification_history')
            ->whereIn('delivery_status', ['awaiting_approval', 'dismissed'])
            ->update(['delivery_status' => 'failed']);
        DB::statement("ALTER TABLE discord_notification_history ADD CONSTRAINT discord_notification_history_delivery_status_check CHECK (delivery_status IN ('pending', 'processing', 'sent', 'failed'))");

        Schema::table('discord_notification_history', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('custom_entry_id');
            $table->dropColumn([
                'is_crosspost',
                'approval_channel_id',
                'approval_message_id',
                'reviewed_by_discord_id',
                'reviewed_at',
            ]);
        });

        Schema::table('discord_server_games', function (Blueprint $table): void {
            $table->dropColumn(['is_fvn_li_link_disabled', 'last_announced_at']);
        });

        DB::statement('ALTER TABLE discord_server_configs DROP CONSTRAINT IF EXISTS discord_server_configs_subscription_mode_check');
        Schema::table('discord_server_configs', function (Blueprint $table): void {
            $table->dropColumn([
                'subscription_mode',
                'approval_channel_id',
                'is_update_approval_required',
                'is_stats_wait_required',
                'is_no_text_update_auto_dismissed',
                'update_cooldown_days',
                'is_update_crosspost_enabled',
                'has_catalog_buttons',
                'edit_request_channel_id',
                'add_request_channel_id',
                'moderator_role_id',
            ]);
        });

        Schema::dropIfExists('discord_server_denied_urls');
        Schema::dropIfExists('discord_server_game_votes');
        Schema::dropIfExists('discord_server_custom_entries');
    }
};
