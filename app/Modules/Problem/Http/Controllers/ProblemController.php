<?php

namespace App\Modules\Problem\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Change\Actions\ChangesOfProblem;
use App\Modules\Identity\Actions\UserNames;
use App\Modules\Identity\Actions\UsersWithPermission;
use App\Modules\Platform\Support\OpenAi;
use App\Modules\Problem\Actions\CommentOnProblem;
use App\Modules\Problem\Actions\LinkTickets;
use App\Modules\Problem\Actions\MoveProblem;
use App\Modules\Problem\Actions\SaveAnalysis;
use App\Modules\Problem\Actions\SaveProblem;
use App\Modules\Problem\Actions\SearchProblems;
use App\Modules\Problem\Actions\SuggestedProblems;
use App\Modules\Problem\Actions\SummariseTickets;
use App\Modules\Problem\Actions\UnlinkTicket;
use App\Modules\Problem\Http\Requests\AnalysisRequest;
use App\Modules\Problem\Http\Requests\MoveProblemRequest;
use App\Modules\Problem\Http\Requests\ProblemRequest;
use App\Modules\Problem\Models\Problem;
use App\Modules\Problem\Models\ProblemEvent;
use App\Modules\Problem\Support\ProblemWorkflow;
use App\Modules\Service\Actions\RepeatTickets;
use App\Modules\Service\Actions\TicketBriefs;
use App\Modules\Service\Support\TitlePriority;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ProblemController extends Controller
{
    public function __construct(private UserNames $userNames, private UsersWithPermission $usersWithPermission, private TicketBriefs $tickets) {}

    public function index(Request $request, SearchProblems $search, SuggestedProblems $suggested): Response
    {
        Gate::authorize('viewAny', Problem::class);

        $filters = SearchProblems::filtersFrom($request);
        $problems = $search->handle($request->user(), $filters)->withCount('ticketLinks')->paginate(20)->withQueryString();
        $names = $this->userNames->handle($problems->pluck('owner_id')->all());

        return Inertia::render('Problem/Index', [
            'problems' => $problems->through(fn (Problem $problem) => [
                ...$problem->only(['ulid', 'problem_no', 'title', 'priority', 'status']),
                'has_workaround' => filled($problem->workaround),
                'owner' => $names[$problem->owner_id] ?? null,
                'tickets_count' => (int) $problem->ticket_links_count,
                'created_at' => $problem->created_at->toIso8601String(),
            ]),
            'suggestions' => $suggested->handle($request->user()),
            'filters' => $filters,
            'statuses' => Problem::STATUSES,
            'priorities' => Problem::PRIORITIES,
            'can' => ['create' => $request->user()->can('create', Problem::class)],
        ]);
    }

    public function create(Request $request, RepeatTickets $repeats, SummariseTickets $summarise): Response
    {
        Gate::authorize('create', Problem::class);

        // From a ticket: it and the earlier ones of the same device come already picked.
        $user = $request->user();
        $ticket = $request->filled('ticket') ? ($this->tickets->handle($user, ['ulids' => [$request->string('ticket')->value()]])[0] ?? null) : null;

        $tickets = $ticket ? $this->tickets->handle($user, ['ids' => [$ticket['id'], ...$repeats->handle($ticket['id'])], 'limit' => 50]) : [];

        return Inertia::render('Problem/Form', [
            ...$this->formProps($request),
            'problem' => null,
            'presetTickets' => $tickets,
            'summary' => $tickets ? $summarise->handle($user, array_column($tickets, 'ulid')) : null,
        ]);
    }

    public function store(ProblemRequest $request, SaveProblem $save): RedirectResponse
    {
        $problem = $save->handle($request->user(), null, $request->validated());

        return redirect()->route('problem.problems.show', $problem)->with('success', __('problem.created', ['no' => $problem->problem_no]));
    }

    public function show(Request $request, Problem $problem, ChangesOfProblem $changes): Response
    {
        Gate::authorize('view', $problem);

        $user = $request->user();
        $ticketIds = $problem->ticketLinks()->pluck('ticket_id')->map(fn ($id) => (int) $id)->all();
        $visible = $this->tickets->handle($user, ['ids' => $ticketIds]);
        $canUpdate = $user->can('update', $problem);
        $search = $request->string('ticket_search')->trim()->value();

        return Inertia::render('Problem/Show', [
            'problem' => [
                ...$problem->only(['ulid', 'problem_no', 'title', 'description', 'priority', 'status', 'created_by_name',
                    'analysis_method', 'five_whys', 'root_cause', 'workaround', 'resolution']),
                'fishbone' => (object) $problem->fishbone,
                'owner' => $this->userNames->handle([$problem->owner_id])[$problem->owner_id] ?? null,
                'monitor_until' => $problem->monitor_until?->toDateString(),
                'is_known_error' => $problem->known_error_at !== null,
                ...collect(['known_error_at', 'closed_at', 'created_at'])->mapWithKeys(fn ($field) => [$field => $problem->{$field}?->toIso8601String()]),
            ],
            'tickets' => $visible,
            // Tied tickets the user may not see: only how many.
            'hiddenTickets' => count($ticketIds) - count($visible),
            'ticketOptions' => fn () => $canUpdate && $search !== '' ? $this->tickets->handle($user, ['search' => $search, 'exclude' => $ticketIds, 'limit' => 10]) : [],
            'changes' => $changes->handle($user, $problem->id),
            'events' => $problem->events()->orderByDesc('id')->get()->map(fn (ProblemEvent $event) => [
                ...$event->only(['id', 'type', 'from_status', 'to_status', 'body', 'user_name']),
                'at' => $event->created_at->toIso8601String(),
            ]),
            'actions' => $canUpdate ? ProblemWorkflow::actionsOf($problem) : [],
            'bones' => Problem::BONES,
            'can' => [
                'update' => $canUpdate && $problem->isActive(),
                'ai' => $visible !== [] && $user->can('create', Problem::class) && app(OpenAi::class)->offeredTo($user),
                'createChange' => $canUpdate && in_array($problem->status, Problem::FIXABLE, true) && $changes->canCreate($user),
            ],
        ]);
    }

    public function edit(Request $request, Problem $problem): Response
    {
        Gate::authorize('update', $problem);

        return Inertia::render('Problem/Form', [
            ...$this->formProps($request),
            'problem' => $problem->only(['ulid', 'problem_no', 'title', 'description', 'priority', 'owner_id']),
            'presetTickets' => [],
            'summary' => null,
        ]);
    }

    public function update(ProblemRequest $request, Problem $problem, SaveProblem $save): RedirectResponse
    {
        $save->handle($request->user(), $problem, $request->validated());

        return redirect()->route('problem.problems.show', $problem)->with('success', __('problem.saved'));
    }

    public function analysis(AnalysisRequest $request, Problem $problem, SaveAnalysis $save): RedirectResponse
    {
        $save->handle($request->user(), $problem, $request->validated() + ['analysis_method' => null, 'root_cause' => null, 'workaround' => null]);

        return back()->with('success', __('problem.saved'));
    }

    public function move(MoveProblemRequest $request, Problem $problem, MoveProblem $move): RedirectResponse
    {
        $move->handle($request->user(), $problem, $request->validated('action'), $request->safe()->except(['action', 'confirmed']));

        return back()->with('success', __('problem.saved'));
    }

    public function comment(Request $request, Problem $problem, CommentOnProblem $comment): RedirectResponse
    {
        // Whoever can see it may tell what they found on site.
        Gate::authorize('view', $problem);
        $data = $request->validate(['body' => ['required', 'string', 'max:5000']], [], __('problem.fields'));
        $comment->handle($request->user(), $problem, $data['body']);

        return back()->with('success', __('problem.commented'));
    }

    public function linkTicket(Request $request, Problem $problem, LinkTickets $link): RedirectResponse
    {
        Gate::authorize('update', $problem);
        abort_unless($problem->isActive(), 403);
        $data = $request->validate(['ticket' => ['required', 'string', 'size:26']], [], __('problem.fields'));
        $link->handle($request->user(), $problem, [$data['ticket']]);

        return back()->with('success', __('problem.saved'));
    }

    public function unlinkTicket(Request $request, Problem $problem, string $ticket, UnlinkTicket $unlink): RedirectResponse
    {
        Gate::authorize('update', $problem);
        abort_unless($problem->isActive(), 403);
        $unlink->handle($request->user(), $problem, $ticket);

        return back()->with('success', __('problem.saved'));
    }

    private function formProps(Request $request): array
    {
        $search = $request->string('ticket_search')->trim()->value();

        return [
            'priorities' => Problem::PRIORITIES,
            'titles' => array_keys(TitlePriority::map()),
            'can' => ['ai' => app(OpenAi::class)->offeredTo($request->user())],
            'owners' => $this->usersWithPermission->handle('problems.update')->sortBy('name')->map->only(['id', 'name'])->values(),
            'ticketOptions' => fn () => $search === '' ? [] : $this->tickets->handle($request->user(), ['search' => $search, 'limit' => 10]),
        ];
    }
}
