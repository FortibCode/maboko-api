<?php

namespace Tests\Feature\Fil;

use App\Models\Boutique;
use App\Models\Follow;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Abonnements façon Instagram : clients, chauffeurs et artisans suivent les
 * artisans et les boutiques validées ; les listes d'abonnés et d'abonnements
 * sont visibles de tous.
 */
class AbonnementsMembresTest extends TestCase
{
    use RefreshDatabase;

    private function boutique(string $statut): User
    {
        $compte = User::factory()->create(['role' => User::ROLE_BOUTIQUE]);
        Boutique::create([
            'utilisateur_id' => $compte->id,
            'nom' => 'Quincaillerie',
            'categorie' => 'Quincaillerie',
            'statut_validation' => $statut,
        ]);

        return $compte;
    }

    public function test_client_chauffeur_et_artisan_peuvent_suivre_un_artisan(): void
    {
        $artisan = User::factory()->artisan()->create();

        foreach ([User::factory()->create(), User::factory()->chauffeur()->create(), User::factory()->artisan()->create()] as $membre) {
            Sanctum::actingAs($membre);
            $this->postJson("/api/v1/suivre/{$artisan->id}")->assertCreated()->assertJsonPath('abonne', true);
        }

        $this->assertSame(3, Follow::where('artisan_id', $artisan->id)->count());
    }

    public function test_on_ne_peut_pas_suivre_un_client_ni_un_chauffeur(): void
    {
        Sanctum::actingAs(User::factory()->artisan()->create());

        $this->postJson('/api/v1/suivre/'.User::factory()->create()->id)->assertStatus(422);
        $this->postJson('/api/v1/suivre/'.User::factory()->chauffeur()->create()->id)->assertStatus(422);
        $this->assertSame(0, Follow::count());
    }

    public function test_seule_une_boutique_validee_peut_etre_suivie(): void
    {
        $validee = $this->boutique(Boutique::STATUT_VALIDE);
        $enAttente = $this->boutique('en_attente');

        Sanctum::actingAs(User::factory()->create());

        $this->postJson("/api/v1/suivre/{$validee->id}")->assertCreated();
        $this->postJson("/api/v1/suivre/{$enAttente->id}")->assertStatus(422);
    }

    public function test_un_nouvel_abonne_est_notifie_a_l_artisan(): void
    {
        $artisan = User::factory()->artisan()->create();
        $client = User::factory()->create(['prenom' => 'Grace', 'nom' => 'Mbemba']);

        Sanctum::actingAs($client);
        $this->postJson("/api/v1/suivre/{$artisan->id}")->assertCreated();

        $notification = Notification::where('artisan_id', $artisan->id)->sole();
        $this->assertSame('nouvel_abonne', $notification->type);
        $this->assertStringContainsString('Grace Mbemba', $notification->body);
    }

    public function test_le_desabonnement_reste_possible_meme_si_le_compte_n_est_plus_suivable(): void
    {
        $client = User::factory()->create();
        $ancien = User::factory()->create(['role' => User::ROLE_CLIENT]);
        Follow::create(['follower_id' => $client->id, 'artisan_id' => $ancien->id]);

        Sanctum::actingAs($client);

        $this->postJson("/api/v1/suivre/{$ancien->id}")->assertOk()->assertJsonPath('abonne', false);
        $this->assertSame(0, Follow::count());
    }

    public function test_les_listes_d_abonnes_et_d_abonnements_sont_visibles_de_tous(): void
    {
        $artisan = User::factory()->artisan()->create();
        $client = User::factory()->create(['prenom' => 'Grace', 'telephone' => '+242061111111']);
        $confrere = User::factory()->artisan()->create();
        Follow::create(['follower_id' => $client->id, 'artisan_id' => $artisan->id]);
        Follow::create(['follower_id' => $confrere->id, 'artisan_id' => $artisan->id]);
        Follow::create(['follower_id' => $artisan->id, 'artisan_id' => $confrere->id]);

        // Un visiteur qui suit déjà le confrère le voit marqué « Abonné(e) ».
        $visiteur = User::factory()->chauffeur()->create();
        Follow::create(['follower_id' => $visiteur->id, 'artisan_id' => $confrere->id]);
        Sanctum::actingAs($visiteur);

        $abonnes = $this->getJson("/api/v1/profils/{$artisan->id}/abonnes")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 2);

        $parId = collect($abonnes->json('data'))->keyBy('id');
        $this->assertFalse($parId[$client->id]['peutEtreSuivi']);
        $this->assertTrue($parId[$confrere->id]['peutEtreSuivi']);
        $this->assertTrue($parId[$confrere->id]['estAbonne']);
        $this->assertStringNotContainsString('+242061111111', $abonnes->getContent());

        $this->getJson("/api/v1/profils/{$artisan->id}/abonnements")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $confrere->id);

        $this->getJson("/api/v1/profils/{$client->id}/abonnements")
            ->assertOk()
            ->assertJsonPath('data.0.id', $artisan->id);
    }

    public function test_la_liste_se_filtre_par_nom(): void
    {
        $artisan = User::factory()->artisan()->create();
        foreach (['Grace', 'Junior'] as $prenom) {
            Follow::create(['follower_id' => User::factory()->create(['prenom' => $prenom])->id, 'artisan_id' => $artisan->id]);
        }

        Sanctum::actingAs(User::factory()->create());

        $this->getJson("/api/v1/profils/{$artisan->id}/abonnes?q=gra")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.nomComplet', fn ($nom) => str_starts_with($nom, 'Grace'));
    }

    public function test_le_profil_indique_s_il_peut_etre_suivi(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/profils/'.User::factory()->artisan()->create()->id)
            ->assertJsonPath('data.peutEtreSuivi', true);
        $this->getJson('/api/v1/profils/'.User::factory()->chauffeur()->create()->id)
            ->assertJsonPath('data.peutEtreSuivi', false);
    }
}
