<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\FintarSandboxService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class FintarSandboxWebhookController extends Controller
{
    public function __invoke(Request $request, FintarSandboxService $sandbox): Response
    {
        abort_unless($sandbox->enabled(), 404);

        $body = $request->getContent();
        abort_unless($sandbox->hasValidSignature($body, (string) $request->header('Fintar-Signature-V1')), 403);

        $event = json_decode($body, true);
        abort_unless(is_array($event), 400);

        try {
            $sandbox->confirm($event);
        } catch (LockTimeoutException) {
            return response('', 503);
        }

        return response()->noContent();
    }
}
