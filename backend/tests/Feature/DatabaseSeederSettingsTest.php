<?php

namespace Tests\Feature;

use App\Models\SystemSetting;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DatabaseSeederSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_reseeding_does_not_reopen_registration_or_wipe_branding(): void
    {
        $this->seed(DatabaseSeeder::class);

        // Admin closes registration and customises branding.
        SystemSetting::where('key', 'allow_registration')->update(['value' => 'false']);
        SystemSetting::where('key', 'app_name')->update(['value' => 'My Diary']);
        SystemSetting::where('key', 'app_logo')->update(['value' => '/logos/custom.png']);

        $this->seed(DatabaseSeeder::class);

        $this->assertSame('false', SystemSetting::where('key', 'allow_registration')->value('value'));
        $this->assertSame('My Diary', SystemSetting::where('key', 'app_name')->value('value'));
        $this->assertSame('/logos/custom.png', SystemSetting::where('key', 'app_logo')->value('value'));
    }
}
