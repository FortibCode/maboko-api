<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Motif du refus d'une fiche artisan ou chauffeur, saisi par l'administrateur.
 *
 * Il n'était jusqu'ici conservé que dans le journal d'audit et dans la
 * notification : l'utilisateur ne le retrouvait plus ensuite, et l'admin ne
 * le voyait pas dans la liste.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['artisans', 'chauffeurs'] as $table) {
            if (! Schema::hasColumn($table, 'motif_refus')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->text('motif_refus')->nullable()->after('statut_validation');
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['artisans', 'chauffeurs'] as $table) {
            if (Schema::hasColumn($table, 'motif_refus')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->dropColumn('motif_refus');
                });
            }
        }
    }
};
