<?php

namespace App\Livewire\Admin\Services;

use App\Livewire\Admin\Agents\AgentDetail;
use App\Models\CommissionEntry;
use App\Models\CommissionRule;
use App\Models\Transaction;
use Illuminate\Validation\Rule;
use Livewire\Component;

/**
 * Library → Commission rules: saved once, given to any shop / service on the
 * Commission page. A change reaches every shop that has the rule.
 */
class CommissionRules extends Component
{
    public bool $ruleModal = false;
    public ?int $ruleId = null;
    public string $name = '';
    public string $basis = 'per';
    public string $value = '';
    public string $unit = 'taka';
    public string $step = '1000';
    public bool $fullSteps = false;
    public string $period = 'month';
    public string $min = '';
    public string $max = '';
    public string $maxEach = '';
    public array $operators = [];
    public array $accountTypes = [];

    protected function manage(): void
    {
        abort_unless(auth()->user()->can('shop.manage'), 403);
    }

    /** Common ones to start from. */
    public const EXAMPLES = [
        'per' => ['label' => '৳2 per 1,000', 'name' => '৳2 per 1,000', 'basis' => 'per', 'value' => '2', 'step' => '1000'],
        'percent' => ['label' => '0.2%', 'name' => '0.2%', 'basis' => 'each', 'value' => '0.2', 'unit' => 'percent'],
        'fixed' => ['label' => '৳5 each', 'name' => '৳5 each transaction', 'basis' => 'each', 'value' => '5'],
        'bonus' => ['label' => 'Bonus from ৳1,000', 'name' => '৳1,000+ bonus', 'basis' => 'each', 'value' => '5', 'min' => '1000'],
        'lac' => ['label' => 'Every 1 lac', 'name' => 'Every 1 lac', 'basis' => 'total', 'value' => '100', 'step' => '100000'],
    ];

    protected const RULE_FIELDS = ['name', 'basis', 'value', 'unit', 'step', 'fullSteps', 'period', 'min', 'max', 'maxEach', 'operators', 'accountTypes'];

    public function example(string $key): void
    {
        $this->manage();
        $this->resetValidation();
        $this->reset(self::RULE_FIELDS);
        $this->fill(collect(self::EXAMPLES[$key] ?? [])->except('label')->all());
    }

    public function openRule(?int $id = null, bool $copy = false): void
    {
        $this->manage();
        $this->resetValidation();
        $this->reset(self::RULE_FIELDS);
        $rule = $id ? CommissionRule::findOrFail($id) : null;
        $this->ruleId = $copy ? null : $rule?->id;
        if ($rule) {
            $text = fn ($v) => $v === null ? '' : str_replace(',', '', CommissionRule::number($v));
            $this->name = $rule->name . ($copy ? ' (copy)' : '');
            $this->basis = $rule->basis;
            $this->value = $text($rule->value);
            $this->unit = $rule->unit;
            $this->step = $text($rule->step) ?: '1000';
            $this->fullSteps = $rule->full_steps;
            $this->period = $rule->period ?? 'month';
            $this->min = $text($rule->conditions['min'] ?? null);
            $this->max = $text($rule->conditions['max'] ?? null);
            $this->maxEach = $text($rule->max_each);
            $this->operators = $rule->conditions['operators'] ?? [];
            $this->accountTypes = $rule->conditions['account_types'] ?? [];
        }
        $this->ruleModal = true;
    }

    public function updatedBasis(string $basis): void
    {
        $this->step = $basis === 'total' ? '100000' : '1000';
        if ($basis !== 'each') {
            $this->unit = 'taka';
        }
    }

    /** The form as a rule (not saved), null while the numbers are not there yet. */
    protected function ruleFromForm(): ?CommissionRule
    {
        $n = fn (string $v) => is_numeric($v = str_replace([',', '৳', ' '], '', $v)) ? (float) $v : null;
        $stepped = in_array($this->basis, ['per', 'total'], true);
        if (! $n($this->value) || ($stepped && ! $n($this->step))) {
            return null;
        }

        return new CommissionRule([
            'name' => trim($this->name),
            'basis' => $this->basis,
            'value' => $n($this->value),
            'unit' => $this->basis === 'each' ? $this->unit : 'taka',
            'step' => $stepped ? $n($this->step) : null,
            'full_steps' => $this->basis === 'per' && $this->fullSteps,
            'period' => $this->basis === 'total' ? $this->period : null,
            'max_each' => $this->basis === 'total' ? null : ($n($this->maxEach) ?: null),
            'conditions' => array_filter([
                'min' => $n($this->min) ?: null,
                'max' => $n($this->max) ?: null,
                'operators' => array_values($this->operators),
                'account_types' => array_values($this->accountTypes),
            ]) ?: null,
        ]);
    }

    public function saveRule(): void
    {
        $this->manage();
        foreach (['value', 'step', 'min', 'max', 'maxEach'] as $f) {
            $this->$f = str_replace([',', '৳', ' '], '', $this->$f);
        }
        $this->validate([
            'name' => 'required|string|max:100',
            'basis' => ['required', Rule::in(array_keys(CommissionRule::BASES))],
            'value' => 'required|numeric|gt:0|max:' . ($this->basis === 'each' && $this->unit === 'percent' ? '100' : '1000000'),
            'unit' => 'required|in:taka,percent',
            'step' => $this->basis === 'each' ? 'nullable' : 'required|numeric|min:1|max:1000000000',
            'period' => ['required', Rule::in(array_keys(CommissionRule::PERIODS))],
            'min' => 'nullable|numeric|min:0|max:1000000000',
            'max' => 'nullable|numeric|min:0|max:1000000000' . ($this->min !== '' ? '|gte:min' : ''),
            'maxEach' => 'nullable|numeric|min:0|max:1000000000',
            'operators.*' => Rule::in(array_keys(AgentDetail::OPERATORS)),
            'accountTypes.*' => Rule::in(array_keys(Transaction::ACCOUNT_TYPES)),
        ], [], ['value' => 'commission', 'step' => 'amount', 'min' => 'from', 'max' => 'up to', 'maxEach' => 'most']);

        $rule = $this->ruleId ? CommissionRule::findOrFail($this->ruleId) : new CommissionRule();
        $new = $this->ruleFromForm();
        // A running target counts sales towards its step; another step or period would re-count old sales.
        if ($rule->exists && ($rule->isTotal() || $new->isTotal())
            && [$rule->basis, $rule->step, $rule->period] != [$new->basis, $new->step, $new->period]
            && CommissionEntry::whereIn('commission_assignment_id', $rule->assignments()->select('id'))->exists()) {
            $this->addError('step', 'This rule has already counted sales. Only the commission and conditions can change — for another target make a copy.');

            return;
        }
        $rule->fill($new->only($rule->getFillable()))->save();
        activity()->performedOn($rule)->causedBy(auth()->user())->log("Commission rule {$rule->name}: {$rule->describe()}");
        $this->ruleModal = false;
        $this->dispatch('toast', ['type' => 'success', 'message' => "{$rule->name} saved"]);
    }

    public function deleteRule(int $id): void
    {
        $this->manage();
        $rule = CommissionRule::findOrFail($id);
        if ($rule->assignments()->notEnded()->exists()) {
            $this->dispatch('toast', ['type' => 'error', 'message' => "{$rule->name} is given to shops now — stop it there first."]);

            return;
        }
        $rule->delete();
        activity()->performedOn($rule)->causedBy(auth()->user())->log("Commission rule {$rule->name} deleted");
        $this->dispatch('toast', ['type' => 'success', 'message' => "{$rule->name} deleted"]);
    }

    public function render(): mixed
    {
        abort_unless(auth()->user()->canAny(['shop.manage', 'shop.all']), 403);

        return view('livewire.admin.services.commission-rules', [
            'rules' => CommissionRule::withCount(['assignments as running' => fn ($q) => $q->notEnded()])->orderBy('name')->get(),
            'formRule' => $this->ruleModal ? $this->ruleFromForm() : null,
            'operatorNames' => AgentDetail::OPERATORS,
        ]);
    }
}
