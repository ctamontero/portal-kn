<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AccessLog;
use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AuditController extends Controller
{
    public function index(Request $request): View
    {
        $action = trim((string) $request->query('action', ''));
        $logs = AuditLog::with('actor')
            ->when($action !== '', fn ($q) => $q->where('action', 'like', $action.'%'))
            ->latest('id')->paginate(50)->withQueryString();

        return view('admin.audit.index', compact('logs', 'action'));
    }

    public function access(Request $request): View
    {
        $event = (string) $request->query('event', '');
        $logs = AccessLog::with('user')
            ->when($event !== '', fn ($q) => $q->where('event', $event))
            ->latest('id')->paginate(50)->withQueryString();

        return view('admin.audit.access', compact('logs', 'event'));
    }
}
