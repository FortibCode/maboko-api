<?php

namespace Tests\Feature\Fil;

use App\Models\Artisan;
use App\Models\Follow;
use App\Models\Post;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Profil public façon Instagram, ouvert en touchant le nom d'un auteur, et
 * publications vidéo qui alimentent son onglet « Vidéos ».
 */
class ProfilPublicTest extends TestCase
{
    use RefreshDatabase;

    public function test_le_profil_public_n_expose_aucune_information_personnelle(): void
    {
        $artisan = Artisan::factory()->create(['bio' => 'Menuisier depuis 15 ans.']);
        $proprietaire = $artisan->utilisateur;
        $visiteur = User::factory()->create(['role' => User::ROLE_CLIENT]);

        Post::create([
            'artisan_id' => $proprietaire->id, 'artisan_category' => 'Réalisation',
            'image_url' => 'p.jpg', 'description' => 'Cuisine',
        ]);
        Follow::create(['follower_id' => $visiteur->id, 'artisan_id' => $proprietaire->id]);

        Sanctum::actingAs($visiteur);

        $reponse = $this->getJson("/api/v1/profils/{$proprietaire->id}")
            ->assertOk()
            ->assertJsonPath('data.bio', 'Menuisier depuis 15 ans.')
            ->assertJsonPath('data.publications', 1)
            ->assertJsonPath('data.abonnes', 1)
            ->assertJsonPath('data.estAbonne', true)
            ->assertJsonPath('data.estMoi', false);

        foreach (['telephone', 'email', 'adresse', 'ville', 'quartier'] as $champ) {
            $this->assertArrayNotHasKey($champ, $reponse->json('data'));
        }
    }

    public function test_une_publication_peut_contenir_une_video(): void
    {
        Storage::fake('public');
        $artisan = Artisan::factory()->create();
        Sanctum::actingAs($artisan->utilisateur);

        $this->postJson('/api/v1/posts', [
            'description' => 'Pose de carrelage en accéléré',
            'medias' => ['data:video/mp4;base64,'.base64_encode('fausse-video')],
        ])->assertCreated()->assertJsonPath('post.typesMedias.0', 'video');

        $this->postJson('/api/v1/posts', [
            'description' => 'Photo seule',
            'medias' => ['data:image/png;base64,'.base64_encode('png')],
        ])->assertCreated();

        $id = $artisan->utilisateur_id;
        $this->getJson("/api/v1/posts?artisan={$id}&type=videos")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/posts?artisan={$id}&type=photos")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/profils/{$id}")->assertJsonPath('data.videos', 1);
    }

    public function test_le_fil_indique_si_l_auteur_est_un_artisan_de_confiance(): void
    {
        $artisan = Artisan::factory()->create();
        $client = User::factory()->create(['role' => User::ROLE_CLIENT]);
        Post::create([
            'artisan_id' => $artisan->utilisateur_id, 'artisan_category' => 'Réalisation',
            'image_url' => 'p.jpg', 'description' => 'Cuisine',
        ]);

        Sanctum::actingAs($client);
        $this->getJson('/api/v1/posts')->assertJsonPath('data.0.auteurEnConfiance', false);

        // L'étoile sur la publication ajoute l'artisan à « Mes artisans de confiance ».
        $this->postJson("/api/v1/favoris/{$artisan->id}")->assertCreated();
        $this->getJson('/api/v1/posts')->assertJsonPath('data.0.auteurEnConfiance', true);
        $this->getJson('/api/v1/favoris')->assertOk()->assertJsonPath('data.0.id', $artisan->id);
    }

    public function test_deux_videos_dans_une_publication_sont_refusees(): void
    {
        Sanctum::actingAs(Artisan::factory()->create()->utilisateur);
        $video = 'data:video/mp4;base64,'.base64_encode('v');

        $this->postJson('/api/v1/posts', ['description' => 'x', 'medias' => [$video, $video]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('medias');
    }
}
