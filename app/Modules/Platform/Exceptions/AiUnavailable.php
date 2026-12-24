<?php

namespace App\Modules\Platform\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** The AI service gave no usable answer: the page says so, and the form is filled in by hand. */
class AiUnavailable extends RuntimeException
{
    public function render(): JsonResponse
    {
        return response()->json(['message' => __('ui.ai.unavailable')], 503);
    }
}
