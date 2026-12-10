<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class OllamaService
{
    private string $baseUrl = 'http://127.0.0.1:11434';

    private string $model = 'gemma3:4b';

    public function generate(string $prompt, ?array $schema = null, int $numPredict = 1200): string
    {
        try {
            $startTime = microtime(true);

            $response = Http::connectTimeout(10)
                ->timeout(240)
                ->post($this->baseUrl . '/api/generate', [
                    'model' => $this->model,
                    'prompt' => $prompt,
                    'stream' => false,
                    'format' => $schema ?? 'json',
                    'keep_alive' => '30m',
                    'options' => [
                        'temperature' => 0,
                        'num_predict' => $numPredict,
                        'num_ctx' => 8192,
                    ],
                ]);

            logger()->info('Waktu respons Ollama', [
                'seconds' => round(microtime(true) - $startTime, 2),
            ]);
        } catch (ConnectionException $e) {
            throw new RuntimeException('Ollama tidak dapat dihubungi. Pastikan Ollama sedang berjalan.');
        }

        if ($response->failed()) {
            logger()->error('Ollama API gagal', [
                'status' => $response->status(),
                'body' => substr($response->body(), 0, 1000),
            ]);

            throw new RuntimeException('Ollama gagal memproses permintaan: ' . $response->status());
        }

        $data = $response->json();

        logger()->info('Metadata respons Ollama', [
            'done_reason' => $data['done_reason'] ?? null,
            'eval_count' => $data['eval_count'] ?? null,
            'prompt_eval_count' => $data['prompt_eval_count'] ?? null,
            'total_duration' => $data['total_duration'] ?? null,
        ]);

        $result = $data['response'] ?? null;

        if (!is_string($result) || trim($result) === '') {
            throw new RuntimeException('Ollama tidak memberikan hasil analisis.');
        }

        return trim($result);
    }
}