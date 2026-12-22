<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PersonProfileTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;
    private Person $own;
    private Person $other;

    protected function setUp(): void
    {
        parent::setUp();

        $typeId = DB::table('typeuser')->insertGetId(['name' => 'TEST_PROFILE']);
        $people = collect(['a', 'b'])->map(fn($key) => Person::create([
            'dni' => '99999901', 'names' => 'Propia', 'fatherSurname' => 'Uno',
            'motherSurname' => 'Dos', 'email' => "propia-$key@example.test",
        ]));
        $this->user = User::factory()->create([
            'names' => 'Propia', 'lastnames' => 'Uno Dos',
            'typeuser_id' => $typeId, 'person_id' => $people[0]->id,
        ]);

        // El id del usuario no coincide con el de su persona, sino con el de otra: el caso de la fuga.
        $this->own = $people->firstWhere('id', '!=', $this->user->id);
        $this->user->update(['person_id' => $this->own->id, 'email' => $this->own->email]);
        DB::table('people')->updateOrInsert(['id' => $this->user->id], [
            'dni' => '99999902', 'names' => 'Ajena', 'email' => 'ajena@example.test',
            'phone' => null, 'deleted_at' => null,
        ]);
        $this->other = Person::find($this->user->id);

        Sanctum::actingAs($this->user->fresh());
    }

    public function test_profile_shows_the_person_linked_to_the_user(): void
    {
        $this->getJson('/api/person')
            ->assertOk()
            ->assertJsonPath('id', $this->own->id)
            ->assertJsonPath('email', $this->own->email);
    }

    public function test_profile_update_only_changes_the_linked_person(): void
    {
        $this->putJson('/api/person', ['phone' => '999999999', 'email' => $this->own->email])
            ->assertOk()
            ->assertJsonPath('id', $this->own->id);

        $this->assertSame('999999999', $this->own->fresh()->phone);
        $this->assertNull($this->other->fresh()->phone);
        $this->assertSame($this->own->email, $this->user->fresh()->email);
    }

    public function test_profile_update_rejects_the_email_of_another_person(): void
    {
        $this->putJson('/api/person', ['email' => 'ajena@example.test'])->assertUnprocessable();

        $this->assertSame($this->own->email, $this->own->fresh()->email);
    }
}
