<?php

namespace App\Http\Controllers;

use App\Services\Customers\FaceBook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The tablet's camera, live on the staff's screen while they capture a
 * customer's face (Customers → a customer → Capture face → a tablet).
 *
 *   tablet → frame()   a small JPEG every moment; the answer says "capture now" / "stop"
 *   staff  → view()    the newest frame and what the tablet sees (far, turned …)
 */
class FaceLiveController extends Controller
{
    /** Biggest frame accepted (a 320 px JPEG is ~15–30 KB). */
    protected const MAX = 250_000;

    public function frame(Request $request): JsonResponse
    {
        $tablet = (int) auth()->id();
        $ask = FaceBook::tabletAsk($tablet);
        if (! $ask || ! hash_equals($ask['token'], (string) $request->input('token'))) {
            return response()->json(['stop' => true]);
        }
        $frame = (string) $request->input('frame');
        if (str_starts_with($frame, 'data:image/jpeg;base64,') && strlen($frame) <= self::MAX) {
            $state = mb_substr((string) $request->input('state'), 0, 40) ?: null;
            FaceBook::putFrame($tablet, $frame, $state);
        }

        return response()->json(['shoot' => FaceBook::shooting($tablet)]);
    }

    public function view(int $tablet): JsonResponse
    {
        abort_unless(auth()->user()?->canAny(['profile.edit', 'transaction.manage']), 403);
        $ask = FaceBook::tabletAsk($tablet);
        // Only who asked sees it.
        if (! $ask || (int) $ask['by'] !== (int) auth()->id()) {
            return response()->json(['gone' => true]);
        }
        $f = FaceBook::frame($tablet);

        return response()->json([
            'frame' => $f['frame'] ?? null,
            'state' => $f['state'] ?? null,
            'age' => $f ? max(0, now()->getTimestampMs() - (int) $f['at']) : null,
            'shooting' => FaceBook::shooting($tablet),
        ])->header('Cache-Control', 'private, no-store');
    }
}
