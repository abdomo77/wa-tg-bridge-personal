<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OwnerTest extends TestCase
{
    use RefreshDatabase;

    public function test_local_setup_creates_only_one_owner(): void
    {
        $password = fake()->password(20, 25);
        $this->artisan('bridge:owner')
            ->expectsQuestion('Email', 'owner@example.org')
            ->expectsQuestion('Password (12+ characters)', $password)
            ->expectsQuestion('Confirm password', $password)
            ->assertSuccessful();
        $this->artisan('bridge:owner')->assertFailed();
        $this->postJson('/api/auth/login', ['email' => 'owner@example.org', 'password' => $password])->assertOk();
        $this->getJson('/api/dashboard')->assertOk()->assertJsonMissingPath('quota')->assertJsonMissingPath('plan');
        $this->postJson('/api/admin/users')->assertNotFound();
        $this->getJson('/api/plans')->assertNotFound();
        $this->assertDatabaseCount('users', 1);
        $this->expectException(QueryException::class);
        User::factory()->create();
    }

    public function test_only_owner_can_pair_the_bridge_phone(): void
    {
        $this->getJson('/api/whatsapp-session')->assertUnauthorized();
        $this->postJson('/api/whatsapp-session/logout')->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson('/api/whatsapp-session')
            ->assertOk()->assertJsonPath('driver', 'cloud');
    }
}
