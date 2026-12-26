# Android phone app ↔ server API

Contract for the Android app that signs in, registers as a service phone and
(later) runs USSD actions. All endpoints are JSON under `{server}/api`.

Send on every request:

```
Accept: application/json
Content-Type: application/json
Authorization: Bearer <token>      (all endpoints except /app/login)
```

Errors always look like:

```json
{ "ok": false, "code": "device_pending", "message": "Human-readable text to show the user" }
```

Show `message` to the user; branch on `code`.

---

## Two gates

| Gate | What it means | Who approves | Where |
|---|---|---|---|
| 1. Device access | This phone may sign in as this user | Admin → Devices → Access Requests | `POST /app/login` |
| 2. Service phone | This phone may handle actions (jobs, WebSocket) | Admin → Phones → All Phones | `POST /phone/register` |

Gate 1 applies to browsers too: a new browser can't sign in to the website or admin
panel until approved. Superadmins are never gated.

---

## Device identity (generate once per install)

On first launch generate and keep in private storage (EncryptedSharedPreferences):

- `device.id`: random UUID v4
- `device.secret`: 32–128 random characters (for example 48 chars from `SecureRandom`)

Send both on every login. The server stores only a hash of the secret. If the same
`id` later arrives with a different secret, login fails with
`device_identity_mismatch`. Uninstalling the app means a new id, which needs a new
approval.

---

## 1. Login: `POST /app/login`

Rate limit: 10 per minute.

```json
{
  "email": "user@example.com",
  "password": "••••••",
  "device": {
    "id": "6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b",
    "secret": "…48 random chars…",
    "brand": "realme",
    "model": "RMX3511",
    "os_version": "13",
    "sdk": 33,
    "app_version": "1.0.0"
  }
}
```

**200: approved**

```json
{
  "ok": true,
  "token": "12|xxxxxxxx",
  "token_type": "Bearer",
  "user": { "id": 5, "name": "Counter 1", "email": "user@example.com" },
  "device": { "id": 31, "approval": "approved" },
  "phone": null
}
```

`phone` is `null` until the phone is registered for services, then
`{ "id", "nickname", "status" }`.

**Failures**

| HTTP | code | App should |
|---|---|---|
| 422 | `invalid_credentials` | show error |
| 422 | (Laravel validation, `errors` object) | fix the form |
| 403 | `device_pending` | show "Waiting for admin approval (request #`request_id`)" and offer a **Retry** button |
| 403 | `device_rejected` | show message and stop |
| 403 | `device_revoked` | show message and stop |
| 403 | `device_identity_mismatch` | reinstall / contact admin |
| 403 | `account_disabled`, `login_blocked` | show message |
| 429 | (throttled) | wait and retry |

The first `device_pending` response files the access request and notifies the
admins. Retrying login later is how the app finds out it was approved.

One live token per device and user: a new login replaces the old token.

## 1b. Sign in with a QR: `POST /app/pair`

No email and password: an admin makes a QR (Admin → Phones → **Pair phone (QR)**), choosing the
account the phone signs in as (a work account, or the admin's own for their own phone) and whether
it **runs jobs**. The QR is JSON:

```json
{ "type": "telecom-pair", "v": 1, "server": "http://192.168.0.104:8000", "code": "…40 chars…" }
```

Take `server` as the API base (`{server}/api`) and keep it. Then send the code with the device
identity (same `device` object as login). Rate limit: 30 per minute.

```json
{ "code": "…", "device": { "id": "…uuid…", "secret": "…", "brand": "realme", "model": "RMX3511",
  "os_version": "13", "sdk": 33, "app_version": "1.0.0" } }
```

**202 `pair_pending`**: the admin sees the phone (brand, model) and approves it. Show "Waiting for
the admin" and send the same request again every `retry_after` (3) seconds.

```json
{ "ok": false, "code": "pair_pending", "message": "Waiting for the admin to approve this phone.",
  "retry_after": 3, "expires_at": "2026-12-12T03:40:00+06:00" }
```

**200**: approved. Same body as login (`token`, `user`, `device`, `phone`). Keep the token. A phone
paired as a service phone is approved on its first `POST /phone/register`, no second approval.

| HTTP | code | App should |
|---|---|---|
| 422 | `pair_invalid` | "Not a valid QR": scan again |
| 410 | `pair_expired` | ask for a new QR (scan within 10 min; approval within 30 min) |
| 409 | `pair_taken` | another phone used it: ask for a new QR |
| 409 | `pair_used` | already used: sign in again with a new QR |
| 403 | `pair_rejected` | show message and stop |
| 403 | `device_identity_mismatch`, `account_disabled`, `login_blocked` | as login |

## `GET /app/me`

Returns `user`, `device` and `phone` (same shape as login). Use it on app start to
check the token is still valid.

## `POST /app/logout`

Deletes the token.

### Token errors (any authenticated endpoint)

| HTTP | code | Meaning |
|---|---|---|
| 401 | (no code, `"Unauthenticated."`) | token missing or deleted → go to login |
| 401 | `token_invalid` | token not bound to a device → login again |
| 403 | `device_revoked` | admin revoked this phone; the token is deleted → login screen |
| 403 | `account_disabled` | user disabled; the token is deleted |

---

## 2. Phone registration: `POST /phone/register`

Call after login when the user wants this phone to handle actions. **Call it again
whenever** the nickname or a SIM number changes in the app. The call is
idempotent.

```json
{
  "nickname": "Realme counter 1",
  "app_version": "1.0.0",
  "public_key": "-----BEGIN PUBLIC KEY-----…",
  "sims": [
    { "slot": 1, "number": "01711000001", "carrier": "Grameenphone", "subscription_id": "3" },
    { "slot": 2, "number": "01811000002", "carrier": "Robi", "subscription_id": "4" }
  ]
}
```

- `sims` is required and lists **every SIM currently in the phone** (it may be an
  empty list). A slot left out is treated as removed.
- `number`: Android usually can't read the SIM's own number, so the app has a
  "set number" field per SIM. Send what the user typed, or `null`.
- `public_key` (optional, recommended): Android Keystore public key, kept for
  end-to-end PIN encryption later. Changing it on an approved phone sends it
  back to `pending`.
- Slots 1–4.

**201** (first registration) or **200** (update):

```json
{
  "ok": true,
  "phone": {
    "id": 4,
    "nickname": "Realme counter 1",
    "status": "pending",
    "status_note": null,
    "public_key_fingerprint": "a3f2…"
  },
  "sims": [
    {
      "slot": 1,
      "label": null,
      "registered_number": "+8801711000001",
      "operator": "gp",
      "reported_number": "+8801711000001",
      "carrier": "Grameenphone",
      "match_status": "matched",
      "match_label": "Matched",
      "is_active": true,
      "usable": false,
      "services": ["bkash"]
    }
  ]
}
```

`phone.status`: `pending` | `approved` | `rejected` | `disabled`.

### SIM matching

The admin registers each SIM's number on the server. The server compares it with
the number the app reports for the same slot. Numbers are normalized, so
`01711000001`, `+880 1711-000001` and `8801711000001` are equal.

| match_status | Meaning | Usable |
|---|---|---|
| `pending` | admin registered it, app hasn't reported the slot yet | no |
| `unregistered` | app reports it, admin hasn't registered a number | no |
| `unverified` | SIM present but no number set in the app | no |
| `matched` | numbers are equal | **yes** (if active and phone approved) |
| `mismatch` | numbers differ → admin is alerted | no |
| `missing` | admin registered it but the SIM is no longer in the phone → admin is alerted | no |

Show `match_label` next to each SIM in the app.

## `GET /phone/status`

Same body as register. `phone: null, sims: []` if not registered. Poll it, or call it
on app start, to see when the phone was approved.

Once approved it also says where the WebSocket is (`null` before):

```json
"socket": {
  "url": "ws://192.168.0.104:8080/app/<key>?protocol=7&client=kotlin&version=1.0",
  "key": "<key>",
  "channel": "private-phone.4",
  "auth_url": "http://192.168.0.104:8000/api/broadcasting/auth"
}
```

Use these as they are: the host is the one the app reached the API on (or the server's
`AGENT_SOCKET_URL`, e.g. `wss://example.com` behind nginx).

---

## Approved phones only

These return **403** with `phone_not_registered`, `phone_pending`,
`phone_rejected` or `phone_disabled` (plus `phone_status`) until the admin
approves the phone.

### `POST /phone/heartbeat`

Every ~60 s while the service runs. The admin panel shows the phone as online if
it sent a heartbeat in the last 2 minutes.

```json
{ "battery": 80, "charging": true, "network": "wifi", "app_version": "1.0.0" }
```

→ `{ "ok": true, "server_time": "2026-12-03T10:00:00+06:00" }`

### Received SMS: `POST /phone/sms`

Forward **every** SMS the phone receives (bKash, Nagad, operators …). The server keeps them
in Admin → Phones → SMS Inbox and will later use them to confirm recharges.

```json
{ "id": "1734", "slot": 1, "to": "01711000001", "from": "bKash", "body": "You have received Tk 500 … TrxID ABC123", "received_at": 1764720000000 }
```

- `slot`: **required in practice.** It tells the server which number the SMS arrived on (Android
  `subscription_id` → SIM slot). Without it the admin sees "Number unknown".
- `to` (optional): the receiving number, used when the slot can't be known.
- `id`: the phone's own SMS id (for example the Android inbox `_id`).
- `received_at`: epoch seconds or milliseconds, or an ISO date. **Always send it.** It is part
  of how duplicates are recognised.
- `from`: the sender **exactly as Android gives it** (`SmsMessage.getOriginatingAddress()`):
  don't trim, change capitals or clean it. The server's fake-SMS guard compares it exactly
  ("bKash" ≠ "BKASH" ≠ "bKash.").
- `smsc` (optional, recommended): the SMS centre, `SmsMessage.getServiceCenterAddress()`.
  The server learns which SMS centres each wallet's real SMS come through, and asks staff to
  check a money SMS that arrives through a new one.
- Buffered while offline? Send up to 100 at once: `{ "messages": [ {…}, {…} ] }`.

**Duplicates are never stored.** An SMS counts as already received when:
1. the same `id` was already sent by this phone, or
2. the same phone + slot + sender + text + `received_at` (to the second) exists. This works even
   with a new `id`, for example after a reinstall, or
3. without `received_at`: the same phone + slot + sender + text arrived in the last 10 minutes.

The reply says what happened to each SMS. Mark both `stored` and `duplicate` as done on the phone:

```json
{ "ok": true, "stored": 1, "duplicates": 1,
  "results": [ { "id": "1734", "status": "stored" }, { "id": "1735", "status": "duplicate" } ] }
```
- Over the WebSocket, send event `app-sms` with the same data (one SMS per event).

**Wallet app notifications.** Something done on a wallet app (bKash, Nagad, Rocket, Upay — send
money, cash in, recharge, meter, bill, fee, merchant payment …) sends no SMS, only the app's
notification. With Notification access on, the app sends those like an SMS:

```json
{ "id": "app-1734…", "source": "app", "package": "com.bKash.customerapp", "from": "com.bKash.customerapp",
  "body": "Send Money\nTk 500.00 sent to 01812565862 … TrxID DLK552RQNH", "received_at": 1764720000000 }
```

- Only notifications of wallet apps; never other apps'. `body` = title + big text.
- The server takes only a package the wallet lists (Admin → Services → wallet → "Wallet app",
  exact) and keeps it as that wallet's SMS on the SIM holding its account on this phone (status
  `invalid` otherwise). It is read by the same SMS rules; a missing balance is not doubted.

**Balance check job.** When a wallet SMS's balance doesn't add up (usually something done on the
app), the server sends a normal `job.assign` with `"transaction": null`, `"purpose": "balance"`
and the wallet's `check_balance` steps. Run it like any job and send `app-job-result` with
`balance` (or the screen in `response`): the server compares it with the SMS.

### Shared receipt: `POST /phone/proof`

Staff press **Share** on a wallet app receipt (bKash's share picture) — or share a screenshot
from the gallery — and pick **Send to Telecom server**. The app copies the picture, reads it on
the phone with ML Kit text recognition (free, offline; English letters and digits only, so the
TrxID and the numbers) and sends it, multipart:

| field | |
|---|---|
| `image` | the picture (≤ 8 MB) — or no picture when only text was shared |
| `id` | the phone's id for it: sent again = duplicate |
| `package` | the app that shared it (`Activity.getReferrer()`), e.g. `com.bKash.customerapp` |
| `text` | text the app shared with it (`EXTRA_TEXT`) |
| `ocr` | the picture's text read on the phone (ML Kit) |
| `shared_at` | ms since epoch |

```json
{ "ok": true, "status": "stored", "proof_id": 12 }
```

`status` is `stored` or `duplicate` (same id, or the same picture again). Nothing is booked:
the receipt waits in POS → **Shared receipts**; "Add entry" reads the picture in the browser
(Tesseract, Bangla + English) and staff confirm with their PIN. A TrxID already in the list
(found in `ocr` / `text`) links the receipt to that entry straight away. Not sent yet (offline):
kept in `files/proof_outbox/` and sent with the SMS outbox. 422 = dropped (not a picture, or empty).
Each new receipt also makes the phone run the wallet's `check_balance` job (once for receipts
shared within 2 minutes), so the server can cross-match the receipt's "new balance" with the
wallet's real balance.

### Wallet balance: `POST /phone/balance`

Send it whenever the phone learns a wallet's balance (after a recharge, from an SMS, or
from a balance check):

```json
{ "slot": 1, "wallet": "bkash", "balance": 1500.50 }
```

→ `{ "ok": true, "balance": "1500.50" }`. You get **404** `account_not_found` if that SIM
has no such wallet. Over the WebSocket, send the same data as event `app-balance`.

The server uses balances to choose a SIM: a job goes to an account that has enough balance,
on a phone that is connected.

### Pause jobs: `POST /phone/pause`

A phone (a work phone, or an admin's own) can stop taking jobs, for example while it is used for
calls. Show a **Pause jobs / Resume jobs** switch in the app.

```json
{ "paused": true }
```

→ `{ "ok": true, "jobs_paused": true }`. While paused the server sends it **no new jobs**; jobs
already in its line still run and report as usual. An admin can pause or resume it from the panel
too; the app is then told with `phone.pause` (below). `GET /phone/status` shows it:
`phone.jobs_paused` (true/false) and `phone.jobs_paused_by` (`admin`, `phone` or null).

**Which phone gets a job.** When staff leave it on **Auto**, the server prefers a phone with no job
on it (a phone runs one USSD at a time); if every ready phone is busy, the one with the shortest
line. When staff **chose a SIM**, the job goes only to that phone, busy or not (it waits in its line)
and waits while that phone is paused or offline.

### `GET /phone/config`

What each SIM may do, and how. Cache it and re-fetch after approval or when told.
**PINs are never included.**

```json
{
  "ok": true,
  "sims": [
    {
      "slot": 1,
      "number": "+8801711000001",
      "operator": "gp",
      "usable": true,
      "services": [
        {
          "code": "bkash",
          "name": "bKash",
          "provider": "bkash",
          "category": "mobile_banking",
          "account_number": null,
          "daily_limit": "5000.00",
          "pin_set": true,
          "balance": "5000.00",
          "balance_updated_at": "2026-12-03T10:00:00+06:00",
          "actions": [
            {
              "code": "recharge",
              "name": "Mobile recharge",
              "service": "mobile_recharge",
              "operators": ["gp", "robi"],
              "ussd_code": "*247#",
              "timeout_seconds": 120,
              "requires_pin": true,
              "steps": [
                { "action": "dial",  "value": "*247#", "expect": "(?i)recharge" },
                { "action": "reply", "value": "{{msisdn}}", "expect": "(?i)amount" },
                { "action": "reply", "value": "{{amount}}", "expect": "(?i)pin" },
                { "action": "reply", "value": "{{PIN}}", "final": true }
              ],
              "rules": [
                { "match": "(?i)wrong pin", "action": "abort" }
              ]
            }
          ]
        }
      ]
    }
  ]
}
```

- `steps[].action`: `dial` | `reply` | `wait` | `offers` (see *Offer lists* below). `expect` is a regex the next screen must
  match. Regexes are written Java-style (`(?i)` = case-insensitive).
- `rules[].action`: `reply` | `reply_option` | `ask_user` | `abort` | `retry` | `wait`
- **How rules run:** on every USSD screen, check `rules` in order first. The first rule whose
  `match` fits the screen acts: `reply` types its `value` and you stay on the same step (its
  `expect` is checked against the next screen); `abort` stops (result `failed`); `wait` stops
  without a verdict (result `waiting`: the server waits for the wallet SMS) — before the PIN it is
  `failed` (nothing was sent), unless its `value` is `"always"`: then `waiting` anyway. That is for
  "repeat" notices ("Possible duplicate request", "… within 3.00 minutes of last successful
  transaction …"): the same one most likely went already, so its SMS confirms it. No rule fits → the
  step goes on as usual. This is how optional screens work, e.g. bKash Send Money's
  "Enter Reference": `{ "match": "(?i)reference", "action": "reply", "value": "{{reference|1}}" }`.
- `retry` closes the dialog and puts the job back at the **end of the phone's line**: the phone runs
  its other jobs meanwhile and starts this one again from the dial after `value` seconds (default 3),
  once only (then failed: staff check and Send again). Send `app-job-status` `queued` with a `note` so the server keeps waiting. Never
  after the PIN (then the result is `waiting`); a job that still hits it on its last try before the
  PIN ends `failed` (nothing was sent). Example:
  `{ "match": "(?i)connection\\s*problem|invalid\\s*mmi", "action": "retry", "value": "5" }`.
- `ask_user`: keep the USSD open and ask staff which option to type, see *Ask staff* below.
- Placeholders such as `{{msisdn}}`, `{{amount}}`, `{{type}}`, `{{reference}}` and `{{PIN}}` are filled from the job.
  `{{name|default}}` uses the default when the job has no value (`{{reference|1}}` → staff's reference, else `1`).
  **Never log the `{{PIN}}` step's input.**
- `type_scripts` (may be empty `{}`): its own `steps` for a customer type, e.g.
  `{ "postpaid": [ … ] }`. Other types run `steps`. For reference only: a job always carries the
  script to run.
- **A silent USSD:** no new screen for `step_wait_seconds` (before the PIN, default 25) or
  `final_wait_seconds` (after it, default 45): cancel the dialog, make sure it is gone for a few
  seconds (a late answer must not be read as the next job's), and run the next job. Before the PIN
  the job goes back in the line like `retry`, once. After the PIN never: result `waiting`.
- `requires_pin` is true when "Uses PIN" is on or a step types `{{PIN}}`.

---

## WebSocket (Laravel Reverb or Pusher Channels, Pusher protocol)

Only **approved phones** can join. Take the URL from `GET /api/phone/status` → `socket.url`:
it points at Reverb, or at `wss://ws-<cluster>.pusher.com` when the server runs
`BROADCAST_CONNECTION=pusher`. With Pusher, the phone's events reach the server through
Pusher's webhook (`POST /api/pusher/webhook`), and **every event the phone sends must
start with `client-`** (Pusher drops the others). Use any Pusher-protocol client (for example
`pusher-java-client`) or a raw WebSocket.

| | Local | Production |
|---|---|---|
| URL | `ws://<host>:8080/app/<REVERB_APP_KEY>?protocol=7&client=java&version=1.0` | `wss://<host>/app/<key>?…` (behind nginx) |
| Channel | `private-phone.<phone.id>` | same |
| Auth endpoint | `POST /api/broadcasting/auth` + `Authorization: Bearer <token>` | same |

### Connect and subscribe

1. Connect. The server sends
   `{"event":"pusher:connection_established","data":"{\"socket_id\":\"123.456\",\"activity_timeout\":30}"}`
2. `POST /api/broadcasting/auth` with `{"socket_id":"123.456","channel_name":"private-phone.4"}`.
   It returns `{"auth":"<key>:<signature>"}`. A 403 means not your channel, or the phone
   isn't approved (the body then carries `code` = `phone_pending` etc.).
3. Send `{"event":"pusher:subscribe","data":{"auth":"<auth>","channel":"private-phone.4"}}`
4. The server confirms with `pusher_internal:subscription_succeeded`.

Keep the connection alive. Answer `pusher:ping` with `{"event":"pusher:pong","data":{}}`;
pusher libraries do this for you. On disconnect, reconnect with backoff
(1 s, 2 s, 4 s … up to 30 s) and subscribe again, which needs a **new** auth call
because the socket_id changes.

### Server → app messages

Every message has the same envelope (the Pusher `data` field is a JSON string):

```json
{
  "event": "ping",
  "channel": "private-phone.4",
  "data": "{\"msg_id\":\"7418c4fa-…\",\"type\":\"ping\",\"ts\":1733200000,\"attempt\":1,\"data\":{…}}"
}
```

Types: `ping` (test), `job.assign`, `job.status`, `job.input`, `phone.pause`, `sms.send`. Next phase:
`job.cancel`, `config.update`.

### Run a job: `job.assign`

A customer request (recharge, cash in, bill …) sent by staff with their action PIN. The server
chose this phone and SIM because it is connected and the wallet account has enough balance.

```json
{ "msg_id": "…", "type": "job.assign", "data": {
    "transaction": "TX261203ABCDE", "transaction_id": 12,
    "slot": 1, "wallet": "bkash", "service": "cash_in", "action": "cash_in",
    "ussd_code": "*247#",
    "steps": [ {"action":"dial","value":"*247#"}, {"action":"reply","value":"01811222333"},
               {"action":"reply","value":"500"}, {"action":"reply","value":"{{PIN}}","final":true} ],
    "rules": [ … ], "timeout_seconds": 120, "requires_pin": true,
    "account_type": "prepaid",
    "number": "01811222333", "amount": 500,
    "pin": "•••••"
} }
```

- `{{msisdn}}`, `{{amount}}`, `{{reference|1}}` and similar placeholders are already filled in — in `steps` and in
  `rules` values. Only `{{PIN}}` is left: put `data.pin` there.
- `steps` is already the right script for the customer's type (`account_type`: prepaid / postpaid /
  personal / agent, or null). Run it as it is.
- `pin` comes only when `requires_pin` is true.
- `pin` is sent only in this message. The server never stores it in its logs. **Never log it on the phone.**

1. Answer `app-received` straight away. The server then shows it as **processing**. (An
   `app-job-status` `queued` / `running` / `done` counts as received too, if that answer got lost.)
2. Put it in the phone's **job line** and run jobs **one at a time** (a phone runs one USSD
   session at a time, whatever the SIM). Tell the server where it is with `app-job-status`
   (below): `queued` with its `position` when it waits, `running` when it starts. POS shows it
   ("Waiting in the phone's line (#2)", "USSD action running on the phone").
3. Right before **every** dial ask the server (when the job has `"confirm_start": true`):
   `POST /api/phone/job-start` with `{ "msg_id": "…", "attempt": 0 }` (`1` for its second try) →
   `{ "ok": true, "go": true }` or `{ "ok": true, "go": false, "reason": "…" }`. No, 404, or no answer:
   **don't dial**; report `failed` with the reason `Not dialed: …`. This is what keeps an old copy of a
   job, sent again on another phone or already paid, from sending the money twice.
   Then run the USSD on SIM `slot`. No other USSD window may be open when you dial.
4. Report the result:

```json
{"event":"app-job-result","channel":"private-phone.4","data":{
  "msg_id":"…", "status":"successful", "response":"<last USSD screen>",
  "trx_id":"BKX12345", "balance": 4500,
  "screens":["Dial *247#", "1. Send Money\n2. …", "→ 1", "Enter Receiver …", "→ 017…", "Enter PIN", "→ (PIN)", "<last screen>"] }}
```

`screens` (optional, at most 30, each at most 500 characters): the whole USSD conversation, each
screen and what was dialed / sent, in order. Write the PIN as `→ (PIN)`: it must never be in it.
The server keeps it on the request's timeline (staff open it under **History**), with the result.

`status`:
- `successful`: done.
- `failed`: add `reason`, for example "Invalid bKash account".
- `waiting`: the USSD accepted it, the confirmation SMS comes later. The server matches that SMS and
  completes the request.

HTTP fallback: `POST /api/phone/job-result` with the same body. You can send `transaction` (the
reference) instead of `msg_id`.

**Never run the same `msg_id` twice.** If the phone can't report, the request goes to **Check** and
staff decide. It is never sent again automatically.

**Connection lost while a job runs:** the server moves that job to **Check** at once (staff see
"The phone lost connection while running this"). Finish the USSD anyway, keep the result, and send
`app-job-result` as soon as the socket is back (or `POST /api/phone/job-result` straight away). A
result for a job in Check still completes it. If staff press **Send again**, it comes as a **new**
`job.assign` with a new `msg_id`: the old one is dead.

### Where is a job: `app-job-status` and `job.status`

Send it yourself when a job waits in the line and when it starts, and as the answer to
`job.status`:

```json
{"event":"app-job-status","channel":"private-phone.4","data":{
  "msg_id":"<the job.assign msg_id>", "state":"running" }}
```

`state`:
- `queued`: in the line; add `"position": 2`. Add a `note` when a `retry` rule put it back at the
  end of the line (`"note": "Connection problem — trying again in 5 s (1/1)"`): POS shows it.
  With that first `queued`, add the failed try's `screens` (same as in `app-job-result`) once:
  they go on the timeline.
- `running`: the USSD is running now.
- `done`: finished; send (or send again) its `app-job-result` too.
- `unknown`: this phone has no such job (app reinstalled, data cleared). The server sends it to **Check**.

HTTP fallback: `POST /api/phone/job-status` with the same `data` (or `transaction` in place of
`msg_id`).

**`job.status`, server → app.** A job past its time (`timeout_seconds` + 2 minutes) with no result:
before it goes to **Check**, the server asks:

```json
{ "msg_id": "…", "type": "job.status", "data": { "transaction": "TX261203ABCDE", "job_msg_id": "<the job's msg_id>" } }
```

Answer `app-received` as always, then `app-job-status` for `job_msg_id` within **30 s**.
- `queued` / `running`: the job stays; the server asks again a minute later.
- no answer in 30 s, or the phone is not connected: **Check** (staff Resolve or Send again).
- In all, after **15 minutes** from `app-received` without a result it goes to **Check** anyway.
  A result that comes later still completes it.

### Late and repeated results

A result counts only for the job whose `msg_id` it carries. After Send again the request has a new
`msg_id`: an earlier try's late `failed` is only noted; its late `successful` completes the request
(and the new try is refused at `job-start`) and staff are alerted. Send again is refused while a
dialed job may still be running (its timeout + 60 s, or until it reports). A second request for the
same number and amount waits until the first one has ended.

### Ask staff: `app-need-input` and `job.input`

An `ask_user` rule fits the screen: the operator shows a list (offers for this amount) instead of
recharging. `job.assign` carries two fields for it:

- `ask_seconds` (e.g. 90): how long to keep the USSD open for the answer. Missing (a balance
  check): don't ask, end the job.
- `ask_reply`: `null`, or `{ "value": "2", "label": "TK49: 70MIN, 2Days" }` when staff chose already
  at Send again. Use it once, without asking: with a `label`, type the number of the line that has
  this text **now** (the list may have another order); no such line → ask. Without a label type `value`.

Otherwise ask, and leave the dialog open:

```json
{"event":"app-need-input","channel":"private-phone.4","data":{
  "msg_id":"<the job.assign msg_id>", "input_id":"<a new UUID>",
  "screen":"1. TK49: 70MIN, 2Days\n2. TK49: 65MIN, 2Days", "seconds": 90 }}
```

Send it again every 10 s with the **same input_id** until the answer comes (the server ignores
repeats). HTTP fallback: `POST /api/phone/job-input` with the same `data`. Staff get a popup on
whatever admin page they are on; the first answer comes back:

```json
{ "msg_id": "…", "type": "job.input", "data": { "job_msg_id": "…", "input_id": "…", "value": "2" } }
```

Answer `app-received`, type `value`, press Send and go on (same step, like `reply`). `value` `null`:
staff chose nothing, close the dialog. The time asked does not count in `timeout_seconds`.

No answer in time, `null`, or the operator closed the list: close the dialog and send
`app-job-result` with `"asked": true`, the list as `response`, and `waiting` after the PIN /
`failed` before it. With `asked`, `waiting` goes straight to **Check** (no SMS will come); Send
again there offers the list's options.

### Offer lists: the `offers` step

An operator's offers for a number (GP Power Load …): numbered lines, often over several pages
("* Next", "Next Page #", "99. More"). The step stands where the list comes; its `value` is the key
for the next page when the screens don't say it (usually empty). `job.assign` says what to do there:

- `"offers": { "mode": "collect", "max_pages": 12 }` with `"transaction": null, "purpose": "offers"`:
  an **offer check**, nothing is bought. Read the page, type the next page key, and so on until there
  is no key, no offer, a page comes again, or `max_pages`. Close the USSD and send `app-job-result`:
  `{ "msg_id": "…", "status": "successful", "pages": ["1. …\n2. …\n* Next", "3. …"] }` (each page whole, at
  most 2000 characters; `reason` when it ended early). No list at all: `failed` with the screen as
  `response`. Before the dial ask `job-start` as usual; the job never goes past this step.
- `"offers": { "mode": "pick", "max_pages": 12, "value": "2", "text": "5GB 30D TK199" }` in a request's
  job: staff picked this one. Turn the pages the same way until an offer has exactly this `text`
  (it may have another number now; `value` is only preferred among equal ones), type its number and go
  on with the next step. Not found: `failed`, nothing was sent. **Never** type `value` without the text.
  From typing the offer until the screen its `expect` describes (the PIN question), count it as sent:
  some operators may sell at once. An unclear end there is `waiting`, never `failed`.
- No `offers`: ask staff at the list, like `ask_user` (they may choose the next page key too).

`ask_user` rules are not used on this step's screens; all other rules are. How a page is read (two-line
offers, "Next" / "Main menu" / "Reply with …" lines left out) must be the same in the app
(`UssdOffers.kt`) and here (`App\Support\UssdMenu`), as the offer is found by its text.

### Paused by an admin: `phone.pause`

```json
{ "msg_id": "…", "type": "phone.pause", "data": { "paused": true, "by": "Admin name" } }
```

Answer `app-received`, then show the switch as paused (or resumed when `paused` is false). Keep
running the jobs already in the line.

### Send an SMS: `sms.send`

The server asks the phone to send an SMS from a SIM (Admin → Phones → SIM → Send SMS,
or the "Shop phone SIM" SMS gateway):

```json
{ "msg_id": "…", "type": "sms.send", "data": { "slot": 1, "to": "+8801999000111", "text": "Hello" } }
```

1. Answer `app-received` as for every message.
2. Send the SMS from SIM `slot` (Android `SmsManager` for that subscription; split long text).
3. Report the result:

```json
{"event":"app-sms-status","channel":"private-phone.4","data":{"msg_id":"…","status":"sent"}}
```

`status`: `sent` or `failed` (add `"error": "…"` when it fails). The server's SMS log
changes from `queued` to `sent` or `failed`.

### Answer every message: `app-received`

Within 10 s, on the same channel (`data` must be an **object**):

```json
{"event":"app-received","channel":"private-phone.4","data":{"msg_id":"7418c4fa-…"}}
```

Send it as `client-app-received` (needed with Pusher; Reverb takes both names).
It means the same thing.

HTTP fallback while the socket is down: `POST /api/phone/received` with `{"msg_id":"…"}`.

- No `app-received` within 10 s: the server sends the message again with the **same msg_id**
  (`attempt` + 1). After 3 tries it is marked failed.
- The app must remember recently handled msg_ids (for example the last 200). On a repeat,
  answer `app-received` again but **do not act twice**. This prevents a double recharge.

### App → server data: `app-…`

Send any event whose name starts with `app-`, as `client-app-…` on the socket (needed with Pusher):

```json
{"event":"app-sent","channel":"private-phone.4","data":{"battery":77,"note":"hello"}}
```

The admin panel shows it as **From app**. The next phase defines `app-job-result`,
`app-need-input` and `app-sms`.

---

## Not built yet (next phase)

- SMS forwarding
- End-to-end PIN encryption with the phone's `public_key`
