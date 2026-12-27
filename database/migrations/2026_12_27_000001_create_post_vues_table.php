<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Publications déjà vues dans le fil : elles descendent au classement, pour
 * qu'actualiser le fil fasse remonter des publications pas encore vues.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('post_vues')) {
            return;
        }

        Schema::create('post_vues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('post_id')->constrained('posts')->cascadeOnDelete();
            $table->timestamp('vu_at');

            $table->unique(['user_id', 'post_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('post_vues');
    }
};
