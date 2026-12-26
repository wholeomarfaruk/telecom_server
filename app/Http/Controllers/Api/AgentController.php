<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AgentDevice;
use App\Models\AgentSim;
use App\Models\AgentSimService;
use App\Services\Agents\AgentRegistrationService;
use App\Services\Agents\PhoneConnections;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Gate 2 for the Android app: register as a service agent (nickname + SIM
 * numbers), read the registration status, and — once approved — send
 * heartbeats and fetch the action config. See docs/android-phone-api.md.
 */
class AgentController extends Controller
{
    /** File or update the registration (nickname, SIM numbers, device key). */
    public function register(Request $request, AgentRegistrationService $agents): JsonResponse
    {
        $data = $request->validate([
            'nickname' => 'required|string|max:60',
            'app_version' => 'nullable|string|max:30',
            'public_key' => 'nullable|string|max:4000',
            'meta' => 'nullable|array',
            'sims' => 'present|array|max:' . (int) config('agents.max_sims', 4),
            'sims.*.slot' => 'required|integer|min:1|max:' . (int) config('agents.max_sims', 4) . '|distinct',
            'sims.*.number' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9 \-]{6,20}$/'],
            'sims.*.carrier' => 'nullable|string|max:60',
            'sims.*.subscription_id' => 'nullable|max:40',
        ]);

        $device = $request->attributes->get('device');
        $isNew = ! AgentDevice::where('device_id', $device->id)->exists();
        $agent = $agents->register($device, $request->user(), $data);

        return response()->json($this->statusPayload($agent), $isNew ? 201 : 200);
    }

    public function status(Request $request): JsonResponse
    {
        $agent = AgentDevice::where('device_id', $request->attributes->get('device')->id)->first();

        if (! $agent) {
            return response()->json(['ok' => true, 'phone' => null, 'sims' => []]);
        }

        return response()->json($this->statusPayload($agent));
    }

    /** Approved agents only: liveness + optional device health. */
    public function heartbeat(Request $request): JsonResponse
    {
        $data = $request->validate([
            'battery' => 'nullable|integer|min:0|max:100',
            'charging' => 'nullable|boolean',
            'network' => 'nullable|string|max:30',
            'app_version' => 'nullable|string|max:30',
        ]);

        /** @var AgentDevice $agent */
        $agent = $request->attributes->get('agent');
        $meta = array_merge((array) $agent->meta, ['health' => array_filter($data, fn ($v) => $v !== null) + ['at' => now()->toIso8601String()]]);

        $agent->update([
            'last_seen_at' => now(),
            'meta' => $meta,
            'app_version' => $data['app_version'] ?? $agent->app_version,
        ]);

        return response()->json(['ok' => true, 'server_time' => now()->toIso8601String()]);
    }

    /**
     * Approved phones only: SMS the phone received (same as socket "app-sms").
     * Send one, or a batch of buffered ones as { "messages": [ … ] }.
     */
    public function sms(Request $request, \App\Services\Agents\AgentMessenger $messenger): JsonResponse
    {
        $items = $request->has('messages') ? (array) $request->input('messages') : [$request->all()];

        validator(['messages' => $items], [
            'messages' => 'required|array|min:1|max:100',
            'messages.*.id' => 'nullable|string|max:64',
            'messages.*.slot' => 'nullable|integer|min:1|max:' . (int) config('agents.max_sims', 4),
            'messages.*.to' => 'nullable|string|max:20',
            'messages.*.from' => 'required|string|max:50',
            'messages.*.body' => 'required|string|max:5000',
            'messages.*.smsc' => 'nullable|string|max:30',
            'messages.*.received_at' => 'nullable',
            'messages.*.source' => 'nullable|in:sms,app',          // app = a wallet app's notification
            'messages.*.package' => 'nullable|string|max:100',
        ])->validate();

        $agent = $request->attributes->get('agent');
        $results = collect($items)->map(fn ($item) => [
            'id' => isset($item['id']) ? (string) $item['id'] : null,
            'status' => $messenger->recordIncomingSms($agent, (array) $item)['status'],   // stored | duplicate | invalid
        ]);

        return response()->json([
            'ok' => true,
            'stored' => $results->where('status', 'stored')->count(),
            'duplicates' => $results->where('status', 'duplicate')->count(),
            'results' => $results->values(),
        ]);
    }

    /**
     * Approved phones only: a wallet app receipt shared to the Telecom app (multipart:
     * image and / or text, package = the app that shared it, id = the phone's id).
     * It waits in POS → "Shared receipts" for staff; nothing is booked here.
     */
    public function proof(Request $request, \App\Services\Agents\SharedProofs $proofs): JsonResponse
    {
        $data = $request->validate([
            'id' => 'nullable|string|max:64',
            'image' => 'nullable|file|image|max:8192',
            'text' => 'nullable|string|max:5000',
            'ocr' => 'nullable|string|max:5000',          // the picture read on the phone (ML Kit)
            'package' => 'nullable|string|max:100',
            'shared_at' => 'nullable',
        ]);
        if (! $request->hasFile('image') && trim((string) ($data['text'] ?? '')) === '') {
            return response()->json(['ok' => false, 'code' => 'empty', 'message' => 'Send a picture or text.'], 422);
        }

        $result = $proofs->record($request->attributes->get('agent'), $data, $request->file('image'));

        return response()->json(['ok' => true, 'status' => $result['status'], 'proof_id' => $result['proof']->id]);
    }

    /** Approved phones only: a wallet balance the phone read (same as socket "app-balance"). */
    public function balance(Request $request, \App\Services\Agents\AgentMessenger $messenger): JsonResponse
    {
        $data = $request->validate([
            'slot' => 'required|integer|min:1|max:' . (int) config('agents.max_sims', 4),
            'wallet' => 'required|string|max:50',
            'balance' => 'required|numeric|min:0|max:999999999',
        ]);

        $account = $messenger->recordBalance($request->attributes->get('agent'), (int) $data['slot'], $data['wallet'], $data['balance']);

        return $account
            ? response()->json(['ok' => true, 'balance' => $account->balance])
            : response()->json(['ok' => false, 'code' => 'account_not_found', 'message' => 'This SIM has no such wallet assigned.'], 404);
    }

    /** Approved phones only: USSD result of a job (same as socket "app-job-result"). */
    public function jobResult(Request $request, \App\Services\Transactions\TransactionService $transactions): JsonResponse
    {
        $data = $request->validate([
            'msg_id' => 'required_without:transaction|nullable|uuid',
            'transaction' => 'required_without:msg_id|nullable|string|max:20',
            'status' => 'required|in:successful,success,failed,fail,waiting',
            'response' => 'nullable|string|max:2000',
            'reason' => 'nullable|string|max:250',
            'trx_id' => 'nullable|string|max:40',
            'balance' => 'nullable|numeric|min:0',
            'fee' => 'nullable|numeric|min:0',
            'asked' => 'nullable|boolean',           // ended at a list no staff answered
            'screens' => 'nullable|array|max:30',   // every USSD screen of the session, for the timeline
            'screens.*' => 'nullable|string|max:500',
            'pages' => 'nullable|array|max:20',     // an offer check: every page of the list
            'pages.*' => 'nullable|string|max:2000',
        ]);

        $tx = $transactions->applyResult($request->attributes->get('agent'), $data);
        if (! $tx && isset($data['msg_id']) && \App\Models\BalanceCheck::where('msg_id', $data['msg_id'])->exists()) {
            return response()->json(['ok' => true, 'balance_check' => true]);
        }
        if (! $tx && \App\Services\Transactions\OfferChecks::find($request->attributes->get('agent'), $data)) {
            return response()->json(['ok' => true, 'offer_check' => true]);
        }

        return $tx
            ? response()->json(['ok' => true, 'transaction' => $tx->reference, 'status' => $tx->status])
            : response()->json(['ok' => false, 'code' => 'job_not_found', 'message' => 'No such job for this phone.'], 404);
    }

    /** Approved phones only: "Pause jobs" / "Resume jobs" from the phone. */
    public function pause(Request $request, AgentRegistrationService $agents): JsonResponse
    {
        $data = $request->validate(['paused' => 'required|boolean']);

        /** @var AgentDevice $agent */
        $agent = $request->attributes->get('agent');
        $agents->setJobsPaused($agent, (bool) $data['paused']);

        return response()->json(['ok' => true, 'jobs_paused' => $agent->fresh()->jobsPaused()]);
    }

    /** Before every dial: may the phone run this job now? */
    public function jobStart(Request $request, \App\Services\Transactions\TransactionService $transactions): JsonResponse
    {
        $data = $request->validate(['msg_id' => 'required|uuid', 'attempt' => 'nullable|integer|min:0|max:10']);
        $answer = $transactions->startJob($request->attributes->get('agent'), $data['msg_id'], (int) ($data['attempt'] ?? 0));

        return $answer
            ? response()->json(['ok' => true] + $answer)
            : response()->json(['ok' => false, 'code' => 'job_not_found', 'message' => 'No such job for this phone.'], 404);
    }

    /** Approved phones only: "app-need-input" over HTTP (a USSD list, staff choose). */
    public function jobInput(Request $request, \App\Services\Transactions\TransactionService $transactions): JsonResponse
    {
        $data = $request->validate([
            'msg_id' => 'required|uuid',
            'input_id' => 'required|string|max:64',
            'screen' => 'required|string|max:2000',
            'seconds' => 'nullable|integer|min:1|max:300',
        ]);

        $tx = $transactions->askStaff($request->attributes->get('agent'), $data);

        return $tx
            ? response()->json(['ok' => true, 'transaction' => $tx->reference, 'status' => $tx->status])
            : response()->json(['ok' => false, 'code' => 'job_not_found', 'message' => 'No such job for this phone.'], 404);
    }

    /** Approved phones only: "app-job-status" over HTTP (queued / running / done / unknown). */
    public function jobStatus(Request $request, \App\Services\Transactions\TransactionService $transactions): JsonResponse
    {
        $data = $request->validate([
            'msg_id' => 'required_without:transaction|nullable|uuid',
            'transaction' => 'required_without:msg_id|nullable|string|max:20',
            'state' => 'required|in:queued,running,done,unknown',
            'position' => 'nullable|integer|min:1|max:1000',
            'note' => 'nullable|string|max:200',
            'screens' => 'nullable|array|max:30',   // the USSD screens of a try put back in the line
            'screens.*' => 'nullable|string|max:500',
        ]);

        $tx = $transactions->applyJobStatus($request->attributes->get('agent'), $data);
        if (! $tx && \App\Services\Transactions\OfferChecks::find($request->attributes->get('agent'), $data)) {
            return response()->json(['ok' => true, 'offer_check' => true]);
        }

        return $tx
            ? response()->json(['ok' => true, 'transaction' => $tx->reference, 'status' => $tx->status])
            : response()->json(['ok' => false, 'code' => 'job_not_found', 'message' => 'No such job for this phone.'], 404);
    }

    /** Approved phones only: "app-received" over HTTP (when the socket is down). */
    public function ack(Request $request, \App\Services\Agents\AgentMessenger $messenger): JsonResponse
    {
        $data = $request->validate(['msg_id' => 'required|uuid']);

        $message = $messenger->ack($request->attributes->get('agent'), $data['msg_id'], 'http');

        return $message
            ? response()->json(['ok' => true, 'status' => 'delivered'])
            : response()->json(['ok' => false, 'code' => 'message_not_found', 'message' => 'No such message for this phone.'], 404);
    }

    /**
     * Approved agents only: which SIM may run which service, and how
     * (USSD code, steps, rules). PINs are never included here — they travel
     * only inside a job.
     */
    public function config(Request $request): JsonResponse
    {
        /** @var AgentDevice $agent */
        $agent = $request->attributes->get('agent');

        $sims = $agent->sims()->with(['serviceAssignments.service.actions.product'])->get();

        return response()->json([
            'ok' => true,
            'sims' => $sims->map(fn (AgentSim $sim) => [
                'slot' => $sim->slot,
                'number' => $sim->msisdn,
                'operator' => $sim->operator,
                'usable' => $sim->setRelation('agentDevice', $agent)->isUsable(),
                'services' => $sim->serviceAssignments
                    ->filter(fn (AgentSimService $a) => $a->is_active && $a->service?->is_active)
                    ->map(fn (AgentSimService $a) => [
                        'code' => $a->service->code,
                        'name' => $a->service->name,
                        'provider' => $a->service->provider,
                        'category' => $a->service->category,
                        'logo_url' => $a->service->logoUrl() ? url($a->service->logoUrl()) : null,
                        'pin_required' => $a->service->pin_required,
                        'pin_length' => $a->service->pin_length,
                        'account_number' => $a->account_number,
                        'daily_limit' => $a->daily_limit,
                        'pin_set' => $a->hasPin(),
                        'balance' => $a->balance,
                        'balance_updated_at' => $a->balance_updated_at?->toIso8601String(),
                        'actions' => $a->service->actions->where('is_active', true)->map(fn ($action) => [
                            'code' => $action->code,
                            'name' => $action->name,
                            'service' => $action->product?->code,
                            'operators' => $action->operators,
                            'ussd_code' => $action->ussd_code,
                            'steps' => $action->stepsFor(null),
                            'type_scripts' => (object) collect($action->type_scripts ?? [])->mapWithKeys(fn ($v, $type) => [$type => $action->stepsFor($type)])->all(),
                            'rules' => $action->allRules(),
                            'timeout_seconds' => $action->timeout_seconds,
                            'requires_pin' => $action->usesPin(),
                        ])->values(),
                    ])->values(),
            ])->values(),
        ]);
    }

    protected function statusPayload(AgentDevice $agent): array
    {
        $agent->loadMissing(['sims.services']);

        return [
            'ok' => true,
            'phone' => [
                'id' => $agent->id,
                'nickname' => $agent->nickname,
                'status' => $agent->status,
                'status_note' => $agent->status_note,
                'public_key_fingerprint' => $agent->public_key_fingerprint,
                'jobs_paused' => $agent->jobsPaused(),
                'jobs_paused_by' => $agent->jobsPaused() ? ($agent->jobs_paused_by ? 'admin' : 'phone') : null,
            ],
            'sims' => $agent->sims->map(fn (AgentSim $sim) => [
                'slot' => $sim->slot,
                'label' => $sim->label,
                'registered_number' => $sim->msisdn,
                'operator' => $sim->operator,
                'reported_number' => $sim->reported_msisdn,
                'carrier' => $sim->reported_carrier,
                'match_status' => $sim->match_status,
                'match_label' => $sim->matchLabel(),
                'is_active' => $sim->is_active,
                'usable' => $sim->setRelation('agentDevice', $agent)->isUsable(),
                'services' => $sim->services->pluck('code')->values(),
            ])->values(),
            'socket' => $agent->isApproved() ? $this->socketInfo($agent) : null,
        ];
    }

    /**
     * Where an approved phone connects its WebSocket (Pusher protocol).
     * Pusher Channels (BROADCAST_CONNECTION=pusher): wss://ws-{cluster}.pusher.com.
     * Reverb without AGENT_SOCKET_URL: the host the phone reached the API on, REVERB_PORT.
     */
    protected function socketInfo(AgentDevice $agent): array
    {
        $driver = PhoneConnections::driver() ?? 'reverb';
        $conn = config("broadcasting.connections.{$driver}");
        $key = (string) ($conn['key'] ?? '');

        if (config("broadcasting.connections.{$driver}.driver") === 'pusher') {
            $base = config('agents.socket_url')
                ?: 'wss://ws-' . ($conn['options']['cluster'] ?? 'mt1') . '.pusher.com';
        } else {
            $base = config('agents.socket_url') ?: sprintf('%s://%s:%s',
                ($conn['options']['scheme'] ?? 'http') === 'https' ? 'wss' : 'ws',
                request()->getHost(),
                $conn['options']['port'] ?? 8080,
            );
        }

        return [
            'url' => rtrim((string) $base, '/') . '/app/' . $key . '?protocol=7&client=kotlin&version=1.0',
            'key' => $key,
            'channel' => 'private-phone.' . $agent->id,
            'auth_url' => url('/api/broadcasting/auth'),
        ];
    }
}
