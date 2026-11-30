<?php

namespace App\Services\Sms;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * A generic HTTP SMS gateway. Most Bangladeshi gateways take the key, number, text and sender id
 * as form or query parameters, so the parameter names are configurable and two presets are built in.
 *
 *  - sms_net_bd (checked against https://www.sms.net.bd/api, Nov 2026):
 *      POST https://api.sms.net.bd/sendsms  api_key, to, msg, sender_id
 *      success: {"error":0,"msg":"Request successfully submitted","data":{"request_id":…}}
 *  - bulksmsbd (from BulkSMSBD's published examples; their docs page was not reachable to re-check):
 *      POST http://bulksmsbd.net/api/smsapi  api_key, type=text, number, senderid, message
 *      success: {"response_code":202,…}
 *
 * Anything else: set SMS_URL, SMS_METHOD and SMS_PARAM_* yourself; success is then any 2xx.
 */
class HttpSmsSender implements SmsSender
{
    public const PRESETS = [
        'sms_net_bd' => [
            'url' => 'https://api.sms.net.bd/sendsms',
            'method' => 'POST',
            'params' => ['api_key' => 'api_key', 'to' => 'to', 'message' => 'msg', 'sender_id' => 'sender_id'],
            'extra' => [],
        ],
        'bulksmsbd' => [
            'url' => 'http://bulksmsbd.net/api/smsapi',
            'method' => 'POST',
            'params' => ['api_key' => 'api_key', 'to' => 'number', 'message' => 'message', 'sender_id' => 'senderid'],
            'extra' => ['type' => 'text'],
        ],
    ];

    private const GENERIC = ['api_key' => 'api_key', 'to' => 'to', 'message' => 'message', 'sender_id' => 'sender_id'];

    public function name(): string
    {
        return 'http';
    }

    public function send(string $to, string $message): array
    {
        $config = config('services.sms');
        $preset = self::PRESETS[$config['preset'] ?? ''] ?? null;
        $url = $config['url'] ?: ($preset['url'] ?? null);
        if (! $url) {
            return ['ok' => false, 'response' => 'SMS_URL is not set', 'message_id' => null];
        }
        $names = ($config['params'] ?? []) + ($preset['params'] ?? self::GENERIC);
        $payload = array_filter([
            $names['api_key'] => $config['api_key'],
            $names['to'] => $to,
            $names['message'] => $message,
            $names['sender_id'] => $config['sender_id'],
        ], fn ($v) => $v !== null && $v !== '') + ($config['extra'] ?? []) + ($preset['extra'] ?? []);

        $request = Http::timeout($config['timeout'] ?? 10)->connectTimeout(5)->acceptJson();
        try {
            $response = strtoupper($config['method'] ?: ($preset['method'] ?? 'POST')) === 'GET'
                ? $request->get($url, $payload)
                : $request->asForm()->post($url, $payload);
        } catch (ConnectionException $e) {
            throw new RuntimeException('SMS gateway unreachable: '.$e->getMessage(), previous: $e);
        }

        if ($response->serverError()) {
            throw new RuntimeException('SMS gateway error HTTP '.$response->status());
        }
        $body = mb_substr($response->body(), 0, 1000);
        $json = $response->json();
        $ok = $response->successful() && match ($config['preset'] ?? null) {
            'sms_net_bd' => (int) ($json['error'] ?? 1) === 0,
            'bulksmsbd' => (int) ($json['response_code'] ?? 0) === 202,
            default => true,
        };
        $id = $json['data']['request_id'] ?? $json['message_id'] ?? $json['request_id'] ?? null;

        return ['ok' => $ok, 'response' => $body, 'message_id' => $id !== null ? (string) $id : null];
    }
}
