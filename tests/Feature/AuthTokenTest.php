<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AuthTokenTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sanctum.access_token_minutes' => 60]);

        $typeId = DB::table('typeuser')->insertGetId(['name' => 'TEST_AUTH']);
        $personId = DB::table('people')->insertGetId(['dni' => '12345678', 'email' => 'auth@example.com']);
        $this->user = User::factory()->create([
            'lastnames' => 'Test', 'typeuser_id' => $typeId, 'person_id' => $personId, 'password' => bcrypt('secreto123'),
        ]);
    }

    private function login(): array
    {
        return $this->postJson('/api/login', ['email' => $this->user->email, 'password' => 'secreto123'])
            ->assertOk()->json();
    }

    private function refresh(string $token): TestResponse
    {
        return $this->postJson('/api/refreshToken', ['refresh_token' => $token]);
    }

    private function getAs(string $token, string $path = '/api/authenticate'): TestResponse
    {
        // Cada petición real llega solo con su token; en las pruebas el login queda en memoria.
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->getJson($path);
    }

    public function test_refresh_extends_the_session_up_to_one_week_from_login(): void
    {
        $session = $this->login();
        $this->getAs($session['access_token'])->assertOk()->assertJsonPath('access_token', $session['access_token']);

        $this->travel(61)->minutes();
        $this->getAs($session['access_token'])->assertUnauthorized();
        $renewed = $this->refresh($session['refresh_token'])->assertOk()->json();
        $this->getAs($renewed['access_token'])->assertOk();
        $this->assertSame($session['refresh_expires_at'], $renewed['refresh_expires_at']);

        // A 30 minutos del tope, el access token no puede durar más que la sesión.
        $this->travel(7 * 24 * 60 - 61 - 30)->minutes();
        $last = $this->refresh($session['refresh_token'])->assertOk()->json();
        $this->assertSame($session['refresh_expires_at'], $last['expires_at']);

        $this->travel(31)->minutes();
        $this->getAs($last['access_token'])->assertUnauthorized();
        $this->refresh($session['refresh_token'])->assertUnauthorized();
    }

    public function test_each_token_only_works_for_its_purpose(): void
    {
        $session = $this->login();

        $this->getAs($session['refresh_token'])->assertUnauthorized();
        $this->refresh($session['access_token'])->assertUnauthorized();
        $this->refresh('invalido')->assertUnauthorized();
        $this->postJson('/api/refreshToken')->assertUnauthorized();
    }

    public function test_logout_closes_only_the_current_session(): void
    {
        $phone = $this->login();
        $laptop = $this->login();
        $other = $this->refresh($phone['refresh_token'])->json();

        $this->getAs($phone['access_token'], '/api/logout')->assertOk();

        $this->refresh($phone['refresh_token'])->assertUnauthorized();
        $this->getAs($other['access_token'])->assertUnauthorized();
        $this->getAs($laptop['access_token'])->assertOk();
        $this->refresh($laptop['refresh_token'])->assertOk();
    }

    public function test_sessions_opened_before_refresh_tokens_keep_working(): void
    {
        $token = $this->user->createToken('AuthToken', expiresAt: now()->addDays(7))->plainTextToken;

        $this->getAs($token)->assertOk();
        $this->getAs($token, '/api/logout')->assertOk();
        $this->getAs($token)->assertUnauthorized();
    }
}
