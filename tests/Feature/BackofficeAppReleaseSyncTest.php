<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BackofficeAppReleaseSyncTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://api.github.com/repos/egifrediansyah/Aplikasi-Store-Releases/releases/latest';

    private const APK = 'https://github.com/egifrediansyah/Aplikasi-Store-Releases/releases/download/v1.0.9/app-release.apk';

    public function test_preview_is_read_only_and_apply_updates_only_the_fallback_even_on_retry(): void
    {
        $this->fakeRelease();
        AppSetting::setMany(['mobile_latest_version' => '1.0.8', 'mobile_min_version' => '1.0.6']);
        $this->assertSame('1.0.8', AppSetting::getValue('mobile_latest_version'));

        $this->artisan('backoffice:sync-app-release', ['tag' => 'v1.0.9'])->assertSuccessful();
        $this->assertDatabaseMissing('app_settings', ['key' => 'mobile_apk_url']);
        $this->assertSame('1.0.8', AppSetting::getValue('mobile_latest_version'));

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->artisan('backoffice:sync-app-release', ['tag' => 'v1.0.9', '--apply' => true])->assertSuccessful();
        }
        $this->getJson('/api/v1/backoffice/app-version')->assertOk()->assertJson([
            'latest_version' => '1.0.9',
            'min_version' => '1.0.6',
            'download_url' => self::APK,
            'release_notes' => 'Notes from GitHub',
        ]);
    }

    public function test_wrong_tag_or_unavailable_download_does_not_write_settings(): void
    {
        $this->fakeRelease(downloadStatus: 404);
        $this->artisan('backoffice:sync-app-release', ['tag' => 'v1.0.8', '--apply' => true])->assertFailed();
        $this->artisan('backoffice:sync-app-release', ['tag' => 'v1.0.9', '--apply' => true])->assertFailed();
        $this->assertDatabaseMissing('app_settings', ['key' => 'mobile_latest_version']);
    }

    public function test_ambiguous_release_is_rejected_before_probing_the_asset(): void
    {
        $this->fakeRelease(duplicate: true);
        $this->artisan('backoffice:sync-app-release', ['tag' => 'v1.0.9', '--apply' => true])->assertFailed();
        Http::assertSentCount(1);
        $this->assertDatabaseMissing('app_settings', ['key' => 'mobile_latest_version']);
    }

    public function test_newer_backoffice_version_is_not_downgraded(): void
    {
        $this->fakeRelease();
        AppSetting::setMany(['mobile_latest_version' => '1.1.0']);
        $this->artisan('backoffice:sync-app-release', ['tag' => 'v1.0.9', '--apply' => true])->assertFailed();
        $this->assertSame('1.1.0', AppSetting::getValue('mobile_latest_version'));
        $this->assertDatabaseMissing('app_settings', ['key' => 'mobile_apk_url']);
    }

    private function fakeRelease(bool $duplicate = false, int $downloadStatus = 200): void
    {
        $apk = ['name' => 'app-release.apk', 'size' => 123, 'state' => 'uploaded', 'browser_download_url' => self::APK];
        Http::preventStrayRequests();
        Http::fake([
            self::API => Http::response([
                'tag_name' => 'v1.0.9',
                'body' => 'Notes from GitHub',
                'draft' => false,
                'prerelease' => false,
                'assets' => $duplicate ? [$apk, $apk] : [$apk],
            ]),
            self::APK => Http::response('', $downloadStatus),
        ]);
    }
}
