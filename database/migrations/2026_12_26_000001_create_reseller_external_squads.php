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
        Schema::create('provisioning_reseller_external_squads', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('reseller_user_id')->unique()->constrained('users')->restrictOnDelete();
            $table->string('remote_name', 30)->unique();
            $table->uuid('remote_uuid')->nullable()->unique();
            $table->string('title', 80)->nullable();
            $table->string('support_url', 512)->nullable();
            $table->string('state', 24);
            $table->uuid('reservation')->nullable();
            $table->string('pending_title', 80)->nullable();
            $table->string('pending_support_url', 512)->nullable();
            $table->char('expected_headers_hash', 64)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('provisioning_reseller_external_squads')->exists()) {
            throw new RuntimeException('Cannot discard existing reseller external squad mappings.');
        }
        Schema::dropIfExists('provisioning_reseller_external_squads');
    }
};
