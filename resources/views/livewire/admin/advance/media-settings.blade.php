<div x-data x-init="$store.pageName = { name: 'Media Settings', slug: 'media-settings' }">
    <div class="bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">
        <div class="px-6 py-5 border-b border-gray-100 flex items-center gap-3">
            <div class="w-9 h-9 rounded-xl bg-sky-100 flex items-center justify-center shrink-0">
                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5 text-sky-600" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z"/>
                </svg>
            </div>
            <div>
                <h2 class="text-sm font-semibold text-gray-900">Thumbnail Settings</h2>
                <p class="text-xs text-gray-400">Controls the auto-generated preview image created for every uploaded photo.</p>
            </div>
        </div>

        <div class="px-6 py-5 space-y-5">
            <div class="flex items-center justify-between gap-4 rounded-xl border border-gray-200 px-4 py-3.5 {{ $thumbnail_enabled ? 'bg-gray-50' : 'bg-white' }}">
                <div>
                    <p class="text-sm font-medium text-gray-800">Generate Thumbnail</p>
                    <p class="text-xs text-gray-400 mt-0.5">New image uploads get a small preview variant queued automatically.</p>
                </div>
                <button wire:click="$toggle('thumbnail_enabled')" type="button"
                    class="relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-all focus:outline-none
                        {{ $thumbnail_enabled ? 'bg-emerald-500 ring-2 ring-emerald-200' : 'bg-gray-300' }}">
                    <span class="inline-block h-4 w-4 transform rounded-full bg-white shadow transition-transform
                        {{ $thumbnail_enabled ? 'translate-x-6' : 'translate-x-1' }}"></span>
                </button>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 border-t border-gray-100 pt-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1.5">Thumbnail Width (px)</label>
                    <input wire:model="thumbnail_width" type="number" min="50" max="1000"
                        class="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                    @error('thumbnail_width') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                    <p class="text-xs text-gray-400 mt-1.5">Height is calculated automatically to preserve aspect ratio — never cropped.</p>
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1.5">Thumbnail Format</label>
                    <select wire:model="thumbnail_format"
                        class="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                        <option value="avif">AVIF</option>
                    </select>
                    <p class="text-xs text-gray-400 mt-1.5">More formats can be added later.</p>
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1.5">Thumbnail Quality (%)</label>
                    <input wire:model="thumbnail_quality" type="number" min="1" max="100"
                        class="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500">
                    @error('thumbnail_quality') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
            </div>

            <p class="text-xs text-gray-400 border-t border-gray-100 pt-4">
                Changing these settings only affects new uploads. Use "Regenerate thumbnail" on an existing image in the Uploads page to apply new settings to it.
            </p>
        </div>

        @can('media_settings.manage')
            <div class="px-6 py-4 bg-gray-50 border-t border-gray-100 flex items-center justify-end">
                <button type="button" wire:click="save" wire:loading.attr="disabled" wire:target="save"
                    class="inline-flex items-center gap-2 px-5 py-2.5 text-sm font-medium text-white bg-indigo-600 rounded-xl hover:bg-indigo-700 transition shadow-sm disabled:opacity-60">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M17 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V7l-4-4Z"/>
                        <path stroke-linecap="round" stroke-linejoin="round" d="M17 3v4H9V3"/>
                    </svg>
                    Save Settings
                </button>
            </div>
        @endcan
    </div>
</div>
