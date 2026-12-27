<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AgencyDiscountApplication;
use App\Models\Site;
use App\Models\SupportTicket;
use App\Services\SupportAccess;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class AdminSupportController extends Controller
{
    public function index(Request $request): View
    {
        $queue = $request->string('queue')->toString();
        $queue = array_key_exists($queue, SupportTicket::QUEUES) || $queue === 'all' ? $queue : 'lifna';
        $counts = collect(SupportTicket::QUEUES)->map(fn (array $statuses): int => SupportTicket::whereIn('status', $statuses)->count());

        $tickets = SupportTicket::with(['user', 'site', 'assignedTo'])
            ->when($queue !== 'all', fn ($query) => $query->whereIn('status', SupportTicket::QUEUES[$queue] ?? []))
            ->orderByRaw("case priority when 'urgent' then 0 when 'high' then 1 when 'normal' then 2 else 3 end")
            ->when($queue === 'lifna', fn ($query) => $query->oldest(), fn ($query) => $query->latest())
            ->paginate(25)
            ->withQueryString();

        return view('admin.support.index', ['tickets' => $tickets, 'queue' => $queue, 'counts' => $counts]);
    }

    public function show(SupportTicket $ticket, SupportAccess $access): View
    {
        $ticket->load(['user', 'site', 'environment', 'replies.user', 'assignedTo']);

        return view('admin.support.show', [
            'ticket' => $ticket,
            'siteAccess' => $ticket->site instanceof Site ? $access->activeFor($ticket->site) : null,
        ]);
    }

    public function reply(Request $request, SupportTicket $ticket)
    {
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:5000'],
            'status' => ['required', 'in:open,in_progress,waiting_user,resolved,closed'],
        ]);

        $ticket->replies()->create([
            'user_id' => $request->user()->id,
            'message' => $validated['message'],
            'is_staff' => true,
        ]);

        $ticket->update(['status' => $validated['status']]);

        return back()->with('success', 'Reply sent.');
    }

    public function discountApplications(): View
    {
        $applications = AgencyDiscountApplication::with(['agency.owner', 'submittedBy'])
            ->where('status', 'pending')
            ->latest()
            ->paginate(20);

        return view('admin.support.discount-applications', ['applications' => $applications]);
    }

    public function reviewDiscountApplication(Request $request, AgencyDiscountApplication $application)
    {
        $validated = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'admin_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $application->update([
            'status' => $validated['decision'],
            'admin_notes' => $validated['admin_notes'] ?? null,
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
        ]);

        if ($validated['decision'] === 'approved') {
            $application->agency->update([
                'discount_status' => 'approved',
                'discount_percent' => 10.00,
            ]);
        } else {
            $application->agency->update(['discount_status' => 'rejected']);
        }

        return back()->with('success', 'Application ' . $validated['decision'] . '.');
    }
}
