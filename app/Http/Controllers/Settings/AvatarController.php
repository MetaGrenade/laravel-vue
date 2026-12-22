<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Support\Commerce\Catalogue\ImageRejected;
use App\Support\Members\Avatars;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * The member's picture, in Settings -> Profile: upload one, or remove it (docs/members.md#pictures).
 */
class AvatarController extends Controller
{
    public function update(Request $request, Avatars $avatars): RedirectResponse
    {
        $request->validate([
            'avatar' => ['required', 'file', 'max:'.Avatars::maxKilobytes()],
        ], [
            'avatar.required' => __('forms.avatar.required'),
            'avatar.file' => __('forms.avatar.required'),
            'avatar.uploaded' => __('forms.avatar.too_large', ['max' => $this->megabytes()]),
            'avatar.max' => __('forms.avatar.too_large', ['max' => $this->megabytes()]),
        ]);

        /** @var UploadedFile $file */
        $file = $request->file('avatar');

        try {
            $path = $avatars->store($file->getContent());
        } catch (ImageRejected $exception) {
            throw ValidationException::withMessages(['avatar' => $exception->getMessage()]);
        }

        $avatars->give($request->user(), $path);

        return to_route('profile.edit')->with('status', 'avatar-updated');
    }

    public function destroy(Request $request, Avatars $avatars): RedirectResponse
    {
        $avatars->remove($request->user());

        return to_route('profile.edit')->with('status', 'avatar-removed');
    }

    private function megabytes(): string
    {
        $megabytes = Avatars::maxKilobytes() / 1024;

        return rtrim(rtrim(number_format($megabytes, 1), '0'), '.');
    }
}
