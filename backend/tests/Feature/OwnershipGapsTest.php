<?php

namespace Tests\Feature;

use App\Models\JournalEntry;
use App\Models\JournalImage;
use App\Models\JournalTag;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Issue #6: cross-user tag attach, unbounded per_page, 403 enumeration,
 * LIKE wildcards, autosave validation, orphaned image files.
 *
 * Written but not executed in the PR environment (no dependency install);
 * run with `php artisan test --filter=OwnershipGapsTest` on a test DB.
 */
class OwnershipGapsTest extends TestCase
{
    use RefreshDatabase;

    private function makeEntry(User $user, array $overrides = []): JournalEntry
    {
        return JournalEntry::create(array_merge([
            'user_id' => $user->id,
            'title' => 'Entry',
            'type' => 'classic',
            'content' => 'Body',
            'journal_date' => now()->toDateString(),
            'is_draft' => false,
        ], $overrides));
    }

    public function test_user_cannot_attach_another_users_tag_by_id(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $foreignTag = JournalTag::create(['user_id' => $other->id, 'name' => 'foreign-secret', 'color' => '#000000']);
        $ownTag = JournalTag::create(['user_id' => $owner->id, 'name' => 'mine', 'color' => '#111111']);

        $response = $this->actingAs($owner)->postJson('/api/journals', [
            'title' => 'Tagged',
            'type' => 'classic',
            'journal_date' => now()->toDateString(),
            // Numeric ID, array-with-id, and own ID mixed together.
            'tags' => [$foreignTag->id, ['id' => $foreignTag->id], $ownTag->id],
        ]);

        $response->assertStatus(201);
        $entry = JournalEntry::findOrFail($response->json('data.id'));
        $this->assertSame([$ownTag->id], $entry->tags->pluck('id')->all());
        $response->assertDontSee('foreign-secret');
    }

    public function test_per_page_is_clamped(): void
    {
        $user = User::factory()->create();
        $this->makeEntry($user);

        $this->actingAs($user)->getJson('/api/journals?per_page=100000')
            ->assertOk()->assertJsonPath('meta.per_page', 100);
        $this->actingAs($user)->getJson('/api/journals?per_page=0')
            ->assertOk()->assertJsonPath('meta.per_page', 1);
        $this->actingAs($user)->getJson('/api/journals?per_page=-5')
            ->assertOk()->assertJsonPath('meta.per_page', 1);
        $this->actingAs($user)->getJson('/api/journals?per_page=abc')
            ->assertOk()->assertJsonPath('meta.per_page', 10);

        $admin = User::factory()->create(['role' => 'admin', 'is_admin' => true]);
        $this->actingAs($admin)->getJson('/api/admin/users?per_page=100000')
            ->assertOk()->assertJsonPath('meta.per_page', 100);
        $this->actingAs($admin)->getJson('/api/admin/journals?per_page=100000')
            ->assertOk()->assertJsonPath('meta.per_page', 100);
    }

    public function test_cross_user_access_returns_404_not_403(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $entry = $this->makeEntry($owner);
        $tag = JournalTag::create(['user_id' => $owner->id, 'name' => 'mine', 'color' => '#111111']);
        $image = JournalImage::create([
            'journal_entry_id' => $entry->id,
            'image_path' => 'journal_images/x.jpg',
            'original_name' => 'x.jpg',
        ]);

        $this->actingAs($other)->getJson("/api/journals/{$entry->id}")->assertStatus(404);
        $this->actingAs($other)->putJson("/api/journals/{$entry->id}", ['title' => 'Hijack'])->assertStatus(404);
        $this->actingAs($other)->deleteJson("/api/journals/{$entry->id}")->assertStatus(404);
        $this->actingAs($other)->postJson("/api/journals/{$entry->id}/favorite")->assertStatus(404);
        $this->actingAs($other)->postJson("/api/journals/{$entry->id}/autosave", ['title' => 'Hijack'])->assertStatus(404);
        $this->actingAs($other)->postJson("/api/journals/{$entry->id}/images")->assertStatus(404);
        $this->actingAs($other)->deleteJson("/api/journals/images/{$image->id}")->assertStatus(404);
        $this->actingAs($other)->deleteJson("/api/tags/{$tag->id}")->assertStatus(404);

        // Indistinguishable from a nonexistent ID, and nothing was changed.
        $this->actingAs($other)->getJson('/api/journals/999999')->assertStatus(404);
        $this->assertDatabaseHas('journal_entries', ['id' => $entry->id, 'title' => 'Entry']);
        $this->assertDatabaseHas('journal_tags', ['id' => $tag->id]);
        $this->assertDatabaseHas('journal_images', ['id' => $image->id]);
    }

    public function test_search_like_wildcards_are_escaped(): void
    {
        $user = User::factory()->create();
        $this->makeEntry($user, ['title' => '100% done']);
        $this->makeEntry($user, ['title' => '1000 done']);
        $this->makeEntry($user, ['title' => 'a_b']);
        $this->makeEntry($user, ['title' => 'axb']);

        $titles = collect($this->actingAs($user)
            ->getJson('/api/journals?search=' . urlencode('100%'))
            ->assertOk()->json('data'))->pluck('title');
        $this->assertSame(['100% done'], $titles->all());

        $titles = collect($this->actingAs($user)
            ->getJson('/api/journals?search=' . urlencode('a_b'))
            ->assertOk()->json('data'))->pluck('title');
        $this->assertSame(['a_b'], $titles->all());
    }

    public function test_autosave_validation_matches_store(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/api/journals/autosave', [
            'title' => 'Draft', 'type' => 'not-a-template',
        ])->assertStatus(422);

        $this->actingAs($user)->postJson('/api/journals/autosave', [
            'title' => 'Draft', 'type' => 'classic', 'mood_score' => 99,
        ])->assertStatus(422);

        $this->actingAs($user)->postJson('/api/journals/autosave', [
            'title' => 'Draft', 'type' => 'classic', 'mood_score' => 5,
        ])->assertOk();
    }

    public function test_entry_delete_removes_image_files(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $entry = $this->makeEntry($user);
        Storage::disk('public')->put('journal_images/pic.jpg', 'fake-bytes');
        JournalImage::create([
            'journal_entry_id' => $entry->id,
            'image_path' => 'journal_images/pic.jpg',
            'original_name' => 'pic.jpg',
        ]);

        $this->actingAs($user)->deleteJson("/api/journals/{$entry->id}")->assertOk();

        Storage::disk('public')->assertMissing('journal_images/pic.jpg');
        $this->assertDatabaseMissing('journal_images', ['journal_entry_id' => $entry->id]);
    }

    public function test_admin_user_delete_removes_image_files(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create(['role' => 'admin', 'is_admin' => true]);
        $user = User::factory()->create();
        $entry = $this->makeEntry($user);
        Storage::disk('public')->put('journal_images/pic.jpg', 'fake-bytes');
        JournalImage::create([
            'journal_entry_id' => $entry->id,
            'image_path' => 'journal_images/pic.jpg',
            'original_name' => 'pic.jpg',
        ]);

        $this->actingAs($admin)->deleteJson("/api/admin/users/{$user->id}")->assertOk();

        Storage::disk('public')->assertMissing('journal_images/pic.jpg');
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
    }

    public function test_statistics_accepts_user_timezone(): void
    {
        $user = User::factory()->create();
        $this->makeEntry($user, [
            'journal_date' => Carbon::now('Asia/Dhaka')->toDateString(),
        ]);

        $this->actingAs($user)->getJson('/api/statistics?timezone=Asia/Dhaka')
            ->assertOk()->assertJsonPath('data.current_streak', 1);

        // Invalid timezone falls back instead of erroring.
        $this->actingAs($user)->getJson('/api/statistics?timezone=Not/AZone')
            ->assertOk();
    }
}
