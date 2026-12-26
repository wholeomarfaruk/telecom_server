<?php

namespace App\Livewire\Admin\Services;

use App\Models\ServiceAction;
use App\Models\SmsRule;
use App\Models\UssdRuleSet;
use App\Models\UssdScript;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Admin → Wallets → Library: USSD scripts, issue rules and SMS rules saved
 * once and linked by many actions / wallets. Fix one here → every action or
 * wallet using it gets the fix. Duplicate to change a copy only.
 */
class Library extends Component
{
    use \App\Livewire\Traits\TriesSmsRules;

    /** scripts | rules | sms | commission (CommissionRules) */
    #[Url(except: 'scripts')]
    public string $tab = 'scripts';

    public ?int $editId = null;
    public string $name = '';
    public string $note = '';
    public string $json = '[]';

    // SMS rule form (tab "sms"); $editId / $name are shared with the other tabs.
    public string $smsCode = '';
    public string $smsPattern = '';
    public string $smsDoes = SmsRule::MONEY_IN;
    public string $smsProductId = '';
    public bool $smsNeedsAccount = true;
    public bool $smsActive = true;
    /** Wallets that use the rule (ids as strings, from checkboxes). */
    public array $smsWallets = [];

    protected function authorizeManage(): void
    {
        abort_unless(auth()->user()->can('service.manage'), 403);
    }

    public function updatedTab(): void
    {
        $this->resetForm();
    }

    public function resetForm(): void
    {
        $this->resetValidation();
        $this->reset(['editId', 'name', 'note', 'smsCode', 'smsPattern', 'smsProductId', 'smsWallets']);
        $this->smsDoes = SmsRule::MONEY_IN;
        $this->smsNeedsAccount = true;
        $this->smsActive = true;
        $this->json = $this->tab === 'rules'
            ? '[]'
            : "[\n  { \"action\": \"dial\", \"value\": \"*247#\", \"expect\": \"(?i)menu\" }\n]";
    }

    public function mount(): void
    {
        $this->resetForm();
    }

    public function edit(int $id): void
    {
        $this->authorizeManage();
        $item = $this->model()::findOrFail($id);

        $this->resetValidation();
        $this->editId = $item->id;
        $this->name = $item->name;
        $this->note = (string) $item->note;
        $this->json = json_encode($this->tab === 'rules' ? $item->rules : $item->steps, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function save(): void
    {
        $this->authorizeManage();
        $this->validate([
            'name' => 'required|string|max:100',
            'note' => 'nullable|string|max:500',
            'json' => 'required|json',
        ], [], ['json' => $this->tab === 'rules' ? 'rules' : 'steps']);

        $list = json_decode($this->json, true);
        $error = $this->tab === 'rules' ? \App\Support\UssdScriptCheck::rulesError($list) : \App\Support\UssdScriptCheck::stepsError($list);
        if ($error === null && $this->tab === 'rules' && $list === []) {
            $error = 'Add at least one rule.';
        }
        if ($error !== null) {
            $this->addError('json', $error);

            return;
        }

        $field = $this->tab === 'rules' ? 'rules' : 'steps';
        $item = $this->model()::updateOrCreate(['id' => $this->editId], [
            'name' => trim($this->name),
            'note' => trim($this->note) ?: null,
            $field => $list,
        ]);

        $used = $item->usedBy()->count();
        activity('services')->causedBy(auth()->user())->performedOn($item)->event($this->editId ? 'updated' : 'created')
            ->log(($this->tab === 'rules' ? 'Issue rules' : 'USSD script') . " \"{$item->name}\" " . ($this->editId ? "updated ({$used} actions use it)" : 'saved to the library'));

        $this->resetForm();
        $this->dispatch('toast', ['type' => 'success', 'message' => $used ? "Saved — {$used} action(s) use it now" : 'Saved to the library']);
    }

    /** A copy to change on its own (nothing links it yet). */
    public function duplicate(int $id): void
    {
        $this->authorizeManage();
        $item = $this->model()::findOrFail($id);
        $copy = $item->replicate();
        $copy->name = mb_substr($item->name . ' (copy)', 0, 100);
        $copy->save();

        $this->edit($copy->id);
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Copy made — edit it, then link it on an action']);
    }

    public function delete(int $id): void
    {
        $this->authorizeManage();
        $item = $this->model()::findOrFail($id);
        if (($used = $item->usedBy())->isNotEmpty()) {
            $this->dispatch('toast', ['type' => 'error', 'message' => 'Used by ' . $used->map(fn (ServiceAction $a) => "{$a->service?->name} · {$a->name}")->implode(', ') . ' — unlink it there first']);

            return;
        }
        $item->delete();
        if ($this->editId === $id) {
            $this->resetForm();
        }
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Deleted']);
    }

    public function editSmsRule(int $id): void
    {
        $this->authorizeManage();
        $rule = SmsRule::with('wallets:id')->findOrFail($id);

        $this->resetValidation();
        $this->editId = $rule->id;
        $this->name = $rule->name;
        $this->smsCode = $rule->code;
        $this->smsPattern = $rule->pattern;
        $this->smsDoes = $rule->does;
        $this->smsProductId = $rule->product_id ? (string) $rule->product_id : '';
        $this->smsNeedsAccount = $rule->needs_account;
        $this->smsActive = $rule->is_active;
        $this->smsWallets = $rule->wallets->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    /**
     * Saves the rule (for every wallet using it) and which wallets use it.
     * A newly added wallet gets it at the end of its list (a catch-all "." last).
     */
    public function saveSmsRule(): void
    {
        $this->authorizeManage();
        if (trim($this->smsCode) === '' && trim($this->name) !== '') {
            $this->smsCode = SmsRule::codeFor($this->name);
        }
        $this->validate([
            'name' => 'required|string|max:100',
            'smsCode' => ['required', 'string', 'max:50', 'regex:/^[a-z0-9_]+$/', \Illuminate\Validation\Rule::unique('sms_rules', 'code')->ignore($this->editId)],
            'smsPattern' => 'required|string|max:500',
            'smsDoes' => ['required', \Illuminate\Validation\Rule::in(array_keys(SmsRule::DOES))],
            'smsProductId' => 'nullable|integer|exists:products,id',
            'smsWallets.*' => 'integer|exists:services,id',
        ], ['smsCode.regex' => 'Use lowercase letters, digits and underscores.'],
            ['smsCode' => 'code', 'smsPattern' => 'words', 'smsDoes' => 'what it does', 'smsWallets.*' => 'wallet']);

        $this->smsPattern = SmsRule::tidyPattern($this->smsPattern);
        if (! SmsRule::validPattern($this->smsPattern)) {
            $this->addError('smsPattern', 'Not a valid regular expression.');

            return;
        }

        $wasEvery = $this->editId && SmsRule::find($this->editId)?->pattern === '.';
        $rule = SmsRule::updateOrCreate(['id' => $this->editId], [
            'code' => $this->smsCode,
            'name' => trim($this->name),
            'pattern' => $this->smsPattern,
            'does' => $this->smsDoes,
            'product_id' => $this->smsProductId !== '' ? (int) $this->smsProductId : null,
            'needs_account' => $this->smsNeedsAccount,
            'is_active' => $this->smsActive,
        ]);

        // Wallets: keep the order where it is already used; new ones go at the end.
        $wanted = array_map('intval', $this->smsWallets);
        $current = $rule->wallets()->pluck('services.id')->all();
        $rule->wallets()->detach(array_diff($current, $wanted));
        // "Every SMS" must stay behind the others, or they never get one; made narrower, it comes before the tail.
        if ($wasEvery !== ($this->smsPattern === '.')) {
            foreach ($rule->wallets()->get() as $wallet) {
                if ($wasEvery || $wallet->pivot->sort_order < 100) {
                    $rule->wallets()->updateExistingPivot($wallet->id, ['sort_order' => SmsRule::nextOrder($wallet->id, $this->smsPattern)]);
                }
            }
        }
        foreach (array_diff($wanted, $current) as $walletId) {
            $rule->wallets()->attach($walletId, ['sort_order' => SmsRule::nextOrder($walletId, $this->smsPattern)]);
        }

        activity('services')->causedBy(auth()->user())->performedOn($rule)->event($this->editId ? 'updated' : 'created')
            ->log("SMS rule \"{$rule->code}\" " . ($this->editId ? 'updated' : 'created') . ' in the library');

        $this->resetForm();
        $this->dispatch('toast', ['type' => 'success', 'message' => 'SMS rule saved']);
    }

    /** SMS rules: a copy no wallet uses yet (add it to a wallet in Wallets → SMS rules). */
    public function duplicateSmsRule(int $id): void
    {
        $this->authorizeManage();
        $rule = SmsRule::findOrFail($id);
        $copy = $rule->replicate();
        $copy->code = ServiceList::freeCode($rule->code);
        $copy->name = mb_substr($rule->name . ' (copy)', 0, 100);
        $copy->save();

        $this->editSmsRule($copy->id);
        $this->dispatch('toast', ['type' => 'success', 'message' => "Copy \"{$copy->code}\" made — edit it and tick its wallets"]);
    }

    public function deleteSmsRule(int $id): void
    {
        $this->authorizeManage();
        $rule = SmsRule::withCount('wallets')->findOrFail($id);
        if ($rule->wallets_count > 0) {
            $this->dispatch('toast', ['type' => 'error', 'message' => 'Wallets still use it — remove it from them first']);

            return;
        }
        $rule->delete();
        if ($this->editId === $id) {
            $this->resetForm();
        }
        $this->dispatch('toast', ['type' => 'success', 'message' => 'SMS rule deleted']);
    }

    /** @return class-string<UssdScript|UssdRuleSet> */
    protected function model(): string
    {
        return $this->tab === 'rules' ? UssdRuleSet::class : UssdScript::class;
    }

    public function render(): mixed
    {
        $user = auth()->user();
        $tabs = [...($user->can('service.view') ? ['scripts', 'rules', 'sms'] : []), ...($user->canAny(['shop.manage', 'shop.all']) ? ['commission'] : [])];
        abort_unless($tabs !== [], 403);
        if (! in_array($this->tab, $tabs, true)) {
            $this->tab = $tabs[0];
        }

        return view('livewire.admin.services.library', [
            'tabs' => $tabs,
            'items' => in_array($this->tab, ['sms', 'commission'], true) ? collect() : $this->model()::orderBy('name')->get()->each(fn ($i) => $i->setAttribute('used', $i->usedBy())),
            'smsRules' => $this->tab === 'sms' ? SmsRule::with(['wallets:id,name', 'product:id,name'])->orderBy('name')->get() : collect(),
            'counts' => ['scripts' => UssdScript::count(), 'rules' => UssdRuleSet::count(), 'sms' => SmsRule::count(), 'commission' => \App\Models\CommissionRule::count()],
            'wallets' => $this->tab === 'sms' ? \App\Models\Service::orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'settings']) : collect(),
            'products' => $this->tab === 'sms' ? \App\Models\Product::orderBy('sort_order')->orderBy('name')->get(['id', 'name']) : collect(),
            'doesOptions' => SmsRule::DOES,
        ])->layout('layouts.admin.admin');
    }
}
