<?php

namespace App\Http\Controllers;

use App\Models\EmailCampaign;
use App\Models\EmailCampaignRecipient;
use App\Services\Email\EmailCampaignRecovery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class EmailCampaignRecoveryController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless($request->user()?->isAdmin(), 403);

        return view('email.recovery-index', [
            'campaigns' => EmailCampaign::query()->with('lists.event')
                ->whereIn('status', [EmailCampaign::STATUS_FAILED, EmailCampaign::STATUS_SENDING, EmailCampaign::STATUS_SCHEDULED])
                ->latest()->paginate(25),
        ]);
    }

    public function show(Request $request, EmailCampaign $campaign): View
    {
        abort_unless($request->user()?->isAdmin(), 403);

        return view('email.show', [
            'campaign' => $campaign->load(['lists', 'stats']),
            'recipients' => $campaign->recipients()->latest('id')->paginate(25),
            'canRecover' => true,
            'campaignRoutePrefix' => 'email.recovery',
            'backUrl' => route('email.recovery.index'),
        ]);
    }

    public function reviewRecipient(Request $request, EmailCampaign $campaign, EmailCampaignRecipient $recipient, EmailCampaignRecovery $recovery): RedirectResponse
    {
        abort_unless($request->user()?->isAdmin(), 403);
        $data = $request->validate(['decision' => ['required', 'in:accepted,not_sent,skip']]);
        $recovery->resolve($campaign, $recipient, $data['decision'], $request->user());

        return redirect()->route('email.recovery.show', $campaign);
    }

    public function markWorkerStopped(Request $request, EmailCampaign $campaign, EmailCampaignRecovery $recovery): RedirectResponse
    {
        abort_unless($request->user()?->isAdmin(), 403);
        $request->validate(['worker_stopped' => ['accepted']]);
        $recovery->markWorkerStopped($campaign, $request->user());

        return redirect()->route('email.recovery.show', $campaign);
    }

    public function resume(Request $request, EmailCampaign $campaign, EmailCampaignRecovery $recovery): RedirectResponse
    {
        abort_unless($request->user()?->isAdmin(), 403);
        $recovery->resume($campaign, $request->user());

        return redirect()->route('email.recovery.show', $campaign);
    }

    public function requeue(Request $request, EmailCampaign $campaign, EmailCampaignRecovery $recovery): RedirectResponse
    {
        abort_unless($request->user()?->isAdmin(), 403);
        $recovery->requeue($campaign, $request->user());

        return redirect()->route('email.recovery.show', $campaign);
    }
}
