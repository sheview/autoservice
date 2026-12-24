<?php

namespace App\Modules\Service\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Platform\Http\Requests\AiDraftRequest;
use App\Modules\Service\Actions\DraftTicketWithAi;
use App\Modules\Service\Models\Ticket;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/** The open-ticket form filled in by AI from what was told (JSON, for Service/Tickets/Create.vue). */
class TicketDraftController extends Controller
{
    public function __invoke(AiDraftRequest $request, DraftTicketWithAi $draft): JsonResponse
    {
        Gate::authorize('create', Ticket::class);

        return response()->json($draft->handle($request->user(), $request->text(), $request->images()));
    }
}
