<?php

namespace App\Services;

class GeminiService
{
    private string $apiKey;
    private string $model;

    public function __construct(?string $apiKey = null, ?string $model = null)
    {
        $this->apiKey = $apiKey ?? (string)(
            $_ENV['GEMINI_API_KEY']
            ?? $_SERVER['GEMINI_API_KEY']
            ?? getenv('GEMINI_API_KEY')
            ?: ''
        );

        $this->model = $model ?? (string)(
            $_ENV['GEMINI_MODEL']
            ?? $_SERVER['GEMINI_MODEL']
            ?? getenv('GEMINI_MODEL')
            ?: 'gemini-2.5-flash'
        );
    }

    /**
     * Send a prompt (with optional conversation history) to the Gemini generateContent API.
     *
     * @param string $systemInstruction
     * @param string $userPrompt
     * @param array<int, array{role?: string, text?: string}> $history
     * @return string
     * @throws \RuntimeException
     */
    public function generateAnswer(string $systemInstruction, string $userPrompt, array $history = []): string
    {
        if (trim($this->apiKey) === '') {
            throw new \RuntimeException('GEMINI_API_KEY is not configured on the server.', 500);
        }

        if (!function_exists('curl_init')) {
            throw new \RuntimeException('PHP cURL extension is required for Gemini API requests.', 500);
        }

        $contents = [];
        foreach ($history as $turn) {
            if (!is_array($turn)) {
                continue;
            }
            $text = trim((string)($turn['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $role = (($turn['role'] ?? 'user') === 'model') ? 'model' : 'user';
            $contents[] = [
                'role' => $role,
                'parts' => [['text' => $text]],
            ];
        }

        $contents[] = [
            'role' => 'user',
            'parts' => [['text' => $userPrompt]],
        ];

        $payload = [
            'systemInstruction' => [
                'parts' => [['text' => $systemInstruction]],
            ],
            'contents' => $contents,
            'generationConfig' => [
                'temperature' => 0.4,
                'maxOutputTokens' => 1024,
            ],
        ];

        $url = sprintf(
            'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent?key=%s',
            rawurlencode($this->model),
            rawurlencode($this->apiKey)
        );

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
        ]);

        $rawResponse = curl_exec($ch);
        $curlError = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($rawResponse === false) {
            throw new \RuntimeException('Failed to reach Gemini API: ' . $curlError, 502);
        }

        $decoded = json_decode($rawResponse, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Invalid JSON response from Gemini API.', 502);
        }

        if ($httpCode === 429) {
            throw new \RuntimeException('Gemini free-tier rate limit reached. Please try again in a moment.', 429);
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            $apiMsg = $decoded['error']['message'] ?? ('Gemini API error (HTTP ' . $httpCode . ')');
            $status = ($httpCode >= 400 && $httpCode < 600) ? $httpCode : 502;
            throw new \RuntimeException($apiMsg, $status);
        }

        $parts = $decoded['candidates'][0]['content']['parts'] ?? [];
        $texts = [];
        foreach ($parts as $part) {
            if (isset($part['text']) && is_string($part['text'])) {
                $texts[] = $part['text'];
            }
        }

        $answer = trim(implode("\n", $texts));
        if ($answer === '') {
            throw new \RuntimeException('Gemini returned an empty response.', 502);
        }

        return $answer;
    }

    public function getModel(): string
    {
        return $this->model;
    }
}
