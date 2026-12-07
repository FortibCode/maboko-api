<?php

use App\Console\Commands\AlerterCoursesNonTerminees;
use App\Console\Commands\RafraichirMusee;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule; // Si l'import existe

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Courses jamais marquées terminées : alerte à l'administration (nom et
// matricule du chauffeur), 30 minutes après la durée estimée du trajet, ou
// COURSES_ALERTE_TEST_MINUTES après l'acceptation en mode test. Vérifiée
// chaque minute pour que l'alerte parte à l'heure.
Schedule::command(AlerterCoursesNonTerminees::class)
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

// Rafraîchissement du musée
Schedule::command(RafraichirMusee::class)
    ->dailyAt('03:30')
    ->withoutOverlapping()
    ->onOneServer();

/*
| Sauvegarde quotidienne de la base et des fichiers privés (§7.1).
| Quatorze jours de rétention : au-delà, le disque se remplit.
*/
Schedule::command('maboko:sauvegarder')
    ->dailyAt('04:00') // Ajuste l'heure si besoin
    ->withoutOverlapping()
    ->onOneServer();
