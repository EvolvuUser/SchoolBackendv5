<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('remark_comment_detail', function (Blueprint $table) {
            $table->id('comment_id');
            $table->integer('remark_id');
            $table->text('comment');
            $table->json('attachments');
            $table->string('created_by', 50);
            $table->timestamp('created_at');

            $table->index('remark_id');
            $table->foreign('remark_id')->references('remark_id')->on('remark')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('remark_comment_detail');
    }
};
