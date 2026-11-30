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
            $table->unsignedBigInteger('next_dine_in_number')->default(1);
            $table->unsignedBigInteger('next_takeaway_number')->default(1);
        });

        $dineInMax = (int) (DB::table('queue_tickets')->where('queue_type', 'dine_in')->max('number') ?? 0);
        $takeawayMax = (int) (DB::table('queue_tickets')->where('queue_type', 'takeaway')->max('number') ?? 0);
        DB::table('queue_settings')->where('id', 1)->update([
            'next_dine_in_number' => $dineInMax + 1,
            'next_takeaway_number' => $takeawayMax + 1,
        ]);

        Schema::table('queue_tickets', function (Blueprint $table) {
            $table->dropUnique(['number']);
            $table->unique(['queue_type', 'number']);
        });
    }

    public function down(): void
    {
        $hasDuplicateNumbers = DB::table('queue_tickets')
            ->select('number')
            ->groupBy('number')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($hasDuplicateNumbers) {
            throw new RuntimeException('Cannot roll back per-service ticket numbering while both queues share identical numbers.');
        }

        Schema::table('queue_tickets', function (Blueprint $table) {
            $table->dropUnique(['queue_type', 'number']);
            $table->unique('number');
        });

        Schema::table('queue_settings', function (Blueprint $table) {
            $table->dropColumn(['next_dine_in_number', 'next_takeaway_number']);
        });
    }
};
