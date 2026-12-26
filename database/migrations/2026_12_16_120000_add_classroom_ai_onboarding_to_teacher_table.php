<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teacher', function (Blueprint $table) {
            $table->text('classroom_ai_pending_password')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('teacher', function (Blueprint $table) {
            $table->dropColumn('classroom_ai_pending_password');
        });
    }
};
