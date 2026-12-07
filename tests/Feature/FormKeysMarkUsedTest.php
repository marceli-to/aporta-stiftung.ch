<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FormKeysMarkUsedTest extends TestCase
{
    private string $list;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::disk('local')->put('key.json', json_encode([
            ['password' => 'code-one', 'token' => 'token-one', 'used' => false],
            ['password' => 'code-two', 'token' => 'token-two', 'used' => true],
            ['password' => 'code-three', 'token' => 'token-three', 'used' => false],
        ]));

        $this->list = tempnam(sys_get_temp_dir(), 'codes');
        file_put_contents($this->list, "code-one\n code-two \n\ncode-missing\r\ncode-one\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->list);
        parent::tearDown();
    }

    private function keys(): array
    {
        return json_decode(Storage::disk('local')->get('key.json'), true);
    }

    public function test_it_marks_listed_codes_and_reports_the_rest(): void
    {
        $this->artisan('form-keys:mark-used', ['file' => $this->list])
            ->expectsOutput('Marked as used: 1')
            ->expectsOutput('Already used: 1')
            ->expectsOutput('  code-missing')
            ->assertSuccessful();

        $keys = $this->keys();
        $this->assertTrue($keys[0]['used']);
        $this->assertNotEmpty($keys[0]['used_at']);
        $this->assertFalse($keys[2]['used']);

        $backups = array_filter(Storage::disk('local')->files(), fn ($f) => str_starts_with($f, 'key.json.bak-'));
        $this->assertCount(1, $backups);
        $this->assertFalse(json_decode(Storage::disk('local')->get(reset($backups)), true)[0]['used']);

        $this->postJson('/api/form/register/authenticate', ['password' => 'code-one'])->assertStatus(401);
    }

    public function test_dry_run_writes_nothing(): void
    {
        $before = Storage::disk('local')->get('key.json');

        $this->artisan('form-keys:mark-used', ['file' => $this->list, '--dry-run' => true])
            ->expectsOutput('Would mark as used: 1')
            ->assertSuccessful();

        $this->assertSame($before, Storage::disk('local')->get('key.json'));
        $this->assertCount(1, Storage::disk('local')->files());
    }
}
