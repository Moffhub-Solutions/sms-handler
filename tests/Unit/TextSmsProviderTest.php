<?php

declare(strict_types=1);

namespace Moffhub\SmsHandler\Tests\Unit;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Moffhub\SmsHandler\Jobs\SendBulkSmsJob;
use Moffhub\SmsHandler\Providers\TextSmsProvider;
use Moffhub\SmsHandler\SmsManager;
use Moffhub\SmsHandler\Tests\TestCase;

class TextSmsProviderTest extends TestCase
{
    protected TextSmsProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = new TextSmsProvider(
            apiKey: 'test_api_key',
            partnerId: '1234',
            shortCode: 'TEXTSMS',
            baseUrl: 'https://sms.textsms.test/',
        );
    }

    public function test_sends_single_sms_with_documented_payload(): void
    {
        Http::fake([
            'sms.textsms.test/api/services/sendsms/' => Http::response([
                'responses' => [[
                    'respose-code' => 200,
                    'response-description' => 'Success',
                    'mobile' => 254712345678,
                    'messageid' => 8290842,
                    'networkid' => '1',
                ]],
            ]),
        ]);

        $result = $this->provider->sendSms('0712345678', 'Hello World');

        $this->assertNotNull($result);
        $this->assertCount(1, $result);
        $this->assertSame('200', $result->first()->status);
        $this->assertSame('8290842', $result->first()->messageId);
        $this->assertSame('254712345678', $result->first()->to);
        $this->assertSame('textsms', $result->first()->provider);
        $this->assertSame('Success', $result->first()->response['description']);

        Http::assertSent(function (Request $request) {
            $data = $request->data();

            return $request->url() === 'https://sms.textsms.test/api/services/sendsms/'
                && $request->method() === 'POST'
                && $data['apikey'] === 'test_api_key'
                && $data['partnerID'] === '1234'
                && $data['shortcode'] === 'TEXTSMS'
                && $data['mobile'] === '254712345678'
                && $data['message'] === 'Hello World'
                && ! array_key_exists('timeToSend', $data);
        });
    }

    public function test_accepts_correctly_spelled_response_code_key(): void
    {
        Http::fake([
            '*' => Http::response([
                'responses' => [['response-code' => 200, 'mobile' => '254712345678', 'messageid' => 1]],
            ]),
        ]);

        $result = $this->provider->sendSms('0712345678', 'Hi');

        $this->assertSame('200', $result->first()->status);
    }

    public function test_maps_error_code_to_description_when_missing(): void
    {
        Http::fake([
            '*' => Http::response([
                'responses' => [['respose-code' => 1004, 'mobile' => '254712345678']],
            ]),
        ]);

        $result = $this->provider->sendSms('0712345678', 'Hi');

        $this->assertSame('1004', $result->first()->status);
        $this->assertSame('Low bulk credits', $result->first()->response['description']);
    }

    public function test_returns_null_on_http_failure(): void
    {
        Http::fake(['*' => Http::response('Server Error', 500)]);

        $this->assertNull($this->provider->sendSms('0712345678', 'Hi'));
    }

    public function test_returns_null_on_unexpected_body(): void
    {
        Http::fake(['*' => Http::response(['foo' => 'bar'])]);

        $this->assertNull($this->provider->sendSms('0712345678', 'Hi'));
    }

    public function test_scheduled_sms_uses_native_time_to_send(): void
    {
        Queue::fake();
        Http::fake([
            '*' => Http::response([
                'responses' => [['respose-code' => 200, 'mobile' => '254712345678', 'messageid' => 5]],
            ]),
        ]);

        $when = Carbon::parse('2030-01-01 10:00:00', 'Africa/Nairobi');

        $result = $this->provider->sendScheduledSms('0712345678', 'Later', CarbonImmutable::instance($when));

        $this->assertSame('5', $result->first()->messageId);
        Queue::assertNothingPushed();

        Http::assertSent(fn (Request $request) => $request->data()['timeToSend'] === $when->getTimestamp());
    }

    public function test_bulk_sms_uses_bulk_endpoint_in_chunks_of_twenty(): void
    {
        Http::fake([
            'sms.textsms.test/api/services/sendbulk/' => function (Request $request) {
                $list = $request->data()['smslist'];

                return Http::response([
                    'responses' => array_map(fn (array $sms) => [
                        'respose-code' => 200,
                        'response-description' => 'Success',
                        'mobile' => $sms['mobile'],
                        'messageid' => random_int(1, 999999),
                        'clientsmsid' => $sms['clientsmsid'],
                    ], $list),
                ]);
            },
        ]);

        $recipients = array_map(fn (int $i) => '07123456'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), range(1, 25));

        $result = $this->provider->sendBulkSms($recipients, 'Bulk');

        $this->assertCount(25, $result);
        Http::assertSentCount(2);

        Http::assertSent(function (Request $request) {
            $data = $request->data();

            return $data['count'] === 20
                && count($data['smslist']) === 20
                && $data['smslist'][0]['partnerID'] === '1234'
                && $data['smslist'][0]['pass_type'] === 'plain'
                && isset($data['smslist'][0]['clientsmsid']);
        });
        Http::assertSent(fn (Request $request) => $request->data()['count'] === 5);
    }

    public function test_bulk_sms_keeps_per_recipient_failures(): void
    {
        Http::fake([
            '*' => Http::response([
                'responses' => [
                    ['respose-code' => 200, 'mobile' => '254733123456', 'messageid' => 1, 'clientsmsid' => 'a'],
                    ['respose-code' => 1006, 'response-description' => 'Invalid credentials', 'mobile' => '0755123456', 'clientsmsid' => 'b'],
                ],
            ]),
        ]);

        $result = $this->provider->sendBulkSms(['0733123456', '0755123456'], 'Bulk');

        $this->assertSame(['200', '1006'], $result->pluck('status')->all());
    }

    public function test_bulk_sms_returns_null_when_all_chunks_fail(): void
    {
        Http::fake(['*' => Http::response('down', 503)]);

        $this->assertNull($this->provider->sendBulkSms(['0712345678'], 'Bulk'));
    }

    public function test_scheduled_bulk_sms_is_queued(): void
    {
        Queue::fake();

        $result = $this->provider->sendScheduledBulkSms(['0712345678'], 'Later', CarbonImmutable::now()->addHour());

        $this->assertSame('scheduled', $result->first()->status);
        Queue::assertPushed(SendBulkSmsJob::class);
    }

    public function test_gets_balance(): void
    {
        Http::fake([
            'sms.textsms.test/api/services/getbalance/' => Http::response([
                'response-code' => 200,
                'credit' => '1520.00',
                'partner-id' => '1234',
            ]),
        ]);

        $this->assertSame(1520, $this->provider->getSmsBalance());
    }

    public function test_balance_is_zero_on_failure(): void
    {
        Http::fake(['*' => Http::response('', 500)]);

        $this->assertSame(0, $this->provider->getSmsBalance());
    }

    public function test_gets_delivery_status(): void
    {
        Http::fake([
            'sms.textsms.test/api/services/getdlr/' => Http::response([
                'response-code' => 200,
                'message-id' => '8290842',
                'delivery-status' => 'DeliveredToTerminal',
            ]),
        ]);

        $this->assertSame('DeliveredToTerminal', $this->provider->getSmsDeliveryStatus('8290842'));

        Http::assertSent(fn (Request $request) => $request->data()['messageID'] === '8290842');
    }

    public function test_delivery_status_is_pending_when_no_report_yet(): void
    {
        Http::fake(['*' => Http::response(['respose-code' => 1008, 'response-description' => 'No Delivery Report'])]);

        $this->assertSame('pending', $this->provider->getSmsDeliveryStatus('1'));
    }

    public function test_manager_resolves_textsms_driver(): void
    {
        config()->set('sms.providers.textsms', [
            'api_key' => 'key',
            'partner_id' => '99',
            'short_code' => 'SENDER',
            'base_url' => null,
        ]);

        $manager = $this->app->make(SmsManager::class);
        $driver = $manager->driver('textsms');

        $this->assertInstanceOf(TextSmsProvider::class, $driver);
        $this->assertSame('https://sms.textsms.co.ke', $driver->getBaseUrl());
        $this->assertTrue($manager->isProviderConfigured('textsms'));
        $this->assertContains('textsms', $manager->getAvailableProviders());
    }

    public function test_manager_reports_unconfigured_textsms(): void
    {
        config()->set('sms.providers.textsms.api_key', null);

        $this->assertFalse($this->app->make(SmsManager::class)->isProviderConfigured('textsms'));
    }
}
