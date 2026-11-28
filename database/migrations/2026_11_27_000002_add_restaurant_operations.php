<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('queue_settings', function (Blueprint $table) {
            $table->string('operation_mode', 12)->default('open');
            $table->unsignedBigInteger('operations_version')->default(0);
            $table->timestamp('paused_at')->nullable();
            $table->string('registration_opens_at', 5)->nullable();
            $table->string('restaurant_closes_at', 5)->nullable();
            $table->unsignedSmallInteger('registration_cutoff_minutes')->nullable();
            $table->unsignedSmallInteger('dine_in_max_eta_minutes')->nullable();
            $table->unsignedSmallInteger('takeaway_max_eta_minutes')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('queue_settings')->where('operation_mode', '!=', 'open')->exists()) {
            throw new RuntimeException('Resume or reopen restaurant operations before rolling back these settings.');
        }

        Schema::table('queue_settings', function (Blueprint $table) {
            $table->dropColumn(['operation_mode', 'operations_version', 'paused_at', 'registration_opens_at',
                'restaurant_closes_at', 'registration_cutoff_minutes', 'dine_in_max_eta_minutes', 'takeaway_max_eta_minutes']);
        });
    }
};
