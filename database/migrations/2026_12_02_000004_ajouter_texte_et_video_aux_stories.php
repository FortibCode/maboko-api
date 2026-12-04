<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stories façon Instagram : en plus de la photo, une story peut être une
 * vidéo ou un simple texte posé sur un fond coloré.
 *
 * - media_url devient facultatif (une story texte n'a pas de média) ;
 * - couleur_fond garde la couleur choisie pour une story texte (#RRGGBB).
 *
 * La colonne « type » existe déjà (image par défaut) : elle prend désormais
 * les valeurs image, video ou texte.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stories', function (Blueprint $table) {
            $table->string('media_url')->nullable()->change();

            if (! Schema::hasColumn('stories', 'couleur_fond')) {
                $table->string('couleur_fond', 9)->nullable()->after('legende');
            }
        });
    }

    public function down(): void
    {
        Schema::table('stories', function (Blueprint $table) {
            if (Schema::hasColumn('stories', 'couleur_fond')) {
                $table->dropColumn('couleur_fond');
            }
        });
    }
};
