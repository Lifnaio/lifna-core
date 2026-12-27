<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BillingDeal;
use App\Models\Team;
use App\Models\User;
use App\Services\BillingDealService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;

class AdminBillingDealController extends Controller
{
    public function __construct(private readonly BillingDealService $deals) {}

    public function index(Request $request): View
    {
        $with = ['dealable', 'createdBy', 'endedBy'];

        return view('admin.billing-deals.index', [
            'active' => BillingDeal::query()->active()->with($with)->latest('id')->get(),
            'history' => BillingDeal::query()
                ->where(fn ($query) => $query->whereNotNull('ended_at')->orWhere('ends_at', '<=', now()))
                ->with($with)->latest('updated_at')->paginate(25),
            'customers' => User::query()->orderBy('email')->limit(500)->pluck('email'),
            'teams' => Team::query()->orderBy('slug')->limit(500)->pluck('slug'),
            'prefill' => $request->only(['target_type', 'target']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'target_type' => ['required', Rule::in(['customer', 'team'])],
            'target' => ['required', 'string', 'max:255'],
            'kind' => ['required', Rule::in(BillingDeal::KINDS)],
            'percent_off' => ['nullable', 'required_if:kind,percent', 'numeric', 'gt:0', 'lt:100'],
            'amount_off' => ['nullable', 'required_if:kind,fixed', 'numeric', 'gt:0', 'max:10000'],
            'duration' => ['required', Rule::in(['forever', 'months', 'until'])],
            'months' => ['nullable', 'required_if:duration,months', 'integer', 'between:1,60'],
            'until' => ['nullable', 'required_if:duration,until', 'date', 'after:today'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $target = $this->findTarget($data['target_type'], trim((string) $data['target']));
        $admin = $request->user();
        abort_unless($admin instanceof User, 403);

        $deal = $this->deals->give($target, [
            'kind' => $data['kind'],
            'percent_off' => $data['percent_off'] ?? null,
            'amount_off_pence' => isset($data['amount_off']) ? (int) round((float) $data['amount_off'] * 100) : null,
            'reason' => $data['reason'],
            'ends_at' => match ($data['duration']) {
                'months' => now()->addMonths((int) $data['months']),
                'until' => Carbon::parse($data['until'])->endOfDay(),
                default => null,
            },
        ], $admin);

        return redirect()->route('admin.billing-deals')
            ->with('success', "{$deal->label()} given to {$deal->targetName()}.");
    }

    public function end(Request $request, BillingDeal $deal): RedirectResponse
    {
        $admin = $request->user();
        $this->deals->end($deal, $admin instanceof User ? $admin : null);

        return redirect()->back(fallback: route('admin.billing-deals'))
            ->with('success', "{$deal->label()} for {$deal->targetName()} has ended. Their sites are back on standard billing.");
    }

    /** A deal on one site, from before discounts belonged to accounts, becomes a deal on whoever owns the site. */
    public function move(Request $request, BillingDeal $deal): RedirectResponse
    {
        $admin = $request->user();
        abort_unless($admin instanceof User, 403);
        try {
            $moved = $this->deals->moveToAccount($deal, $admin);
        } catch (InvalidArgumentException $e) {
            return to_route('admin.billing-deals')->with('error', $e->getMessage());
        }

        return to_route('admin.billing-deals')->with('success', "{$moved->label()} now belongs to {$moved->targetName()} and covers all their sites and their plan.");
    }

    private function findTarget(string $type, string $target): User|Team
    {
        $found = match ($type) {
            'customer' => User::query()->where('email', $target)->first(),
            default => Team::query()->where('slug', $target)->first(),
        };

        if ($found === null) {
            throw ValidationException::withMessages(['target' => "No {$type} matches “{$target}”."]);
        }

        return $found;
    }
}
