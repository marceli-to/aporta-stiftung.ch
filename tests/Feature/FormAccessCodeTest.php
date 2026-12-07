<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FormAccessCodeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::disk('local')->put('key.json', json_encode([
            ['password' => 'code-one', 'token' => 'token-one', 'used' => false],
            ['password' => 'code-two', 'token' => 'token-two', 'used' => true],
        ]));

        config()->set('form.public', false);
        config()->set('form.master_password', 'master-secret');
        config()->set('aporta.intake_url', 'https://backend.test/api/v1/applications');

        Http::fake(['backend.test/*' => Http::response(['data' => ['reference_number' => 1]], 201)]);
    }

    public function test_an_unused_code_unlocks_the_form(): void
    {
        $this->postJson('/api/form/register/authenticate', ['password' => 'code-one'])
            ->assertOk()
            ->assertJsonPath('token', 'token-one');
    }

    public function test_a_spent_code_is_refused_at_the_gate(): void
    {
        $this->postJson('/api/form/register/authenticate', ['password' => 'code-two'])
            ->assertStatus(401);
    }

    public function test_a_code_can_only_be_used_for_one_submit(): void
    {
        $this->submit('token-one')->assertOk();

        $keys = json_decode(Storage::disk('local')->get('key.json'), true);
        $this->assertTrue($keys[0]['used']);
        $this->assertNotEmpty($keys[0]['used_at']);

        // Forwarded link: the gate refuses the code, and a second submit with
        // the token the first visitor got is refused too.
        $this->postJson('/api/form/register/authenticate', ['password' => 'code-one'])
            ->assertStatus(401);
        $this->submit('token-one')->assertStatus(401);
    }

    public function test_validation_errors_do_not_spend_the_code(): void
    {
        $this->postJson('/api/form/register', [], ['X-Form-Token' => 'token-one'])
            ->assertStatus(422);

        $keys = json_decode(Storage::disk('local')->get('key.json'), true);
        $this->assertFalse($keys[0]['used']);
    }

    public function test_the_master_password_is_never_spent(): void
    {
        $this->submit('master-secret')->assertOk();
        $this->submit('master-secret')->assertOk();

        $keys = json_decode(Storage::disk('local')->get('key.json'), true);
        $this->assertFalse($keys[0]['used']);
    }

    private function submit(string $token)
    {
        return $this->postJson('/api/form/register', $this->payload(), ['X-Form-Token' => $token]);
    }

    private function payload(): array
    {
        return [
            'shares_apartment' => false,
            'housing_wish' => [
                'earliest_move_in' => now()->addMonth()->toDateString(),
                'max_gross_rent' => 2000,
                'wants_elevator' => null,
                'districts' => ['kreis-1'],
                'floors' => ['any'],
            ],
            'household_info' => [
                'total_persons' => 1,
                'adults_count' => 1,
                'children_count' => 0,
                'has_pets' => false,
                'has_car' => false,
            ],
            'children' => [],
            'co_applicant' => null,
            'main_applicant' => [
                'salutation' => 'mrs',
                'first_name' => 'Test',
                'last_name' => 'Person',
                'birth_date' => '1980-01-01',
                'marital_status' => 'single',
                'nationality' => 'CH',
                'place_of_origin' => 'Zürich',
                'mobile_phone' => '+41 79 123 45 67',
                'email' => 'test@example.com',
                'occupation' => 'Tester',
                'employment_status' => 'unemployed',
                'debt_enforcement_last_2y' => false,
                'street' => 'Teststrasse',
                'street_number' => '1',
                'postal_code' => '8000',
                'city' => 'Zürich',
                'current_housing' => [
                    'tenant_role' => 'main_tenant',
                    'terminated_by_landlord' => false,
                    'landlord_name' => 'Vermieter AG',
                ],
            ],
        ];
    }
}
