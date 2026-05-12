<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Agency;
use App\Models\Site;

class AdminSiteController extends Controller
{
    public function index()
    {
        $sites = Site::with(['user', 'agency'])
            ->withCount('environments')
            ->latest()
            ->paginate(25);

        return view('admin.sites.index', compact('sites'));
    }

    public function agencies()
    {
        $agencies = Agency::with(['owner'])
            ->withCount('sites')
            ->latest()
            ->paginate(25);

        return view('admin.agencies.index', compact('agencies'));
    }
}
