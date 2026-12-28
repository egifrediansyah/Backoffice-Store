<?php

namespace App\Console\Commands;

use App\Models\AppSetting;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

#[Signature('backoffice:sync-app-release {tag : Expected public stable tag, e.g. v1.0.9} {--apply : Write to the database configured for this backend}')]
#[Description('Verify the public Android release and optionally update the Backoffice fallback')]
class SyncBackofficeAppReleaseCommand extends Command
{
    private const REPO = 'egifrediansyah/Aplikasi-Store-Releases';

    public function handle(): int
    {
        $tag = (string) $this->argument('tag');
        if (! preg_match('/^v(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$/D', $tag)) {
            $this->error('Expected a stable vMAJOR.MINOR.PATCH tag.');

            return self::FAILURE;
        }

        try {
            $client = Http::connectTimeout(5)->timeout(15);
            $response = $client->accept('application/vnd.github+json')->withoutRedirecting()
                ->get('https://api.github.com/repos/'.self::REPO.'/releases/latest');
            $release = $response->json();
            $url = $response->ok() && is_array($release) ? $this->apkUrl($release, $tag) : null;
            if ($url === null || ! $client->withOptions(['allow_redirects' => ['protocols' => ['https'], 'max' => 3]])->head($url)->ok()) {
                $this->error('Expected the requested tag to be the public stable latest release with one downloadable APK.');

                return self::FAILURE;
            }
        } catch (ConnectionException $exception) {
            $this->error('Could not verify the public release. No settings were changed.');

            return self::FAILURE;
        }

        if (! $this->option('apply')) {
            $this->info("Verified $tag: $url (preview only; database not changed).");

            return self::SUCCESS;
        }

        $version = substr($tag, 1);
        $synced = DB::transaction(function () use ($version, $url, $release): bool {
            $current = AppSetting::query()->where('key', 'mobile_latest_version')->lockForUpdate()->first();
            if ($current?->value !== null && version_compare($current->value, $version, '>')) {
                return false;
            }

            AppSetting::setMany([
                'mobile_latest_version' => $version,
                'mobile_apk_url' => $url,
                'mobile_release_notes' => is_string($release['body'] ?? null) ? $release['body'] : '',
            ]);

            return true;
        });

        if (! $synced) {
            $this->error('Backoffice already advertises a newer version; refusing to downgrade.');

            return self::FAILURE;
        }

        $this->info("Backoffice fallback synced to $tag. Minimum version unchanged.");

        return self::SUCCESS;
    }

    /** @param array<string, mixed> $release */
    private function apkUrl(array $release, string $tag): ?string
    {
        if (($release['tag_name'] ?? null) !== $tag || ($release['draft'] ?? null) !== false || ($release['prerelease'] ?? null) !== false || ! is_array($release['assets'] ?? null)) {
            return null;
        }

        $apks = array_values(array_filter($release['assets'], fn (mixed $asset): bool => is_array($asset)
            && is_string($asset['name'] ?? null) && str_ends_with(strtolower($asset['name']), '.apk')));
        if (count($apks) !== 1) {
            return null;
        }

        $apk = $apks[0];
        $name = $apk['name'];
        $size = $apk['size'] ?? null;
        if (! preg_match('/^[A-Za-z0-9._-]+\.apk$/D', $name) || ($apk['state'] ?? null) !== 'uploaded'
            || ! is_int($size) || $size <= 0 || $size > 209715200) {
            return null;
        }

        $expectedUrl = 'https://github.com/'.self::REPO."/releases/download/$tag/$name";

        return ($apk['browser_download_url'] ?? null) === $expectedUrl ? $expectedUrl : null;
    }
}
