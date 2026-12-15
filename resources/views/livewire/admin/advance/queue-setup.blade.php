<div x-data x-init="$store.pageName = { name: 'Queue Setup', slug: 'queue-setup' }">
    <div class="bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">
        <div class="px-6 py-5 border-b border-gray-100 flex items-center gap-3">
            <div class="w-9 h-9 rounded-xl bg-cyan-100 flex items-center justify-center shrink-0">
                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5 text-cyan-600" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M8.25 6.75h12M8.25 12h12m-12 5.25h12M3.75 6.75h.007v.008H3.75V6.75Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0ZM3.75 12h.007v.008H3.75V12Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm-.375 5.25h.007v.008H3.75v-.008Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z"/>
                </svg>
            </div>
            <div>
                <h2 class="text-sm font-semibold text-gray-900">Queue Setup</h2>
                <p class="text-xs text-gray-400">Current queue configuration and operational notes</p>
            </div>
        </div>

        <livewire:admin.advance.queue-monitor wire:key="queue-monitor" />

        <div class="px-6 py-5 space-y-5">
            {{-- Connection / driver --}}
            <div>
                <p class="text-xs font-semibold text-gray-400 uppercase tracking-wide mb-3">Current Configuration</p>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1.5">Queue Connection</label>
                        <input type="text" value="{{ $queueConnection }}" disabled
                            class="w-full rounded-lg border border-gray-200 bg-gray-50 px-3 py-2.5 text-sm text-gray-500 font-mono">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1.5">Failed Job Driver</label>
                        <input type="text" value="{{ $queueFailedDriver }}" disabled
                            class="w-full rounded-lg border border-gray-200 bg-gray-50 px-3 py-2.5 text-sm text-gray-500 font-mono">
                    </div>
                </div>
                <p class="text-xs text-gray-400 mt-1.5">Switching queue drivers requires updating .env and restarting workers — shown here for reference only.</p>
            </div>

            {{-- Queue name --}}
            <div class="border-t border-gray-100 pt-4">
                <label class="block text-sm font-medium text-gray-700 mb-1.5">Default Queue Name</label>
                <input type="text" value="{{ $queueName }}" disabled
                    class="w-full rounded-lg border border-gray-200 bg-gray-50 px-3 py-2.5 text-sm text-gray-500 font-mono">
                <p class="text-xs text-gray-400 mt-1.5">
                    Read-only. Change <code class="bg-gray-100 px-1 rounded">QUEUE_CONNECTION</code>
                    @if ($queueConnection === 'database')
                        (or <code class="bg-gray-100 px-1 rounded">DB_QUEUE</code>)
                    @endif
                    in <code class="bg-gray-100 px-1 rounded">.env</code> to update.
                    @if ($queueConnection === 'sync')
                        Currently set to <code class="bg-gray-100 px-1 rounded">sync</code> — jobs run immediately inline rather than being queued.
                    @endif
                </p>
            </div>

            {{-- Worker command --}}
            <div class="border-t border-gray-100 pt-4">
                <label class="block text-sm font-medium text-gray-700 mb-1.5">Queue Worker Command</label>
                <div class="rounded-lg bg-gray-900 px-4 py-3 overflow-x-auto">
                    <code class="text-sm text-emerald-400 whitespace-nowrap">php artisan queue:work --queue={{ $queueName }} --sleep=3 --tries=3</code>
                </div>
                <p class="text-xs text-gray-400 mt-1.5">Run this command on the server (e.g. under Supervisor) to process queued jobs — emails, SMS and notifications. Without Supervisor, the scheduler cron below also drains the queue every minute.</p>
            </div>

            {{-- Cron / Supervisor --}}
            <div class="border-t border-gray-100 pt-4">
                <label class="block text-sm font-medium text-gray-700 mb-1.5">Cron / Supervisor Config Path</label>
                <input wire:model="queue_cron_supervisor_path" type="text" placeholder="e.g. /etc/supervisor/conf.d/laravel-worker.conf"
                    class="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm font-mono focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                @error('queue_cron_supervisor_path') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                <p class="text-xs text-gray-400 mt-1.5">Where this server's Supervisor config for the worker process lives — saved here for the team, not read by the app.</p>

                <label class="block text-sm font-medium text-gray-700 mt-4 mb-1.5">Laravel Scheduler Cron Entry</label>
                <div class="rounded-lg bg-gray-900 px-4 py-3 overflow-x-auto">
                    <code class="text-sm text-emerald-400 whitespace-nowrap">* * * * * cd {{ base_path() }} && php artisan schedule:run >> /dev/null 2>&1</code>
                </div>
            </div>

            {{-- Notes --}}
            <div class="border-t border-gray-100 pt-4">
                <label class="block text-sm font-medium text-gray-700 mb-1.5">Notes</label>
                <textarea wire:model="queue_notes" rows="6" placeholder="e.g. worker restart procedure, escalation contact..."
                    class="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500"></textarea>
                @error('queue_notes') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                <p class="text-xs text-gray-400 mt-1.5">Free-text ops documentation, saved here for the team.</p>
            </div>
        </div>

        @can('queue_setup.manage')
            <div class="px-6 py-4 bg-gray-50 border-t border-gray-100 flex items-center justify-end">
                <button type="button" wire:click="save" wire:loading.attr="disabled" wire:target="save"
                    class="inline-flex items-center gap-2 px-5 py-2.5 text-sm font-medium text-white bg-indigo-600 rounded-xl hover:bg-indigo-700 transition shadow-sm disabled:opacity-60">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M17 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V7l-4-4Z"/>
                        <path stroke-linecap="round" stroke-linejoin="round" d="M17 3v4H9V3"/>
                    </svg>
                    Save Notes
                </button>
            </div>
        @endcan
    </div>
</div>
