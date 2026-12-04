<?php

namespace Tests\Feature\Chauffeur;

use App\Models\Chauffeur;
use App\Models\Course;
use App\Models\Notification;
use App\Models\User;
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
}
