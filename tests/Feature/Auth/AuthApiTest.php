<?php

use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;

function validRegisterPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Ana',
        'last_name' => 'López',
        'email' => 'ana@example.com',
        'password' => 'secreto123',
        'password_confirmation' => 'secreto123',
    ], $overrides);
}

describe('POST /api/register', function () {
    it('crea el usuario sin acceso y sin token', function () {
        $this->postJson('/api/register', validRegisterPayload())
            ->assertCreated()
            ->assertJsonPath('user.email', 'ana@example.com')
            ->assertJsonPath('user.last_name', 'López')
            ->assertJsonPath('user.is_active', false)
            ->assertJsonPath('message', 'Cuenta creada. Podrás entrar cuando el administrador la autorice.')
            ->assertJsonMissingPath('user.password')
            ->assertJsonMissingPath('token');

        expect(User::where('email', 'ana@example.com')->value('is_active'))->toBeFalsy()
            ->and(PersonalAccessToken::count())->toBe(0);
    });

    it('no deja autoactivarse al registrarse', function () {
        $this->postJson('/api/register', validRegisterPayload(['is_active' => true]))
            ->assertCreated()
            ->assertJsonPath('user.is_active', false);
    });

    it('normaliza el correo', function () {
        $this->postJson('/api/register', validRegisterPayload(['email' => '  ANA@Example.com ']))
            ->assertCreated()
            ->assertJsonPath('user.email', 'ana@example.com');
    });

    it('valida campos obligatorios', function () {
        $this->postJson('/api/register', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'last_name', 'email', 'password']);
    });

    it('exige confirmar la contraseña y un mínimo de 8 caracteres', function () {
        $this->postJson('/api/register', validRegisterPayload(['password_confirmation' => 'otra']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password' => 'Las contraseñas no coinciden.']);

        $this->postJson('/api/register', validRegisterPayload(['password' => 'corta', 'password_confirmation' => 'corta']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);
    });

    it('no permite un correo repetido', function () {
        User::factory()->create(['email' => 'ana@example.com']);

        $this->postJson('/api/register', validRegisterPayload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email' => 'Ya existe una cuenta con este correo.']);
    });
});

describe('POST /api/login', function () {
    beforeEach(function () {
        $this->user = User::factory()->create([
            'email' => 'ana@example.com',
            'password' => 'secreto123',
        ]);
    });

    it('devuelve el token con credenciales válidas', function () {
        $token = $this->postJson('/api/login', ['email' => 'ana@example.com', 'password' => 'secreto123'])
            ->assertOk()
            ->assertJsonPath('user.id', $this->user->id)
            ->json('token');

        $this->withToken($token)->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('email', 'ana@example.com');
    });

    it('responde 401 con contraseña incorrecta o correo inexistente', function () {
        $this->postJson('/api/login', ['email' => 'ana@example.com', 'password' => 'incorrecta'])
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Credenciales inválidas');

        $this->postJson('/api/login', ['email' => 'nadie@example.com', 'password' => 'secreto123'])
            ->assertUnauthorized();
    });

    it('valida campos obligatorios', function () {
        $this->postJson('/api/login', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'password']);
    });
});

describe('POST /api/logout', function () {
    it('revoca solo el token de la sesión actual', function () {
        $user = User::factory()->create();
        $current = $user->createToken('auth_token')->plainTextToken;
        $user->createToken('auth_token');

        $this->withToken($current)->postJson('/api/logout')->assertOk();

        expect(PersonalAccessToken::count())->toBe(1)
            ->and(PersonalAccessToken::findToken($current))->toBeNull();
    });

    it('rechaza peticiones sin token', function () {
        $this->postJson('/api/logout')->assertUnauthorized();
        $this->getJson('/api/user')->assertUnauthorized();
    });
});
