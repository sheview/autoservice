<?php

namespace App\Modules\Platform\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Platform\Exceptions\AiUnavailable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The client of OpenAI (Responses API), the only way the app asks an AI: instructions and what a person
 * typed or pictured go in, an answer in the shape of a JSON schema comes out. It only ever drafts: a person checks
 * the form and saves it. Nothing is kept at OpenAI for later calls (store: false); here the activity log
 * keeps who asked, for what and the tokens used, not the text or pictures.
 */
class OpenAi
{
    public const MODULE = 'ai';

    public function __construct(private Modules $modules) {}

    /** Whether the user may be offered AI: switched on for the company, a key set, our own staff. */
    public function offeredTo(User $user): bool
    {
        return $user->customer_id === null && filled(config('services.openai.key')) && $this->modules->enabled(self::MODULE);
    }

    /**
     * @param  string  $feature  what it is for, a short key ("ticket_draft")
     * @param  array<string, mixed>  $properties  JSON schema of each field; all are required, "nullable" ones may be null
     * @param  list<UploadedFile>  $images  jpg or png
     * @return array<string, mixed>
     *
     * @throws AiUnavailable
     */
    public function ask(User $user, string $feature, string $instructions, string $input, array $properties, array $images = []): array
    {
        try {
            $content = [['type' => 'input_text', 'text' => $input !== '' ? $input : '(No text: see the pictures.)']];
            foreach ($images as $image) {
                $content[] = ['type' => 'input_image', 'detail' => 'high',
                    'image_url' => 'data:'.$image->getMimeType().';base64,'.base64_encode($image->getContent())];
            }
            $answer = Http::withToken((string) config('services.openai.key'))
                ->timeout((int) config('services.openai.timeout'))
                ->connectTimeout(10)
                ->acceptJson()
                ->post('https://api.openai.com/v1/responses', [
                    'model' => config('services.openai.model'),
                    'instructions' => $instructions,
                    'input' => [['role' => 'user', 'content' => $content]],
                    'reasoning' => ['effort' => 'low'],
                    'max_output_tokens' => 12000,
                    'store' => false,
                    'text' => ['format' => ['type' => 'json_schema', 'name' => $feature, 'strict' => true, 'schema' => self::object($properties)]],
                ])->throw()->json();

            $text = collect($answer['output'] ?? [])->where('type', 'message')->flatMap(fn (array $message) => $message['content'] ?? [])
                ->where('type', 'output_text')->implode('text', '');
            $result = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
            if (($answer['status'] ?? null) !== 'completed' || ! is_array($result)) {
                throw new AiUnavailable('OpenAI answered with status '.($answer['status'] ?? '-'));
            }
        } catch (Throwable $e) {
            report($e);

            throw new AiUnavailable(previous: $e);
        }

        activity()->causedBy($user)->event('ai_used')
            ->withProperties(['feature' => $feature, 'model' => $answer['model'] ?? null, 'images' => count($images),
                'input_tokens' => $answer['usage']['input_tokens'] ?? null, 'output_tokens' => $answer['usage']['output_tokens'] ?? null])
            ->log(__("ui.ai.log.{$feature}"));

        return $result;
    }

    /**
     * An object as strict schemas want it: every property required, no others.
     *
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    public static function object(array $properties): array
    {
        return ['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties), 'additionalProperties' => false];
    }

    /** @return array<string, mixed> a text field that may be null */
    public static function text(string $description): array
    {
        return ['type' => ['string', 'null'], 'description' => $description];
    }
}
