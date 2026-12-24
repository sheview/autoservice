<?php

namespace App\Modules\Change\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Change\Actions\ChangeFormHelp;
use App\Modules\Change\Actions\MoveChange;
use App\Modules\Change\Actions\SaveChange;
use App\Modules\Change\Actions\SearchChanges;
use App\Modules\Change\Actions\SuggestedChanges;
use App\Modules\Change\Http\Requests\ChangeForm;
use App\Modules\Change\Http\Requests\MoveChangeRequest;
use App\Modules\Change\Models\ChangeRequest;
use App\Modules\Change\Models\ChangeRequestEvent;
use App\Modules\Change\Support\ChangeWorkflow;
use App\Modules\Identity\Actions\UserNames;
use App\Modules\Identity\Actions\UsersWithPermission;
use App\Modules\Problem\Actions\ProblemBrief;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ChangeController extends Controller
{
    public function __construct(private UserNames $userNames, private UsersWithPermission $usersWithPermission, private ProblemBrief $problemBrief) {}

    public function index(Request $request, SearchChanges $search, SuggestedChanges $suggested): Response
    {
        Gate::authorize('viewAny', ChangeRequest::class);

        $filters = SearchChanges::filtersFrom($request);
        $changes = $search->handle($request->user(), $filters)->paginate(20)->withQueryString();
        $names = $this->userNames->handle($changes->pluck('implementer_id')->all());

        return Inertia::render('Change/Index', [
            'changes' => $changes->through(fn (ChangeRequest $change) => [
                ...$change->only(['ulid', 'change_no', 'title', 'type', 'risk', 'status', 'result']),
                'implementer' => $names[$change->implementer_id] ?? null,
                'planned_start_at' => $change->planned_start_at->toIso8601String(),
            ]),
            'suggestions' => $suggested->handle($request->user()),
            'filters' => $filters,
            'statuses' => ChangeRequest::STATUSES,
            'types' => ChangeRequest::TYPES,
            'risks' => ChangeRequest::RISKS,
            'can' => ['create' => $request->user()->can('create', ChangeRequest::class)],
        ]);
    }

    public function create(Request $request, ChangeFormHelp $help): Response
    {
        Gate::authorize('create', ChangeRequest::class);

        $problem = $request->filled('problem') ? $this->problemBrief->handle($request->user(), $request->string('problem')->value()) : null;

        return Inertia::render('Change/Form', [
            ...$this->formProps(), ...$help->handle($request->user()), 'change' => null, 'problem' => ($problem['fixable'] ?? false) ? $problem : null,
        ]);
    }

    public function store(ChangeForm $request, SaveChange $save): RedirectResponse
    {
        $change = $save->handle($request->user(), null, $request->changeData());

        return redirect()->route('change.changes.show', $change)->with('success', __('change.created', ['no' => $change->change_no]));
    }

    public function show(Request $request, ChangeRequest $change): Response
    {
        Gate::authorize('view', $change);

        $user = $request->user();

        return Inertia::render('Change/Show', [
            'change' => [
                ...$change->only(['ulid', 'change_no', 'title', 'type', 'risk', 'status', 'reason', 'impact', 'plan', 'rollback_plan',
                    'created_by_name', 'approved_by_name', 'result', 'result_note']),
                'implementer' => $this->userNames->handle([$change->implementer_id])[$change->implementer_id] ?? null,
                ...collect(['planned_start_at', 'planned_end_at', 'approved_at', 'started_at', 'finished_at', 'closed_at', 'created_at'])
                    ->mapWithKeys(fn ($field) => [$field => $change->{$field}?->toIso8601String()]),
            ],
            'problem' => $change->problem_id ? $this->problemBrief->handle($user, $change->problem_id) : null,
            'events' => $change->events()->orderByDesc('id')->get()->map(fn (ChangeRequestEvent $event) => [
                ...$event->only(['id', 'type', 'from_status', 'to_status', 'body', 'user_name']),
                'at' => $event->created_at->toIso8601String(),
            ]),
            'actions' => ChangeWorkflow::actionsOf($change, $user),
            'results' => ChangeRequest::RESULTS,
            // They may approve, but not this one: they asked for it.
            'waitsForOthers' => $change->status === ChangeRequest::STATUS_PENDING && $change->created_by === $user->id,
            'can' => ['edit' => $change->status === ChangeRequest::STATUS_DRAFT && $user->can('update', $change)],
        ]);
    }

    public function edit(ChangeRequest $change): Response
    {
        Gate::authorize('update', $change);
        abort_unless($change->status === ChangeRequest::STATUS_DRAFT, 403);

        return Inertia::render('Change/Form', [
            ...$this->formProps(),
            'change' => [
                ...$change->only(['ulid', 'change_no', 'title', 'type', 'risk', 'reason', 'impact', 'plan', 'rollback_plan', 'implementer_id']),
                'planned_start_at' => $change->planned_start_at->format('Y-m-d\TH:i'),
                'planned_end_at' => $change->planned_end_at->format('Y-m-d\TH:i'),
            ],
            'problem' => null,
            // Only a new one is filled in.
            'templates' => [],
            'problems' => [],
            'startAt' => '',
        ]);
    }

    public function update(ChangeForm $request, ChangeRequest $change, SaveChange $save): RedirectResponse
    {
        $save->handle($request->user(), $change, $request->changeData());

        return redirect()->route('change.changes.show', $change)->with('success', __('change.saved'));
    }

    public function move(MoveChangeRequest $request, ChangeRequest $change, MoveChange $move): RedirectResponse
    {
        $move->handle($request->user(), $change, $request->validated('action'), $request->safe()->except('action'));

        return back()->with('success', __('change.saved'));
    }

    private function formProps(): array
    {
        return [
            'types' => ChangeRequest::TYPES,
            'risks' => ChangeRequest::RISKS,
            'people' => $this->usersWithPermission->handle('changes.update')->sortBy('name')->map->only(['id', 'name'])->values(),
        ];
    }
}
