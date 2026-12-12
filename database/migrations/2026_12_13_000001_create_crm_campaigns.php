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
        Schema::create('crm_campaigns', function (Blueprint $table): void {
            $table->id();
            $table->char('request_key', 64)->unique();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('audience', 16);
            $table->text('message');
            $table->boolean('buy');
            $table->unsignedSmallInteger('recipients');
            $table->timestamp('stopped_at')->nullable();
            $table->timestamps();
            $table->index(['actor_id', 'id']);
        });
    }

    public function down(): void
    {
        if (DB::table('crm_campaigns')->exists()) {
            throw new RuntimeException('Preserve campaign delivery evidence. Use a forward fix.');
        }

        Schema::dropIfExists('crm_campaigns');
    }
};
