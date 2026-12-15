<?php

namespace App\Livewire\Admin\Services;

use App\Models\ServiceAction;
use Livewire\Component;

/**
 * Admin → Phones → Display: which service items (wallet action → service)
 * appear as tiles on the POS and on the customer panel, and in what order.
 * A hidden tile can't be requested from that screen either.
 */
class ServiceDisplay extends Component
{
    protected function authorizeManage(): void
    {
        abort_unless(auth()->user()->can('service.manage'), 403);
    }

    public function toggle(int $id, string $place): void
    {
        $this->authorizeManage();
        abort_unless(isset(ServiceAction::PLACES[$place]), 404);

        $action = ServiceAction::findOrFail($id);
        $column = ServiceAction::PLACES[$place];
        $action->update([$column => ! $action->{$column}]);
    }

    /** Show or hide every tile on one place. */
    public function setAll(string $place, bool $on): void
    {
        $this->authorizeManage();
        abort_unless(isset(ServiceAction::PLACES[$place]), 404);

        ServiceAction::query()->usable()->update([ServiceAction::PLACES[$place] => $on]);
        $this->dispatch('toast', ['type' => 'success', 'message' => ($on ? 'All shown on ' : 'All hidden from ') . ($place === 'pos' ? 'POS' : 'customer panel')]);
    }

    public function move(int $id, int $by): void
    {
        $this->authorizeManage();

        $ids = ServiceAction::tiles()->pluck('id')->all();
        $from = array_search($id, $ids, true);
        $to = $from === false ? false : $from + ($by < 0 ? -1 : 1);
        if ($from === false || $to < 0 || $to >= count($ids)) {
            return;
        }

        [$ids[$from], $ids[$to]] = [$ids[$to], $ids[$from]];
        foreach ($ids as $i => $actionId) {
            ServiceAction::whereKey($actionId)->update(['tile_order' => $i + 1]);
        }
    }

    public function render(): mixed
    {
        abort_unless(auth()->user()->can('service.view'), 403);

        $tiles = ServiceAction::tiles();

        // Linked but switched off somewhere — listed so the admin knows why they don't show.
        $off = ServiceAction::with(['service', 'product'])->whereNotNull('product_id')
            ->whereNotIn('id', $tiles->pluck('id'))->get();

        return view('livewire.admin.services.service-display', [
            'tiles' => $tiles,
            'off' => $off,
            'counts' => [
                'pos' => $tiles->where('show_in_pos', true)->count(),
                'customer' => $tiles->where('show_in_customer', true)->count(),
            ],
        ])->layout('layouts.admin.admin');
    }
}
