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
        Schema::create('official_channel_posts', function (Blueprint $table): void {
            $table->bigInteger('channel_id');
            $table->unsignedBigInteger('message_id');
            $table->string('title', 120)->nullable();
            $table->unsignedBigInteger('published_at');
            $table->unsignedBigInteger('version_at');
            $table->unsignedBigInteger('update_id')->nullable();
            $table->primary(['channel_id', 'message_id']);
            $table->index(['channel_id', 'published_at', 'message_id']);
        });
    }

    public function down(): void
    {
        if (DB::table('official_channel_posts')->exists()) {
            throw new RuntimeException('Preserve recorded channel posts; roll back application code instead.');
        }

        Schema::dropIfExists('official_channel_posts');
    }
};
