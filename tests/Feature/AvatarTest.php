<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AvatarTest extends TestCase
{
    use RefreshDatabase;

    public function test_changing_the_photo_replaces_it_and_the_url_works_without_storage_link(): void
    {
        Storage::fake('public');
        $u = User::factory()->create();
        Sanctum::actingAs($u);

        $first = $this->post('/api/me', ['avatar' => UploadedFile::fake()->image('a.png', 64, 64)], ['Accept' => 'application/json'])->assertOk()->json('avatar_url');
        $this->travel(2)->seconds();
        $second = $this->post('/api/me', ['avatar' => UploadedFile::fake()->image('b.png', 64, 64)], ['Accept' => 'application/json'])->assertOk()->json('avatar_url');

        $this->assertNotSame($first, $second, 'a new photo gets a new URL so browsers show it');
        $this->assertStringNotContainsString('//storage', preg_replace('#^https?://#', '', $second));
        $this->assertCount(1, Storage::disk('public')->files('avatars'), 'the old photo is deleted');

        $path = parse_url($second, PHP_URL_PATH);
        $this->get($path)->assertOk();
        $this->get('/storage/avatars/missing.png')->assertNotFound();
        $this->get('/storage/../.env')->assertNotFound();
    }
}
