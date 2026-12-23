<?php

namespace App\Services\Agents;

use App\Models\AgentDevice;
use App\Models\AgentSimService;
use App\Models\SharedProof;
use App\Models\Transaction;
use App\Services\Transactions\ScreenshotReader;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Receipts shared from an agent phone: staff press "Share" on the bKash / Nagad
 * app's receipt (or share a screenshot from the gallery) and pick the Telecom app.
 * The phone sends the picture (and any text the app shared with it); it waits in
 * POS → "Shared receipts" until staff add it as an entry or ignore it.
 *
 * Nothing is booked here: the picture is read in the admin's browser (free OCR)
 * and staff check it and confirm with their PIN, as with an uploaded screenshot.
 * The phone also reads it (ML Kit: English letters / digits, good at the TrxID):
 * a TrxID already in the list links the receipt to that entry, nothing to do.
 */
class SharedProofs
{
    /** @return array{status: string, proof: SharedProof} status: stored | duplicate */
    public function record(AgentDevice $phone, array $data, ?UploadedFile $image): array
    {
        $msgId = isset($data['id']) && (string) $data['id'] !== '' ? mb_substr((string) $data['id'], 0, 64) : null;
        if ($msgId !== null && ($same = SharedProof::where('agent_device_id', $phone->id)->where('msg_id', $msgId)->first())) {
            return ['status' => 'duplicate', 'proof' => $same];
        }

        $sha1 = $image ? sha1_file($image->getRealPath()) : null;
        if ($sha1 !== null && ($same = SharedProof::where('sha1', $sha1)->first())) {
            return ['status' => 'duplicate', 'proof' => $same];
        }

        $package = trim((string) ($data['package'] ?? '')) ?: null;
        $text = trim((string) ($data['text'] ?? '')) ?: null;
        $ocr = trim((string) ($data['ocr'] ?? '')) ?: null;
        $trx = ScreenshotReader::looseTrx(ScreenshotReader::clean(trim(($ocr ?? '') . "\n" . ($text ?? ''))));
        $known = $trx ? Transaction::where('trx_id', $trx)->first() : null;
        $path = $image?->store('proofs/shared/' . now()->format('Y/m'), 'public');
        if ($known && $path && ! $known->proof_path) {
            $known->update(['proof_path' => $path]);
        }

        $proof = SharedProof::create([
            'agent_device_id' => $phone->id,
            'agent_sim_service_id' => $this->accountFor($phone, $package)?->id,
            'msg_id' => $msgId,
            'app_package' => $package ? mb_substr($package, 0, 100) : null,
            'path' => $path,
            'sha1' => $sha1,
            'text' => $text ? mb_substr($text, 0, 5000) : null,
            'ocr_text' => $ocr ? mb_substr($ocr, 0, 5000) : null,
            'trx_id' => $trx,
            // Already in the list (its SMS came, or added by hand): kept as that entry's proof.
            'status' => $known ? SharedProof::USED : SharedProof::NEW,
            'transaction_id' => $known?->id,
            'handled_at' => $known ? now() : null,
            'shared_at' => $this->time($data['shared_at'] ?? null) ?? now(),
        ]);

        return ['status' => 'stored', 'proof' => $proof];
    }

    /**
     * Whose receipt: the wallet's account on this phone when Android told us the app
     * (bKash shares as itself), else the phone's only wallet account; else staff choose.
     */
    protected function accountFor(AgentDevice $phone, ?string $package): ?AgentSimService
    {
        if ($wallet = WalletNotices::walletOf($package)) {
            return WalletNotices::accountOn($phone, $wallet);
        }

        $accounts = AgentSimService::where('is_active', true)
            ->whereHas('sim', fn ($q) => $q->where('agent_device_id', $phone->id))
            ->whereHas('service', fn ($q) => $q->where('category', 'mobile_banking'))->get();

        return $accounts->count() === 1 ? $accounts->first() : null;
    }

    protected function time(mixed $value): ?Carbon
    {
        try {
            if (is_numeric($value)) {
                return Carbon::createFromTimestamp((int) $value > 9_999_999_999 ? intdiv((int) $value, 1000) : (int) $value);
            }

            return $value ? Carbon::parse((string) $value) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
