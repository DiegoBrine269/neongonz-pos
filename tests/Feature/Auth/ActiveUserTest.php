<?php

use App\Http\Middleware\EnsureUserIsActive;
use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

/*
 * Solo los usuarios con `users.is_active` pueden usar la aplicación. Se activa
 * a mano en la BD (no hay formulario). Middleware `active` en routes/api.php.
 */

describe('login', function () {
    it('un usuario sin autorizar no puede iniciar sesión aunque la contraseña sea correcta', function () {
        User::factory()->inactive()->create(['email' => 'ana@example.com', 'password' => 'secreto123']);

        $this->postJson('/api/login', ['email' => 'ana@example.com', 'password' => 'secreto123'])
            ->assertForbidden()
            ->assertJsonPath('message', EnsureUserIsActive::MESSAGE)
            ->assertJsonPath('code', 'inactive_user')
            ->assertJsonMissingPath('token');

        expect(PersonalAccessToken::count())->toBe(0);
    });

    it('con la contraseña incorrecta sigue respondiendo 401 (no revela si está autorizado)', function () {
        User::factory()->inactive()->create(['email' => 'ana@example.com', 'password' => 'secreto123']);

        $this->postJson('/api/login', ['email' => 'ana@example.com', 'password' => 'otra'])
            ->assertUnauthorized();
    });

    it('al activarlo en la BD ya puede entrar', function () {
        $user = User::factory()->inactive()->create(['email' => 'ana@example.com', 'password' => 'secreto123']);
        $user->forceFill(['is_active' => true])->save();

        $this->postJson('/api/login', ['email' => 'ana@example.com', 'password' => 'secreto123'])
            ->assertOk()
            ->assertJsonStructure(['user', 'token']);
    });
});

describe('middleware active', function () {
    it('rechaza con 403 cualquier ruta protegida si el usuario no está autorizado', function (string $method, string $uri) {
        Sanctum::actingAs(User::factory()->inactive()->create());

        $this->json($method, $uri)
            ->assertForbidden()
            ->assertJsonPath('code', 'inactive_user');
    })->with([
        ['GET', '/api/user'],
        ['GET', '/api/customers'],
        ['GET', '/api/orders'],
        ['POST', '/api/products'],
        ['GET', '/api/units'],
    ]);

    it('si se desactiva con la sesión abierta, su token deja de servir', function () {
        $user = User::factory()->create();
        $token = $user->createToken('auth_token')->plainTextToken;
        $this->withToken($token)->getJson('/api/customers')->assertOk();

        $user->forceFill(['is_active' => false])->save();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/customers')
            ->assertForbidden()
            ->assertJsonPath('code', 'inactive_user');
    });

    it('un usuario desactivado sí puede cerrar sesión', function () {
        $user = User::factory()->inactive()->create();
        $token = $user->createToken('auth_token')->plainTextToken;

        $this->withToken($token)->postJson('/api/logout')->assertOk();

        expect(PersonalAccessToken::count())->toBe(0);
    });

    it('sin token sigue respondiendo 401', function () {
        $this->getJson('/api/customers')->assertUnauthorized();
    });
});
