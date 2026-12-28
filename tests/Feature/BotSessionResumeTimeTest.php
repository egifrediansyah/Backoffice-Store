<?php

namespace Tests\Feature;

use App\Http\Resources\V1\BotSessionResource;
use App\Models\BotSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BotSessionResumeTimeTest extends TestCase
{
    use RefreshDatabase;

    public function test_resume_time_follows_pause_state(): void
    {
        config(['services.whatsapp.bot_auto_resume_minutes' => 120]);
        $this->freezeSecond();

        $session = new BotSession(['phone' => '620000000000', 'is_bot_paused' => true, 'paused_at' => now()]);
        $this->assertSame(
            now()->addMinutes(120)->toIso8601String(),
            (new BotSessionResource($session))->toArray(request())['bot_resumes_at'],
        );

        $session->is_bot_paused = false;
        $this->assertNull((new BotSessionResource($session))->toArray(request())['bot_resumes_at']);
    }
}
