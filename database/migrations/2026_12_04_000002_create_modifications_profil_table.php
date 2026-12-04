<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Modifications de profil des chauffeurs, à justifier auprès de l'équipe.
 *
 * Chaque modification (nom, photo, coordonnées, véhicule, permis) est
 * consignée avec ses valeurs avant / après. Un message automatique part
 * dans la conversation de support pour demander pourquoi ; la première
 * réponse du chauffeur est enregistrée comme justification.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('modifications_profil', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('conversation_id')->nullable()->constrained('conversations')->nullOnDelete();

            // [{ champ, libelle, avant, apres }]
            $table->json('changements');

            // en_attente : justification demandée ; justifiee : le chauffeur a
            // répondu ; traitee : l'administrateur a clos le dossier.
            $table->string('statut', 20)->default('en_attente');
            $table->text('justification')->nullable();
            $table->timestamp('justifiee_at')->nullable();

            $table->foreignId('traitee_par')->nullable()->constrained('users')->nullOnDelete();
            $table->text('note_admin')->nullable();
            $table->timestamp('traitee_at')->nullable();

            $table->timestamps();

            $table->index(['user_id', 'statut']);
            $table->index('statut');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('modifications_profil');
    }
};
