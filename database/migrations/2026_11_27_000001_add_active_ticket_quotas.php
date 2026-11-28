<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('queue_settings', function (Blueprint $table) {
            $table->unsignedInteger('dine_in_active_ticket_quota')->nullable();
            $table->unsignedInteger('takeaway_active_ticket_quota')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('queue_settings', function (Blueprint $table) {
            $table->dropColumn(['dine_in_active_ticket_quota', 'takeaway_active_ticket_quota']);
        });
    }
};
