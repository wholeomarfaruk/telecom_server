<?php

namespace Tests\Feature;

use App\Livewire\Admin\Transactions\Offers;
use App\Livewire\Admin\Transactions\Pos;
use App\Models\AgentMessage;
use App\Models\AgentSim;
use App\Models\AgentSimService;
use App\Models\OfferCheck;
use App\Models\Product;
use App\Models\Service;
use App\Models\ServiceAction;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Agents\AgentMessenger;
use App\Services\Transactions\OfferChecks;
use App\Services\Transactions\TransactionException;
use App\Services\Transactions\TransactionService;
use App\Support\UssdMenu;
use App\Support\UssdScriptCheck;
use Livewire\Livewire;

/** The phone reads an operator's offer list over all pages; staff pick one and it is recharged. */
class OfferChecksTest extends JobPhoneCase
{
    protected const PAGE1 = "Offers for 01712345678\n1. 5GB 30D TK199\n2. 70MIN\n2Days TK49\n* Next";
    protected const PAGE2 = "3. 1GB 3D 38 Tk\n4. Surprise pack\n0. Main menu";

    protected ServiceAction $recharge;
    protected ServiceAction $offers;

    protected function setUp(): void
    {
        parent::setUp();
        $gp = Service::where('code', 'gp_recharge')->sole();
        AgentSimService::create(['agent_sim_id' => AgentSim::first()->id, 'service_id' => $gp->id, 'pin' => '4321', 'is_active' => true, 'balance' => 5000]);
        $this->recharge = ServiceAction::create(['service_id' => $gp->id, 'product_id' => Product::where('code', 'mobile_recharge')->value('id'), 'code' => 'recharge', 'name' => 'GP',
            'operators' => ['gp'], 'show_in_pos' => true, 'steps' => [['action' => 'dial', 'value' => '*444*0*{{msisdn}}*{{amount}}*{{PIN}}#', 'final' => true]]]);
        $this->offers = ServiceAction::create(['service_id' => $gp->id, 'code' => 'check_offers', 'name' => 'Offers', 'is_active' => true, 'steps' => [
            ['action' => 'dial', 'value' => '*222*{{msisdn}}*2#'], ['action' => 'offers', 'value' => '', 'expect' => '(?i)pin'], ['action' => 'reply', 'value' => '{{PIN}}', 'final' => true]]]);
        $this->actingAs($this->admin);
        $this->tx->update(['status' => Transaction::SUCCESSFUL]);
    }

    protected function start(?float $amount = null): OfferCheck
    {
        return app(OfferChecks::class)->start($this->recharge->id, '01712345678', $amount, $this->admin);
    }

    protected function answer(OfferCheck $check, array $data): OfferCheck
    {
        app(AgentMessenger::class)->receive($this->phone, 'app-job-result', ['msg_id' => $check->msg_id] + $data);

        return $check->refresh();
    }

    protected function done(?float $amount = null): OfferCheck
    {
        return $this->answer($this->start($amount), ['status' => 'successful', 'pages' => [self::PAGE1, self::PAGE2]]);
    }

    protected function job(string $msgId): AgentMessage
    {
        return AgentMessage::where('msg_id', $msgId)->sole();
    }

    protected function secrets(AgentMessage $m): array
    {
        return (fn () => $this->secretsFor($m))->call(app(AgentMessenger::class));
    }

    public function test_a_check_reads_all_pages_and_can_not_buy(): void
    {
        $check = $this->start();
        $job = $this->job($check->msg_id);
        $this->assertEquals([['action' => 'dial', 'value' => '*222*01712345678*2#'], ['value' => '', 'action' => 'offers', 'expect' => '(?i)pin']], $job->payload['steps']);
        $this->assertSame('collect', $job->payload['offers']['mode']);
        $this->assertNull($job->payload['transaction']);
        // Neither the PIN step nor the PIN goes along.
        $this->assertFalse($job->payload['requires_pin']);
        $this->assertSame([], $this->secrets($job));

        $this->assertSame($check->id, $this->start()->id, 'pressed twice: one dial');
        $this->assertTrue(app(TransactionService::class)->startJob($this->phone, $check->msg_id)['go']);

        $this->answer($check, ['status' => 'successful', 'pages' => [self::PAGE1, self::PAGE2, self::PAGE1]]);
        $this->assertSame(OfferCheck::DONE, $check->status);
        $this->assertEquals([[1, '1', '5GB 30D TK199', 199], [1, '2', '70MIN 2Days TK49', 49], [2, '3', '1GB 3D 38 Tk', 38], [2, '4', 'Surprise pack', null]],
            array_map(fn ($o) => [$o['page'], $o['value'], $o['text'], $o['price']], $check->offers));
        $this->assertFalse(app(TransactionService::class)->startJob($this->phone, $check->msg_id)['go']);
        $this->assertSame(1, Transaction::count(), 'nothing was sold');
    }

    public function test_the_code_with_amount_is_used_when_there_is_one(): void
    {
        $this->assertSame('*222*01712345678*2#', $this->job($this->start(49)->msg_id)->payload['steps'][0]['value']);
        ServiceAction::create(['service_id' => $this->offers->service_id, 'code' => 'check_offers_amount', 'name' => 'Offers', 'steps' => [
            ['action' => 'dial', 'value' => '*222*{{msisdn}}*{{amount}}#'], ['action' => 'offers', 'value' => '*']]]);
        $this->assertSame('*222*01712345678*50#', $this->job($this->start(50)->msg_id)->payload['steps'][0]['value']);
        $this->assertSame('*222*01712345678*2#', $this->job($this->start()->msg_id)->payload['steps'][0]['value']);

        $this->offers->update(['is_active' => false]);
        OfferCheck::query()->delete();
        $this->expectExceptionMessage('needs the amount');
        $this->start();
    }

    public function test_a_picked_offer_becomes_a_recharge_that_types_it(): void
    {
        $check = $this->done();
        Livewire::test(Offers::class)->call('show', $this->recharge->id, '01712345678')->call('check')->assertSee('Sent to Counter');
        OfferCheck::where('status', OfferCheck::PENDING)->delete();

        Livewire::test(Pos::class)->assertSee('Offers')->dispatch('offer-picked', check: $check->id, index: 1)
            ->assertSet('addStep', 4)->assertSet('addAmount', '49')->assertSet('addNumber', '01712345678')->assertSee('70MIN 2Days TK49')
            ->set('addPin', '1234')->call('submitAdd')->assertHasNoErrors();

        $tx = Transaction::latest('id')->first();
        $this->assertSame('70MIN 2Days TK49', $tx->offer['text']);
        $this->assertSame($this->recharge->id, $tx->service_action_id);
        $this->assertSame(Transaction::PENDING, $tx->status);
        $job = $this->job($tx->job_msg_id);
        $this->assertSame(['*222*01712345678*2#', '', '{{PIN}}'], array_column($job->payload['steps'], 'value'));
        $this->assertEquals(['mode' => 'pick', 'max_pages' => OfferChecks::MAX_PAGES, 'value' => '2', 'text' => '70MIN 2Days TK49'], $job->payload['offers']);
        $this->assertTrue($job->payload['requires_pin']);
        $this->assertSame(['pin' => '4321'], $this->secrets($job));

        app(AgentMessenger::class)->receive($this->phone, 'app-job-result', ['msg_id' => $tx->job_msg_id, 'status' => 'failed', 'reason' => 'The offer is not in the operator\'s list now']);
        $this->assertSame(Transaction::FAILED, $tx->refresh()->status);
        $again = app(TransactionService::class)->retry($tx, $this->admin, '1234');
        $this->assertSame('pick', $this->job($again->job_msg_id)->payload['offers']['mode']);
    }

    public function test_an_offer_can_not_be_sent_with_another_price_number_or_when_old(): void
    {
        $check = $this->done();
        $create = fn (array $with) => app(TransactionService::class)->createRequest($with + ['service_action_id' => $this->recharge->id, 'number' => '01712345678', 'amount' => 49,
            'offer' => ['check' => $check->id, 'index' => 1]], $this->admin);
        foreach ([['amount' => 20], ['number' => '01799999999'], ['offer' => ['check' => $check->id, 'index' => 9]]] as $bad) {
            try {
                $create($bad);
                $this->fail('refused: ' . json_encode($bad));
            } catch (TransactionException) {
            }
        }
        // No price in its text: staff type it.
        $this->assertSame('Surprise pack', $create(['amount' => 30, 'offer' => ['check' => $check->id, 'index' => 3]])->offer['text']);

        $tx = $create([]);
        try {
            app(TransactionService::class)->updateRequest($tx, ['service_action_id' => $this->recharge->id, 'number' => '01712345678', 'amount' => 199], $this->admin);
            $this->fail('its price can not be edited');
        } catch (TransactionException) {
        }

        Livewire::test(Pos::class)->dispatch('offer-picked', check: $check->id, index: 1)->set('addStep', 3)->set('addAmount', '60')->call('addNext')->assertHasErrors('addAmount')
            ->call('dropOffer')->call('addNext')->assertHasNoErrors()->assertSet('addOffer', null);

        $this->travel(OfferChecks::FRESH_MINUTES + 1)->minutes();
        $this->expectException(TransactionException::class);
        $create([]);
    }

    public function test_the_typed_amount_is_a_price_only_when_the_operator_used_it(): void
    {
        // Our own filter: "Surprise pack" names no price, so staff must type it.
        $check = $this->done(49);
        Livewire::test(Pos::class)->dispatch('offer-picked', check: $check->id, index: 3)->assertSet('addStep', 3)->assertSet('addAmount', '');

        // The code took 50: whatever the operator lists for it shows, at its own price.
        ServiceAction::create(['service_id' => $this->offers->service_id, 'code' => 'check_offers_amount', 'name' => 'Offers', 'steps' => [
            ['action' => 'dial', 'value' => '*222*{{msisdn}}*{{amount}}#'], ['action' => 'offers', 'value' => '*']]]);
        $check = $this->done(50);
        Livewire::test(Offers::class, ['checkId' => $check->id])->set('open', true)->assertSee('70MIN 2Days TK49')->assertSee('4 offers');
        Livewire::test(Pos::class)->dispatch('offer-picked', check: $check->id, index: 3)->assertSet('addStep', 4)->assertSet('addAmount', '50');
    }

    public function test_no_list_no_answer_and_an_old_app(): void
    {
        $check = $this->answer($this->start(), ['status' => 'failed', 'response' => 'No offer for this customer', 'reason' => 'No offer list came']);
        $this->assertSame(OfferCheck::EMPTY, $check->status);
        $this->assertSame(['No offer for this customer'], $check->pages);

        $check = $this->answer($this->start(), ['status' => 'failed', 'reason' => "Step 2 (offers) can't run inside a USSD session — before the PIN, nothing was sent"]);
        $this->assertStringContainsString('Update it', $check->note);

        $check = $this->start();
        app(AgentMessenger::class)->receive($this->phone, 'app-job-status', ['msg_id' => $check->msg_id, 'state' => 'queued', 'position' => 2]);
        $this->assertStringContainsString('#2', $check->refresh()->note);
        $this->travel(5)->minutes();
        app(TransactionService::class)->tick();
        $this->assertSame(OfferCheck::FAILED, $check->refresh()->status);
        // It came after all: still useful.
        $this->assertSame(OfferCheck::DONE, $this->answer($check, ['status' => 'successful', 'pages' => [self::PAGE1]])->status);
    }

    public function test_who_and_which_phone(): void
    {
        $viewer = User::factory()->create();
        $viewer->givePermissionTo('transaction.view');
        Livewire::actingAs($viewer)->test(Offers::class)->call('show')->assertForbidden();
        $this->actingAs($this->admin);

        $check = $this->start();
        $other = $this->phone->replicate();
        $other->device_id = \App\Models\Device::create(['fingerprint' => (string) \Illuminate\Support\Str::uuid(), 'source' => 'app', 'device_type' => 'smartphone', 'platform' => 'Android'])->id;
        $other->save();
        app(AgentMessenger::class)->receive($other, 'app-job-result', ['msg_id' => $check->msg_id, 'status' => 'successful', 'pages' => [self::PAGE1]]);
        $this->assertSame(OfferCheck::PENDING, $check->refresh()->status, 'only the phone that was asked');

        AgentSim::query()->update(['is_active' => false]);
        Livewire::test(Offers::class)->call('show', $this->recharge->id, '01712340000')->call('check')->assertHasErrors('number');
    }

    public function test_reading_a_page(): void
    {
        foreach (["* Next" => '*', "Next Page *" => '*', "#. Next" => '#', "99. More" => '99', "Press # for next page" => '#', "For more offers press 9" => '9', "Next: #" => '#', "*পরবর্তী" => '*',
            "1. 5GB more data TK50" => null, "For more offers dial *121#" => null, "1. Next Day 1GB TK20" => null, "More 5GB TK50" => null] as $line => $key) {
            $this->assertSame($key, UssdMenu::nextKey("1. A\n{$line}"), $line);
        }
        $this->assertSame([3 => '3GB 7D 1.5GB bonus TK99', 4 => 'Next Day 1GB TK20'], UssdMenu::offers("Choose offer\n3) 3GB 7D\r\n1.5GB bonus TK99\n4. Next Day 1GB TK20\nReply with number\n# Next"));
        $this->assertSame([], UssdMenu::offers("Success\n1.Main menu 0.LogOut\nNext Page *"));
        $this->assertSame([1 => '_M_TK49: 70MIN, 2Days (C:0)', 2 => '_M_TK49: 65MIN, 2Days (C:0)'], UssdMenu::offers("1. _M_TK49: 70MIN, 2Days (C:0)\n2. _M_TK49: 65MIN, 2Days (C:0)"));
        foreach (['_M_TK49: 70MIN, 2Days (C:0)' => 49.0, '২৫জিবি-৩০দিন-৳২০৯' => 209.0, '5GB 1,099 Tk' => 1099.0, 'Tk. 38 1GB' => 38.0, '199TK 10TK cashback' => null, '5GB 30D' => null, '5GB, TK5 cashback' => null] as $text => $price) {
            $this->assertSame($price, UssdMenu::price($text), $text);
        }

        $dial = ['action' => 'dial', 'value' => '*1#'];
        $this->assertNull(UssdScriptCheck::stepsError([$dial, ['action' => 'offers', 'value' => '#']]));
        $this->assertNull(UssdScriptCheck::stepsError([$dial, ['action' => 'offers']]));
        $this->assertNotNull(UssdScriptCheck::stepsError([['action' => 'offers'], $dial]));
        $this->assertNotNull(UssdScriptCheck::stepsError([$dial, ['action' => 'offers', 'value' => 'next']]));
    }

    public function test_the_phone_api_and_the_list_on_screen(): void
    {
        $check = $this->start(49);
        $this->app['auth']->forgetGuards();
        $token = $this->admin->createToken('app');
        $token->accessToken->forceFill(['device_id' => $this->phone->device_id])->save();
        \App\Models\DeviceApproval::create(['device_id' => $this->phone->device_id, 'user_id' => $this->admin->id, 'status' => 'approved', 'source' => 'app']);
        $this->withToken($token->plainTextToken);
        $this->postJson('/api/phone/job-start', ['msg_id' => $check->msg_id, 'attempt' => 0])->assertOk()->assertJson(['go' => true]);
        $this->postJson('/api/phone/job-status', ['msg_id' => $check->msg_id, 'state' => 'running'])->assertOk()->assertJson(['offer_check' => true]);
        $this->postJson('/api/phone/job-result', ['msg_id' => $check->msg_id, 'status' => 'successful', 'pages' => [self::PAGE1, self::PAGE2]])->assertOk()->assertJson(['offer_check' => true]);

        // Asked for ৳49 with a code that takes no amount: that price, and the one with no price.
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->admin);
        Livewire::test(Offers::class, ['checkId' => $check->id])->set('open', true)
            ->assertSee('70MIN 2Days TK49')->assertSee('Surprise pack')->assertDontSee('5GB 30D TK199')->assertSee('2 of 4 offers')
            ->set('find', 'surprise')->assertDontSee('70MIN')
            ->call('pick', 3)->assertDispatched('offer-picked', check: $check->id, index: 3)->assertSet('open', false);
    }
}
