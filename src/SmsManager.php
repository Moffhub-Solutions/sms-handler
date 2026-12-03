<?php

declare(strict_types=1);

namespace Moffhub\SmsHandler;

use Illuminate\Foundation\Application;
use Illuminate\Support\Manager;
use Moffhub\SmsHandler\Providers\AdvantaProvider;
use Moffhub\SmsHandler\Providers\AfricasTalkingProvider;
use Moffhub\SmsHandler\Providers\NexmoProvider;
use Moffhub\SmsHandler\Providers\OnfonMediaProvider;
use Moffhub\SmsHandler\Providers\TextSmsProvider;
use Moffhub\SmsHandler\Providers\TwilioProvider;

class SmsManager extends Manager
{
    protected Application $app;

    public function __construct(Application $app)
    {
        parent::__construct($app);
        $this->app = $app;
    }

    public function createAdvantaDriver(): AdvantaProvider
    {
        return new AdvantaProvider(
            app: $this->app,
            apiKey: $this->app['config']['sms.providers.advanta.api_key'],
            apiUrl: $this->app['config']['sms.providers.advanta.api_url'],
            partnerId: $this->app['config']['sms.providers.advanta.partner_id'],
            shortCode: $this->app['config']['sms.providers.advanta.short_code'],
            bulkApiUrl: $this->app['config']['sms.providers.advanta.bulk_api_url'],
        );
    }

    public function createAfricasTalkingDriver(): AfricasTalkingProvider
    {
        return new AfricasTalkingProvider(
            username: $this->app['config']['sms.providers.at.username'],
            apiKey: $this->app['config']['sms.providers.at.api_key'],
            from: $this->app['config']['sms.providers.at.from'],
            apiUrl: $this->app['config']['sms.providers.at.api_url'],
            baseUrl: $this->app['config']['sms.providers.at.base_url'] ?? null,
        );
    }

    public function createOnfonMediaDriver(): OnfonMediaProvider
    {
        return new OnfonMediaProvider(
            app: $this->app,
            apiKey: $this->app['config']['sms.providers.onfon.api_key'],
            apiUrl: $this->app['config']['sms.providers.onfon.api_url'],
            senderId: $this->app['config']['sms.providers.onfon.sender_id'],
            clientId: $this->app['config']['sms.providers.onfon.client_id'],
        );
    }

    public function createTextsmsDriver(): TextSmsProvider
    {
        return new TextSmsProvider(
            apiKey: (string) $this->app['config']['sms.providers.textsms.api_key'],
            partnerId: (string) $this->app['config']['sms.providers.textsms.partner_id'],
            shortCode: (string) $this->app['config']['sms.providers.textsms.short_code'],
            baseUrl: $this->app['config']['sms.providers.textsms.base_url'] ?? null,
        );
    }

    public function createNexmoDriver(): NexmoProvider
    {
        return new NexmoProvider(
            key: $this->app['config']['sms.providers.nexmo.key'],
            secret: $this->app['config']['sms.providers.nexmo.secret'],
            from: $this->app['config']['sms.providers.nexmo.from'],
            apiUrl: $this->app['config']['sms.providers.nexmo.api_url'],
            baseUrl: $this->app['config']['sms.providers.nexmo.base_url'] ?? 'https://rest.nexmo.com',
        );
    }

    public function createTwilioDriver(): TwilioProvider
    {
        return new TwilioProvider(
            accountSid: $this->app['config']['sms.providers.twilio.account_sid'],
            authToken: $this->app['config']['sms.providers.twilio.auth_token'],
            from: $this->app['config']['sms.providers.twilio.from'],
            apiUrl: $this->app['config']['sms.providers.twilio.api_url'],
            baseUrl: $this->app['config']['sms.providers.twilio.base_url'] ?? 'https://api.twilio.com',
        );
    }

    public function getDefaultDriver(): string
    {
        return $this->app['config']['sms.default'];
    }

    /**
     * Get the list of available SMS providers.
     *
     * @return array<string>
     */
    public function getAvailableProviders(): array
    {
        return [
            'advanta',
            'africastalking',
            'onfon',
            'textsms',
            'nexmo',
            'twilio',
        ];
    }

    /**
     * Check if a provider is configured.
     */
    public function isProviderConfigured(string $provider): bool
    {
        $configKey = match ($provider) {
            'africastalking' => 'at',
            'onfon' => 'onfon',
            default => $provider,
        };

        $config = $this->app['config']["sms.providers.{$configKey}"] ?? [];

        // Check if at least the basic required config is set
        return match ($provider) {
            'advanta' => ! empty($config['api_key']) && ! empty($config['api_url']),
            'africastalking' => ! empty($config['api_key']),
            'onfon' => ! empty($config['api_key']) && ! empty($config['api_url']),
            'textsms' => ! empty($config['api_key']) && ! empty($config['partner_id']) && ! empty($config['short_code']),
            'nexmo' => ! empty($config['key']) && ! empty($config['secret']),
            'twilio' => ! empty($config['account_sid']) && ! empty($config['auth_token']),
            default => false,
        };
    }
}
