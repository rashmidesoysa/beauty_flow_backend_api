<?php

namespace App\Http\Concerns;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

trait HandlesImageUpload
{
    /**
     * Resolve the image path for create/update:
     *  - new file uploaded  -> store it (and delete the old one)
     *  - remove_image=true  -> delete the old one, return null
     *  - otherwise          -> keep the existing path
     */
    protected function resolveImage(Request $request, string $folder, ?string $existing = null, string $field = 'image'): ?string
    {
        if ($request->hasFile($field)) {
            $this->deleteImage($existing);

            return $request->file($field)->store($folder, 'public');
        }

        if ($request->boolean('remove_image')) {
            $this->deleteImage($existing);

            return null;
        }

        return $existing;
    }

    protected function deleteImage(?string $path): void
    {
        if ($path && Storage::disk('public')->exists($path)) {
            Storage::disk('public')->delete($path);
        }
    }
}
