<?php

namespace App\Modules\Platform\Http\Requests;

use App\Modules\Platform\Support\OpenAi;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/** What someone tells the AI: words, pictures (a name plate, a chat, a paper form), or both. */
class AiDraftRequest extends FormRequest
{
    public const MAX_IMAGES = 4;

    private const MAX_KB = 2048;

    public function authorize(OpenAi $ai): bool
    {
        return $ai->offeredTo($this->user());
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'text' => ['nullable', 'required_without:images', 'string', 'min:5', 'max:3000'],
            'images' => ['nullable', 'array', 'max:'.self::MAX_IMAGES],
            'images.*' => ['file', 'mimes:jpg,jpeg,png', 'max:'.self::MAX_KB],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['text' => __('ui.ai.text'), 'images' => __('ui.photos.field'), 'images.*' => __('ui.photos.field')];
    }

    public function text(): string
    {
        return (string) $this->validated('text');
    }

    /** @return list<UploadedFile> */
    public function images(): array
    {
        return array_values($this->file('images', []));
    }
}
