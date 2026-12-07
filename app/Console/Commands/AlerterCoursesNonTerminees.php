<?php

namespace App\Console\Commands;

use App\Models\Course;
use App\Models\User;
use App\Services\ServiceNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Alerte l'administration quand une course n'a pas été marquée terminée
 * alors qu'elle aurait dû l'être.
 *
 * Délai : la durée estimée du trajet, plus une marge de 30 minutes, à
 * compter de la prise en charge (ou de l'acceptation si le client n'a pas
 * encore été pris en charge). L'alerte donne le nom et le matricule MBK du
 * chauffeur, et ne part qu'une fois par course.
 *
 * Mode test (config courses.alerte_test_minutes, variable
 * COURSES_ALERTE_TEST_MINUTES) : l'alerte part ce nombre de minutes après
 * l'acceptation, sans tenir compte de la durée estimée.
 */
class AlerterCoursesNonTerminees extends Command
{
    /** Marge ajoutée à la durée estimée avant d'alerter, en minutes. */
    public const MARGE_MINUTES = 30;

    protected $signature = 'courses:alerter-non-terminees';

    protected $description = 'Alerte les administrateurs des courses qui n’ont pas été marquées terminées.';

    public function handle(ServiceNotification $notifications): int
    {
        $courses = Course::query()
            ->whereIn('statut', [Course::STATUT_ACCEPTEE, Course::STATUT_EN_ROUTE, Course::STATUT_PRISE_EN_CHARGE])
            ->whereNull('alerte_fin_envoyee_at')
            ->whereNotNull('acceptee_at')
            ->with(['client:id,nom,prenom', 'chauffeur.utilisateur:id,nom,prenom,matricule,telephone'])
            ->get()
            ->filter(fn (Course $course) => $this->limite($course)->isPast());

        if ($courses->isEmpty()) {
            $this->info('Aucune course en retard.');

            return self::SUCCESS;
        }

        $admins = User::whereIn('role', [User::ROLE_ADMIN, User::ROLE_SUPER_ADMIN])
            ->where('statut', User::STATUT_ACTIF)
            ->get();

        foreach ($courses as $course) {
            $chauffeur = $course->chauffeur?->utilisateur;
            $nomChauffeur = $chauffeur ? trim(($chauffeur->prenom ?? '').' '.$chauffeur->nom) : 'Chauffeur inconnu';
            $matricule = $chauffeur?->matricule ?? 'sans matricule';
            $client = trim(($course->client?->prenom ?? '').' '.($course->client?->nom ?? '')) ?: 'le client';

            foreach ($admins as $admin) {
                try {
                    $notifications->notifier(
                        $admin,
                        'Course non terminée',
                        "{$nomChauffeur} ({$matricule}) n’a pas signalé la fin de la course de {$client} : "
                            ."{$course->lieu_depart} → {$course->lieu_arrivee}.",
                        type: 'course_non_terminee',
                        donnees: ['course_id' => $course->id],
                        important: true,
                    );
                } catch (\Throwable $e) {
                    Log::error("Alerte de course non terminée impossible ({$course->id}) : ".$e->getMessage());
                }
            }

            $course->forceFill(['alerte_fin_envoyee_at' => now()])->save();
        }

        $this->info("✓ {$courses->count()} course(s) signalée(s) à l’administration.");

        return self::SUCCESS;
    }

    /** Moment à partir duquel la course est considérée en retard. */
    private function limite(Course $course): Carbon
    {
        $minutesTest = (int) config('courses.alerte_test_minutes', 0);

        if ($minutesTest > 0) {
            return $course->acceptee_at->copy()->addMinutes($minutesTest);
        }

        $debut = $course->prise_en_charge_at ?? $course->acceptee_at;

        return $debut->copy()->addMinutes((int) $course->duree_estimee_min + self::MARGE_MINUTES);
    }
}
