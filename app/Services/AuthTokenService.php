<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Sesión = un refresh token (7 días fijos desde el login) + access tokens cortos.
 * Ambos viven en personal_access_tokens; el access token guarda en abilities a qué sesión pertenece.
 */
class AuthTokenService
{
    public const REFRESH = 'RefreshToken';
    private const ACCESS = 'AuthToken';
    private const SESSION = 'session:';

    public function issue(User $user): array
    {
        $refresh = $user->createToken(self::REFRESH, [], now()->addDays(config('sanctum.refresh_token_days')));

        return $this->accessToken($user, $refresh->accessToken) + ['refresh_token' => $refresh->plainTextToken];
    }

    /** Devuelve un access token nuevo, o null si el refresh token no sirve. No extiende el tope de la sesión. */
    public function refresh(string $refreshToken): ?array
    {
        $refresh = PersonalAccessToken::findToken($refreshToken);

        if ($refresh?->name !== self::REFRESH || $refresh->expires_at->isPast() || !$refresh->tokenable) {
            return null;
        }

        $refresh->tokenable->tokens()->where('expires_at', '<', now())->delete();

        return $this->accessToken($refresh->tokenable, $refresh);
    }

    /** Cierra la sesión del access token: lo borra junto con su refresh token y los demás de esa sesión. */
    public function revoke(User $user, PersonalAccessToken $access): void
    {
        $session = collect($access->abilities)->first(fn ($ability) => str_starts_with((string) $ability, self::SESSION));

        if ($session) {
            $user->tokens()->where('abilities', 'like', '%"' . $session . '"%')->delete();
            $user->tokens()->whereKey(Str::after($session, self::SESSION))->delete();
        }

        $access->delete();
    }

    private function accessToken(User $user, PersonalAccessToken $refresh): array
    {
        $expiresAt = now()->addMinutes(config('sanctum.access_token_minutes'))->min($refresh->expires_at);
        $access = $user->createToken(self::ACCESS, ['*', self::SESSION . $refresh->id], $expiresAt);

        return [
            'access_token' => $access->plainTextToken,
            'expires_at' => $expiresAt->toIso8601String(),
            'refresh_expires_at' => $refresh->expires_at->toIso8601String(),
        ];
    }
}
