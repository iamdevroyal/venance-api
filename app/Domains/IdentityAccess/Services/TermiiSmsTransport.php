<?php

declare(strict_types=1);

namespace App\Domains\IdentityAccess\Services;

use App\Domains\AdminAudit\Services\PlatformSettingsCatalog;
use App\Domains\IdentityAccess\Contracts\SmsTransportInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class TermiiSmsTransport implements SmsTransportInterface
{
    public function send(string $e164Phone, string $message): void
    {
        $driver = strtolower(PlatformSettingsCatalog::string('otp_driver', (string) config('venance.auth.otp_driver', 'log')));

        if ($driver === 'termii') {
            $baseUrl = rtrim(PlatformSettingsCatalog::string('termii_base_url', (string) config('venance.auth.termii.base_url', 'https://api.ng.termii.com')), '/');
            $apiKey = PlatformSettingsCatalog::secret('termii_api_key', (string) config('venance.auth.termii.api_key', ''));
            $senderId = PlatformSettingsCatalog::string('termii_sender_id', (string) config('venance.auth.termii.sender_id', 'Venance'));
            $channel = PlatformSettingsCatalog::string('termii_channel', (string) config('venance.auth.termii.channel', 'dnd'));

            if ($apiKey === '') {
                throw new RuntimeException('TERMII_API_KEY is not configured for SMS OTP delivery.');
            }

            $destination = ltrim(trim($e164Phone), '+');

            $response = Http::timeout(8)
                ->acceptJson()
                ->asJson()
                ->post("{$baseUrl}/api/sms/send", [
                    'api_key' => $apiKey,
                    'to' => $destination,
                    'from' => $senderId,
                    'sms' => $message,
                    'type' => 'plain',
                    'channel' => $channel,
                ]);

            $body = $response->json() ?? [];
            $code = strtolower((string) ($body['code'] ?? ''));

            if (! $response->successful() || $code !== 'ok') {
                throw new RuntimeException(
                    'Termii SMS delivery failed: '.((string) ($body['message'] ?? $response->status())),
                );
            }

            return;
        }

        if (app()->environment('production')) {
            throw new RuntimeException('Log-only OTP driver cannot be used in production; configure VENANCE_OTP_DRIVER=termii.');
        }

        Log::info('OTP SMS dispatched via dev log driver', array_filter([
            'phone_tail' => substr($e164Phone, -4),
            'length' => strlen($message),
            'dev_message' => app()->environment('local') ? $message : null,
        ]));
    }
}
