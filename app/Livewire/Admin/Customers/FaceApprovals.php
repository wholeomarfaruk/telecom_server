<?php

namespace App\Livewire\Admin\Customers;

use App\Models\CustomerFace;
use App\Models\Profile;
use App\Models\Setting;
use App\Services\Customers\CustomerBook;
use App\Services\Customers\FaceBook;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * New faces the customer panel's camera saw on requests. Customers are never
 * asked on the tablet: staff link a face to the customer (usually the
 * request's own) or throw it away. Also the camera's settings.
 */
class FaceApprovals extends Component
{
    use WithPagination;

    /** Linking to another customer: which face, and the search. */
    public ?int $pickFor = null;

    public string $pickSearch = '';

    public bool $enabled = true;

    public string $threshold = '0.55';

    public const THRESHOLDS = ['0.50' => 'Loose (finds more, may mix up)', '0.55' => 'Normal', '0.60' => 'Careful', '0.65' => 'Strict (finds fewer)'];

    public function mount(): void
    {
        abort_unless(auth()->user()->canAny(['transaction.view', 'profile.view']), 403);
        $this->enabled = FaceBook::enabled();
        $this->threshold = number_format(FaceBook::threshold(), 2);
    }

    protected function authorizeEdit(): void
    {
        abort_unless(auth()->user()->canAny(['profile.edit', 'transaction.manage']), 403);
    }

    /** The face is this customer's (the request's own, or one picked). */
    public function link(int $faceId, ?int $profileId = null): void
    {
        $this->authorizeEdit();
        $face = CustomerFace::where('status', CustomerFace::PENDING)->findOrFail($faceId);
        $profile = Profile::find($profileId ?? $face->suggested_profile_id);
        if (! $profile) {
            $this->dispatch('toast', ['type' => 'warning', 'message' => 'Pick the customer first.']);

            return;
        }
        app(FaceBook::class)->approve($face, $profile, auth()->user());
        $this->reset(['pickFor', 'pickSearch']);
        $this->dispatch('toast', ['type' => 'success', 'message' => "Face linked to {$profile->display_name}"]);
    }

    public function reject(int $faceId): void
    {
        $this->authorizeEdit();
        app(FaceBook::class)->reject(CustomerFace::where('status', CustomerFace::PENDING)->findOrFail($faceId));
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Face removed']);
    }

    public function pick(?int $faceId): void
    {
        $this->pickFor = $faceId;
        $this->pickSearch = '';
    }

    public function saveSettings(): void
    {
        $this->authorizeEdit();
        $this->threshold = array_key_exists($this->threshold, self::THRESHOLDS) ? $this->threshold : '0.55';
        Setting::set('enabled', $this->enabled, FaceBook::GROUP);
        Setting::set('threshold', (float) $this->threshold, FaceBook::GROUP);
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Camera settings saved']);
    }

    public function render(): mixed
    {
        $faces = CustomerFace::with(['suggested:id,display_name,phone', 'transaction:id,reference,customer_number,amount,product_id,created_at', 'transaction.product:id,name'])
            ->where('status', CustomerFace::PENDING)->latest('updated_at')->paginate(24);

        return view('livewire.admin.customers.face-approvals', [
            'faces' => $faces,
            'results' => $this->pickFor ? app(CustomerBook::class)->search($this->pickSearch) : collect(),
            'known' => CustomerFace::where('status', CustomerFace::APPROVED)->distinct()->count('profile_id'),
            'recent' => CustomerFace::with(['profile:id,display_name', 'approver:id,name'])->where('status', CustomerFace::APPROVED)
                ->where('source', '!=', 'auto')->latest('approved_at')->limit(8)->get(),
            'canEdit' => auth()->user()->canAny(['profile.edit', 'transaction.manage']),
        ])->layout('layouts.admin.admin');
    }
}
