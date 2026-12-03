<?php

declare(strict_types=1);

namespace Moffhub\SmsHandler\Providers;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Moffhub\SmsHandler\Data\SmsResponseData;
use Moffhub\SmsHandler\Exceptions\ProviderException;
use Moffhub\SmsHandler\Jobs\SendBulkSmsJob;
use Throwable;

use function Moffhub\SmsHandler\Helpers\formatPhoneNumber;

/**
 * TextSMS Kenya (https://textsms.co.ke) provider.
 *
 * API reference: https://textsms.co.ke/bulk-sms-api/
 */
class TextSmsProvider extends BaseProvider
{
    public const string PROVIDER = 'textsms';

    /** Maximum messages the bulk endpoint accepts per call. */
    public const int BULK_CHUNK_SIZE = 20;

    /**
     * Response codes documented by TextSMS.
     *
     * @var array<int, string>
     */
    public const array RESPONSE_CODES = [
        200 => 'Successful Request Call',
        1001 => 'Invalid sender id',
        1002 => 'Network not allowed',
        1003 => 'Invalid mobile number',
        1004 => 'Low bulk credits',
        1005 => 'Failed. System error',
        1006 => 'Invalid credentials',
        1007 => 'Failed. System error',
        1008 => 'No Delivery Report',
        1009 => 'Unsupported data type',
        1010 => 'Unsupported request type',
        4090 => 'Internal Error. Try again after 5 minutes',
        4091 => 'No Partner ID is Set',
        4092 => 'No API KEY Provided',
        4093 => 'Details Not Found',
    ];

    protected string $baseUrl;

    public function __construct(
        protected string $apiKey,
        protected string $partnerId,
        protected string $shortCode,
        ?string $baseUrl = null,
    ) {
        $this->baseUrl = rtrim($baseUrl ?: 'https://sms.textsms.co.ke', '/');
    }

    public function getApiKey(): string
    {
        return $this->apiKey;
    }

    public function getPartnerId(): string
    {
        return $this->partnerId;
    }

    public function getShortCode(): string
    {
        return $this->shortCode;
    }

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * @return Collection<int, SmsResponseData>|null
     */
    public function sendSms(string $to, string $message, Carbon|string|null $scheduleAt = null): ?Collection
    {
        $payload = $this->messagePayload($to, $message);

        if ($scheduleAt !== null) {
            $payload['timeToSend'] = $this->toTimestamp($scheduleAt);
        }

        try {
            $response = $this->post('sendsms', $payload);

            return $this->parseSendResponse($response, $message);
        } catch (Throwable $exception) {
            logger()->error('TextSMS send failed: '.$exception->getMessage(), [
                'to' => $payload['mobile'],
            ]);

            return null;
        }
    }

    /**
     * Schedules natively through the TextSMS "timeToSend" parameter, so no
     * queue worker is needed for the message to go out on time.
     *
     * @return Collection<int, SmsResponseData>|null
     */
    public function sendScheduledSms(string $to, string $message, Carbon|CarbonImmutable|string $date): ?Collection
    {
        $scheduledTime = $date instanceof CarbonImmutable ? $date->toMutable() : $date;

        return $this->sendSms($to, $message, $scheduledTime);
    }

    /**
     * Sends through the bulk endpoint in chunks of 20 (the API limit).
     *
     * @return Collection<int, SmsResponseData>|null
     */
    public function sendBulkSms(array $recipients, string $message): ?Collection
    {
        $allResponses = collect();

        collect($recipients)
            ->map(fn (string $recipient) => $this->messagePayload($recipient, $message) + [
                'clientsmsid' => uniqid('sms_'),
            ])
            ->chunk(self::BULK_CHUNK_SIZE)
            ->each(function (Collection $chunk) use (&$allResponses, $message) {
                $smsList = $chunk->values()->all();

                try {
                    $response = $this->post('sendbulk', [
                        'count' => count($smsList),
                        'smslist' => $smsList,
                    ]);

                    $allResponses = $allResponses->merge($this->parseSendResponse($response, $message));
                } catch (Throwable $exception) {
                    logger()->error('TextSMS bulk send failed: '.$exception->getMessage(), [
                        'count' => count($smsList),
                    ]);
                }
            });

        return $allResponses->isEmpty() ? null : $allResponses;
    }

    /**
     * The bulk endpoint does not document "timeToSend", so scheduled bulk
     * sends are deferred through the queue.
     *
     * @return Collection<int, SmsResponseData>|null
     */
    public function sendScheduledBulkSms(array $recipients, string $message, CarbonImmutable|string $date): ?Collection
    {
        $scheduledTime = $date instanceof CarbonImmutable ? $date : CarbonImmutable::parse($date);

        SendBulkSmsJob::dispatch($recipients, $message)->delay($scheduledTime);

        return collect(array_map(
            fn (string $recipient) => new SmsResponseData(
                messageId: '',
                status: 'scheduled',
                to: $this->formatMobile($recipient),
                message: $message,
                provider: self::PROVIDER,
                response: ['scheduled_at' => $scheduledTime->toIso8601String()]
            ),
            $recipients
        ));
    }

    public function getSmsDeliveryStatus(string $messageId): string
    {
        try {
            $response = $this->post('getdlr', [
                'apikey' => $this->apiKey,
                'partnerID' => $this->partnerId,
                'messageID' => $messageId,
            ]);
        } catch (Throwable $exception) {
            logger()->error('TextSMS delivery status check failed: '.$exception->getMessage(), [
                'message_id' => $messageId,
            ]);

            return 'unknown';
        }

        if (! $response->successful() || ! is_array($json = $response->json())) {
            return 'unknown';
        }

        $item = isset($json['responses'][0]) && is_array($json['responses'][0]) ? $json['responses'][0] : $json;

        foreach (['delivery-status', 'deliveryStatus', 'delivery-description', 'status', 'dlr-status'] as $key) {
            if (isset($item[$key]) && is_scalar($item[$key]) && (string) $item[$key] !== '') {
                return (string) $item[$key];
            }
        }

        return $this->responseCode($item) === 1008 ? 'pending' : 'unknown';
    }

    public function getSmsBalance(): int
    {
        try {
            $response = $this->post('getbalance', [
                'apikey' => $this->apiKey,
                'partnerID' => $this->partnerId,
            ]);
        } catch (Throwable $exception) {
            logger()->error('TextSMS balance check failed: '.$exception->getMessage());

            return 0;
        }

        $json = $response->json();

        if (! $response->successful() || ! is_array($json)) {
            return 0;
        }

        foreach (['credit', 'balance', 'credits'] as $key) {
            if (isset($json[$key]) && is_numeric($json[$key])) {
                return (int) $json[$key];
            }
        }

        return 0;
    }

    /**
     * @return array<string, string>
     */
    protected function messagePayload(string $to, string $message): array
    {
        return [
            'apikey' => $this->apiKey,
            'partnerID' => $this->partnerId,
            'message' => $message,
            'shortcode' => $this->shortCode,
            'mobile' => $this->formatMobile($to),
            'pass_type' => 'plain',
        ];
    }

    protected function formatMobile(string $to): string
    {
        return formatPhoneNumber($to, '254');
    }

    protected function toTimestamp(Carbon|CarbonImmutable|string $date): int
    {
        return match (true) {
            $date instanceof Carbon, $date instanceof CarbonImmutable => $date->getTimestamp(),
            default => Carbon::parse($date)->getTimestamp(),
        };
    }

    protected function endpoint(string $service): string
    {
        return "{$this->baseUrl}/api/services/{$service}/";
    }

    protected function post(string $service, array $payload): Response
    {
        $url = $this->endpoint($service);

        $this->logProviderRequest('POST', $url, $payload);

        return Http::acceptJson()->asJson()->post($url, $payload);
    }

    /**
     * @return Collection<int, SmsResponseData>
     *
     * @throws ProviderException
     */
    protected function parseSendResponse(Response $response, string $message): Collection
    {
        $body = $response->body();

        if (! $response->successful()) {
            throw ProviderException::sendFailed(self::PROVIDER, "HTTP {$response->status()}: {$body}");
        }

        $json = $response->json();

        if (! is_array($json) || ! isset($json['responses']) || ! is_array($json['responses'])) {
            throw ProviderException::unexpectedResponse(self::PROVIDER, $body);
        }

        return collect($json['responses'])->map(function (mixed $item) use ($message, $body): SmsResponseData {
            if (! is_array($item)) {
                throw ProviderException::unexpectedResponse(self::PROVIDER, $body);
            }

            $code = $this->responseCode($item);

            return new SmsResponseData(
                messageId: (string) ($item['messageid'] ?? ''),
                status: $code === null ? '' : (string) $code,
                to: (string) ($item['mobile'] ?? ''),
                message: $message,
                provider: self::PROVIDER,
                response: array_filter([
                    'description' => (string) ($item['response-description'] ?? self::RESPONSE_CODES[$code] ?? ''),
                    'networkId' => (string) ($item['networkid'] ?? ''),
                    'clientSmsId' => (string) ($item['clientsmsid'] ?? ''),
                ], fn (string $value) => $value !== ''),
            );
        });
    }

    /**
     * TextSMS documents the key as "respose-code" (sic); accept both spellings.
     */
    protected function responseCode(array $item): ?int
    {
        $code = $item['respose-code'] ?? $item['response-code'] ?? null;

        return is_numeric($code) ? (int) $code : null;
    }
}
