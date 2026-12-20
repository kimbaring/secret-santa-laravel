<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('presentations', function (Blueprint $table) {
            $table->id('present_id');
            $table->unsignedBigInteger('event_id');
            $table->tinyInteger('reveal_order')->default(0);
            $table->tinyInteger('reveal_mode')->default(0);
            $table->unsignedInteger('trans_duration_participants')->default(500);
            $table->unsignedInteger('trans_duration_giftees')->default(1500);
            $table->string('bkgsong_file_url', 500)->nullable()->default(null);

            $table->foreign('event_id')->references('event_id')->on('events')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('presentations');
    }
};
