<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('instagram_connections', function (Blueprint $table): void {
            $table->id();
            $table->string('instagram_user_id');
            $table->string('username')->nullable();
            $table->text('access_token');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('paused_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('rate_limited_until')->nullable();
            $table->timestamps();
        });

        Schema::create('instagram_accounts', function (Blueprint $table): void {
            $table->id();
            $table->string('username')->unique();
            $table->string('instagram_user_id')->nullable();
            $table->string('title')->nullable();
            $table->string('url');
            $table->boolean('enabled')->default(true)->index();
            $table->timestamp('initialized_at')->nullable();
            $table->timestamp('last_media_at')->nullable();
            $table->unsignedTinyInteger('consecutive_failures')->default(0);
            foreach (['last_checked_at', 'last_backfilled_at', 'last_queued_at', 'next_check_at', 'check_pending_at', 'last_success_at', 'last_error_at', 'paused_at', 'disabled_at'] as $column) {
                $table->timestamp($column)->nullable();
            }
            $table->uuid('check_claim_token')->nullable();
            $table->text('last_error')->nullable();
            $table->string('last_error_type')->nullable();
            $table->text('disabled_reason')->nullable();
            $table->timestamps();
            $table->index(['enabled', 'next_check_at']);
        });

        Schema::create('instagram_posts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('instagram_account_id')->constrained()->cascadeOnDelete();
            $table->string('media_id');
            $table->text('caption')->nullable();
            $table->string('media_type')->nullable();
            $table->string('url', 2048);
            $table->timestamp('posted_at');
            $table->boolean('is_backfilled')->default(false);
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();
            $table->unique(['instagram_account_id', 'media_id']);
            $table->index('posted_at');
        });

        Schema::create('instagram_post_keyword_hits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('instagram_post_id')->constrained()->cascadeOnDelete();
            $table->foreignId('keyword_id')->constrained()->cascadeOnDelete();
            $table->text('matched_text');
            $table->text('context')->nullable();
            $table->timestamps();
            $table->unique(['instagram_post_id', 'keyword_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('instagram_post_keyword_hits');
        Schema::dropIfExists('instagram_posts');
        Schema::dropIfExists('instagram_accounts');
        Schema::dropIfExists('instagram_connections');
    }
};
