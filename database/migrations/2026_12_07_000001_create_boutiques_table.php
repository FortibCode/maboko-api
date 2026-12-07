<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fiche d'un compte Boutique : un compte rattaché à un artisan, qui publie
 * dans le fil une fois validé par l'équipe Maboko.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('boutiques')) {
            return;
        }

        Schema::create('boutiques', function (Blueprint $table) {
            $table->id();
            $table->foreignId('utilisateur_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('nom');
            $table->string('categorie')->nullable();
            $table->text('description')->nullable();
            $table->string('ville')->nullable();
            $table->string('quartier')->nullable();
            $table->string('adresse')->nullable();
            $table->string('telephone', 30)->nullable();
            $table->string('whatsapp', 30)->nullable();
            $table->json('horaires')->nullable();
            $table->boolean('livraison')->default(false);
            $table->string('couverture_url')->nullable();
            $table->string('statut_validation')->default('en_attente')->index();
            $table->timestamp('valide_at')->nullable();
            $table->string('motif_refus', 500)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('boutiques');
    }
};
