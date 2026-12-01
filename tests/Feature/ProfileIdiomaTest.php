<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProfileIdiomaTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_y_usuario_traen_el_idioma(): void
    {
        $usuario = User::factory()->create();

        $this->postJson('/api/auth/login', ['email' => $usuario->email, 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('user.idioma', 'es');

        Sanctum::actingAs($usuario->fresh());

        $this->getJson('/api/auth/user')
            ->assertOk()
            ->assertJsonPath('user.idioma', 'es');
    }

    public function test_puede_cambiar_su_idioma(): void
    {
        $usuario = User::factory()->create();
        $otro = User::factory()->create();
        Sanctum::actingAs($usuario);

        $this->putJson('/api/profile/idioma', ['idioma' => 'en'])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.idioma', 'en');

        $this->assertDatabaseHas('users', ['id' => $usuario->id, 'idioma' => 'en']);
        $this->assertDatabaseHas('users', ['id' => $otro->id, 'idioma' => 'es']);

        Sanctum::actingAs($usuario->fresh());

        $this->getJson('/api/auth/user')
            ->assertOk()
            ->assertJsonPath('user.idioma', 'en');

        $this->postJson('/api/auth/login', ['email' => $usuario->email, 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('user.idioma', 'en');

        $this->putJson('/api/profile/idioma', ['idioma' => 'es'])
            ->assertOk()
            ->assertJsonPath('data.idioma', 'es');

        $this->assertDatabaseHas('users', ['id' => $usuario->id, 'idioma' => 'es']);
    }

    public function test_rechaza_un_idioma_invalido(): void
    {
        $usuario = User::factory()->create();
        Sanctum::actingAs($usuario);

        foreach (['fr', 'EN', '', null, ['en']] as $invalido) {
            $this->putJson('/api/profile/idioma', ['idioma' => $invalido])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('idioma');
        }

        $this->putJson('/api/profile/idioma', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('idioma');

        $this->assertDatabaseHas('users', ['id' => $usuario->id, 'idioma' => 'es']);
    }

    public function test_sin_sesion_no_puede(): void
    {
        $this->putJson('/api/profile/idioma', ['idioma' => 'en'])
            ->assertUnauthorized();
    }

    public function test_cualquier_valor_distinto_de_en_se_trata_como_es(): void
    {
        $this->assertSame('en', (new User())->forceFill(['idioma' => 'en'])->idioma());

        foreach (['es', 'EN', 'fr', '', null] as $guardado) {
            $this->assertSame('es', (new User())->forceFill(['idioma' => $guardado])->idioma());
        }

        // Modelo sin la columna cargada (recién creado o con select parcial).
        $this->assertSame('es', (new User())->idioma());
    }
}
