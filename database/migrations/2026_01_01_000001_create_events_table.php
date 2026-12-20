<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('events', function (Blueprint $table) {
            $table->id('event_id');
            $table->string('label', 255);
            $table->string('password', 255);
            $table->string('icon_file_url', 500)->default('');
            $table->string('bkg_file_url', 500)->default('');
            $table->boolean('locked')->default(0);
            $table->boolean('closed')->default(0);
            $table->text('description')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('events');
    }
};
