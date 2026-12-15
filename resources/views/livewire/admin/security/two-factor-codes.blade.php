<div class="space-y-4">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h3 class="text-lg font-medium text-gray-900">Two-step sign-in</h3>
            <p class="mt-1 text-sm text-gray-600">After your password, confirm it's you with a second step.</p>
        </div>
        @if($current)
            <span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-3 py-1 text-xs font-semibold text-emerald-700 ring-1 ring-inset ring-emerald-600/20">
                <i class="bx bx-shield-quarter"></i> On · {{ $current->label() }}
            </span>
        @else
            <span class="inline-flex items-center gap-1.5 rounded-full bg-amber-50 px-3 py-1 text-xs font-semibold text-amber-700 ring-1 ring-inset ring-amber-600/20">
                <i class="bx bx-shield-x"></i> Off
            </span>
        @endif
    </div>

    @if(! $current && $enforced)
        <p class="text-xs text-indigo-700 bg-indigo-50 rounded-lg px-3 py-2">
            Your organization requires a second step for admin access — until you choose a method, a code is emailed to you at each sign-in.
        </p>
    @endif

    @error('setup') <p class="text-sm text-red-600">{{ $message }}</p> @enderror

    <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
        @foreach([
            ['method' => \App\Enums\User\TwoFactorMethod::EMAIL, 'ready' => $emailReady, 'allowed' => $emailAllowed, 'to' => $emailMasked,
             'why' => $emailAllowed ? 'Email sending is not configured.' : 'Disabled by the administrator.'],
            ['method' => \App\Enums\User\TwoFactorMethod::SMS, 'ready' => $smsReady, 'allowed' => $smsAllowed, 'to' => $phoneMasked,
             'why' => ! $smsAllowed ? 'Disabled by the administrator.' : (! $hasPhone ? 'Add a phone number (with country code) to your profile first.' : 'SMS gateway is not configured.')],
        ] as $opt)
            @php $active = $current === $opt['method']; $m = $opt['method']; @endphp
            <div class="rounded-xl border p-4 flex flex-col {{ $active ? 'border-emerald-400 bg-emerald-50/40 ring-1 ring-emerald-400' : 'border-gray-200' }}">
                <div class="flex items-center gap-2">
                    <i class="bx {{ $m->icon() }} text-xl {{ $active ? 'text-emerald-600' : 'text-gray-500' }}"></i>
                    <span class="text-sm font-semibold text-gray-900">{{ $m->label() }}</span>
                    @if($active) <span class="ml-auto text-[10px] font-bold uppercase text-emerald-700">Active</span> @endif
                </div>
                <p class="text-xs text-gray-500 mt-1.5 flex-1">{{ $m->description() }}</p>
                @if($opt['ready'])
                    <p class="text-xs text-gray-400 mt-2 font-mono truncate">{{ $opt['to'] }}</p>
                    @unless($active)
                        <button type="button" wire:click="startSetup('{{ $m->value }}')" wire:loading.attr="disabled"
                            class="mt-3 inline-flex items-center justify-center gap-1.5 px-3 py-1.5 text-xs font-medium text-indigo-700 bg-indigo-50 rounded-lg hover:bg-indigo-100 transition">
                            Use {{ Str::lower($m->label()) }}s
                        </button>
                    @endunless
                @else
                    <p class="text-xs text-amber-700 mt-2">{{ $opt['why'] }}</p>
                @endif
            </div>
        @endforeach

        @php $totp = \App\Enums\User\TwoFactorMethod::TOTP; $totpActive = $current === $totp; @endphp
        <div class="rounded-xl border p-4 flex flex-col {{ $totpActive ? 'border-emerald-400 bg-emerald-50/40 ring-1 ring-emerald-400' : 'border-gray-200' }}">
            <div class="flex items-center gap-2">
                <i class="bx {{ $totp->icon() }} text-xl {{ $totpActive ? 'text-emerald-600' : 'text-gray-500' }}"></i>
                <span class="text-sm font-semibold text-gray-900">{{ $totp->label() }}</span>
                @if($totpActive) <span class="ml-auto text-[10px] font-bold uppercase text-emerald-700">Active</span> @endif
            </div>
            <p class="text-xs text-gray-500 mt-1.5 flex-1">{{ $totp->description() }}</p>
            <p class="text-xs text-gray-400 mt-2">{{ $totpActive ? 'Manage it in the section below.' : 'Set it up in the "Two Factor Authentication" section below.' }}</p>
        </div>
    </div>

    {{-- Confirm a channel --}}
    @if($setupChannel)
        <form wire:submit.prevent="confirmSetup" class="rounded-xl border border-indigo-200 bg-indigo-50/50 p-4 space-y-3">
            <p class="text-sm text-gray-700">
                Enter the code we just sent {{ $setupChannel === 'sms' ? 'by SMS to ' . $phoneMasked : 'to ' . $emailMasked }}.
                @if($current === \App\Enums\User\TwoFactorMethod::TOTP)
                    <span class="block text-xs text-amber-700 mt-1">This replaces your authenticator app (and its recovery codes).</span>
                @endif
            </p>
            <div class="flex flex-wrap gap-2">
                <input type="text" wire:model="setupCode" inputmode="numeric" autocomplete="one-time-code" placeholder="Code"
                    class="w-40 rounded-lg border border-gray-300 px-3 py-2 text-center font-mono tracking-widest text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                <button type="submit" class="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700">Confirm &amp; turn on</button>
                <button type="button" wire:click="startSetup('{{ $setupChannel }}')" class="px-3 py-2 text-xs text-indigo-700 hover:underline">Resend</button>
                <button type="button" wire:click="cancelSetup" class="px-3 py-2 text-xs text-gray-500 hover:underline">Cancel</button>
            </div>
            @error('setupCode') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
        </form>
    @endif

    {{-- Turn off --}}
    @if($current && $current->isDelivered())
        <div class="pt-2">
            @if($confirmingDisable)
                <form wire:submit.prevent="disable" class="flex flex-wrap items-start gap-2">
                    <div>
                        <input type="password" wire:model="password" placeholder="Current password" autocomplete="current-password"
                            class="w-56 rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-red-500 focus:ring-1 focus:ring-red-500">
                        @error('password') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <button type="submit" class="px-4 py-2 text-sm font-medium text-white bg-red-600 rounded-lg hover:bg-red-700">Turn off</button>
                    <button type="button" wire:click="$set('confirmingDisable', false)" class="px-3 py-2 text-xs text-gray-500 hover:underline">Cancel</button>
                </form>
            @else
                <button type="button" wire:click="$set('confirmingDisable', true)" class="text-sm text-red-600 hover:text-red-700">
                    Turn off two-step sign-in
                </button>
            @endif
        </div>
    @endif
</div>
