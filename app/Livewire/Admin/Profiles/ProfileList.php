<?php

namespace App\Livewire\Admin\Profiles;

use App\Enums\Profile\Status;
use App\Models\Profile;
use App\Models\ProfileType;
use App\Services\ProfileService;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Admin → Profiles. One list for every profile type, with a tab per type
 * (?type=customer), search, status / login filters and trash.
 */
class ProfileList extends Component
{
    use WithPagination;

    #[Url(except: '')]
    public string $type = '';

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(except: '')]
    public string $login = '';

    #[Url(except: false)]
    public bool $trashed = false;

    public int $perPage = 15;

    public function updating($property): void
    {
        if (in_array($property, ['type', 'search', 'status', 'login', 'trashed', 'perPage'], true)) {
            $this->resetPage();
        }
    }

    public function setType(string $slug): void
    {
        $this->type = $slug;
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'status', 'login', 'trashed']);
        $this->resetPage();
    }

    public function delete(string $uuid, ProfileService $service): void
    {
        abort_unless(auth()->user()->can('profile.delete'), 403);

        $profile = Profile::with('user')->where('uuid', $uuid)->firstOrFail();

        if ($profile->user?->hasRole('superadmin')) {
            $this->dispatch('toast', ['type' => 'error', 'message' => 'A profile linked to the superadmin cannot be deleted']);

            return;
        }

        $service->delete($profile);
        $this->dispatch('toast', ['type' => 'success', 'message' => "\"{$profile->display_name}\" moved to trash"]);
    }

    public function restore(string $uuid): void
    {
        abort_unless(auth()->user()->can('profile.delete'), 403);

        $profile = Profile::onlyTrashed()->where('uuid', $uuid)->firstOrFail();
        $profile->restore();

        $this->dispatch('toast', ['type' => 'success', 'message' => "\"{$profile->display_name}\" restored"]);
    }

    public function forceDelete(string $uuid): void
    {
        abort_unless(auth()->user()->can('profile.delete'), 403);

        $profile = Profile::onlyTrashed()->where('uuid', $uuid)->firstOrFail();
        $name = $profile->display_name;
        $profile->forceDelete();

        $this->dispatch('toast', ['type' => 'success', 'message' => "\"{$name}\" deleted permanently"]);
    }

    public function render(): mixed
    {
        abort_unless(auth()->user()->can('profile.view'), 403);

        $types = ProfileType::active()->ordered()->get();
        $currentType = $this->type !== '' ? $types->firstWhere('slug', $this->type) : null;

        // Unknown / inactive slug in the URL → fall back to "All".
        if ($this->type !== '' && ! $currentType) {
            $this->type = '';
        }

        $counts = ProfileType::active()
            ->withCount(['assignments' => fn ($q) => $q->whereHas('profile')])
            ->pluck('assignments_count', 'id');

        $profiles = Profile::query()
            ->with(['types', 'user', 'avatar'])
            ->when($this->trashed, fn ($q) => $q->onlyTrashed())
            ->when($currentType, fn ($q) => $q->ofType($currentType->slug, activeOnly: false))
            ->search($this->search)
            ->when($this->status !== '', fn ($q) => $q->where('status', $this->status))
            ->when($this->login === 'with', fn ($q) => $q->whereHas('user'))
            ->when($this->login === 'without', fn ($q) => $q->whereDoesntHave('user'))
            ->latest()
            ->paginate($this->perPage);

        return view('livewire.admin.profiles.profile-list', [
            'types' => $types,
            'currentType' => $currentType,
            'counts' => $counts,
            'totalCount' => Profile::count(),
            'trashedCount' => Profile::onlyTrashed()->count(),
            'profiles' => $profiles,
            'statuses' => Status::cases(),
        ])->layout('layouts.admin.admin');
    }
}
