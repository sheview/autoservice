<?php

namespace App\Modules\Problem\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Platform\Support\OpenAi;
use App\Modules\Problem\Actions\AnalyseTicketsWithAi;
use App\Modules\Problem\Actions\SummariseTickets;
use App\Modules\Problem\Http\Requests\AnalyseTicketsRequest;
use Illuminate\Http\JsonResponse;

/** The problem's fields worked out from its tickets (JSON, for the problem pages); saves nothing. */
class ProblemAnalysisController extends Controller
{
    public function summary(AnalyseTicketsRequest $request, SummariseTickets $summarise): JsonResponse
    {
        return response()->json($summarise->handle($request->user(), $request->validated('tickets')) ?? (object) []);
    }

    public function ai(AnalyseTicketsRequest $request, AnalyseTicketsWithAi $analyse, OpenAi $ai): JsonResponse
    {
        abort_unless($ai->offeredTo($request->user()), 403);

        return response()->json($analyse->handle($request->user(), $request->validated('tickets')));
    }
}
