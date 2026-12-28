<?php

namespace App\Http\Controllers;

use App\Models\SupportTicket;
use App\Notifications\SupportTicketCreatedNotification;
use App\Services\Support\HelpArticles;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;

class SupportTicketController extends Controller
{
    public function __construct(private readonly HelpArticles $articles) {}

    public function index(Request $request): View
    {
        $tickets = $request->user()->supportTickets()->with(['site:id,name', 'latestReply.user:id,name'])->latest()->paginate(15);

        return view('support.index', ['tickets' => $tickets, 'categories' => $this->articles->byCategory()]);
    }

    public function create(Request $request): View
    {
        $siteId = $request->query('site_id');
        $envId = $request->query('environment_id');
        $type = $request->query('type', 'general');
        $subject = mb_substr($request->string('subject')->toString(), 0, 255);
        $sites = $request->user()->sites()->with(['environments:id,site_id,name,slug,branch,url,type'])->get(['id', 'name', 'slug']);

        return view('support.create', [
            'sites' => $sites,
            'siteId' => $siteId,
            'envId' => $envId,
            'type' => $type,
            'subject' => $subject,
            'articles' => $this->articles->all(),
            'suggestions' => $this->articles->suggestionMap(),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'message' => ['required', 'string', 'max:5000'],
            'type' => ['required', 'in:extend_free_period,agency_discount,billing_issue,deploy_issue,domain_issue,general'],
            'site_id' => ['nullable', 'exists:sites,id'],
            'environment_id' => ['nullable', 'exists:environments,id'],
        ]);

        // Ensure user owns the site / env
        if (! empty($validated['site_id'])) {
            $request->user()->sites()->findOrFail($validated['site_id']);
        }
        if (! empty($validated['environment_id'])) {
            $env = \App\Models\Environment::with('site')->findOrFail($validated['environment_id']);
            if ($env->site->user_id !== $request->user()->id) {
                abort(403);
            }
            // Auto-fill site_id from env if not provided
            $validated['site_id'] ??= $env->site_id;
        }

        $ticket = $request->user()->supportTickets()->create($validated);

        Notification::route('mail', config('lifna.support.notification_email'))
            ->notify(new SupportTicketCreatedNotification($ticket->load(['user', 'site', 'environment'])));

        return redirect()->route('support.show', $ticket->id)
            ->with('success', "Ticket {$ticket->reference} created.");
    }

    public function show(Request $request, SupportTicket $ticket): View
    {
        $this->authorize('view', $ticket);
        $ticket->load(['replies.user', 'site', 'environment', 'user']);

        return view('support.show', ['ticket' => $ticket]);
    }

    public function reply(Request $request, SupportTicket $ticket)
    {
        $this->authorize('view', $ticket);

        $validated = $request->validate([
            'message' => ['required', 'string', 'max:5000'],
        ]);

        $ticket->replies()->create([
            'user_id' => $request->user()->id,
            'message' => $validated['message'],
            'is_staff' => $request->user()->isAdmin(),
        ]);

        if (! $request->user()->isAdmin() && $ticket->status === 'waiting_user') {
            $ticket->update(['status' => 'in_progress']);
        }

        return back()->with('success', 'Reply sent.');
    }
}
