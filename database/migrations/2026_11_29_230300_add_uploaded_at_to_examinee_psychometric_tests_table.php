<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('examinee_psychometric_tests', function (Blueprint $table) {
            $table->timestamp('uploaded_at')
                ->nullable()
                ->after('file_size');
        });
    }

    public function down(): void
    {
        Schema::table('examinee_psychometric_tests', function (Blueprint $table) {
            $table->dropColumn('uploaded_at');
        });
    }
};