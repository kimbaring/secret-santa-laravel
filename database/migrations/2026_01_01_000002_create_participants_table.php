<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('participants', function (Blueprint $table) {
            $driver = Schema::getConnection()->getDriverName();

            $table->id('part_id');
            $table->unsignedBigInteger('event_id');
            $nickname = $table->string('nickname', 255);
            if ($driver === 'sqlite') {
                $nickname->collation('NOCASE');
            } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
                $nickname->collation('utf8mb4_unicode_ci');
            }
            $table->string('password', 255)->nullable()->default(null);
            $table->unsignedBigInteger('giftee')->nullable();
            $table->text('wishlist')->nullable();

            $table->unique(['event_id', 'nickname'], 'unique_event_nickname');
            $table->foreign('event_id')->references('event_id')->on('events')->cascadeOnDelete();
            $table->foreign('giftee')->references('part_id')->on('participants')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('participants');
    }
};
