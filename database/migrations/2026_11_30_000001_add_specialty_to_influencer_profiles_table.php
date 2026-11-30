<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('influencer_profiles', function (Blueprint $table) {
            $table->string('specialty', 50)->nullable()->after('handle');
            $table->index('specialty', 'influencer_profiles_specialty_index');
        });
    }

    public function down(): void
    {
        Schema::table('influencer_profiles', function (Blueprint $table) {
            $table->dropIndex('influencer_profiles_specialty_index');
            $table->dropColumn('specialty');
        });
    }
};