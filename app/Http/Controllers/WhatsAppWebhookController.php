<?php

namespace App\Http\Controllers;

use App\Services\WhatsAppService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class WhatsAppWebhookController extends Controller
{
    public function __construct(
        protected WhatsAppService $whatsAppService
    ) {}

    /**
     * Responde a Meta cuando verifica la URL del webhook.
     */
    public function verify(Request $request): Response
    {
        $mode = $request->query('hub_mode', $request->query('hub.mode'));
        $token = $request->query('hub_verify_token', $request->query('hub.verify_token'));
        $challenge = $request->query('hub_challenge', $request->query('hub.challenge'));

        if (
            !is_string($mode)
            || !is_string($token)
            || !is_string($challenge)
            || !$this->whatsAppService->verifyWebhook($mode, $token)
        ) {
            return response('Verificación no autorizada.', 403);
        }

        return response($challenge, 200)
            ->header('Content-Type', 'text/plain');
    }

    /**
     * Recibe notificaciones de Meta después de validar su firma.
     */
    public function receive(Request $request): JsonResponse
    {
        $payload = $request->getContent();
        $signature = $request->header('X-Hub-Signature-256');

        if (!$this->whatsAppService->hasValidWebhookSignature($payload, $signature)) {
            return response()->json([
                'message' => 'Firma no válida.',
            ], 403);
        }

        $data = json_decode($payload, true);

        if (!is_array($data) || ($data['object'] ?? null) !== 'whatsapp_business_account') {
            return response()->json([
                'message' => 'Notificación no válida.',
            ], 400);
        }

        return response()->json([
            'message' => 'Notificación recibida.',
        ]);
    }
}