<?php
declare(strict_types=1);

namespace Chat\Integrations\Ai;

use Chat\Core\Config;

/**
 * Cliente de chat completions compatible con la API de OpenAI. Por defecto: Cerebras + gpt-oss-120b.
 *   AI_API_KEY   (o CEREBRAS_API_KEY)  clave de la API (nunca llega al navegador)
 *   AI_BASE_URL  https://api.cerebras.ai/v1
 *   AI_MODEL     gpt-oss-120b
 *   AI_TIMEOUT   45 (segundos)
 */
final class LlmClient
{
    public function __construct(
        private string $baseUrl,
        private string $apiKey,
        private string $model,
        private int $timeout = 45,
    ) {
    }

    public static function fromConfig(): self
    {
        return new self(
            rtrim(Config::get('AI_BASE_URL', 'https://api.cerebras.ai/v1'), '/'),
            (string) (Config::get('AI_API_KEY') ?? Config::get('CEREBRAS_API_KEY') ?? ''),
            Config::get('AI_MODEL', 'gpt-oss-120b'),
            max(5, (int) Config::get('AI_TIMEOUT', '45')),
        );
    }

    public static function isConfigured(): bool
    {
        return (Config::get('AI_API_KEY') ?? Config::get('CEREBRAS_API_KEY') ?? '') !== '';
    }

    public function model(): string
    {
        return $this->model;
    }

    /**
     * @param list<array> $messages formato OpenAI (system/user/assistant/tool)
     * @param list<array> $tools    definiciones de funciones
     * @return array{message:array, usage:array{prompt_tokens:int, completion_tokens:int}, finish_reason:?string}
     */
    public function chat(array $messages, array $tools = [], array $opts = []): array
    {
        if ($this->apiKey === '') {
            throw new LlmException('Falta la clave de la IA (AI_API_KEY en .env).', 0);
        }
        $body = [
            'model' => $this->model,
            'messages' => $messages,
            'temperature' => $opts['temperature'] ?? 0.3,
            'max_completion_tokens' => $opts['max_tokens'] ?? 1500,
        ];
        if (!empty($opts['reasoning_effort'])) {
        $body['reasoning_effort'] = $opts['reasoning_effort'];
        }

        // Evita que el razonamiento interno del modelo aparezca en el mensaje al cliente.
        if ($this->model === 'gpt-oss-120b') {
            $body['reasoning_format'] = 'hidden';
        }
        if ($tools) {
            $body['tools'] = $tools;
            $body['tool_choice'] = 'auto';
            $body['parallel_tool_calls'] = false;
        }

        // Un reintento ante limite de uso (429), error del proveedor (5xx) o corte de red.
        for ($attempt = 1; ; $attempt++) {
            try {
                $j = $this->post('/chat/completions', $body);
                break;
            } catch (LlmException $e) {
                $retry = $e->httpStatus === 0 || $e->httpStatus === 429 || $e->httpStatus >= 500;
                if (!$retry || $attempt >= 2 || str_contains($e->getMessage(), 'AI_API_KEY')) {
                    throw $e;
                }
                usleep($e->httpStatus === 429 ? 2_000_000 : 800_000);
            }
        }
        $choice = $j['choices'][0] ?? null;
        if (!is_array($choice) || !is_array($choice['message'] ?? null)) {
            throw new LlmException('La IA devolvio una respuesta sin contenido.', 502);
        }
        return [
            'message' => $choice['message'],
            'finish_reason' => $choice['finish_reason'] ?? null,
            'usage' => [
                'prompt_tokens' => (int) ($j['usage']['prompt_tokens'] ?? 0),
                'completion_tokens' => (int) ($j['usage']['completion_tokens'] ?? 0),
            ],
        ];
    }

    private function post(string $path, array $body): array
    {
        $ch = curl_init($this->baseUrl . $path);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'Authorization: Bearer ' . $this->apiKey],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new LlmException('No se pudo conectar con la IA: ' . $err, 0);
        }
        $j = json_decode((string) $raw, true);
        if ($code >= 400 || !is_array($j)) {
            $msg = is_array($j) ? ($j['error']['message'] ?? $j['message'] ?? $j['error'] ?? null) : null;
            $msg = is_string($msg) ? $msg : substr(trim((string) $raw), 0, 200);
            $label = match (true) {
                $code === 401 || $code === 403 => 'Clave de la IA invalida o sin permiso',
                $code === 429 => 'Limite de uso de la IA alcanzado',
                $code === 404 => 'Modelo o URL de la IA no encontrados',
                default => 'Error de la IA',
            };
            throw new LlmException($label . ' (HTTP ' . $code . '): ' . $msg, $code ?: 502);
        }
        return $j;
    }
}
