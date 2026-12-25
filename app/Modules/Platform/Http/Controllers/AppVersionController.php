<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The version of the pages on the server now (the one Inertia sends with every page). A page left
 * open compares it with its own to tell that the system was updated (VersionBanner.vue).
 */
class AppVersionController
{
    public function __invoke(Request $request, HandleInertiaRequests $inertia): JsonResponse
    {
        return response()->json(['version' => $inertia->version($request)])->header('Cache-Control', 'no-store');
    }
}
