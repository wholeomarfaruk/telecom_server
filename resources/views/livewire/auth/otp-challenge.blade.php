<div class="bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden"
     x-data="{
        wait: {{ (int) $cooldown }},
        tick() { if (this.wait > 0) { this.wait--; setTimeout(() => this.tick(), 1000) } }
     }"
     x-init="tick()"
     x-on:otp-sent.window="wait = {{ \App\Support\SecuritySettings::resendSeconds() }}; tick()">

    <div class="px-6 py-5 border-b border-gray-100 flex items-start gap-3">
        <div class="w-10 h-10 rounded-xl bg-indigo-100 text-indigo-600 flex items-center justify-center shrink-0">
            <i class="bx {{ $channel === 'sms' ? 'bx-message-rounded-dots' : 'bx-envelope' }} text-xl"></i>
        </div>
        <div class="min-w-0">
            <h1 class="text-base font-semibold text-gray-900">Verify it's you</h1>
            @if($destination)
                <p class="text-xs text-gray-500 mt-0.5">
                    We sent a {{ $codeLength }}-digit code {{ $channel === 'sms' ? 'by SMS to' : 'to' }}
                    <span class="font-medium text-gray-700">{{ $destination }}</span>.
                    It expires in {{ $minutes }} minutes.
                </p>
            @endif
        </div>
    </div>

    <form wire:submit.prevent="verify" class="px-6 py-5 space-y-4">
        @if($notice && ! $errors->any())
            <div class="rounded-xl bg-emerald-50 border border-emerald-100 px-4 py-2.5 text-xs text-emerald-700">{{ $notice }}</div>
        @endif

        <div>
            <label for="otp-code" class="block text-sm font-medium text-gray-700 mb-1.5">Verification code</label>
            <input id="otp-code" type="text" wire:model="code" inputmode="numeric" autocomplete="one-time-code"
                maxlength="{{ $codeLength + 2 }}" autofocus placeholder="{{ str_repeat('•', $codeLength) }}"
                class="w-full rounded-lg border border-gray-300 px-3 py-3 text-center text-xl tracking-[0.5em] font-mono focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
            @error('code') <p class="text-xs text-red-600 mt-1.5">{{ $message }}</p> @enderror
        </div>

        <button type="submit" wire:loading.attr="disabled" wire:target="verify"
            class="w-full inline-flex items-center justify-center gap-2 px-5 py-2.5 text-sm font-medium text-white bg-indigo-600 rounded-xl hover:bg-indigo-700 transition shadow-sm disabled:opacity-60">
            <i class="bx bx-loader-alt animate-spin" wire:loading wire:target="verify"></i>
            Verify &amp; sign in
        </button>

        <div class="flex items-center justify-between text-xs pt-1">
            <button type="button" wire:click="resend" x-bind:disabled="wait > 0"
                class="text-indigo-600 hover:text-indigo-700 disabled:text-gray-400 disabled:cursor-not-allowed">
                <span x-show="wait > 0">Resend code in <span x-text="wait"></span>s</span>
                <span x-show="wait <= 0">Resend code</span>
            </button>
            <a href="{{ route('login') }}" class="text-gray-500 hover:text-gray-700">Back to login</a>
        </div>

        @if(count($otherChannels) || $hasTotp)
            <div class="pt-3 border-t border-gray-100 space-y-1.5">
                <p class="text-[11px] font-semibold uppercase tracking-wide text-gray-400">Try another way</p>
                @foreach($otherChannels as $other)
                    <button type="button" wire:click="useChannel('{{ $other }}')"
                        class="flex items-center gap-2 text-xs text-gray-600 hover:text-indigo-600">
                        <i class="bx {{ $other === 'sms' ? 'bx-message-rounded-dots' : 'bx-envelope' }}"></i>
                        Send the code {{ $other === 'sms' ? 'by SMS' : 'by email' }} instead
                    </button>
                @endforeach
                @if($hasTotp)
                    <a href="{{ route('two-factor.login') }}" class="flex items-center gap-2 text-xs text-gray-600 hover:text-indigo-600">
                        <i class="bx bx-mobile-alt"></i> Use my authenticator app or a recovery code
                    </a>
                @endif
            </div>
        @endif
    </form>
</div>
