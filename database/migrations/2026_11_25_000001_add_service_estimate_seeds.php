<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('queue_settings', function (Blueprint $table) {
            $table->decimal('dine_in_seed_minutes', 6, 2)->nullable();
            $table->decimal('takeaway_seed_minutes', 6, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('queue_settings', function (Blueprint $table) {
            $table->dropColumn(['dine_in_seed_minutes', 'takeaway_seed_minutes']);
        });
    }
};
