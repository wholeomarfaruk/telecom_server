<?php

namespace App\Livewire\Admin\Advance;

use App\Models\Setting;
use Livewire\Component;

/**
 * Advance → Media: thumbnail generation settings
 * (see App\Services\Media\ThumbnailService).
 */
class MediaSettings extends Component
{
    public bool $thumbnail_enabled = true;
    public $thumbnail_width = 200;   // untyped: an emptied number input must reach validation (Livewire would reset a typed int)
    public string $thumbnail_format = 'avif';
    public $thumbnail_quality = 65;

    public function mount(): void
    {
        $this->thumbnail_enabled = (bool) Setting::get('thumbnail_enabled', config('media.thumbnail.enabled'), 'media');
        $this->thumbnail_width = (int) Setting::get('thumbnail_width', config('media.thumbnail.width'), 'media');
        $this->thumbnail_format = (string) Setting::get('thumbnail_format', config('media.thumbnail.format'), 'media');
        $this->thumbnail_quality = (int) Setting::get('thumbnail_quality', config('media.thumbnail.quality'), 'media');
    }

    public function save(): void
    {
        abort_unless(auth()->user()->can('media_settings.manage'), 403);

        $this->validate([
            'thumbnail_width' => 'required|integer|min:50|max:1000',
            'thumbnail_quality' => 'required|integer|min:1|max:100',
            'thumbnail_format' => 'required|in:avif',
        ]);

        $old = [
            'thumbnail_enabled' => (bool) Setting::get('thumbnail_enabled', config('media.thumbnail.enabled'), 'media'),
            'thumbnail_width' => Setting::get('thumbnail_width', config('media.thumbnail.width'), 'media'),
            'thumbnail_format' => Setting::get('thumbnail_format', config('media.thumbnail.format'), 'media'),
            'thumbnail_quality' => Setting::get('thumbnail_quality', config('media.thumbnail.quality'), 'media'),
        ];

        Setting::set('thumbnail_enabled', $this->thumbnail_enabled ? '1' : '0', 'media');
        Setting::set('thumbnail_width', (int) $this->thumbnail_width, 'media');
        Setting::set('thumbnail_format', $this->thumbnail_format, 'media');
        Setting::set('thumbnail_quality', (int) $this->thumbnail_quality, 'media');

        $new = [
            'thumbnail_enabled' => $this->thumbnail_enabled,
            'thumbnail_width' => (int) $this->thumbnail_width,
            'thumbnail_format' => $this->thumbnail_format,
            'thumbnail_quality' => (int) $this->thumbnail_quality,
        ];

        if (array_filter(array_keys($new), fn ($k) => ($old[$k] ?? null) != $new[$k])) {
            activity('settings')
                ->causedBy(auth()->user())
                ->withProperties(['old' => $old, 'attributes' => $new])
                ->event('updated')
                ->log('Media settings were updated');
        }

        $this->dispatch('toast', ['type' => 'success', 'message' => 'Media settings saved']);
    }

    public function render()
    {
        abort_unless(auth()->user()->can('media_settings.view'), 403);

        return view('livewire.admin.advance.media-settings')->layout('layouts.admin.admin');
    }
}
