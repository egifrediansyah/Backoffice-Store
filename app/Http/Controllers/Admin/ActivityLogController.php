<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ActivityLogController extends Controller
{
    public function index(Request $request): View
    {
        $logs = ActivityLog::query()
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', (int) $request->input('user_id')))
            ->when($request->filled('action'), fn ($q) => $q->where('action', $request->string('action')->toString()))
            ->when($request->filled('search'), function ($q) use ($request): void {
                $term = '%'.mb_strtolower($request->string('search')->trim()->toString()).'%';
                $q->where(function ($sub) use ($term): void {
                    $sub->whereRaw("LOWER(COALESCE(description, '')) LIKE ?", [$term])
                        ->orWhereRaw("LOWER(COALESCE(user_name, '')) LIKE ?", [$term])
                        ->orWhereRaw("LOWER(COALESCE(subject_id, '')) LIKE ?", [$term]);
                });
            })
            ->latest('id')
            ->paginate(30)
            ->withQueryString();

        $users = User::query()->orderBy('name')->get(['id', 'name', 'email']);
        $actions = ActivityLog::query()->distinct()->orderBy('action')->pluck('action');

        return view('admin.audit-logs.index', compact('logs', 'users', 'actions'));
    }
}
