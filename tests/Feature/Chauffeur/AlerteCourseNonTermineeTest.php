<?php

namespace Tests\Feature\Chauffeur;

use App\Models\Chauffeur;
use App\Models\Course;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Une course jamais marquée terminée déclenche une alerte unique à
 * l'administration, avec le nom et le matricule du chauffeur.
 */
class AlerteCourseNonTermineeTest extends TestCase
{
    use RefreshDatabase;

    private function course(array $attributs): Course
    {
        $chauffeur = Chauffeur::factory()->create(['statut_validation' => Chauffeur::VALIDATION_VALIDE]);

        return Course::factory()->avecChauffeur($chauffeur)->statut(Course::STATUT_PRISE_EN_CHARGE)->create($attributs + [
            'utilisateur_id' => User::factory()->create()->id,
            'duree_estimee_min' => 20,
        ]);
    }

    public function test_une_course_en_retard_alerte_l_administration_une_seule_fois(): void
    {
        $admin = User::factory()->admin()->create();
        $course = $this->course(['acceptee_at' => now()->subHours(2), 'prise_en_charge_at' => now()->subMinutes(60)]);
        $matricule = $course->chauffeur->utilisateur->matricule;

        $this->artisan('courses:alerter-non-terminees')->assertSuccessful();

        $this->assertNotNull($course->fresh()->alerte_fin_envoyee_at);
        $this->assertDatabaseHas('notifications', ['artisan_id' => $admin->id, 'type' => 'course_non_terminee']);
        $this->assertStringContainsString(
            $matricule,
            Notification::where('type', 'course_non_terminee')->value('body'),
        );

        // Deuxième passage : pas de nouvelle alerte pour la même course.
        $this->artisan('courses:alerter-non-terminees')->assertSuccessful();
        $this->assertSame(1, Notification::where('type', 'course_non_terminee')->count());
    }

    public function test_une_course_dans_les_temps_ne_declenche_rien(): void
    {
        User::factory()->admin()->create();
        // 20 min estimées + 30 min de marge : à 10 minutes, rien à signaler.
        $course = $this->course(['acceptee_at' => now()->subMinutes(15), 'prise_en_charge_at' => now()->subMinutes(10)]);

        $this->artisan('courses:alerter-non-terminees')->assertSuccessful();

        $this->assertNull($course->fresh()->alerte_fin_envoyee_at);
    }

    public function test_en_mode_test_l_alerte_part_cinq_minutes_apres_l_acceptation(): void
    {
        config(['courses.alerte_test_minutes' => 5]);
        $admin = User::factory()->admin()->create();

        // Trajet de 20 min : sans le mode test, rien ne partirait avant 50 min.
        $recente = $this->course(['acceptee_at' => now()->subMinutes(4), 'prise_en_charge_at' => now()->subMinutes(3)]);
        $enRetard = $this->course(['acceptee_at' => now()->subMinutes(6), 'prise_en_charge_at' => now()->subMinutes(5)]);

        $this->artisan('courses:alerter-non-terminees')->assertSuccessful();

        $this->assertNull($recente->fresh()->alerte_fin_envoyee_at);
        $this->assertNotNull($enRetard->fresh()->alerte_fin_envoyee_at);
        $this->assertDatabaseHas('notifications', ['artisan_id' => $admin->id, 'type' => 'course_non_terminee']);
    }

    public function test_une_course_terminee_ne_declenche_rien_meme_en_mode_test(): void
    {
        config(['courses.alerte_test_minutes' => 5]);
        User::factory()->admin()->create();

        $course = $this->course(['acceptee_at' => now()->subMinutes(30)]);
        $course->forceFill(['statut' => Course::STATUT_TERMINEE])->save();

        $this->artisan('courses:alerter-non-terminees')->assertSuccessful();

        $this->assertNull($course->fresh()->alerte_fin_envoyee_at);
    }

    public function test_l_alerte_est_verifiee_chaque_minute(): void
    {
        $tache = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains($e->command ?? '', 'courses:alerter-non-terminees'));

        $this->assertNotNull($tache);
        $this->assertSame('* * * * *', $tache->expression);
    }
}
