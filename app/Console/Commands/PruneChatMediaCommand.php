<?php

namespace App\Console\Commands;

use App\Models\ChatLog;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

#[Signature('chat-media:prune {--days=30 : Hapus media chat yang lebih lama dari N hari}')]
#[Description('Bersihkan file chat-media yang sudah kedaluwarsa agar penyimpanan tetap ringan')]
class PruneChatMediaCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $cutoff = now()->subDays($days);
        $cutoffTimestamp = $cutoff->getTimestamp();
        $cutoffYmd = $cutoff->format('Ymd');
        $disk = Storage::disk('public');

        $deletedFiles = 0;
        $deletedUrls = [];

        foreach ($disk->allFiles('chat-media') as $filePath) {
            $isOldByFolder = preg_match('#^chat-media/(\d{8})/#', $filePath, $matches) === 1
                && $matches[1] < $cutoffYmd;
            $isOldByTimestamp = $disk->lastModified($filePath) < $cutoffTimestamp;

            if (! $isOldByFolder && ! $isOldByTimestamp) {
                continue;
            }

            if ($disk->delete($filePath)) {
                $deletedFiles++;
                $deletedUrls[] = '/storage/'.$filePath;
            }
        }

        foreach ($disk->directories('chat-media') as $dir) {
            if ($disk->allFiles($dir) === []) {
                $disk->deleteDirectory($dir);
            }
        }

        $updatedLogs = 0;

        if ($deletedUrls !== []) {
            $updatedLogs += ChatLog::query()
                ->whereIn('media_url', $deletedUrls)
                ->update(['media_url' => 'pruned://expired']);
        }

        $updatedLogs += ChatLog::query()
            ->where('media_url', 'like', '/storage/chat-media/%')
            ->where('created_at', '<', $cutoff)
            ->update(['media_url' => 'pruned://expired']);

        $this->info("Pruned chat media: {$deletedFiles} file(s), updated {$updatedLogs} chat log(s).");

        return self::SUCCESS;
    }
}
