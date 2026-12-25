<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\TeamRole;
use App\Http\Controllers\Controller;
use App\Models\Team;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdminTeamController extends Controller
{
    public function index(Request $request): View
    {
        $search = mb_substr(trim($request->string('q')->toString()), 0, 100);
        $discounted = $request->boolean('discounted');

        $teams = Team::query()
            ->withCount(['members', 'sites'])
            ->with(['activeBillingDeals', 'members' => fn ($query) => $query->wherePivot('role', TeamRole::Owner->value)])
            ->when($search !== '', fn ($query) => $query->where(fn ($inner) => $inner
                ->where('name', 'like', '%' . $search . '%')
                ->orWhere('slug', 'like', '%' . $search . '%')
                ->orWhereHas('members', fn ($member) => $member->where('email', 'like', '%' . $search . '%'))))
            ->when($discounted, fn ($query) => $query->whereHas('activeBillingDeals'))
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString();

        return view('admin.teams.index', ['teams' => $teams, 'search' => $search, 'discounted' => $discounted]);
    }
}
