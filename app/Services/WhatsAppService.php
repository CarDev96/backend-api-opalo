<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

class WhatsAppService
{
    /**
     * Envía una plantilla de WhatsApp mediante la API de Meta.
     *
     * El teléfono debe incluir la clave del país.
     * Ejemplo para México: 523312345678.
     *
     * @param  array  $components  Componentes y parámetros de la plantilla.
     * @return array Respuesta de la API de Meta.
     */
    public function sendTemplate(
        string $phone,
        string $templateName,
        string $language = 'es_MX',
        array $components = []
    ): array {
        $accessToken = (string) config('services.whatsapp.access_token');
        $phoneNumberId = (string) config('services.whatsapp.phone_number_id');
        $apiVersion = (string) config('services.whatsapp.api_version', 'v25.0');

        if ($accessToken === '' || $phoneNumberId === '' || $apiVersion === '') {
            throw new RuntimeException(
                'Falta configurar las credenciales de WhatsApp.'
            );
        }

        // Retira espacios y caracteres comunes de formato.
        $phone = preg_replace('/[\s()+-]+/', '', $phone);

        if (!preg_match('/^[1-9][0-9]{7,14}$/', $phone)) {
            throw new InvalidArgumentException(
                'El teléfono debe incluir la clave del país y contener entre 8 y 15 dígitos.'
            );
        }

        if (trim($templateName) === '' || trim($language) === '') {
            throw new InvalidArgumentException(
                'La plantilla y el idioma son obligatorios.'
            );
        }

        $template = [
            'name' => $templateName,
            'language' => [
                'code' => $language,
            ],
        ];

        if ($components !== []) {
            $template['components'] = $components;
        }

        $url = "https://graph.facebook.com/{$apiVersion}/{$phoneNumberId}/messages";

        return Http::withToken($accessToken)
            ->acceptJson()
            ->timeout(20)
            ->post($url, [
                'messaging_product' => 'whatsapp',
                'to' => $phone,
                'type' => 'template',
                'template' => $template,
            ])
            ->throw()
            ->json();
    }

    /**
     * Verifica el token que Meta envía al configurar el webhook.
     */
    public function verifyWebhook(string $mode, string $verifyToken): bool
    {
        $configuredToken = (string) config('services.whatsapp.verify_token');

        return $mode === 'subscribe'
            && $configuredToken !== ''
            && hash_equals($configuredToken, $verifyToken);
    }

    /**
     * Verifica que la notificación recibida tenga una firma válida de Meta.
     */
    public function hasValidWebhookSignature(
        string $payload,
        ?string $signature
    ): bool {
        $appSecret = (string) config('services.whatsapp.app_secret');

        if ($appSecret === '' || !$signature) {
            return false;
        }

        $expectedSignature = 'sha256=' . hash_hmac(
            'sha256',
            $payload,
            $appSecret
        );

        return hash_equals($expectedSignature, $signature);
    }
}