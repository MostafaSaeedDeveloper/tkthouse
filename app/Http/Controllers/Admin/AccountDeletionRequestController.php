<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AccountDeletionStatus;
use App\Http\Controllers\Controller;
use App\Models\AccountDeletionRequest;
use App\Services\Account\AccountDeletionAnalyzer;
use App\Services\Account\AccountDeletionWorkflow;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/**
 * Customers → Account deletion requests. Viewing needs account-deletions.view; every action needs
 * account-deletions.process (enforced by the routes). The rules themselves live in AccountDeletionWorkflow.
 */
class AccountDeletionRequestController extends Controller
{
    private const SORTS = ['created_at', 'status', 'processed_at', 'id'];

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'string', 'in:open,'.implode(',', array_column(AccountDeletionStatus::cases(), 'value'))],
            'source' => ['nullable', 'string', 'in:web,android,ios,app'],
            'overdue' => ['nullable', 'boolean'],
            'sort' => ['nullable', 'string', 'in:'.implode(',', self::SORTS)],
            'dir' => ['nullable', 'string', 'in:asc,desc'],
        ]);
        $days = (int) config('account_deletion.handling_days', 30);

        $query = AccountDeletionRequest::query()->with(['user:id,name,email', 'reviewer:id,name']);

        if (filled($filters['search'] ?? null)) {
            $term = trim($filters['search']);
            $query->where(function ($q) use ($term) {
                if (preg_match('/^(?:DEL-)?0*(\d+)$/i', $term, $m)) {
                    $q->orWhere('id', (int) $m[1]);
                }
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';
                $q->orWhere('email', 'like', $like)
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $like)->orWhere('email', 'like', $like));
            });
        }
        match ($filters['status'] ?? null) {
            null, '' => null,
            'open' => $query->open(),
            default => $query->where('status', $filters['status']),
        };
        match ($filters['source'] ?? null) {
            'web' => $query->where('source', AccountDeletionRequest::SOURCE_WEB),
            'android', 'ios' => $query->where('source', AccountDeletionRequest::SOURCE_APP)->where('platform', $filters['source']),
            'app' => $query->where('source', AccountDeletionRequest::SOURCE_APP)->whereNull('platform'),
            default => null,
        };
        if (! empty($filters['overdue'])) {
            $query->open()->where('created_at', '<=', now()->subDays($days));
        }

        $sort = $filters['sort'] ?? 'created_at';
        $dir = $filters['dir'] ?? 'desc';
        $requests = $query->orderBy($sort, $dir)->orderByDesc('id')->paginate(25)->withQueryString();

        $counts = AccountDeletionRequest::query()->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');

        return view('admin.account-deletions.index', [
            'requests' => $requests,
            'counts' => $counts,
            'overdue' => AccountDeletionRequest::query()->open()->where('created_at', '<=', now()->subDays($days))->count(),
            'days' => $days,
            'sort' => $sort,
            'dir' => $dir,
        ]);
    }

    public function show(AccountDeletionRequest $deletion, AccountDeletionAnalyzer $analyzer): View
    {
        $deletion->load(['user:id,name,email,phone,is_active,created_at,email_verified_at', 'reviewer:id,name', 'decider:id,name', 'events.actor:id,name']);

        return view('admin.account-deletions.show', [
            'deletion' => $deletion,
            // Account numbers are only meaningful while the data still exists; after completion the stored result is shown.
            'summary' => $deletion->status === AccountDeletionStatus::Completed ? null : $analyzer->summary($deletion),
            'matrix' => AccountDeletionAnalyzer::matrix(),
            'canProcess' => (bool) request()->user()?->can('account-deletions.process'),
            'days' => (int) config('account_deletion.handling_days', 30),
        ]);
    }

    public function start(Request $request, AccountDeletionRequest $deletion, AccountDeletionWorkflow $workflow): RedirectResponse
    {
        $workflow->startReview($deletion, $request->user(), $request->ip());

        return back()->with('success', 'You are now reviewing '.$deletion->reference().'.');
    }

    public function takeOver(Request $request, AccountDeletionRequest $deletion, AccountDeletionWorkflow $workflow): RedirectResponse
    {
        $workflow->takeOver($deletion, $request->user(), (string) $request->input('note'), $request->ip());

        return back()->with('success', 'You took over '.$deletion->reference().'.');
    }

    public function note(Request $request, AccountDeletionRequest $deletion, AccountDeletionWorkflow $workflow): RedirectResponse
    {
        $workflow->addNote($deletion, $request->user(), (string) $request->input('note'), $request->ip());

        return back()->with('success', 'Note added.');
    }

    public function hold(Request $request, AccountDeletionRequest $deletion, AccountDeletionWorkflow $workflow): RedirectResponse
    {
        $data = $request->validate(['hold_reason' => ['required', 'string', 'max:2000'], 'follow_up_at' => ['nullable', 'date']]);
        $workflow->putOnHold($deletion, $request->user(), $data['hold_reason'], filled($data['follow_up_at'] ?? null) ? Carbon::parse($data['follow_up_at'])->endOfDay() : null, $request->ip());

        return back()->with('success', 'The request is on hold and the customer was told why.');
    }

    public function clearHold(Request $request, AccountDeletionRequest $deletion, AccountDeletionWorkflow $workflow): RedirectResponse
    {
        $workflow->clearHold($deletion, $request->user(), $request->ip());

        return back()->with('success', 'Hold cleared.');
    }

    public function reject(Request $request, AccountDeletionRequest $deletion, AccountDeletionWorkflow $workflow): RedirectResponse
    {
        $workflow->reject($deletion, $request->user(), (string) $request->input('decision_code'), (string) $request->input('decision_note'), $request->ip());

        return back()->with('success', $deletion->reference().' was closed without deletion. The customer was e-mailed the reason and how to appeal.');
    }

    public function complete(Request $request, AccountDeletionRequest $deletion, AccountDeletionWorkflow $workflow): RedirectResponse
    {
        $request->validate(['acknowledge' => ['accepted']], ['acknowledge.accepted' => 'Tick the box to confirm you checked the request.']);
        $workflow->complete($deletion, $request->user(), (string) $request->input('confirmation'), $request->ip());

        return back()->with('success', $deletion->reference().' is completed: personal data was erased or anonymised, and the customer will be e-mailed.');
    }
}
