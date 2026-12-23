<?php

namespace App\Modules\Document\Actions;

use App\Modules\Document\Support\PhotoSlots;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Puts an uploaded photo in a slot of a record, replacing the photo that was there.
 */
class SavePhotoSlot
{
    /** $keepFile: the same upload goes to other records too, so it is copied instead of moved. */
    public function handle(HasMedia $model, int $slot, UploadedFile $file, bool $keepFile = false): Media
    {
        return DB::transaction(function () use ($model, $slot, $file, $keepFile) {
            PhotoSlots::find($model, $slot)?->delete();

            return $model->addMedia($file)
                ->preservingOriginal($keepFile)
                ->usingName(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME))
                ->withCustomProperties(['slot' => $slot])
                ->toMediaCollection(PhotoSlots::COLLECTION);
        });
    }
}
