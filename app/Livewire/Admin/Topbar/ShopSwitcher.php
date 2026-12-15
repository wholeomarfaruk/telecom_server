<?php

namespace App\Livewire\Admin\Topbar;

use App\Services\Shops\Shops;
use Livewire\Component;

/** Top bar: the shop being worked in. Owners may also pick "All shops". */
class ShopSwitcher extends Component
{
    public function choose(string $shop)
    {
        Shops::choose($shop === Shops::ALL ? Shops::ALL : (int) $shop);

        return $this->redirect(request()->header('Referer') ?: route('admin.dashboard'));
    }

    public function render(): mixed
    {
        $user = auth()->user();

        return view('livewire.admin.topbar.shop-switcher', [
            'shops' => Shops::allowed($user),
            'current' => Shops::current(),
            'canAll' => Shops::seesAll($user),
        ]);
    }
}
