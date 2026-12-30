<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Support\ExamAnalytics;
use App\Support\StaffDashboard;
use Illuminate\Http\Request;
use Illuminate\View\View;

class StaffDashboardController extends Controller
{
    public function show(Request $request): View
    {
        $user = $request->user();

        abort_unless($user->role && $user->is_active, 403, 'You do not have access to this page.');

        return view('staff.dashboard', ['user' => $user, 'dashboard' => new StaffDashboard($user, ExamAnalytics::fromRequest($request))]);
    }
}
