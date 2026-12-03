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
        Schema::create('arianet_cloud_floating_operations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('actor_user_id')->index();
            $table->unsignedBigInteger('floating_id')->nullable()->index();
            $table->string('active_key', 64)->nullable()->unique();
            $table->string('operation', 12);
            $table->string('token_hash', 64)->unique();
            $table->json('snapshot');
            $table->string('status', 24);
            $table->string('failure_code', 64)->nullable();
            $table->unsignedBigInteger('action_id')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('arianet_cloud_floating_operations')->exists()) {
            throw new RuntimeException('Refusing to drop recorded Floating IP operations.');
        }
        Schema::dropIfExists('arianet_cloud_floating_operations');
    }
};
