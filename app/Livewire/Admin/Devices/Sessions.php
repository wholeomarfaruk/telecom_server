<?php

namespace App\Livewire\Admin\Devices;

use App\Models\User;
use App\Services\Auth\LoginSessions;
use App\Support\Devices\UserAgentParser;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * Admin → Devices → Signed-in sessions: who is logged in, on which panel and
 * device — and a remote "Log out" for any of them (e.g. your own account
 * still signed in to the customer panel on another phone).
 */
class Sessions extends Component
{
    #[Url(except: '')]
    public string $search = '';

    /** '' | admin | customer */
    #[Url(except: '')]
    public string $panel = '';

    public function logout(string $sessionId): void
    {
        abort_unless(auth()->user()->can('device.manage'), 403);

        try {
            app(LoginSessions::class)->end($sessionId, auth()->user());
            $this->dispatch('toast', ['type' => 'success', 'message' => 'Logged out — that device is back at the login page']);
        } catch (RuntimeException $e) {
            $this->dispatch('toast', ['type' => 'error', 'message' => $e->getMessage()]);
        }
    }

    public function logoutAll(int $userId): void
    {
        abort_unless(auth()->user()->can('device.manage'), 403);

        try {
            $count = app(LoginSessions::class)->endAllFor(User::findOrFail($userId), auth()->user());
            $this->dispatch('toast', ['type' => 'success', 'message' => "Logged out from {$count} session(s)"]);
        } catch (RuntimeException $e) {
            $this->dispatch('toast', ['type' => 'error', 'message' => $e->getMessage()]);
        }
    }

    public function render(LoginSessions $sessions, UserAgentParser $parser): mixed
    {
        abort_unless(auth()->user()->can('device.view'), 403);

        $all = $sessions->list();
        $search = mb_strtolower(trim($this->search));

        $rows = $all
            ->when(in_array($this->panel, \App\Support\AuthPanel::PANELS, true), fn ($c) => $c->where('panel', $this->panel))
            ->when($search !== '', fn ($c) => $c->filter(fn ($r) => str_contains(mb_strtolower($r->user->name . ' ' . $r->user->email . ' ' . $r->ip_address), $search)))
            ->each(function ($r) use ($parser) {
                if (! $r->device) {
                    $ua = $parser->parse((string) $r->user_agent);
                    $r->agent = trim(($ua['browser'] ?? 'Unknown browser') . ' on ' . ($ua['operating_system'] ?? 'unknown OS'));
                }
            });

        return view('livewire.admin.devices.sessions', [
            'rows' => $rows,
            'counts' => [
                'all' => $all->count(),
                'admin' => $all->where('panel', 'admin')->count(),
                'customer' => $all->where('panel', 'customer')->count(),
            ],
        ])->layout('layouts.admin.admin');
    }
}
