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
        Schema::create('network_ips', function (Blueprint $table): void {
            $table->id();
            $table->binary('address', length: 16)->unique('network_ips_address_unique');
            $table->unsignedTinyInteger('health_status')->default(0);
            $table->dateTime('first_seen_at');
            $table->dateTime('last_seen_at');
            $table->dateTime('last_checked_at')->nullable();
            $table->timestamps();

            $table->index(['health_status', 'id']);
        });

        Schema::create('network_ip_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('network_ip_id')->constrained('network_ips')->restrictOnDelete();
            $table->string('resource_type', 32);
            $table->binary('resource_id', length: 128);
            $table->dateTime('assigned_at');
            $table->dateTime('released_at')->nullable();
            // NULL allows multiple historical assignments of the same pair.
            $table->unsignedTinyInteger('active')->nullable()->default(1);

            $table->unique(['network_ip_id', 'resource_type', 'resource_id', 'active'], 'network_ip_active_pair_unique');
            $table->index(['network_ip_id', 'id'], 'network_ip_assignment_history');
            $table->index(['resource_type', 'resource_id', 'active'], 'network_ip_resource_lookup');
            $table->index(['active', 'id'], 'network_ip_active_lookup');
        });
    }

    public function down(): void
    {
        // Preserve the address registry and its history once used in production.
        if ((Schema::hasTable('network_ips') && DB::table('network_ips')->exists())
            || (Schema::hasTable('network_ip_assignments') && DB::table('network_ip_assignments')->exists())) {
            throw new RuntimeException('Network IP history exists; retain the data and use a reviewed forward fix.');
        }

        Schema::dropIfExists('network_ip_assignments');
        Schema::dropIfExists('network_ips');
    }
};
