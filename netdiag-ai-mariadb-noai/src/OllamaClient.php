<?php
declare(strict_types=1);

namespace NetDiag;

use RuntimeException;

final class OllamaClient
{
    public function __construct(private array $config) {}

    public function analyze(array $job, array $diag): string
    {
        $model = (string)($this->config['model'] ?? 'qwen2.5:1.5b');
        $system = <<<'PROMPT'
Você é um analista NOC especialista em ISP, DNS, IP, ICMP, TCP, UDP, HTTP/HTTPS, hosting, MikroTik, OSPF, BGP, CGNAT, latência, jitter e perda.

Regras:
- Use somente o JSON recebido.
- Não invente medições.
- Diferencie fato medido, hipótese e ação recomendada.
- Considere que o diagnóstico foi executado do ponto de vista do servidor PHP.
- UDP open_or_filtered é inconclusivo.
- Seja objetivo e priorize ações práticas.

Responda com:
1. Resumo executivo
2. Achados por camada: DNS, IP/rota, ICMP, TCP, UDP, HTTP/HTTPS e hosting
3. Latências/perdas relevantes
4. Portas abertas, filtradas ou suspeitas
5. Possíveis causas
6. Ações recomendadas por prioridade
7. Limitações
8. Severidade final: OK, Atenção ou Crítico
PROMPT;

        $diagForAi = $this->prepareDiagnosisForAi($diag);
        $json = json_encode($diagForAi, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (!is_string($json)) {
            throw new RuntimeException('Falha ao serializar JSON para análise da IA.');
        }

        $extraPrompt = trim((string)($job['prompt'] ?? ''));
        $user = 'Modo: ' . ($job['mode'] ?? '') . "\n";
        if ($extraPrompt !== '') {
            $user .= 'Observação do operador: ' . $extraPrompt . "\n";
        }
        $user .= "\nJSON técnico compactado para análise:\n" . $json;

        $payload = [
            'model' => $model,
            'stream' => (bool)($this->config['stream'] ?? true),
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ],
            'options' => [
                'temperature' => (float)($this->config['temperature'] ?? 0.1),
                'num_ctx' => (int)($this->config['num_ctx'] ?? 4096),
                'num_predict' => (int)($this->config['num_predict'] ?? 900),
            ],
        ];

        if ($payload['stream']) {
            return $this->postChatStreaming('/api/chat', $payload);
        }

        $res = $this->post('/api/chat', $payload);
        $content = $res['message']['content'] ?? null;
        if (!is_string($content) || trim($content) === '') {
            throw new RuntimeException('Ollama não retornou análise.');
        }
        return trim($content);
    }

    public function health(): array
    {
        return $this->get('/api/tags');
    }

    private function prepareDiagnosisForAi(array $diag): array
    {
        $sendFull = (bool)($this->config['send_full_json'] ?? false);
        $maxChars = max(3000, (int)($this->config['max_prompt_json_chars'] ?? 30000));

        if ($sendFull) {
            return $this->trimForPrompt($diag, $maxChars);
        }

        $compact = [
            'mode' => $diag['mode'] ?? null,
            'scope' => $diag['scope'] ?? null,
            'target' => $diag['target'] ?? $diag['target_input'] ?? null,
            'cidr' => $diag['cidr'] ?? null,
            'unit_type' => $diag['unit_type'] ?? null,
            'resolver' => $diag['resolver'] ?? null,
            'duration_ms' => $diag['duration_ms'] ?? null,
            'summary_flags' => $diag['summary_flags'] ?? null,
        ];

        $sections = ['dns','route','ping','traceroute','tcp_scan','udp_probe','http_https','hosting','mtr','mtu_probe','system','local_network','dns_checks','latency_checks','tcp_services','http_services','summary','unit_result'];
        foreach ($sections as $section) {
            if (array_key_exists($section, $diag)) {
                $compact[$section] = $this->compactValue($diag[$section], 0);
            }
        }

        if (($diag['mode'] ?? null) === 'range_scan') {
            $compact['summary'] = $diag['summary'] ?? null;
            $compact['host_count'] = $diag['host_count'] ?? null;
            $compact['ports'] = $diag['ports'] ?? null;
            $compact['results_sample'] = array_slice($diag['results'] ?? [], 0, 80);
            $compact['results_truncated'] = max(0, count($diag['results'] ?? []) - 80);
        }

        return $this->trimForPrompt($compact, $maxChars);
    }

    private function compactValue(mixed $value, int $depth): mixed
    {
        if ($depth > 5) {
            return '[truncado_por_profundidade]';
        }
        if (is_string($value)) {
            return $this->limitString($value, 1800);
        }
        if (!is_array($value)) {
            return $value;
        }

        $out = [];
        $count = 0;
        foreach ($value as $k => $v) {
            $count++;
            if ($count > 120) {
                $out['_truncated_items'] = count($value) - 120;
                break;
            }
            if (is_string($k) && in_array($k, ['stdout','stderr','headers_raw','body_preview','command','commands'], true)) {
                $out[$k] = $this->limitString(is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (string)$v, 1200);
                continue;
            }
            $out[$k] = $this->compactValue($v, $depth + 1);
        }
        return $out;
    }

    private function trimForPrompt(array $data, int $maxChars): array
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (is_string($json) && strlen($json) <= $maxChars) {
            return $data;
        }
        $data['_ai_prompt_notice'] = 'JSON compactado/truncado para evitar timeout do Ollama. O JSON bruto completo continua salvo no banco.';
        foreach (['mtr','mtu_probe','http_https','http_services','local_network','traceroute','udp_probe'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = $this->compactValue($data[$key], 4);
            }
            $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (is_string($json) && strlen($json) <= $maxChars) {
                return $data;
            }
        }
        $data['_hard_truncated'] = true;
        return $this->compactValue($data, 4);
    }

    private function limitString(string $text, int $max): string
    {
        $text = trim($text);
        if (strlen($text) <= $max) {
            return $text;
        }
        $head = substr($text, 0, (int)($max * 0.65));
        $tail = substr($text, -1 * (int)($max * 0.25));
        return $head . "\n...[truncado " . (strlen($text) - strlen($head) - strlen($tail)) . " bytes]...\n" . $tail;
    }

    private function postChatStreaming(string $path, array $payload): string
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('php-curl não instalado.');
        }

        $url = rtrim((string)($this->config['base_url'] ?? 'http://127.0.0.1:11434'), '/') . $path;
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Falha ao inicializar cURL.');
        }

        $answer = '';
        $buffer = '';
        $ollamaError = null;

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_CONNECTTIMEOUT => (int)($this->config['connect_timeout_seconds'] ?? 15),
            CURLOPT_TIMEOUT => max(0, (int)($this->config['timeout_seconds'] ?? 0)),
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$answer, &$buffer, &$ollamaError): int {
                $buffer .= $chunk;
                while (($pos = strpos($buffer, "\n")) !== false) {
                    $line = trim(substr($buffer, 0, $pos));
                    $buffer = substr($buffer, $pos + 1);
                    if ($line === '') {
                        continue;
                    }
                    $data = json_decode($line, true);
                    if (!is_array($data)) {
                        continue;
                    }
                    if (isset($data['error'])) {
                        $ollamaError = (string)$data['error'];
                    }
                    if (isset($data['message']['content']) && is_string($data['message']['content'])) {
                        $answer .= $data['message']['content'];
                    }
                }
                return strlen($chunk);
            },
        ]);

        $ok = curl_exec($ch);
        $curlErr = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($buffer !== '') {
            $data = json_decode(trim($buffer), true);
            if (is_array($data)) {
                if (isset($data['error'])) {
                    $ollamaError = (string)$data['error'];
                }
                if (isset($data['message']['content']) && is_string($data['message']['content'])) {
                    $answer .= $data['message']['content'];
                }
            }
        }

        if ($ok === false) {
            throw new RuntimeException('Erro cURL ao chamar Ollama: ' . $curlErr);
        }
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException('Ollama HTTP ' . $status . ($ollamaError ? ': ' . $ollamaError : ''));
        }
        if ($ollamaError) {
            throw new RuntimeException('Ollama retornou erro: ' . $ollamaError);
        }
        if (trim($answer) === '') {
            throw new RuntimeException('Ollama não retornou conteúdo no streaming.');
        }
        return trim($answer);
    }

    private function post(string $path, array $payload): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('php-curl não instalado.');
        }
        $url = rtrim((string)($this->config['base_url'] ?? 'http://127.0.0.1:11434'), '/') . $path;
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Falha ao inicializar cURL.');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_CONNECTTIMEOUT => (int)($this->config['connect_timeout_seconds'] ?? 15),
            CURLOPT_TIMEOUT => max(0, (int)($this->config['timeout_seconds'] ?? 0)),
        ]);
        $body = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($body === false) {
            throw new RuntimeException('Erro cURL ao chamar Ollama: ' . $err);
        }
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException('Ollama HTTP ' . $status . ': ' . substr($body, 0, 500));
        }
        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new RuntimeException('Resposta inválida do Ollama.');
        }
        return $data;
    }

    private function get(string $path): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('php-curl não instalado.');
        }
        $url = rtrim((string)($this->config['base_url'] ?? 'http://127.0.0.1:11434'), '/') . $path;
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Falha ao inicializar cURL.');
        }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 20]);
        $body = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($body === false) {
            throw new RuntimeException('Erro cURL ao chamar Ollama: ' . $err);
        }
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException('Ollama HTTP ' . $status);
        }
        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new RuntimeException('Resposta inválida do Ollama.');
        }
        return $data;
    }
}
