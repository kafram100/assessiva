<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('course_topics')) {
            Schema::create('course_topics', function (Blueprint $table) {
                $table->id();
                $table->foreignId('course_id')->constrained('courses')->cascadeOnDelete();
                $table->string('name', 150);
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();

                $table->unique(['course_id', 'name']);
                $table->index(['course_id', 'sort_order']);
            });
        }

        if (Schema::hasTable('courses') && ! Schema::hasColumn('courses', 'outline_text')) {
            Schema::table('courses', function (Blueprint $table) {
                $table->longText('outline_text')->nullable()->after('description');
            });
        }

        if (Schema::hasTable('question_bank') && Schema::hasColumn('question_bank', 'topic_id')) {
            Schema::table('question_bank', function (Blueprint $table) {
                if (! Schema::hasIndex('question_bank', 'question_bank_topic_id_index')) {
                    $table->index('topic_id');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('courses') && Schema::hasColumn('courses', 'outline_text')) {
            Schema::table('courses', function (Blueprint $table) {
                $table->dropColumn('outline_text');
            });
        }

        Schema::dropIfExists('course_topics');
    }
};
