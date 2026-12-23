<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CustomerFace;
use App\Services\Customers\FaceBook;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/** A customer's face photo: staff only, from the private disk, never cached by the browser. */
class CustomerFacePhotoController extends Controller
{
    public function __invoke(CustomerFace $face): Response
    {
        abort_unless(auth()->user()?->canAny(['transaction.view', 'profile.view']), 403);
        abort_unless($face->photo_path && Storage::disk(FaceBook::DISK)->exists($face->photo_path), 404);

        return Storage::disk(FaceBook::DISK)->response($face->photo_path, null, [
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
