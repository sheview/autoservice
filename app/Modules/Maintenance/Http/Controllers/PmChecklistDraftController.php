<?php

namespace App\Modules\Maintenance\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Maintenance\Actions\DraftChecklistWithAi;
use App\Modules\Maintenance\Models\PmChecklist;
use App\Modules\Platform\Http\Requests\AiDraftRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/** The fields of a PM template drafted by AI (JSON, for Maintenance/Checklists/Form.vue). */
class PmChecklistDraftController extends Controller
{
    public function __invoke(AiDraftRequest $request, DraftChecklistWithAi $draft): JsonResponse
    {
        Gate::authorize('create', PmChecklist::class);

        return response()->json($draft->handle($request->user(), $request->text(), $request->images()));
    }
}
