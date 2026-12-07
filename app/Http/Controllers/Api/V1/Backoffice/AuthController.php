<?php

namespace App\Http\Controllers\Api\V1\Backoffice;

use App\Http\Controllers\Controller;
use App\Http\Resources\V1\UserResource;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        $user = User::query()
            ->whereRaw('LOWER(email) = ?', [mb_strtolower(trim($data['email']))])
            ->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            return response()->json([
                'ok' => false,
                'message' => 'Email atau password tidak sesuai.',
            ], 422);
        }

        if (! ($user->is_active ?? true)) {
            return response()->json([
                'ok' => false,
                'message' => 'Akun ini sedang dinonaktifkan oleh Owner.',
            ], 403);
        }

        $deviceName = trim((string) ($data['device_name'] ?? 'flutter-mobile')) ?: 'flutter-mobile';
        $token = $user->createToken($deviceName)->plainTextToken;

        ActivityLog::record(
            'auth.api_login',
            "Login aplikasi mobile ({$deviceName})",
            'User',
            (string) $user->id,
        );

        return response()->json([
            'ok' => true,
            'token' => $token,
            'token_type' => 'Bearer',
            'user' => new UserResource($user),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! ($user->is_active ?? true)) {
            $user->tokens()->delete();

            return response()->json([
                'ok' => false,
                'message' => 'Akun ini telah dinonaktifkan oleh Owner.',
            ], 403);
        }

        return response()->json([
            'ok' => true,
            'user' => new UserResource($user),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()?->currentAccessToken();

        if ($token !== null) {
            $token->delete();
        }

        return response()->json([
            'ok' => true,
            'message' => 'Berhasil logout.',
        ]);
    }
}
