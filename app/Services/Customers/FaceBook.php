<?php

namespace App\Services\Customers;

use App\Models\CustomerFace;
use App\Models\Profile;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The customer panel's faces. The tablet's camera turns a face into a face
 * code (Human's "faceres" descriptor, read in the browser); here it is matched
 * to a customer so their numbers come up for a quick request. Only for speed:
 * a wrong match just shows other numbers, and staff send the money anyway.
 *
 * A new face is never asked about on the tablet: it waits for staff (pending)
 * with one small photo, and they link it to a customer or throw it away.
 */
class FaceBook
{
    public const GROUP = 'faces';

    /** Face codes kept per customer: new looks are learnt, the oldest learnt ones make room. */
    public const MAX_CODES = 6;

    /** The best customer must be this much closer than the next one, else it is nobody. */
    public const MARGIN = 0.05;

    /** A sure match this much above the threshold teaches a new look of the face (no staff needed). */
    public const LEARN_ABOVE = 0.10;

    public const DISK = 'local';

    protected static ?array $memo = null;

    // ── Settings ────────────────────────────────────────────────────────

    public static function enabled(): bool
    {
        return (bool) Setting::get('enabled', true, self::GROUP);
    }

    /** How close a face must be (Human's similarity, 0–1; above 0.5 is the same person). */
    public static function threshold(): float
    {
        return max(0.4, min(0.9, (float) Setting::get('threshold', 0.55, self::GROUP)));
    }

    // ── Face codes ──────────────────────────────────────────────────────

    /** A face code from the browser, packed for keeping (float32, base64). null when it isn't one. */
    public static function code(mixed $embedding): ?string
    {
        if (! is_array($embedding) || count($embedding) < 128 || count($embedding) > 2048) {
            return null;
        }
        $values = [];
        foreach (array_values($embedding) as $v) {
            if (! is_int($v) && ! is_float($v) && ! (is_string($v) && is_numeric($v))) {
                return null;
            }
            $v = (float) $v;
            if (! is_finite($v) || abs($v) > 100) {
                return null;
            }
            $values[] = $v;
        }

        return base64_encode(pack('g*', ...$values));
    }

    /** @return list<float> */
    public static function unpack(string $code): array
    {
        $bytes = base64_decode($code, true);

        return $bytes === false || $bytes === '' ? [] : array_values(unpack('g*', $bytes));
    }

    /**
     * Human's own similarity (src/face/match.ts): euclidean distance, ×25,
     * normalised to 0.2–0.8 and clamped. Above 0.5 is the same person.
     */
    public static function similarity(array $a, array $b): float
    {
        $n = count($a);
        if ($n === 0 || $n !== count($b)) {
            return 0.0;
        }
        $sum = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $d = $a[$i] - $b[$i];
            $sum += $d * $d;
        }
        $dist = round(100 * 25 * $sum) / 100;
        if ($dist == 0.0) {
            return 1.0;
        }
        $norm = (1 - (sqrt($dist) / 100) - 0.2) / (0.8 - 0.2);

        return round(100 * max(min($norm, 1), 0)) / 100;
    }

    // ── Who is it? ──────────────────────────────────────────────────────

    /**
     * The customer this face belongs to: the closest one, close enough and
     * clearly closer than anybody else.
     *
     * @return array{profile_id: int, score: float, face_id: int}|null
     */
    public function match(string $code): ?array
    {
        $face = static::unpack($code);
        $best = [];   // profile_id => [score, face_id]
        foreach ($this->index() as [$id, $profileId, $vector]) {
            $score = static::similarity($face, $vector);
            if (! isset($best[$profileId]) || $score > $best[$profileId][0]) {
                $best[$profileId] = [$score, $id];
            }
        }
        if ($best === []) {
            return null;
        }
        uasort($best, fn ($x, $y) => $y[0] <=> $x[0]);
        $top = array_key_first($best);
        [$score, $faceId] = $best[$top];
        $next = count($best) > 1 ? array_values($best)[1][0] : 0.0;

        return $score >= static::threshold() && $score - $next >= self::MARGIN
            ? ['profile_id' => (int) $top, 'score' => (float) $score, 'face_id' => (int) $faceId]
            : null;
    }

    /** How close this face is to one customer's own face codes (their best one). */
    public function scoreFor(string $code, int $profileId): float
    {
        $face = static::unpack($code);
        $best = 0.0;
        foreach ($this->index() as [$id, $pid, $vector]) {
            if ($pid === $profileId) {
                $best = max($best, static::similarity($face, $vector));
            }
        }

        return $best;
    }

    /** @return list<array{0: int, 1: int, 2: list<float>}> every customer's face codes, unpacked */
    protected function index(): array
    {
        if (static::$memo !== null) {
            return static::$memo;
        }
        $rows = Cache::rememberForever('faces:index', fn () => CustomerFace::where('status', CustomerFace::APPROVED)
            ->whereNotNull('profile_id')->get(['id', 'profile_id', 'embedding'])
            ->map(fn ($f) => [$f->id, $f->profile_id, $f->embedding])->all());

        return static::$memo = array_map(fn ($r) => [$r[0], $r[1], static::unpack($r[2])], $rows);
    }

    public static function forgetIndex(): void
    {
        static::$memo = null;
        Cache::forget('faces:index');
    }

    // ── Photos (private disk; staff only) ───────────────────────────────

    /** Keep the tablet's small face photo until the request is sent. null when it isn't a picture. */
    public function storeTemp(?string $dataUrl): ?string
    {
        if (! is_string($dataUrl) || ! preg_match('#^data:image/(jpeg|png|webp);base64,#', $dataUrl, $m)) {
            return null;
        }
        $bytes = base64_decode(substr($dataUrl, strpos($dataUrl, ',') + 1), true);
        if ($bytes === false || strlen($bytes) > 200 * 1024 || ! @getimagesizefromstring($bytes)) {
            return null;
        }
        $this->pruneTemp();
        $path = 'faces/tmp/' . Str::uuid() . '.' . ($m[1] === 'jpeg' ? 'jpg' : $m[1]);
        Storage::disk(self::DISK)->put($path, $bytes);

        return $path;
    }

    public function discardTemp(?string $path): void
    {
        if ($path && str_starts_with($path, 'faces/tmp/')) {
            Storage::disk(self::DISK)->delete($path);
        }
    }

    /** Photos of requests never sent (tablet closed …), a day old. */
    protected function pruneTemp(): void
    {
        if (! Cache::add('faces:prune', 1, 3600)) {
            return;
        }
        $disk = Storage::disk(self::DISK);
        foreach ($disk->files('faces/tmp') as $file) {
            if ($disk->lastModified($file) < now()->subDay()->getTimestamp()) {
                $disk->delete($file);
            }
        }
    }

    protected function keepPhoto(CustomerFace $face, ?string $tmp): void
    {
        if (! $tmp || ! str_starts_with($tmp, 'faces/tmp/') || ! Storage::disk(self::DISK)->exists($tmp)) {
            return;
        }
        $path = 'faces/' . $face->id . '-' . Str::random(6) . '.' . pathinfo($tmp, PATHINFO_EXTENSION);
        Storage::disk(self::DISK)->move($tmp, $path);
        $face->update(['photo_path' => $path]);
    }

    /** One photo per customer: the newest stays. */
    protected function onePhoto(int $profileId, int $keepId): void
    {
        CustomerFace::where('profile_id', $profileId)->whereKeyNot($keepId)->whereNotNull('photo_path')->get()
            ->each(function (CustomerFace $f) {
                Storage::disk(self::DISK)->delete($f->photo_path);
                $f->update(['photo_path' => null]);
            });
    }

    protected function deletePhoto(CustomerFace $face): void
    {
        if ($face->photo_path) {
            Storage::disk(self::DISK)->delete($face->photo_path);
        }
    }

    // ── After a request from the tablet ─────────────────────────────────

    /**
     * The face that came with a request. Known (it chose this customer): a
     * sure match learns this look too. Unknown: it waits for staff with its
     * photo; the same new face on more requests waits once.
     *
     * @param  array{profile_id: int, score: float, face_id: int}|null  $match
     */
    public function seen(Transaction $tx, string $code, ?string $tmpPhoto, ?array $match, ?User $by): void
    {
        if ($match && (int) $tx->profile_id === $match['profile_id']) {
            CustomerFace::whereKey($match['face_id'])->increment('matches', 1, ['last_matched_at' => now()]);
            if ($match['score'] >= static::threshold() + self::LEARN_ABOVE && $match['score'] < 0.97) {
                $this->addCode(Profile::find($match['profile_id']), $code, 'auto', null, null, $match['score']);
            }
            $this->discardTemp($tmpPhoto);

            return;
        }

        $vector = static::unpack($code);
        $same = CustomerFace::where('status', CustomerFace::PENDING)->latest('id')->limit(200)->get()
            ->first(fn (CustomerFace $f) => static::similarity($vector, static::unpack($f->embedding)) >= static::threshold());
        if ($same) {
            $same->update([
                'seen' => $same->seen + 1,
                'transaction_id' => $tx->id,
                'suggested_profile_id' => $same->suggested_profile_id ?? $tx->profile_id,
            ]);
            $this->discardTemp($tmpPhoto);

            return;
        }

        $face = CustomerFace::create([
            'status' => CustomerFace::PENDING, 'embedding' => $code, 'source' => 'kiosk',
            'transaction_id' => $tx->id, 'suggested_profile_id' => $tx->profile_id, 'created_by' => $by?->id,
        ]);
        $this->keepPhoto($face, $tmpPhoto);
    }

    // ── Staff ───────────────────────────────────────────────────────────

    /** A face code under a customer (staff captured it, or a sure match learnt it). */
    public function addCode(?Profile $profile, string $code, string $source, ?string $tmpPhoto, ?User $by, ?float $score = null): ?CustomerFace
    {
        if (! $profile) {
            return null;
        }
        $face = CustomerFace::create([
            'profile_id' => $profile->id, 'status' => CustomerFace::APPROVED, 'embedding' => $code, 'source' => $source,
            'score' => $score, 'created_by' => $by?->id, 'approved_by' => $source === 'auto' ? null : $by?->id,
            'approved_at' => now(), 'seen' => 0,
        ]);
        $this->keepPhoto($face, $tmpPhoto);
        if ($face->photo_path) {
            $this->onePhoto($profile->id, $face->id);
        }
        $this->trim($profile->id);
        static::forgetIndex();

        return $face;
    }

    /** A waiting face is this customer's. */
    public function approve(CustomerFace $face, Profile $profile, User $by): void
    {
        $face->update([
            'status' => CustomerFace::APPROVED, 'profile_id' => $profile->id,
            'approved_by' => $by->id, 'approved_at' => now(),
        ]);
        if ($face->photo_path) {
            $this->onePhoto($profile->id, $face->id);
        }
        $this->trim($profile->id);
        static::forgetIndex();
    }

    /** Not anybody we know: the face code and its photo go. */
    public function reject(CustomerFace $face): void
    {
        $this->deletePhoto($face);
        $face->delete();
        static::forgetIndex();
    }

    /** All of a customer's faces go (they asked, or it was the wrong person). */
    public function forget(Profile $profile): int
    {
        $faces = CustomerFace::where('profile_id', $profile->id)->get();
        $faces->each(fn (CustomerFace $f) => $this->deletePhoto($f));
        CustomerFace::whereKey($faces->pluck('id'))->delete();
        static::forgetIndex();

        return $faces->count();
    }

    /** Too many looks: the oldest learnt ones make room (staff-added ones stay longest). */
    protected function trim(int $profileId): void
    {
        $faces = CustomerFace::where('profile_id', $profileId)->where('status', CustomerFace::APPROVED)
            ->orderByRaw("source = 'auto' desc")->orderBy('id')->get();
        $faces->take(max(0, $faces->count() - self::MAX_CODES))->each(function (CustomerFace $f) {
            $this->deletePhoto($f);
            $f->delete();
        });
    }

    // ── Capture on the counter tablet, asked from the customer's page ───

    public static function askTablet(int $tabletUserId, Profile $profile, User $by): void
    {
        Cache::put("faces:ask:{$tabletUserId}", [
            'profile_id' => $profile->id, 'name' => $profile->display_name, 'by' => $by->id, 'token' => Str::random(16),
        ], now()->addMinutes(3));
    }

    /** @return array{profile_id: int, name: string, by: int, token: string}|null */
    public static function tabletAsk(int $tabletUserId): ?array
    {
        return Cache::get("faces:ask:{$tabletUserId}");
    }

    public static function cancelAsk(int $tabletUserId): void
    {
        Cache::forget("faces:ask:{$tabletUserId}");
        Cache::forget("faces:frame:{$tabletUserId}");
        Cache::forget("faces:shoot:{$tabletUserId}");
    }

    // ── Live view: the tablet's camera on the staff's screen ────────────
    // While asked, the tablet sends a small frame every moment; the staff
    // watch it and press Capture. Frames live a few seconds in the cache,
    // never on disk: only the face saved at the end is kept.

    public static function putFrame(int $tabletUserId, string $frame, ?string $state): void
    {
        Cache::put("faces:frame:{$tabletUserId}", ['frame' => $frame, 'state' => $state, 'at' => now()->getTimestampMs()], now()->addSeconds(10));
    }

    /** @return array{frame: string, state: ?string, at: int}|null */
    public static function frame(int $tabletUserId): ?array
    {
        return Cache::get("faces:frame:{$tabletUserId}");
    }

    /** Staff pressed Capture: the tablet reads the face now. */
    public static function shoot(int $tabletUserId): void
    {
        if (static::tabletAsk($tabletUserId)) {
            Cache::put("faces:shoot:{$tabletUserId}", true, now()->addMinutes(3));
        }
    }

    public static function shooting(int $tabletUserId): bool
    {
        return (bool) Cache::get("faces:shoot:{$tabletUserId}");
    }

    /** The counter tablets (customer panel accounts). */
    public static function tablets(): Collection
    {
        return User::role('customer')->orderBy('name')->get(['id', 'name']);
    }

    /** The tablets this staff may use: their own shop's (the owner: all). */
    public static function tabletsFor(User $staff): Collection
    {
        $tablets = static::tablets();
        if (\App\Services\Shops\Shops::seesAll($staff)) {
            return $tablets;
        }
        $mine = \App\Services\Shops\Shops::allowedIds($staff);

        return $tablets->filter(fn (User $t) => array_intersect(\App\Services\Shops\Shops::allowedIds($t), $mine) !== [])->values();
    }
}
