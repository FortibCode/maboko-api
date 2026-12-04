<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Date à laquelle l'administration a été alertée qu'une course n'a pas été
 * marquée terminée : l'alerte ne part qu'une fois par course.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('courses', 'alerte_fin_envoyee_at')) {
            Schema::table('courses', function (Blueprint $table) {
                $table->timestamp('alerte_fin_envoyee_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('courses', 'alerte_fin_envoyee_at')) {
            Schema::table('courses', function (Blueprint $table) {
                $table->dropColumn('alerte_fin_envoyee_at');
            });
        }
    }
};
