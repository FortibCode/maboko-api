<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE messages DROP CONSTRAINT IF EXISTS messages_type_check');
        }

        Schema::table('messages', function (Blueprint $table) {
            $table->string('type', 30)->default('texte')->change();

            if (! Schema::hasColumn('messages', 'nom_fichier')) {
                $table->string('nom_fichier')->nullable()->after('media_url');
            }
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            if (Schema::hasColumn('messages', 'nom_fichier')) {
                $table->dropColumn('nom_fichier');
            }
        });
    }
};
