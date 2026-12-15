<?php

namespace App\Livewire\Admin\Advance;

use App\Models\Setting;
use Livewire\Component;

/**
 * Advance → Queue Setup: live worker monitor (QueueMonitor), the current
 * queue configuration (read-only, from .env) and the team's ops notes.
 */
class QueueSetup extends Component
{
    public string $queue_notes = '';
    public string $queue_cron_supervisor_path = '';

    public function mount(): void
    {
        $this->queue_notes = (string) Setting::get('notes', '', 'queue');
        $this->queue_cron_supervisor_path = (string) Setting::get('cron_supervisor_path', '', 'queue');
    }

    public function save(): void
    {
        abort_unless(auth()->user()->can('queue_setup.manage'), 403);

        $this->validate([
            'queue_notes' => 'nullable|string|max:5000',
            'queue_cron_supervisor_path' => 'nullable|string|max:255',
        ]);

        $old = [
            'notes' => Setting::get('notes', '', 'queue'),
            'cron_supervisor_path' => Setting::get('cron_supervisor_path', '', 'queue'),
        ];

        Setting::set('notes', $this->queue_notes, 'queue');
        Setting::set('cron_supervisor_path', $this->queue_cron_supervisor_path, 'queue');

        if ($old['notes'] !== $this->queue_notes || $old['cron_supervisor_path'] !== $this->queue_cron_supervisor_path) {
            activity('settings')
                ->causedBy(auth()->user())
                ->withProperties(['old' => $old, 'attributes' => [
                    'notes' => $this->queue_notes,
                    'cron_supervisor_path' => $this->queue_cron_supervisor_path,
                ]])
                ->event('updated')
                ->log('Queue notes were updated');
        }

        $this->dispatch('toast', ['type' => 'success', 'message' => 'Queue notes saved']);
    }

    public function render()
    {
        abort_unless(auth()->user()->can('queue_setup.view'), 403);

        return view('livewire.admin.advance.queue-setup', [
            'queueConnection' => config('queue.default'),
            'queueFailedDriver' => config('queue.failed.driver'),
            'queueName' => config('queue.connections.'.config('queue.default').'.queue', 'default'),
        ])->layout('layouts.admin.admin');
    }
}
