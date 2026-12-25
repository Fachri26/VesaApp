<?php

namespace App\Http\Controllers\Telegram;

use App\Http\Controllers\Controller;
use App\Services\Telegram\UpdateIntake;
use App\Support\TelegramMode;
use Illuminate\Http\Request;
use JsonException;
use Symfony\Component\HttpFoundation\Response;

class WebhookController extends Controller
{
    public function __invoke(Request $request, UpdateIntake $intake): Response
    {
        if (! TelegramMode::isWebhook()) {
            abort(404);
        }

        if (! $this->secretIsValid($request)) {
            return response('', 403);
        }

        $maxBytes = (int) config('vesa.timeouts.webhook_max_body_bytes', 1_048_576);
        $contentLength = $request->header('Content-Length');

        if ($contentLength !== null && is_numeric($contentLength) && (int) $contentLength > $maxBytes) {
            return response('', 413);
        }

        $raw = $request->getContent();

        if (strlen($raw) > $maxBytes) {
            return response('', 413);
        }

        try {
            $update = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return response('', 400);
        }

        if (! is_array($update) || ! is_int($update['update_id'] ?? null)) {
            return response('', 400);
        }

        $intake->handle($update);

        return response()->json(['ok' => true]);
    }

    private function secretIsValid(Request $request): bool
    {
        $provided = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');

        if ($provided === '') {
            return false;
        }

        $secrets = [
            config('services.telegram.webhook_secret'),
            config('services.telegram.webhook_secret_previous'),
        ];

        $valid = false;

        foreach ($secrets as $secret) {
            if (is_string($secret) && $secret !== '' && hash_equals($secret, $provided)) {
                $valid = true;
            }
        }

        return $valid;
    }
}
