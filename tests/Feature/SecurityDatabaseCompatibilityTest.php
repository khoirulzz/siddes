<?php

namespace Tests\Feature;

use App\Models\MessagingSubmission;
use App\Models\PopulationRecord;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class SecurityDatabaseCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('t', 32)),
            'visitor_statistics.enabled' => false,
            'messaging.enabled' => true,
            'messaging.base_url' => 'https://messaging.test',
            'messaging.operator_key' => str_repeat('o', 32),
            'messaging.admin_key' => str_repeat('a', 32),
        ]);
        Cache::flush();
        Http::preventStrayRequests();
    }

    public function test_login_matches_email_case_without_changing_the_saved_identity(): void
    {
        $user = $this->user('operator', 'Operator.Mixed@example.test');

        $this->post(route('login.attempt'), ['email' => 'operator.mixed@EXAMPLE.TEST', 'password' => 'synthetic-password'])
            ->assertRedirect(route('dashboard.index'))->assertSessionHasNoErrors();

        $this->assertAuthenticatedAs($user);
        $this->assertSame('Operator.Mixed@example.test', $user->fresh()->email);
        Http::assertNothingSent();
    }

    public function test_login_still_requires_the_password_and_uses_a_generic_error(): void
    {
        $this->user('operator', 'wrong-password@example.test');

        $this->from(route('login'))->post(route('login.attempt'), [
            'email' => 'wrong-password@example.test', 'password' => 'incorrect-password',
        ])->assertRedirect(route('login'))->assertSessionHasErrors('email');

        $this->assertGuest();
        Http::assertNothingSent();
    }

    public function test_operator_creation_rejects_a_case_variant_of_an_existing_email(): void
    {
        $admin = $this->user('admin', 'admin@example.test');
        $existing = $this->user('operator', 'Operator.Mixed@example.test');

        $this->actingAs($admin)->postJson(route('dashboard.operators.store'), [
            'name' => 'Synthetic duplicate', 'email' => 'operator.mixed@EXAMPLE.TEST',
            'password' => 'synthetic-password', 'password_confirmation' => 'synthetic-password',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->assertDatabaseCount('users', 2);
        $this->assertSame('Operator.Mixed@example.test', $existing->fresh()->email);
        Http::assertNothingSent();
    }

    public function test_operator_update_rejects_another_accounts_case_variant(): void
    {
        $admin = $this->user('admin', 'admin@example.test');
        $existing = $this->user('operator', 'Other.Mixed@example.test');
        $operator = $this->user('operator', 'original@example.test');

        $this->actingAs($admin)->putJson(route('dashboard.operators.update', $operator), [
            'name' => 'Synthetic operator', 'email' => 'other.mixed@EXAMPLE.TEST',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->assertSame('original@example.test', $operator->fresh()->email);
        $this->assertSame('Other.Mixed@example.test', $existing->fresh()->email);
        Http::assertNothingSent();
    }

    public function test_operator_can_change_the_case_of_their_own_email_only(): void
    {
        $admin = $this->user('admin', 'admin@example.test');
        $operator = $this->user('operator', 'own@example.test');

        $this->actingAs($admin)->put(route('dashboard.operators.update', $operator), [
            'name' => 'Synthetic operator', 'email' => 'Own@EXAMPLE.TEST',
        ])->assertRedirect(route('dashboard.operators.index'))->assertSessionHasNoErrors();

        $this->assertSame('Own@EXAMPLE.TEST', $operator->fresh()->email);
        Http::assertNothingSent();
    }

    public function test_concurrent_operator_email_write_returns_a_generic_validation_error(): void
    {
        $admin = $this->user('admin', 'admin@example.test');
        $dispatcher = User::getEventDispatcher();
        User::setEventDispatcher(clone $dispatcher);
        try {
            // Interleave a synthetic competing insert after validation, before save.
            // The unique index, rather than a second existence check, must win.
            User::creating(function (User $user): void {
                if ($user->email === 'Synthetic.Race@example.test') {
                    DB::table('users')->insert([
                        'name' => 'Synthetic competing writer', 'email' => 'synthetic.race@EXAMPLE.TEST',
                        'role' => 'operator', 'password' => Hash::make('synthetic-password'),
                    ]);
                }
            });
            $this->actingAs($admin)->postJson(route('dashboard.operators.store'), [
                'name' => 'Synthetic raced operator', 'email' => 'Synthetic.Race@example.test',
                'password' => 'synthetic-password', 'password_confirmation' => 'synthetic-password',
            ])->assertUnprocessable()->assertJsonValidationErrors('email')
                ->assertDontSee('SQLSTATE')->assertDontSee('synthetic-password');
        } finally {
            User::setEventDispatcher($dispatcher);
        }
        Http::assertNothingSent();
    }

    public function test_database_rejects_a_case_duplicate_even_without_application_validation(): void
    {
        $user = $this->user('operator', 'Direct.Mixed@example.test');
        $rejected = false;

        try {
            // A savepoint keeps PostgreSQL's outer test transaction usable.
            DB::transaction(fn () => DB::table('users')->insert([
                'name' => 'Synthetic concurrent insert', 'email' => 'direct.mixed@EXAMPLE.TEST',
                'role' => 'operator', 'password' => $user->getRawOriginal('password'),
            ]));
        } catch (UniqueConstraintViolationException) {
            $rejected = true;
        }

        $this->assertTrue($rejected);
        $this->assertDatabaseCount('users', 1);
        $this->assertSame('Direct.Mixed@example.test', $user->fresh()->email);
        Http::assertNothingSent();
    }

    public function test_migration_refuses_case_collisions_without_mutating_accounts_and_login_fails_closed(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            // Never drop MySQL indexes: DDL would implicitly commit the test transaction.
            $this->assertTrue(Schema::hasIndex('users', 'users_email_unique'));

            return;
        }

        $migration = require database_path('migrations/2026_12_04_000003_enforce_case_insensitive_user_email.php');
        $first = $this->user('operator', 'Collision.Mixed@example.test');
        $second = null;
        $migration->down();
        try {
            $second = $this->user('operator', 'collision.mixed@EXAMPLE.TEST');
            $failure = null;
            try {
                $migration->up();
            } catch (RuntimeException $error) {
                $failure = $error;
            }

            $this->assertNotNull($failure);
            $this->assertSame('Case-equivalent account emails must be resolved before this migration. No account data was changed.', $failure->getMessage());
            $this->assertDatabaseCount('users', 2);
            $this->assertFalse(Schema::hasIndex('users', 'users_email_case_insensitive_unique'));
            $this->assertTrue(Schema::hasIndex('users', 'users_email_unique'));
            $this->post(route('login.attempt'), ['email' => 'COLLISION.MIXED@example.test', 'password' => 'synthetic-password'])
                ->assertSessionHasErrors('email');
            $this->assertGuest();
            $this->assertSame('Collision.Mixed@example.test', $first->fresh()->email);
            $this->assertSame('collision.mixed@EXAMPLE.TEST', $second->fresh()->email);
            Http::assertNothingSent();
        } finally {
            $second?->delete();
            $migration->up();
        }
        $this->assertTrue(Schema::hasIndex('users', 'users_email_case_insensitive_unique'));
        $this->assertTrue(Schema::hasIndex('users', 'users_email_unique'));
    }

    public function test_roles_cannot_be_escalated_by_accessing_admin_routes(): void
    {
        $operator = $this->user('operator', 'operator@example.test');
        $this->actingAs($operator)->get(route('dashboard.operators.index'))->assertForbidden();
        $this->post(route('dashboard.messaging.connection.action', 'connect'))->assertForbidden();

        $unknown = $this->user('Operator', 'unknown-role@example.test');
        $this->actingAs($unknown)->get(route('dashboard.index'))->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_ledger_replay_and_conflict_guards_do_not_repeat_external_creation(): void
    {
        $owner = $this->user('operator', 'owner@example.test');
        $other = $this->user('operator', 'other@example.test');
        $payload = $this->campaignPayload();
        Http::fake(['messaging.test/*' => Http::response(['id' => $payload['contactIds'][0]], 201)]);
        $this->actingAs($owner)->post('/dashboard/messaging/campaigns', $payload)
            ->assertRedirect('/dashboard/messaging/campaigns/'.$payload['contactIds'][0]);
        $ledger = MessagingSubmission::sole();

        $this->actingAs($owner)->post('/dashboard/messaging/campaigns', $payload)
            ->assertRedirect('/dashboard/messaging/campaigns/'.$payload['contactIds'][0]);
        $this->actingAs($other)->post('/dashboard/messaging/campaigns', $payload)->assertStatus(409);
        $this->actingAs($owner)->post('/dashboard/messaging/campaigns', [...$payload, 'content' => 'Changed content'])->assertStatus(409);

        $this->assertDatabaseCount('messaging_submissions', 1);
        $this->assertSame('CONFIRMED', $ledger->fresh()->status);
        $this->assertSame($owner->id, (int) $ledger->fresh()->actor_id);
        Http::assertSentCount(1);
    }

    public function test_reconciliation_is_scoped_to_the_ledger_owner(): void
    {
        $owner = $this->user('operator', 'owner@example.test');
        $other = $this->user('operator', 'other@example.test');
        $payload = $this->campaignPayload();
        $ledger = MessagingSubmission::create([
            'request_uuid' => $payload['request_uuid'], 'actor_id' => $owner->id,
            'payload_hash' => str_repeat('a', 64), 'status' => 'UNCERTAIN',
        ]);

        $this->actingAs($other)->get('/dashboard/messaging/campaigns/reconcile/'.$payload['request_uuid'])->assertNotFound();
        Http::assertNothingSent();
        Http::fake(['messaging.test/*' => Http::response(['id' => $payload['contactIds'][0]])]);
        $this->actingAs($owner)->get('/dashboard/messaging/campaigns/reconcile/'.$payload['request_uuid'])
            ->assertRedirect('/dashboard/messaging/campaigns/'.$payload['contactIds'][0]);
        $this->assertSame('CONFIRMED', $ledger->fresh()->status);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && $request->hasHeader('X-SID-Actor-Id', (string) $owner->id)
            && $request->hasHeader('Authorization', 'Bearer '.str_repeat('o', 32)));
    }

    public function test_invalid_reconciliation_response_does_not_confirm_or_corrupt_the_ledger(): void
    {
        $owner = $this->user('operator', 'owner@example.test');
        $key = $this->campaignPayload()['request_uuid'];
        $ledger = MessagingSubmission::create([
            'request_uuid' => $key, 'actor_id' => $owner->id,
            'payload_hash' => str_repeat('a', 64), 'status' => 'UNCERTAIN',
        ]);
        Http::fake(['messaging.test/*' => Http::response(['id' => 'invalid-campaign-id'])]);

        $this->actingAs($owner)->from('/dashboard/messaging')->get('/dashboard/messaging/campaigns/reconcile/'.$key)
            ->assertRedirect('/dashboard/messaging')->assertSessionHas('error');

        $this->assertSame('UNCERTAIN', $ledger->fresh()->status);
        $this->assertNull($ledger->fresh()->campaign_id);
        Http::assertSentCount(1);
    }

    public function test_private_document_rejects_guests_wrong_roles_and_wrong_resident(): void
    {
        $resident = $this->resident(1);
        $otherResident = $this->resident(2);
        $document = $resident->documents()->create([
            'jenis' => 'surat_pindah', 'status_keberadaan' => 'pindah',
            'original_name' => 'synthetic.pdf', 'size' => 30,
            'cloudinary_asset_id' => 'synthetic-asset', 'cloudinary_public_id' => 'synthetic/private.pdf',
        ]);
        $url = route('dashboard.population-documents.show', [$resident, $document]);
        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs($this->user('viewer', 'viewer@example.test'))->get($url)->assertForbidden();
        $this->actingAs($this->user('operator', 'operator@example.test'));
        $this->get(route('dashboard.population-documents.show', [$otherResident, $document]))->assertNotFound();
        $this->delete(route('dashboard.population-documents.destroy', [$otherResident, $document]))->assertNotFound();
        $this->assertDatabaseCount('population_documents', 1);
        Http::assertNothingSent();
    }

    public function test_cloudinary_failure_keeps_private_document_metadata_and_never_returns_public_content(): void
    {
        config([
            'cloudinary.enabled' => true, 'cloudinary.cloud_name' => 'synthetic',
            'cloudinary.api_key' => 'synthetic-key', 'cloudinary.api_secret' => 'synthetic-secret',
            'cloudinary.delivery_base_url' => '',
        ]);
        $resident = $this->resident(1);
        $document = $resident->documents()->create([
            'jenis' => 'surat_pindah', 'status_keberadaan' => 'pindah',
            'original_name' => 'synthetic.pdf', 'size' => 30,
            'cloudinary_asset_id' => 'synthetic-asset', 'cloudinary_public_id' => 'synthetic/private.pdf',
        ]);
        Http::fake(['api.cloudinary.com/*' => Http::response([], 503)]);
        $this->actingAs($this->user('operator', 'operator@example.test'));
        $this->get(route('dashboard.population-documents.show', [$resident, $document]))->assertStatus(503);
        $this->delete(route('dashboard.population-documents.destroy', [$resident, $document]))
            ->assertRedirect()->assertSessionHas('error');

        $this->assertDatabaseHas('population_documents', ['id' => $document->id, 'cloudinary_asset_id' => 'synthetic-asset']);
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/raw/destroy') && $request['type'] === 'authenticated');
    }

    private function user(string $role, string $email): User
    {
        return User::factory()->create([
            'name' => 'Synthetic security tester', 'role' => $role,
            'email' => $email, 'password' => 'synthetic-password',
        ]);
    }

    private function campaignPayload(): array
    {
        return [
            'name' => 'Synthetic campaign', 'content' => 'Synthetic content',
            'contactIds' => ['c53dfbb3-58d3-4e92-bf85-32f39f317064'], 'batchSize' => 10,
            'request_uuid' => '7f04a191-7eef-4cef-9970-7e4c7d7fa72e', 'previewToken' => 'synthetic-preview',
        ];
    }

    private function resident(int $serial): PopulationRecord
    {
        $identifier = str_pad((string) $serial, 16, '0', STR_PAD_LEFT);

        return PopulationRecord::create([
            'full_name' => 'Synthetic resident '.$serial, 'nik' => $identifier, 'nkk' => $identifier,
            'birth_place' => 'Synthetic place', 'birth_date' => '1990-01-01', 'gender' => 'Laki-laki',
            'hamlet' => 'Bojongireng', 'religion' => 'Islam', 'occupation' => 'Petani',
            'status_keberadaan' => 'pindah',
        ]);
    }
}
