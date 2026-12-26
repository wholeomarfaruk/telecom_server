<?php

namespace App\Livewire\Admin\Services;

use App\Livewire\Traits\WithMediaPicker;
use App\Models\Service;
use App\Models\ServiceAction;
use App\Models\SmsRule;
use App\Services\Transactions\SmsTransactions;
use Illuminate\Validation\Rule;
use Livewire\Component;

/**
 * Admin → Phones → Wallets: bKash, Rocket, Nagad, GP recharge SIM … — the
 * things that hold balance. Each wallet has accounts (one per SIM, with its
 * own balance + PIN) and actions: how the app does a service with it (USSD
 * code, steps, rules) — e.g. bKash → "DPDC meter", bKash → "Mobile recharge".
 * Table: services (historical name).
 */
class ServiceList extends Component
{
    use WithMediaPicker;
    use \App\Livewire\Traits\TriesSmsRules;

    // Service modal
    public bool $serviceModal = false;
    public ?int $serviceId = null;
    public string $code = '';
    public string $name = '';
    public string $provider = '';
    public string $category = 'mobile_banking';
    public string $description = '';
    public bool $isActive = true;
    public ?int $logo_id = null;
    public bool $pinRequired = false;
    public string $pinLength = '';
    public string $smsSender = '';

    /** Wallet apps on the agent phone whose notifications count like the wallet's SMS. */
    public string $appPackages = '';
    /** @var array<string, string> kind (personal | agent | customer) → "send_money: 50000/day, 300000/month" lines */
    public array $walletLimits = ['personal' => '', 'agent' => '', 'customer' => ''];

    // Actions modal
    public bool $actionsModal = false;
    public ?int $actionsServiceId = null;
    public ?int $actionId = null;
    public string $actionCode = '';
    public string $actionName = '';
    public string $actionUssd = '';
    public int $actionTimeout = 120;
    public bool $actionRequiresPin = false;
    public bool $actionActive = true;
    public string $actionSteps = '[]';
    /** Library script to run ('' = the steps written here). */
    public string $actionScriptId = '';
    /** Customer type → library script id ('' = usual script). */
    public array $actionTypeScripts = [];
    /** Library issue rule sets, used after the action's own rules. */
    public array $actionRuleSetIds = [];
    public string $actionRules = '[]';
    public string $actionProductId = '';
    public array $actionOperators = [];
    public string $actionAccountKind = '';
    public string $actionFeeRules = '';   // fee the wallet takes from us ("* | 1.85%")
    public string $actionLimitGroup = '';  // send_money, cash_out, payment … (actions sharing one limit)
    public string $actionLimits = '';      // "50000/day, 300000/month, 50 tx/day"
    public string $modalTab = 'actions';   // actions | sms

    // SMS rules (same modal, "SMS rules" tab)
    public ?int $ruleId = null;
    public string $ruleCode = '';
    public string $ruleName = '';
    public string $rulePattern = '';
    public string $ruleDoes = SmsRule::MONEY_IN;
    public string $ruleProductId = '';
    public bool $ruleNeedsAccount = true;
    public bool $ruleActive = true;
    public int $ruleOrder = 10;
    /** Library: an existing rule (used by other wallets) to add to this wallet. */
    public string $linkRuleId = '';
    public string $testSms = '';
    public ?array $testResult = null;

    protected function authorizeManage(): void
    {
        abort_unless(auth()->user()->can('service.manage'), 403);
    }

    // ── Services ────────────────────────────────────────────────────────

    public function openService(?int $id = null): void
    {
        $this->authorizeManage();
        $this->resetValidation();
        $service = $id ? Service::findOrFail($id) : null;

        $this->serviceId = $service?->id;
        $this->code = (string) $service?->code;
        $this->name = (string) $service?->name;
        $this->provider = (string) $service?->provider;
        $this->category = $service?->category ?? 'mobile_banking';
        $this->description = (string) $service?->description;
        $this->isActive = $service?->is_active ?? true;
        $this->logo_id = $service?->logo_id;
        $this->pinRequired = $service?->pin_required ?? false;
        $this->pinLength = $service?->pin_length ? (string) $service->pin_length : '';
        $this->smsSender = (string) ($service?->settings['sms_sender'] ?? '');
        $this->appPackages = implode(', ', \App\Services\Agents\WalletNotices::packagesOf($service));
        $this->walletLimits = collect(\App\Support\WalletLimits::KINDS)
            ->map(fn ($l, $kind) => \App\Support\LimitRules::text($service?->settings['limits'][$kind] ?? null))->all();
        $this->serviceModal = true;
    }

    public function saveService(): void
    {
        $this->authorizeManage();
        $data = $this->validate([
            'code' => ['required', 'string', 'max:50', 'regex:/^[a-z0-9_]+$/', Rule::unique('services', 'code')->ignore($this->serviceId)],
            'name' => 'required|string|max:100',
            'provider' => ['nullable', 'string', 'max:30', 'regex:/^[a-z0-9_]+$/'],
            'category' => ['required', Rule::in(array_keys(Service::CATEGORIES))],
            'description' => 'nullable|string|max:1000',
            'logo_id' => 'nullable|integer|exists:files,id',
            'smsSender' => 'nullable|string|max:100',
            'appPackages' => ['nullable', 'string', 'max:300', 'regex:/^[A-Za-z0-9_.,\s]*$/'],
            'pinLength' => ['nullable', 'required_if:pinRequired,true', Rule::in(array_map('strval', Service::PIN_LENGTHS))],
        ], ['pinLength.required_if' => 'Choose how many digits the PIN has.', 'code.regex' => 'Use lowercase letters, digits and underscores.', 'provider.regex' => 'Use lowercase letters, digits and underscores.']);

        unset($data['pinLength'], $data['smsSender'], $data['appPackages']);
        $settings = (array) ($this->serviceId ? Service::find($this->serviceId)?->settings : []);
        $settings['sms_sender'] = trim($this->smsSender) !== '' ? trim($this->smsSender) : null;
        $packages = array_values(array_filter(array_map('trim', explode(',', $this->appPackages))));
        $settings['app_packages'] = $packages ?: null;

        $limits = [];
        foreach (array_keys(\App\Support\WalletLimits::KINDS) as $kind) {
            try {
                $limits[$kind] = \App\Support\LimitRules::parse($this->walletLimits[$kind] ?? '') ?? [];
            } catch (\InvalidArgumentException $e) {
                $this->addError("walletLimits.{$kind}", $e->getMessage());

                return;
            }
        }
        $settings['limits'] = array_filter($limits) ?: null;

        $service = Service::updateOrCreate(['id' => $this->serviceId], [
            ...$data,
            'pin_required' => $this->pinRequired,
            'settings' => array_filter($settings, fn ($v) => $v !== null),
            'pin_length' => $this->pinRequired && $this->pinLength !== '' ? (int) $this->pinLength : null,
            'provider' => $data['provider'] ?: null,
            'description' => $data['description'] ?: null,
            'is_active' => $this->isActive,
            'sort_order' => $this->serviceId ? Service::find($this->serviceId)?->sort_order ?? 0 : (Service::max('sort_order') ?? 0) + 1,
        ]);

        activity('services')->causedBy(auth()->user())->performedOn($service)->event($this->serviceId ? 'updated' : 'created')
            ->log("Service \"{$service->name}\" " . ($this->serviceId ? 'updated' : 'created'));

        $this->serviceModal = false;
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Wallet saved']);
    }

    public function toggleService(int $id): void
    {
        $this->authorizeManage();
        $service = Service::findOrFail($id);
        $service->update(['is_active' => ! $service->is_active]);
        $this->dispatch('toast', ['type' => 'success', 'message' => "{$service->name} " . ($service->is_active ? 'enabled' : 'disabled')]);
    }

    public function deleteService(int $id): void
    {
        $this->authorizeManage();
        $service = Service::withCount('sims')->findOrFail($id);

        if ($service->sims_count > 0) {
            $this->dispatch('toast', ['type' => 'error', 'message' => "{$service->name} has {$service->sims_count} account(s) on SIMs — remove those first or turn it off."]);

            return;
        }

        $service->delete();
        activity('services')->causedBy(auth()->user())->event('deleted')->log("Service \"{$service->name}\" deleted");
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Wallet deleted']);
    }

    // ── Actions ─────────────────────────────────────────────────────────

    public function openActions(int $serviceId, string $tab = 'actions'): void
    {
        $this->actionsServiceId = Service::findOrFail($serviceId)->id;
        $this->resetActionForm();
        $this->resetRuleForm();
        $this->reset(['testSms', 'testResult']);
        $this->modalTab = $tab === 'sms' ? 'sms' : 'actions';
        $this->actionsModal = true;
    }

    public function editAction(int $id): void
    {
        $this->authorizeManage();
        $action = ServiceAction::where('service_id', $this->actionsServiceId)->findOrFail($id);

        $this->resetValidation();
        $this->actionId = $action->id;
        $this->actionCode = $action->code;
        $this->actionName = $action->name;
        $this->actionUssd = (string) $action->ussd_code;
        $this->actionTimeout = $action->timeout_seconds;
        $this->actionRequiresPin = $action->requires_pin;
        $this->actionActive = $action->is_active;
        $this->actionSteps = json_encode($action->steps ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->actionScriptId = $action->script_id ? (string) $action->script_id : '';
        $this->actionTypeScripts = collect($action->type_scripts ?? [])->filter(fn ($v) => is_numeric($v))->map(fn ($v) => (string) $v)->all();
        $this->actionRuleSetIds = array_map('strval', $action->rule_set_ids ?? []);
        $this->actionRules = json_encode($action->rules ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->actionProductId = $action->product_id ? (string) $action->product_id : '';
        $this->actionOperators = $action->operators ?? [];
        $this->actionAccountKind = (string) $action->account_kind;
        $this->actionFeeRules = $action->feeRulesText();
        $this->actionLimitGroup = (string) $action->limit_group;
        $this->actionLimits = \App\Support\LimitRules::line($action->limits);
    }

    public function resetActionForm(): void
    {
        $this->resetValidation();
        $this->reset(['actionId', 'actionCode', 'actionName', 'actionUssd', 'actionRequiresPin', 'actionScriptId', 'actionTypeScripts', 'actionRuleSetIds', 'actionProductId', 'actionOperators', 'actionAccountKind', 'actionFeeRules', 'actionLimitGroup', 'actionLimits']);
        $this->actionTimeout = 120;
        $this->actionActive = true;
        $this->actionSteps = "[\n  { \"action\": \"dial\", \"value\": \"*247#\", \"expect\": \"(?i)menu\" }\n]";
        $this->actionRules = '[]';
    }

    public function saveAction(): void
    {
        $this->authorizeManage();
        $service = Service::findOrFail($this->actionsServiceId);

        $this->validate([
            'actionCode' => ['required', 'string', 'max:50', 'regex:/^[a-z0-9_]+$/',
                Rule::unique('service_actions', 'code')->where('service_id', $service->id)->ignore($this->actionId)],
            'actionName' => 'required|string|max:100',
            'actionUssd' => ['nullable', 'string', 'max:50', 'regex:/^[0-9*#]+$/'],
            'actionTimeout' => 'required|integer|min:10|max:600',
            'actionSteps' => 'required|json',
            'actionRules' => 'required|json',
            'actionProductId' => 'nullable|integer|exists:products,id',
            'actionOperators' => 'array',
            'actionAccountKind' => ['nullable', Rule::in(array_keys(\App\Models\AgentSimService::KINDS))],
            'actionLimitGroup' => ['nullable', 'string', 'max:30', 'regex:/^[a-z0-9_]+$/'],
            'actionOperators.*' => Rule::in(array_keys(\App\Livewire\Admin\Agents\AgentDetail::OPERATORS)),
        ], ['actionCode.regex' => 'Use lowercase letters, digits and underscores.', 'actionUssd.regex' => 'Only digits, * and #.'],
            ['actionCode' => 'code', 'actionName' => 'name', 'actionUssd' => 'USSD code', 'actionTimeout' => 'timeout', 'actionSteps' => 'steps', 'actionRules' => 'rules']);

        $steps = json_decode($this->actionSteps, true);
        $rules = json_decode($this->actionRules, true);

        if (($error = $this->stepsError($steps)) !== null) {
            $this->addError('actionSteps', $error);

            return;
        }
        if (($error = $this->rulesError($rules)) !== null) {
            $this->addError('actionRules', $error);

            return;
        }
        $this->validate([
            'actionScriptId' => 'nullable|integer|exists:ussd_scripts,id',
            'actionTypeScripts.*' => 'nullable|integer|exists:ussd_scripts,id',
            'actionRuleSetIds.*' => 'integer|exists:ussd_rule_sets,id',
        ], [], ['actionScriptId' => 'script', 'actionTypeScripts.*' => 'script', 'actionRuleSetIds.*' => 'issue rules']);
        $product = $this->actionProductId !== '' ? \App\Models\Product::find((int) $this->actionProductId) : null;
        $typeScripts = array_map('intval', array_filter($this->actionTypeScripts, fn ($v) => $v !== '' && $v !== null));
        if (($error = $this->typeScriptsError($typeScripts, $product)) !== null) {
            $this->addError('actionTypeScripts', $error);

            return;
        }
        try {
            $feeRules = \App\Support\MoneyRules::parse($this->actionFeeRules);
        } catch (\InvalidArgumentException $e) {
            $this->addError('actionFeeRules', $e->getMessage());

            return;
        }

        try {
            $limits = \App\Support\LimitRules::parseLine($this->actionLimits);
        } catch (\InvalidArgumentException $e) {
            $this->addError('actionLimits', $e->getMessage());

            return;
        }

        $action = ServiceAction::updateOrCreate(['id' => $this->actionId, 'service_id' => $service->id], [
            'code' => $this->actionCode,
            'name' => $this->actionName,
            'ussd_code' => $this->actionUssd ?: null,
            'timeout_seconds' => $this->actionTimeout,
            'requires_pin' => $this->actionRequiresPin,
            'is_active' => $this->actionActive,
            'steps' => $steps,
            'script_id' => $this->actionScriptId !== '' ? (int) $this->actionScriptId : null,
            'type_scripts' => $typeScripts ?: null,
            'rules' => $rules,
            'rule_set_ids' => array_values(array_unique(array_map('intval', $this->actionRuleSetIds))) ?: null,
            'product_id' => $this->actionProductId !== '' ? (int) $this->actionProductId : null,
            'operators' => array_values($this->actionOperators) ?: null,
            'account_kind' => $this->actionAccountKind !== '' ? $this->actionAccountKind : null,
            'fee_rules' => $feeRules,
            'limit_group' => $this->actionLimitGroup !== '' ? $this->actionLimitGroup : null,
            'limits' => $limits,
        ]);

        activity('services')->causedBy(auth()->user())->performedOn($action)->event($this->actionId ? 'updated' : 'created')
            ->log("Action \"{$action->name}\" of {$service->name} " . ($this->actionId ? 'updated' : 'created'));

        $this->resetActionForm();
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Action saved']);
    }

    public function deleteAction(int $id): void
    {
        $this->authorizeManage();
        $action = ServiceAction::where('service_id', $this->actionsServiceId)->findOrFail($id);
        $action->delete();

        if ($this->actionId === $id) {
            $this->resetActionForm();
        }
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Action deleted']);
    }

    // ── SMS rules ───────────────────────────────────────────────────────

    /** A rule this wallet uses (with its order here in pivot). */
    protected function walletRule(int $id): SmsRule
    {
        return Service::findOrFail($this->actionsServiceId)->smsRules()->where('sms_rules.id', $id)->firstOrFail();
    }

    public function editRule(int $id): void
    {
        $this->authorizeManage();
        $rule = $this->walletRule($id);

        $this->resetValidation();
        $this->ruleId = $rule->id;
        $this->ruleCode = $rule->code;
        $this->ruleName = $rule->name;
        $this->rulePattern = $rule->pattern;
        $this->ruleDoes = $rule->does;
        $this->ruleProductId = $rule->product_id ? (string) $rule->product_id : '';
        $this->ruleNeedsAccount = $rule->needs_account;
        $this->ruleActive = $rule->is_active;
        $this->ruleOrder = (int) $rule->pivot->sort_order;
    }

    public function resetRuleForm(): void
    {
        $this->resetValidation();
        $this->reset(['ruleId', 'ruleCode', 'ruleName', 'rulePattern', 'ruleProductId', 'linkRuleId']);
        $this->ruleDoes = SmsRule::MONEY_IN;
        $this->ruleNeedsAccount = true;
        $this->ruleActive = true;
        $this->ruleOrder = $this->nextRuleOrder();
    }

    /** Next free place before the tail (90 "no money in it", 100+ catch-all confirm). */
    protected function nextRuleOrder(): int
    {
        return $this->actionsServiceId ? SmsRule::nextOrder($this->actionsServiceId) : 10;
    }

    /** Edits the rule for every wallet that uses it; the order is this wallet's. */
    public function saveRule(): void
    {
        $this->authorizeManage();
        $service = Service::findOrFail($this->actionsServiceId);
        if ($this->ruleId) {
            $this->walletRule($this->ruleId);   // must be one of this wallet's
        }
        if (trim($this->ruleCode) === '' && trim($this->ruleName) !== '') {
            $this->ruleCode = SmsRule::codeFor($this->ruleName);
        }

        $this->validate([
            'ruleCode' => ['required', 'string', 'max:50', 'regex:/^[a-z0-9_]+$/', Rule::unique('sms_rules', 'code')->ignore($this->ruleId)],
            'ruleName' => 'required|string|max:100',
            'rulePattern' => 'required|string|max:500',
            'ruleDoes' => ['required', Rule::in(array_keys(SmsRule::DOES))],
            'ruleProductId' => 'nullable|integer|exists:products,id',
            'ruleOrder' => 'required|integer|min:0|max:9999',
        ], ['ruleCode.regex' => 'Use lowercase letters, digits and underscores.'],
            ['ruleCode' => 'code', 'ruleName' => 'name', 'rulePattern' => 'words', 'ruleDoes' => 'what it does', 'ruleOrder' => 'order']);

        $this->rulePattern = SmsRule::tidyPattern($this->rulePattern);
        if (! SmsRule::validPattern($this->rulePattern)) {
            $this->addError('rulePattern', 'Not a valid regular expression.');

            return;
        }

        $rule = SmsRule::updateOrCreate(['id' => $this->ruleId], [
            'code' => $this->ruleCode,
            'name' => $this->ruleName,
            'pattern' => $this->rulePattern,
            'does' => $this->ruleDoes,
            'product_id' => $this->ruleProductId !== '' ? (int) $this->ruleProductId : null,
            'needs_account' => $this->ruleNeedsAccount,
            'is_active' => $this->ruleActive,
        ]);
        // "Every SMS" goes behind the others, or they never get one.
        $order = $this->rulePattern === '.' ? max(100, $this->ruleOrder) : $this->ruleOrder;
        $rule->wallets()->syncWithoutDetaching([$service->id => ['sort_order' => $order]]);

        activity('services')->causedBy(auth()->user())->performedOn($rule)->event($this->ruleId ? 'updated' : 'created')
            ->log("SMS rule \"{$rule->code}\" of {$service->name} " . ($this->ruleId ? 'updated' : 'created'));

        $this->resetRuleForm();
        $this->dispatch('toast', ['type' => 'success', 'message' => 'SMS rule saved']);
    }

    /** Library: use a rule that other wallets already have (linked — fix it once, all get it). */
    public function linkRule(): void
    {
        $this->authorizeManage();
        $this->validate(['linkRuleId' => 'required|integer|exists:sms_rules,id'], [], ['linkRuleId' => 'rule']);
        $service = Service::findOrFail($this->actionsServiceId);
        $rule = SmsRule::findOrFail((int) $this->linkRuleId);

        $rule->wallets()->syncWithoutDetaching([$service->id => ['sort_order' => $this->nextRuleOrder()]]);
        activity('services')->causedBy(auth()->user())->performedOn($rule)->event('updated')
            ->log("SMS rule \"{$rule->code}\" now used by {$service->name}");

        $this->resetRuleForm();
        $this->dispatch('toast', ['type' => 'success', 'message' => "Using \"{$rule->name}\" — shared with its other wallets"]);
    }

    /**
     * Own copy for this wallet: a new rule takes the shared one's place here;
     * other wallets keep the original. Opens the copy to edit.
     */
    public function duplicateRule(int $id): void
    {
        $this->authorizeManage();
        $service = Service::findOrFail($this->actionsServiceId);
        $original = $this->walletRule($id);

        $copy = $original->replicate(['link_wallet_id']);
        $copy->code = static::freeCode($original->code);
        $copy->name = mb_substr($original->name . ' (copy)', 0, 100);
        $copy->save();

        $copy->wallets()->attach($service->id, ['sort_order' => (int) $original->pivot->sort_order]);
        $original->wallets()->detach($service->id);

        activity('services')->causedBy(auth()->user())->performedOn($copy)->event('created')
            ->log("SMS rule \"{$original->code}\" copied as \"{$copy->code}\" for {$service->name}");

        $this->editRule($copy->id);
        $this->dispatch('toast', ['type' => 'success', 'message' => "Own copy \"{$copy->code}\" made for {$service->name} — edit it below"]);
    }

    /** "bkacr" → "bkacr_2" (first code not taken). */
    public static function freeCode(string $code, string $table = 'sms_rules'): string
    {
        $base = mb_substr(preg_replace('/_\d+$/', '', $code), 0, 44);
        for ($n = 2; \Illuminate\Support\Facades\DB::table($table)->where('code', "{$base}_{$n}")->exists(); $n++);

        return "{$base}_{$n}";
    }

    /** On / off for every wallet that uses it. */
    public function toggleRule(int $id): void
    {
        $this->authorizeManage();
        $rule = $this->walletRule($id);
        $rule->update(['is_active' => ! $rule->is_active]);
    }

    /** Removes it from this wallet; a rule no wallet uses any more is deleted. */
    public function deleteRule(int $id): void
    {
        $this->authorizeManage();
        $rule = $this->walletRule($id);
        $rule->wallets()->detach($this->actionsServiceId);
        $gone = ! $rule->wallets()->exists();
        if ($gone) {
            $rule->delete();
        }

        if ($this->ruleId === $id) {
            $this->resetRuleForm();
        }
        $this->dispatch('toast', ['type' => 'success', 'message' => $gone ? 'SMS rule deleted' : 'Removed from this wallet — other wallets still use it']);
    }

    /** "Test an SMS": which rule catches this text and what it reads — nothing is saved. */
    public function testRule(): void
    {
        $this->validate(['testSms' => 'required|string|max:2000'], [], ['testSms' => 'SMS text']);
        $result = app(SmsTransactions::class)->preview(Service::findOrFail($this->actionsServiceId), $this->testSms);

        $this->testResult = [
            'rule' => $result['rule'] ? ['code' => $result['rule']->code, 'name' => $result['rule']->name] : null,
            'does' => $result['does'],
            'parsed' => $result['parsed'],
        ];
    }

    /** { "postpaid": 5 }: only types the linked service asks for. */
    protected function typeScriptsError(array $scripts, ?\App\Models\Product $product): ?string
    {
        $offered = $product ? $product->accountTypeOptions() : \App\Models\Transaction::ACCOUNT_TYPES;
        foreach (array_keys($scripts) as $type) {
            if (! isset($offered[$type])) {
                return "The service \"{$product?->name}\" doesn't ask for \"{$type}\". It asks: " . implode(', ', array_keys($offered)) . ' (Services → edit).';
            }
        }

        return null;
    }

    /** The steps written here become a library script, and this action links it. */
    public function saveStepsToLibrary(): void
    {
        $this->authorizeManage();
        $steps = json_decode($this->actionSteps, true);
        if (($error = $this->stepsError($steps)) !== null || $steps === []) {
            $this->addError('actionSteps', $error ?? 'Write the steps first.');

            return;
        }
        $script = \App\Models\UssdScript::create(['name' => mb_substr(trim($this->actionName) ?: 'Script', 0, 100), 'steps' => $steps]);
        $this->actionScriptId = (string) $script->id;
        $this->dispatch('toast', ['type' => 'success', 'message' => "Saved to the library as \"{$script->name}\" — Save the action to link it"]);
    }

    /** The issue rules written here become a library set, and this action links it. */
    public function saveRulesToLibrary(): void
    {
        $this->authorizeManage();
        $rules = json_decode($this->actionRules, true);
        if (($error = $this->rulesError($rules)) !== null || $rules === []) {
            $this->addError('actionRules', $error ?? 'Write the rules first.');

            return;
        }
        $set = \App\Models\UssdRuleSet::create(['name' => mb_substr((trim($this->actionName) ?: 'Action') . ' rules', 0, 100), 'rules' => $rules]);
        $this->actionRuleSetIds[] = (string) $set->id;
        $this->actionRules = '[]';
        $this->dispatch('toast', ['type' => 'success', 'message' => "Saved to the library as \"{$set->name}\" — Save the action to link it"]);
    }

    /** A copy of the action (off, hidden from POS / customer panel) to change for another use. */
    public function duplicateAction(int $id): void
    {
        $this->authorizeManage();
        $action = ServiceAction::where('service_id', $this->actionsServiceId)->findOrFail($id);

        $copy = $action->replicate();
        $copy->code = static::freeCode($action->code, 'service_actions');
        $copy->name = mb_substr($action->name . ' (copy)', 0, 100);
        $copy->is_active = false;
        $copy->show_in_pos = false;
        $copy->show_in_customer = false;
        $copy->save();

        activity('services')->causedBy(auth()->user())->performedOn($copy)->event('created')
            ->log("Action \"{$action->code}\" copied as \"{$copy->code}\"");

        $this->editAction($copy->id);
        $this->dispatch('toast', ['type' => 'success', 'message' => "Copy \"{$copy->code}\" made (off) — edit it below"]);
    }

    protected function stepsError(mixed $steps): ?string
    {
        return \App\Support\UssdScriptCheck::stepsError($steps);
    }

    protected function rulesError(mixed $rules): ?string
    {
        return \App\Support\UssdScriptCheck::rulesError($rules);
    }

    /** From the wallet page: ?edit=ID opens the wallet's form, ?actions=ID&tab=sms its actions / SMS rules. */
    public function mount(): void
    {
        if (! auth()->user()->can('service.manage')) {
            return;
        }
        $edit = (int) request()->query('edit');
        $actions = (int) request()->query('actions');
        if ($edit && Service::whereKey($edit)->exists()) {
            $this->openService($edit);
        } elseif ($actions && Service::whereKey($actions)->exists()) {
            $this->openActions($actions, request()->query('tab') === 'sms' ? 'sms' : 'actions');
            $action = (int) request()->query('action');
            if ($action && ServiceAction::where('service_id', $actions)->whereKey($action)->exists()) {
                $this->editAction($action);
            }
        }
    }

    public function render(): mixed
    {
        abort_unless(auth()->user()->can('service.view'), 403);

        return view('livewire.admin.services.service-list', [
            'services' => Service::withCount(['actions', 'sims', 'smsRules'])->withSum('accounts', 'balance')->orderBy('sort_order')->orderBy('name')->get(),
            'actionsService' => $this->actionsServiceId ? Service::with(['actions.product', 'actions.script:id,name', 'smsRules.product', 'smsRules.wallets:id,name'])->find($this->actionsServiceId) : null,
            'doesOptions' => SmsRule::DOES,
            // Library: rules other wallets use, to add here.
            'libraryRules' => $this->actionsServiceId && $this->modalTab === 'sms'
                ? SmsRule::with('wallets:id,name')->whereDoesntHave('wallets', fn ($q) => $q->whereKey($this->actionsServiceId))->orderBy('name')->get()
                : collect(),
            'scripts' => \App\Models\UssdScript::orderBy('name')->get(['id', 'name', 'steps']),
            'ruleSets' => \App\Models\UssdRuleSet::orderBy('name')->get(['id', 'name', 'rules']),
            'products' => \App\Models\Product::orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'category']),
            'operators' => \App\Livewire\Admin\Agents\AgentDetail::OPERATORS,
            'categories' => Service::CATEGORIES,
            'pinLengths' => Service::PIN_LENGTHS,
        ])->layout('layouts.admin.admin');
    }
}
