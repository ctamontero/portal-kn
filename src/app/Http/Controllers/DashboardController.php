<?php

namespace App\Http\Controllers;

use App\Models\AccessLog;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(Request $request): View
    {
        $user = $request->user();
        $stats = null;
        if ($user->hasPermission('users.view')) {
            $stats = [
                'users_active' => User::where('is_active', true)->count(),
                'users_inactive' => User::where('is_active', false)->count(),
                'failed_24h' => AccessLog::where('event', AccessLog::FAILED)->where('created_at', '>=', now()->subDay())->count(),
                'changes_7d' => AuditLog::where('created_at', '>=', now()->subDays(7))->count(),
            ];
        }

        $people = null;
        if ($user->hasPermission('employees.view')) {
            $people = [
                'active' => Employee::where('status', 'active')->count(),
                'without_user' => Employee::where('status', 'active')->whereDoesntHave('user')->count(),
                'sicf_pending' => Employee::where('status', 'active')->whereNull('sicf_employee_id')->count(),
            ];
        }

        $orders = null;
        if ($user->hasPermission('orders.view')) {
            $orders = [
                'open' => WorkOrder::open()->count(),
                'overdue' => WorkOrder::overdue()->count(),
                'unassigned' => WorkOrder::where('status', 'pending')->count(),
                'done_today' => WorkOrder::where('status', 'completed')->where('completed_at', '>=', today())->count(),
            ];
        } elseif ($user->hasPermission('orders.own') && $user->employee_id) {
            $orders = ['mine' => WorkOrder::open()->where('assigned_employee_id', $user->employee_id)->count()];
        }

        return view('dashboard', ['stats' => $stats, 'people' => $people, 'orders' => $orders]);
    }
}
