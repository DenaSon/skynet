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
        Schema::table('network_ips', function (Blueprint $table): void {
            $table->dateTime('manual_added_at')->nullable();
            $table->unsignedTinyInteger('manual_health_status')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('network_ips')->whereNotNull('manual_added_at')->exists()) {
            throw new RuntimeException('Manual network IP history exists; retain the data and use a reviewed forward fix.');
        }

        Schema::table('network_ips', function (Blueprint $table): void {
            $table->dropColumn(['manual_added_at', 'manual_health_status']);
        });
    }
};
