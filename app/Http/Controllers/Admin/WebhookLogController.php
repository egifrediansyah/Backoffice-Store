<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\WebhookLog;
use Illuminate\Http\Request;
use Illuminate\View\View;

class WebhookLogController extends Controller
{
    public function index(Request $request): View
    {
        $logs = WebhookLog::query()
            ->when($request->filled('source'), fn ($q) => $q->where('source', $request->string('source')))
            ->latest()
            ->paginate(25)
            ->withQueryString();

        return view('admin.webhooks.index', compact('logs'));
    }
}
