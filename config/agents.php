<?php

/*
 * Service agents — Android phones that run USSD actions (Admin → Agents).
 * See docs/android-phone-api.md for the app ↔ server contract.
 */
return [

    // Numbers typed without a country code (01711…) are read as this country.
    'default_dial_code' => env('AGENT_DEFAULT_DIAL_CODE', '+880'),

    // An agent counts as online when its last heartbeat is this recent.
    'online_seconds' => 120,

    // Most SIM slots a device may report.
    'max_sims' => 4,

    // WebSocket messages (AgentMessenger): an unacked message is re-sent
    // (same msg_id) after this many seconds, and marked failed after
    // max_attempts sends. Driven by `agents:retry-messages` (scheduler).
    'messaging' => [
        'ack_timeout_seconds' => (int) env('AGENT_ACK_TIMEOUT', 10),
        'max_attempts' => (int) env('AGENT_MAX_ATTEMPTS', 3),
        // agents:prune-messages (daily) deletes the message log after this many days.
        'keep_days' => (int) env('AGENT_MESSAGES_KEEP_DAYS', 30),
    ],

    // Jobs: the phone runs them one by one (a job may wait in its line).
    // When one runs past its time, the server asks the phone ("job.status")
    // before sending it to Check.
    'jobs' => [
        // No answer to job.status within this → Check.
        'answer_seconds' => (int) env('AGENT_JOB_ANSWER_SECONDS', 30),
        // The phone said queued / running → ask again after this.
        'recheck_seconds' => (int) env('AGENT_JOB_RECHECK_SECONDS', 60),
        // The USSD stopped answering in the middle: the phone cancels it after this many seconds
        // and runs its next job. Before the PIN it tries once more by itself, never after it.
        'step_wait_seconds' => (int) env('AGENT_JOB_STEP_WAIT_SECONDS', 25),
        // The same after the PIN (the wallet's last answer is slower).
        'final_wait_seconds' => (int) env('AGENT_JOB_FINAL_WAIT_SECONDS', 45),
        // An "ask_user" rule: how long the phone holds the USSD open for staff's answer.
        // The operator may close it sooner by itself.
        'ask_seconds' => (int) env('AGENT_JOB_ASK_SECONDS', 90),
        // Never longer than this in all, from when the phone got it → Check.
        'max_running_seconds' => (int) env('AGENT_JOB_MAX_RUNNING_SECONDS', 900),
    ],

    // WebSocket address given to approved phones (GET /phone/status → socket).
    // Blank: the host the phone used for the API, on REVERB_PORT (ws:// or wss://
    // by REVERB_SCHEME) — fine on a local network. Behind nginx set e.g.
    // AGENT_SOCKET_URL=wss://example.com (no path). With BROADCAST_CONNECTION=pusher
    // leave it blank: wss://ws-{PUSHER_APP_CLUSTER}.pusher.com is used.
    'socket_url' => env('AGENT_SOCKET_URL'),

    // QR pairing (Admin → Phones → Pair phone): the QR holds this server's
    // address and a one-time code. Set AGENT_SERVER_URL to the address phones
    // can reach (e.g. http://192.168.0.104:8000 on a local network).
    'pairing' => [
        'server_url' => env('AGENT_SERVER_URL', env('APP_URL')),
        'scan_minutes' => 10,      // the QR must be scanned within this
        'approve_minutes' => 30,   // then an admin approves within this
    ],

];
