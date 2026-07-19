<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AgencyDiscountApplication;
use App\Models\SupportTicket;
use Illuminate\Http\Request;

class AdminSupportController extends Controller
{
    public function index()
    {
        $tickets = SupportTicket::with(['user', 'site', 'assignedTo'])
            ->orderBy('priority', 'desc')
            ->latest()
            ->paginate(25);

        return view('admin.support.index', ['tickets' => $tickets]);
    }

    public function show(SupportTicket $ticket)
    {
        $ticket->load(['user', 'site', 'replies.user', 'assignedTo']);

        return view('admin.support.show', ['ticket' => $ticket]);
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

    public function discountApplications()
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
