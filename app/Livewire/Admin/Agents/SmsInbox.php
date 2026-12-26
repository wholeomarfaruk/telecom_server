<?php

namespace App\Livewire\Admin\Agents;

use App\Models\AgentDevice;
use App\Models\PhoneSms;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Admin → Phones → SMS Inbox: SMS the shop's phones received.
 *
 *  All            every SMS, newest first
 *  Conversations  grouped by phone SIM × sender (like a messaging app);
 *                 opening one marks it read
 */
class SmsInbox extends Component
{
    use WithPagination;

    /** all | conversations */
    #[Url(except: 'conversations')]
    public string $tab = 'conversations';

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $sender = '';

    #[Url(except: '')]
    public string $phone = '';

    /** Receiving number (the shop SIM it arrived on). */
    #[Url(except: '')]
    public string $number = '';

    /** Date range (Y-m-d, in the site's timezone). Blank = no limit. */
    #[Url(except: '')]
    public string $dateFrom = '';

    #[Url(except: '')]
    public string $dateTo = '';

    #[Url(except: false)]
    public bool $unreadOnly = false;

    /** Open conversation: "phoneId:slot:sender". */
    #[Url(except: '')]
    public string $conversation = '';

    public function updating($property): void
    {
        if (in_array($property, ['tab', 'search', 'sender', 'phone', 'number', 'dateFrom', 'dateTo', 'unreadOnly'], true)) {
            $this->resetPage();
        }
    }

    public function openConversation(string $key): void
    {
        $this->conversation = PhoneSms::parseConversationKey($key) ? $key : '';
        $this->tab = 'conversations';
    }

    public function closeConversation(): void
    {
        $this->conversation = '';
    }

    public function markAllRead(): void
    {
        PhoneSms::whereNull('read_at')->update(['read_at' => now()]);
        $this->dispatch('toast', ['type' => 'success', 'message' => 'All SMS marked as read']);
    }

    public function clearDates(): void
    {
        $this->reset(['dateFrom', 'dateTo']);
        $this->resetPage();
    }

    /** A picked day (site timezone) → its start / end as a stored (UTC) time. */
    protected function dayBound(string $date, bool $end): ?\Illuminate\Support\Carbon
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return null;
        }

        try {
            $day = \Illuminate\Support\Carbon::createFromFormat('Y-m-d', $date, site_timezone());
        } catch (\Throwable) {
            return null;
        }

        return ($end ? $day->endOfDay() : $day->startOfDay())->setTimezone(config('app.timezone'));
    }

    /** Filters shared by both tabs. */
    protected function filtered()
    {
        $search = trim($this->search);
        $from = $this->dayBound($this->dateFrom, false);
        $to = $this->dayBound($this->dateTo, true);

        return PhoneSms::query()
            ->when($search !== '', fn ($q) => $q->where(fn ($s) => $s->where('body', 'like', "%{$search}%")->orWhere('sender', 'like', "%{$search}%")))
            ->when($this->sender !== '', fn ($q) => $q->where('sender', $this->sender))
            ->when(ctype_digit($this->phone), fn ($q) => $q->where('agent_device_id', (int) $this->phone))
            ->when($this->number !== '', fn ($q) => $q->where('receiver', $this->number))
            ->when($from, fn ($q) => $q->where('received_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('received_at', '<=', $to))
            ->when($this->unreadOnly, fn ($q) => $q->whereNull('read_at'));
    }

    public function render(): mixed
    {
        abort_unless(auth()->user()->can('agent.view'), 403);

        $data = [
            'senders' => PhoneSms::query()->select('sender')->distinct()->orderBy('sender')->limit(200)->pluck('sender'),
            'phones' => AgentDevice::orderBy('nickname')->get(['id', 'nickname']),
            // Every number SMS arrived on, with how many and how many unread.
            'numbers' => PhoneSms::query()->whereNotNull('receiver')
                ->selectRaw('receiver, count(*) as total, sum(case when read_at is null then 1 else 0 end) as unread')
                ->groupBy('receiver')->orderBy('receiver')->get(),
            'phoneNames' => AgentDevice::withTrashed()->pluck('nickname', 'id'),
            'stats' => [
                'total' => PhoneSms::count(),
                'today' => PhoneSms::where('received_at', '>=', local_today())->count(),
                'unread' => PhoneSms::whereNull('read_at')->count(),
            ],
            'messages' => null,
            'conversations' => null,
            'lastMessages' => collect(),
            'thread' => null,
            'threadInfo' => null,
        ];

        if ($this->tab === 'all') {
            $data['messages'] = $this->filtered()
                ->with(['agentDevice:id,nickname', 'sim:id,msisdn,slot', 'smsRule:id,code'])
                ->orderByDesc('received_at')->orderByDesc('id')
                ->paginate(30);
        } else {
            $data['conversations'] = $this->filtered()
                ->selectRaw('agent_device_id, slot, sender, max(receiver) as receiver, max(received_at) as last_at, max(id) as last_id, count(*) as total, sum(case when read_at is null then 1 else 0 end) as unread')
                ->groupBy('agent_device_id', 'slot', 'sender')
                ->orderByDesc('last_at')
                ->paginate(30);
            $data['lastMessages'] = PhoneSms::whereIn('id', $data['conversations']->pluck('last_id'))->get()->keyBy('id');

            if ($parsed = PhoneSms::parseConversationKey($this->conversation)) {
                [$phoneId, $slot, $sender] = $parsed;

                // You're looking at it → it's read (also new ones arriving while open).
                PhoneSms::inConversation($phoneId, $slot, $sender)->whereNull('read_at')->update(['read_at' => now()]);

                $data['thread'] = PhoneSms::inConversation($phoneId, $slot, $sender)
                    ->with('sim:id,msisdn')
                    ->orderByDesc('received_at')->orderByDesc('id')
                    ->limit(200)->get()->reverse()->values();
                $data['threadInfo'] = [
                    'sender' => $sender,
                    'phone' => $data['phoneNames'][$phoneId] ?? "Phone #{$phoneId}",
                    'phoneId' => $phoneId,
                    'phoneExists' => AgentDevice::whereKey($phoneId)->exists(),   // not deleted
                    'slot' => $slot,
                    'msisdn' => $data['thread']->last()?->receiver ?? $data['thread']->last()?->sim?->msisdn,
                ];
            }
        }

        return view('livewire.admin.agents.sms-inbox', $data)->layout('layouts.admin.admin');
    }
}
