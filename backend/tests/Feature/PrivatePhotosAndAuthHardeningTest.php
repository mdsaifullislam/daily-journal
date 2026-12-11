<?php

namespace Tests\Feature;

use App\Models\JournalEntry;
use App\Models\JournalImage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Issues #4 (private journal photos, logo validation) and #5 (login
 * throttling, token revocation, password policy).
 */
class PrivatePhotosAndAuthHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function entryFor(User $user): JournalEntry
    {
        return JournalEntry::create([
            'user_id' => $user->id,
            'title' => 'Private',
            'type' => 'classic',
            'content' => 'secret',
            'journal_date' => now()->toDateString(),
            'is_draft' => false,
        ]);
    }

    public function test_uploaded_photo_lands_on_private_disk_and_needs_authorisation(): void
    {
        Storage::fake('private');
        Storage::fake('public');
        $owner = User::factory()->create();
        $entry = $this->entryFor($owner);

        $response = $this->actingAs($owner)->postJson("/api/journals/{$entry->id}/images", [
            'image' => UploadedFile::fake()->image('photo.jpg'),
        ]);

        $response->assertCreated();
        $image = JournalImage::firstOrFail();
        Storage::disk('private')->assertExists($image->image_path);
        Storage::disk('public')->assertMissing($image->image_path);

        // No signature, no token: rejected. (Forget the actingAs user.)
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/journals/images/{$image->id}/file")->assertUnauthorized();

        // Another user's token: forbidden.
        $other = User::factory()->create();
        $this->actingAs($other)->getJson("/api/journals/images/{$image->id}/file")->assertForbidden();

        // Owner token and the signed URL both work.
        $this->actingAs($owner)->get("/api/journals/images/{$image->id}/file")->assertOk();
        $this->app['auth']->forgetGuards();
        $this->get($image->url)->assertOk();
    }

    public function test_logo_upload_rejects_svg_and_disguised_files(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create();
        $admin->forceFill(['role' => 'admin', 'is_admin' => true])->save();

        $svg = UploadedFile::fake()->createWithContent('logo.svg', '<svg onload="alert(1)"></svg>');
        $this->actingAs($admin)->postJson('/api/admin/settings/logo', ['logo' => $svg])
            ->assertUnprocessable();

        // Raster extension but script content: MIME check must catch it.
        $fake = UploadedFile::fake()->createWithContent('logo.png', '<script>alert(1)</script>');
        $this->actingAs($admin)->postJson('/api/admin/settings/logo', ['logo' => $fake])
            ->assertUnprocessable();

        $this->actingAs($admin)->postJson('/api/admin/settings/logo', [
            'logo' => UploadedFile::fake()->image('logo.png'),
        ])->assertOk();
    }

    public function test_login_is_throttled_per_email_and_ip(): void
    {
        $user = User::factory()->create(['email' => 'victim@example.com']);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', [
                'email' => 'victim@example.com',
                'password' => 'wrong-password1',
            ])->assertUnprocessable();
        }

        $this->postJson('/api/login', [
            'email' => 'victim@example.com',
            'password' => 'wrong-password1',
        ])->assertTooManyRequests();
    }

    public function test_password_change_revokes_other_tokens_but_keeps_current(): void
    {
        $user = User::factory()->create();
        $current = $user->createToken('auth_token')->plainTextToken;
        $other = $user->createToken('auth_token')->plainTextToken;

        $this->withToken($current)->putJson('/api/user/password', [
            'current_password' => 'password',
            'new_password' => 'newpassword123',
            'new_password_confirmation' => 'newpassword123',
        ])->assertOk();

        $this->withToken($other)->getJson('/api/user')->assertUnauthorized();
        $this->withToken($current)->getJson('/api/user')->assertOk();
    }

    public function test_weak_passwords_are_rejected_everywhere(): void
    {
        // min 8 + letters + numbers (Password::defaults()).
        $this->postJson('/api/register', [
            'name' => 'Weak',
            'email' => 'weak@example.com',
            'password' => 'short1',
            'password_confirmation' => 'short1',
        ])->assertUnprocessable();

        $this->postJson('/api/register', [
            'name' => 'Weak',
            'email' => 'weak2@example.com',
            'password' => 'onlyletters',
            'password_confirmation' => 'onlyletters',
        ])->assertUnprocessable();
    }

    public function test_role_and_is_admin_are_not_mass_assignable(): void
    {
        $user = User::create([
            'name' => 'Sneaky',
            'email' => 'sneaky@example.com',
            'password' => 'password123',
            'role' => 'admin',
            'is_admin' => true,
        ]);

        $this->assertFalse($user->fresh()->isAdmin());
    }
}
