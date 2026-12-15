{{--
    Phone number with a searchable country dial-code picker — use this for
    every phone field so numbers are always stored as  code + national number.

    <x-phone-input code="country_code" phone="phone" label="Phone" />
    <x-phone-input code="company_mobile_code" phone="company_mobile" label="Mobile" size="lg" />

    Props:
      code      Livewire property holding the dial code ("+880")
      phone     Livewire property holding the number
      label     optional label
      required  show the required star
      placeholder
      size      'md' (default) | 'lg' — matches the two input styles used in the admin
      live      bind the number with wire:model.live (default: deferred)
--}}
@props([
    'code',
    'phone',
    'label'       => null,
    'required'    => false,
    'placeholder' => 'Phone number',
    'size'        => 'md',
    'live'        => false,
])

@php
    $inputClasses = $size === 'lg'
        ? 'rounded-xl px-4 py-2.5 focus:ring-2 focus:ring-indigo-500/20 outline-none'
        : 'rounded-lg px-3 py-2.5 focus:ring-1 focus:ring-indigo-500';
@endphp

<div {{ $attributes->class(['min-w-0']) }}>
    @if($label)
        <label class="block text-xs font-medium text-gray-600 mb-1.5">
            {{ $label }} @if($required) <span class="text-red-500">*</span> @endif
        </label>
    @endif

    <div class="flex gap-2">
        @include('livewire.admin.users.partials._phone-code-picker', [
            'wireProperty' => $code,
            'inputClass'   => 'w-32 shrink-0',
        ])
        <input type="tel" inputmode="tel" autocomplete="tel-national"
            @if($live) wire:model.live.debounce.400ms="{{ $phone }}" @else wire:model="{{ $phone }}" @endif
            placeholder="{{ $placeholder }}"
            class="flex-1 min-w-0 w-full border border-gray-300 bg-white text-sm focus:border-indigo-500 {{ $inputClasses }}">
    </div>

    @error($code) <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
    @error($phone) <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
</div>
