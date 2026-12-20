<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('presentations', function (Blueprint $table) {
            $table->string('sfx_participants_file_url', 500)->nullable()->default(null)->after('bkgsong_file_url');
            $table->string('sfx_giftees_file_url', 500)->nullable()->default(null)->after('sfx_participants_file_url');
        });
    }

    public function down(): void
    {
        Schema::table('presentations', function (Blueprint $table) {
            $table->dropColumn(['sfx_participants_file_url', 'sfx_giftees_file_url']);
        });
    }
};
