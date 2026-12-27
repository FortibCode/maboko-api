<?php

namespace Tests\Feature\Fil;

use App\Models\Follow;
use App\Models\Like;
use App\Models\Post;
use App\Models\PostVue;
use App\Models\User;
use App\Services\FilPourToi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Fil « Pour toi » façon Instagram : ce que le membre aime remonte, ce qu'il
 * a déjà vu descend, et les auteurs varient.
 */
class FilPourToiTest extends TestCase
{
    use RefreshDatabase;

    private function publication(User $auteur, string $categorie = 'Menuiserie', int $heures = 1, int $likes = 0): Post
    {
        $post = Post::create([
            'artisan_id' => $auteur->id,
            'artisan_category' => $categorie,
            'image_url' => 'https://exemple.cg/photo.jpg',
            'description' => "{$categorie} de {$auteur->nom}",
            'likes_count' => $likes,
        ]);
        $post->forceFill(['created_at' => now()->subHours($heures)])->save();

        return $post;
    }

    private function aimer(User $membre, Post $post): void
    {
        Like::create(['user_id' => $membre->id, 'likeable_type' => Post::class, 'likeable_id' => $post->id]);
    }

    /** @return list<int> */
    private function fil(User $membre, int $graine = 1, int $page = 1): array
    {
        Sanctum::actingAs($membre);

        return collect($this->getJson("/api/v1/posts?mode=pour_toi&graine={$graine}&page={$page}")
            ->assertOk()
            ->json('data'))->pluck('id')->all();
    }

    public function test_un_taximan_voit_d_abord_la_categorie_qu_il_like(): void
    {
        $taximan = User::factory()->chauffeur()->create();
        $menuisier = User::factory()->artisan()->create(['nom' => 'Menuisier']);
        $plombier = User::factory()->artisan()->create(['nom' => 'Plombier']);
        $autreMenuisier = User::factory()->artisan()->create(['nom' => 'Autre']);

        // Il a aimé plusieurs réalisations de menuiserie.
        foreach (range(1, 3) as $i) {
            $this->aimer($taximan, $this->publication($menuisier, 'Menuiserie', heures: 48 + $i));
        }

        // Une menuiserie d'un autre artisan, un peu plus ancienne qu'une plomberie.
        $menuiserie = $this->publication($autreMenuisier, 'Menuiserie', heures: 6);
        $plomberie = $this->publication($plombier, 'Plomberie', heures: 3);

        $ordre = $this->fil($taximan);

        $this->assertLessThan(
            array_search($plomberie->id, $ordre, true),
            array_search($menuiserie->id, $ordre, true),
            'La catégorie aimée doit passer devant, même un peu plus ancienne.',
        );
    }

    public function test_un_auteur_suivi_passe_devant_une_publication_plus_recente(): void
    {
        $client = User::factory()->create();
        $suivi = User::factory()->artisan()->create();
        $inconnu = User::factory()->artisan()->create();
        Follow::create(['follower_id' => $client->id, 'artisan_id' => $suivi->id]);

        $deSuivi = $this->publication($suivi, heures: 10);
        $recente = $this->publication($inconnu, heures: 1);

        $ordre = $this->fil($client);

        $this->assertSame($deSuivi->id, $ordre[0]);
        $this->assertContains($recente->id, $ordre);
    }

    public function test_sans_gouts_le_fil_montre_le_recent_et_le_populaire(): void
    {
        $nouveau = User::factory()->create();
        $a = User::factory()->artisan()->create();
        $b = User::factory()->artisan()->create();

        $ancienne = $this->publication($a, heures: 72);
        $populaire = $this->publication($b, heures: 5, likes: 40);

        $this->assertSame([$populaire->id, $ancienne->id], $this->fil($nouveau));
    }

    public function test_une_publication_deja_vue_descend_au_rafraichissement(): void
    {
        $client = User::factory()->create();
        $a = User::factory()->artisan()->create();
        $b = User::factory()->artisan()->create();

        $plusRecente = $this->publication($a, heures: 1);
        $autre = $this->publication($b, heures: 4);

        $this->assertSame($plusRecente->id, $this->fil($client, graine: 1)[0]);

        $this->postJson('/api/v1/posts/vues', ['ids' => [$plusRecente->id, 999999]])
            ->assertOk()
            ->assertJsonPath('enregistrees', 1);
        $this->assertTrue(PostVue::where('user_id', $client->id)->where('post_id', $plusRecente->id)->exists());

        // Nouvelle graine = rafraîchissement : la publication pas encore vue remonte.
        $this->assertSame($autre->id, $this->fil($client, graine: 2)[0]);
    }

    public function test_jamais_trois_publications_d_affilee_du_meme_auteur(): void
    {
        $client = User::factory()->create();
        $prolifique = User::factory()->artisan()->create();
        $autre = User::factory()->artisan()->create();

        foreach (range(1, 6) as $i) {
            $this->publication($prolifique, heures: $i);
        }
        $this->publication($autre, heures: 30);

        $auteurs = Post::findMany($ordre = $this->fil($client))->keyBy('id');
        $suite = array_map(fn (int $id) => $auteurs[$id]->artisan_id, $ordre);

        $this->assertNotSame([$prolifique->id, $prolifique->id, $prolifique->id], array_slice($suite, 0, 3));
        $this->assertSame($autre->id, $suite[2]);
    }

    public function test_une_place_sur_cinq_sert_a_decouvrir_un_nouveau_compte(): void
    {
        $client = User::factory()->create();
        $suivis = User::factory()->artisan()->count(2)->create();
        $inconnu = User::factory()->artisan()->create();
        foreach ($suivis as $suivi) {
            Follow::create(['follower_id' => $client->id, 'artisan_id' => $suivi->id]);
            foreach (range(1, 5) as $i) {
                $this->publication($suivi, heures: $i);
            }
        }
        // Ancienne : sans place de découverte, elle finirait tout en bas.
        $decouverte = $this->publication($inconnu, heures: 100);

        $ordre = $this->fil($client);

        $this->assertSame($decouverte->id, $ordre[4]);
    }

    public function test_les_pages_d_une_meme_graine_se_suivent_sans_doublon(): void
    {
        $client = User::factory()->create();
        $auteurs = User::factory()->artisan()->count(5)->create();
        foreach (range(1, FilPourToi::PAR_PAGE + 5) as $i) {
            $this->publication($auteurs[$i % 5], heures: $i);
        }

        Sanctum::actingAs($client);
        $premiere = $this->getJson('/api/v1/posts?mode=pour_toi&graine=7&page=1')
            ->assertOk()
            ->assertJsonPath('meta.derniere', false)
            ->assertJsonPath('meta.graine', 7);
        $seconde = $this->getJson('/api/v1/posts?mode=pour_toi&graine=7&page=2')
            ->assertOk()
            ->assertJsonPath('meta.derniere', true);

        $ids = array_merge(
            collect($premiere->json('data'))->pluck('id')->all(),
            collect($seconde->json('data'))->pluck('id')->all(),
        );
        $this->assertCount(FilPourToi::PAR_PAGE + 5, $ids);
        $this->assertSame($ids, array_values(array_unique($ids)));
    }

    public function test_la_bulle_compte_les_nouvelles_publications_des_autres(): void
    {
        $client = User::factory()->artisan()->create();
        $autre = User::factory()->artisan()->create();
        $depuis = now()->subMinutes(10)->toIso8601String();

        $this->publication($autre, heures: 0);
        $this->publication($client, heures: 0);
        $this->publication($autre, heures: 5);

        Sanctum::actingAs($client);
        $this->getJson('/api/v1/posts/nouveautes?depuis='.urlencode($depuis))
            ->assertOk()
            ->assertJsonPath('nouvelles', 1);
    }

    public function test_le_fil_par_defaut_reste_chronologique(): void
    {
        $client = User::factory()->create();
        $suivi = User::factory()->artisan()->create();
        Follow::create(['follower_id' => $client->id, 'artisan_id' => $suivi->id]);
        $this->publication($suivi, heures: 10);
        $recente = $this->publication(User::factory()->artisan()->create(), heures: 1);

        Sanctum::actingAs($client);
        $this->getJson('/api/v1/posts')->assertOk()->assertJsonPath('data.0.id', $recente->id);
    }
}
