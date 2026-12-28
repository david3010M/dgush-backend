<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class AuthTokenRenewalTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $typeId = DB::table('typeuser')->insertGetId(['name' => 'TEST_AUTH']);
        $personId = DB::table('people')->insertGetId(['dni' => '12345678', 'email' => 'auth@example.com']);
        $this->user = User::factory()->create([
            'lastnames' => 'Test', 'typeuser_id' => $typeId, 'person_id' => $personId,
        ]);
    }

    private function authenticate(string $token): TestResponse
    {
        // Cada petición real resuelve el usuario de nuevo; en las pruebas el guard lo deja en memoria.
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->getJson('/api/authenticate');
    }

    public function test_authenticate_keeps_the_current_token_and_renews_it(): void
    {
        $token = $this->user->createToken('AuthToken', expiresAt: now()->addDay())->plainTextToken;

        $this->authenticate($token)->assertOk()->assertJsonPath('access_token', $token)
            ->assertJsonPath('user.id', $this->user->id);
        $this->authenticate($token)->assertOk();

        $expiresAt = PersonalAccessToken::findToken($token)->expires_at;
        $this->assertNotNull($expiresAt);
        $this->assertTrue($expiresAt->between(now()->addDays(7)->subMinute(), now()->addDays(7)->addMinute()));
    }

    public function test_authenticate_does_not_close_the_session_on_other_devices(): void
    {
        $phone = $this->user->createToken('AuthToken', expiresAt: now()->addDays(7))->plainTextToken;
        $laptop = $this->user->createToken('AuthToken', expiresAt: now()->addDays(7))->plainTextToken;

        $this->authenticate($laptop)->assertOk();
        $this->authenticate($phone)->assertOk();
    }

    public function test_expired_token_cannot_be_renewed(): void
    {
        $token = $this->user->createToken('AuthToken', expiresAt: now()->subMinute())->plainTextToken;

        $this->authenticate($token)->assertUnauthorized();
    }
}
