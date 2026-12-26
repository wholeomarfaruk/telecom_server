<?php

namespace Tests\Feature;

use App\Models\AgentMessage;
use App\Models\Transaction;
use App\Services\Agents\IncomingSms;
use App\Services\Transactions\TransactionException;
use Illuminate\Support\Str;

/** The same money never goes twice: lost connections, stuck USSD, late answers, SMS in between. */
class JobSafetyTest extends JobPhoneCase
{
    protected const MENU = "1. A\n2. B";

    protected function start(int $attempt = 0, ?string $msgId = null): ?bool
    {
        return $this->jobs()->startJob($this->phone, $msgId ?? $this->tx->job_msg_id, $attempt)['go'] ?? null;
    }

    protected function jobs(): \App\Services\Transactions\TransactionService
    {
        return app(\App\Services\Transactions\TransactionService::class);
    }

    protected function another(string $number = '01811222333'): Transaction
    {
        return $this->jobs()->send($this->jobs()->createRequest(['service_action_id' => $this->tx->service_action_id, 'number' => $number, 'amount' => 500], $this->admin), $this->admin, '1234', 'paid');
    }

    protected function sms(string $trx = 'TRX1AAAAA1', ?int $at = null): string
    {
        return app(IncomingSms::class)->record($this->phone, ['slot' => 1, 'from' => 'bKash', 'received_at' => $at ?? now()->timestamp,
            'body' => "Cash In Tk 500.00 to 01811222333 successful. Fee Tk 0.00. Balance Tk 4,500.00. TrxID {$trx} at 26/12/2026 10:00"])['sms']->fresh()->outcome;
    }

    public function test_the_job_tells_the_phone_how_long_to_wait(): void
    {
        $job = AgentMessage::where('msg_id', $this->tx->job_msg_id)->sole()->payload;
        $this->assertSame([25, 45, true], [$job['step_wait_seconds'], $job['final_wait_seconds'], $job['confirm_start']]);
    }

    public function test_the_phone_asks_over_http(): void
    {
        $token = $this->admin->createToken('app');
        $token->accessToken->forceFill(['device_id' => $this->phone->device_id])->save();
        \App\Models\DeviceApproval::create(['device_id' => $this->phone->device_id, 'user_id' => $this->admin->id, 'status' => 'approved', 'source' => 'app']);
        $id = $this->tx->job_msg_id;
        $this->withToken($token->plainTextToken);

        $this->postJson('/api/phone/job-start', ['msg_id' => $id, 'attempt' => 0])->assertOk()->assertJson(['go' => true]);
        $this->postJson('/api/phone/job-start', ['msg_id' => (string) Str::uuid()])->assertNotFound();
        $this->postJson('/api/phone/job-input', ['msg_id' => $id, 'input_id' => 'q1', 'screen' => self::MENU, 'seconds' => 90])->assertOk();
        $this->assertSame('q1', $this->tx->refresh()->ask_id);
        $this->postJson('/api/phone/job-result', ['msg_id' => $id, 'status' => 'waiting', 'asked' => true, 'response' => self::MENU])->assertOk()->assertJson(['status' => 'review']);
        $this->postJson('/api/phone/job-start', ['msg_id' => $id, 'attempt' => 5])->assertOk()->assertJson(['go' => false]);
    }

    public function test_it_is_processing_as_soon_as_the_phone_has_it(): void
    {
        $this->assertSame([Transaction::PROCESSING, 'Processing'], [$this->tx->status, Transaction::statusLabel($this->tx->status)]);

        // app-received got lost, but the phone says it is in its line.
        $tx = $this->another('01811222444');
        $this->assertSame(Transaction::PENDING, $tx->status);
        $says = function (string $event, array $data = []) use (&$tx) {
            app(\App\Services\Agents\AgentMessenger::class)->receive($this->phone, $event, ['msg_id' => $tx->job_msg_id] + $data);
        };
        $says('app-job-status', ['state' => 'unknown']);
        $this->assertSame(Transaction::PENDING, $tx->refresh()->status);
        app(\App\Services\Agents\AgentMessenger::class)->receive($this->phone, 'app-job-status', ['transaction' => $tx->reference, 'state' => 'running']);
        $this->assertSame(Transaction::PENDING, $tx->refresh()->status, 'maybe an earlier try');
        // The open details follow it, but not under a form (the PIN is being typed).
        $page = \Livewire\Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Transactions\Pos::class)->call('openDetail', $tx->id)->assertSeeHtml('detail-live-');
        $page->set('pinModal', true)->assertDontSeeHtml('detail-live-');
        $says('app-job-status', ['state' => 'queued', 'position' => 1]);
        $this->assertSame(Transaction::PROCESSING, $tx->refresh()->status);
        $this->assertStringContainsString('#1', $tx->status_reason);
        $this->assertNotNull($tx->processing_at);
        $this->assertSame(AgentMessage::ACKED, AgentMessage::where('msg_id', $tx->job_msg_id)->value('status'), 'not sent again');

        // app-received after the server gave up waiting for it: back from Check.
        $tx = $this->another('01811222555');
        $this->jobs()->deliveryFailed(AgentMessage::where('msg_id', $tx->job_msg_id)->sole());
        $this->assertSame(Transaction::REVIEW, $tx->refresh()->status);
        $says('app-received');
        $this->assertSame(Transaction::PROCESSING, $tx->refresh()->status);

        // Never back from its result.
        $says('app-job-result', ['status' => 'failed', 'reason' => 'Invalid']);
        $says('app-received');
        $says('app-job-status', ['state' => 'running']);
        $this->assertSame(Transaction::FAILED, $tx->refresh()->status);
    }

    public function test_two_tries_at_most(): void
    {
        $this->assertTrue($this->start(0));
        $this->assertTrue($this->start(0), 'the answer got lost: asked again');
        $this->assertTrue($this->start(1));
        $this->assertFalse($this->start(0));
        $this->assertFalse($this->start(2));
        $this->assertSame(2, $this->tx->refresh()->job_tries);
        $this->assertNull($this->start(0, (string) Str::uuid()));
    }

    public function test_an_old_copy_on_a_phone_is_refused_after_send_again(): void
    {
        $old = $this->tx->job_msg_id;
        $this->jobs()->phoneLost($this->phone);
        $this->tx = $this->jobs()->retry($this->tx->refresh(), $this->admin, '1234');
        $this->assertFalse($this->start(0, $old));
        $this->assertTrue($this->start(0));

        // Its late "failed" does not end the new one either.
        app(\App\Services\Agents\AgentMessenger::class)->receive($this->phone, 'app-job-result', ['msg_id' => $old, 'transaction' => $this->tx->reference, 'status' => 'failed', 'reason' => 'x']);
        $this->assertSame(Transaction::PROCESSING, $this->tx->refresh()->status);
    }

    public function test_an_earlier_try_that_went_through_stops_the_new_one(): void
    {
        $old = $this->tx->job_msg_id;
        $this->jobs()->phoneLost($this->phone);
        $this->tx = $this->jobs()->retry($this->tx->refresh(), $this->admin, '1234');
        $this->jobs()->applyResult($this->phone, ['msg_id' => $old, 'status' => 'successful', 'trx_id' => 'AAA111']);
        $this->assertSame(Transaction::SUCCESSFUL, $this->tx->refresh()->status);
        $this->assertFalse($this->start());
    }

    public function test_send_again_waits_while_the_phone_may_be_typing(): void
    {
        $this->start();
        $this->jobs()->phoneLost($this->phone);
        try {
            $this->jobs()->retry($this->tx->refresh(), $this->admin, '1234');
            $this->fail('sent again while running');
        } catch (TransactionException $e) {
            $this->assertStringContainsString('may still be doing it', $e->getMessage());
        }
        $this->travel(10)->minutes();
        $this->assertSame(Transaction::PENDING, $this->jobs()->retry($this->tx->refresh(), $this->admin, '1234')->status);
    }

    public function test_paid_resolved_or_old_jobs_are_not_dialed(): void
    {
        $this->sms();
        $this->assertSame(Transaction::SUCCESSFUL, $this->tx->refresh()->status);
        $this->assertFalse($this->start());

        $this->tx = $this->another('01811222444');
        $this->travel(16)->minutes();
        $this->assertFalse($this->start());
    }

    public function test_same_number_and_amount_go_one_after_the_other(): void
    {
        $second = $this->another();
        $this->assertNull($second->job_msg_id);
        $this->assertStringContainsString('still running', $second->status_reason);
        $this->assertNotNull($this->another('01811222444')->job_msg_id);

        $this->start();
        $this->jobs()->applyResult($this->phone, ['msg_id' => $this->tx->job_msg_id, 'status' => 'successful', 'balance' => 4500]);
        $this->jobs()->tick();
        $second->refresh();
        $this->assertNotNull($second->job_msg_id);

        // The first one's SMS comes only now: it belongs to the first, the second still runs.
        $this->assertSame('confirmed', $this->sms());
        $this->assertNotNull($this->tx->refresh()->phone_sms_id);
        $this->assertTrue($this->start(0, $second->job_msg_id));
    }

    public function test_the_sms_of_a_dialed_request_is_not_given_to_an_older_same_one(): void
    {
        // The first ended without its SMS; the second typed the PIN and waits.
        $this->start();
        $this->jobs()->applyResult($this->phone, ['msg_id' => $this->tx->job_msg_id, 'status' => 'successful', 'trx_id' => 'TRX1AAAAA1']);
        $second = $this->another();
        $this->start(0, $second->job_msg_id);
        $this->jobs()->applyResult($this->phone, ['msg_id' => $second->job_msg_id, 'status' => 'waiting']);

        // The first one's SMS, late: by its TrxID.
        $this->sms('TRX1AAAAA1');
        $this->assertSame(Transaction::WAITING, $second->refresh()->status);
        $this->sms('TRX2BBBBB2', now()->addSeconds(5)->timestamp);
        $this->assertSame(Transaction::SUCCESSFUL, $second->refresh()->status);
        $this->assertSame('TRX2BBBBB2', $second->trx_id);
    }

    public function test_without_a_trx_id_the_dialed_one_gets_the_sms(): void
    {
        $this->start();
        $this->jobs()->applyResult($this->phone, ['msg_id' => $this->tx->job_msg_id, 'status' => 'successful']);
        $second = $this->another();
        $this->start(0, $second->job_msg_id);
        $this->jobs()->applyResult($this->phone, ['msg_id' => $second->job_msg_id, 'status' => 'waiting']);
        $this->sms();
        $this->assertSame(Transaction::SUCCESSFUL, $second->refresh()->status);
    }

    public function test_an_older_result_sent_twice_counts_once(): void
    {
        $old = $this->tx->job_msg_id;
        $this->jobs()->phoneLost($this->phone);
        $this->tx = $this->jobs()->retry($this->tx->refresh(), $this->admin, '1234');
        foreach ([1, 2] as $_) {
            $this->jobs()->applyResult($this->phone, ['msg_id' => $old, 'status' => 'successful']);
        }
        $this->assertSame(1, $this->tx->events()->where('note', 'like', 'An earlier try%')->count());
    }

    public function test_sms_during_the_ussd_finishes_it_and_the_late_result_changes_nothing(): void
    {
        $this->start();
        $this->travel(5)->seconds();
        $this->assertSame('confirmed', $this->sms());
        $this->fromPhone('app-job-result', ['status' => 'failed', 'reason' => 'The USSD stopped answering']);
        $this->assertSame(Transaction::SUCCESSFUL, $this->tx->status);
    }

    public function test_failed_on_the_phone_but_the_sms_says_it_went(): void
    {
        $this->start();
        $this->fromPhone('app-job-result', ['status' => 'failed', 'reason' => 'x']);
        $this->assertSame('confirmed', $this->sms());
        $this->assertSame(Transaction::REVIEW, $this->tx->refresh()->status);
        $this->assertSame('TRX1AAAAA1', $this->tx->trx_id);
        $this->assertSame('failed_but_paid', $this->tx->guide()['key'] ?? null);
    }
}
