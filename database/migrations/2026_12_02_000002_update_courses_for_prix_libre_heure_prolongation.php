<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('courses', function (Blueprint $table) {
            if (! Schema::hasColumn('courses', 'heure_souhaitee')) {
                $table->timestamp('heure_souhaitee')->nullable()->after('type_vehicule');
            }

            if (! Schema::hasColumn('courses', 'course_parent_id')) {
                $table->foreignId('course_parent_id')
                    ->nullable()
                    ->after('id')
                    ->constrained('courses')
                    ->nullOnDelete();
            }

            if (! Schema::hasColumn('courses', 'chauffeur_cible_id')) {
                $table->foreignId('chauffeur_cible_id')
                    ->nullable()
                    ->after('chauffeur_id')
                    ->constrained('chauffeurs')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('courses', function (Blueprint $table) {
            if (Schema::hasColumn('courses', 'chauffeur_cible_id')) {
                $table->dropForeign(['chauffeur_cible_id']);
                $table->dropColumn('chauffeur_cible_id');
            }

            if (Schema::hasColumn('courses', 'course_parent_id')) {
                $table->dropForeign(['course_parent_id']);
                $table->dropColumn('course_parent_id');
            }

            if (Schema::hasColumn('courses', 'heure_souhaitee')) {
                $table->dropColumn('heure_souhaitee');
            }
        });
    }
};
