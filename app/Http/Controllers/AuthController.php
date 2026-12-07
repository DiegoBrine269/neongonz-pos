<?php

namespace App\Http\Controllers;

use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Requests\GetUserRequest;
use App\Http\Requests\StoreUserRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    /**
     * Crea la cuenta sin acceso (`is_active = false`) y sin token: hasta que
     * se active a mano en la BD no puede iniciar sesión.
     */
    public function register(StoreUserRequest $request): JsonResponse
    {
        $user = User::create($request->validated());

        return response()->json([
            'user' => $user,
            'message' => 'Cuenta creada. Podrás entrar cuando el administrador la autorice.',
        ], 201);
    }

    public function login(GetUserRequest $request): JsonResponse
    {
        $fields = $request->validated();

        $user = User::where('email', $fields['email'])->first();

        if (! $user || ! Hash::check($fields['password'], $user->password)) {
            return response()->json([
                'message' => 'Credenciales inválidas',
            ], 401);
        }

        // Contraseña correcta pero sin autorización: no se crea token
        if (! $user->is_active) {
            return response()->json([
                'message' => EnsureUserIsActive::MESSAGE,
                'code' => 'inactive_user',
            ], 403);
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'user' => $user,
            'token' => $token,
        ], 200);
    }

    /**
     * Revoca solo el token de la sesión actual.
     */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Sesión cerrada']);
    }
}
