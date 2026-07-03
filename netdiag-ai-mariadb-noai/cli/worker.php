#!/usr/bin/env php
<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use NetDiag\Database;
use NetDiag\DiagnosticRunner;
use NetDiag\JobRepository;
use NetDiag\OllamaClient;

$loop = in_array('--loop', $argv, true);
$repo = new JobRepository(Database::pdo(app_config('database')));
$runner = new DiagnosticRunner(app_config());
$ollama = new OllamaClient(app_config('ollama'));

echo 'NetDiag worker ' . ($loop ? 'loop' : 'once') . PHP_EOL;

while (true) {
    $job = $repo->claimNext();
    if (!$job) {
        $job = $repo->claimNextAiAnalysis();
    }

    if (!$job) {
        if (!$loop) {
            echo "Nenhum job.\n";
            exit(0);
        }
        sleep(3);
        continue;
    }

    $id = (string)$job['id'];
    $task = (string)($job['__worker_task'] ?? 'diagnostic');
    echo "Processando {$id} ({$task})\n";

    try {
        if ($task === 'ai_analysis') {
            $result = json_decode((string)($job['result_json'] ?? ''), true);
            if (!is_array($result)) {
                throw new RuntimeException('result_json inválido para análise da IA.');
            }
            $repo->progress($id, 98, 'Enviando JSON compactado para Ollama');
            $analysis = $ollama->analyze($job, $result);
            $repo->saveAiResponse($id, $analysis);
            echo "IA do job {$id} concluída\n";
            if (!$loop) exit(0);
            continue;
        }

        $result = $runner->run($job, fn($progress, $step) => $repo->progress($id, (int)$progress, (string)$step));

        if ((int)($job['use_ai'] ?? 1) === 1) {
            $repo->progress($id, 96, 'Enviando JSON compactado para Ollama');
            $analysis = $ollama->analyze($job, $result);
        } else {
            $repo->progress($id, 96, 'IA desativada; salvando somente testes');
            $repo->event($id, 'info', 'Ollama não foi chamado neste job.');
            $analysis = "IA/Ollama não chamada neste job.\n\nOs testes técnicos foram executados e o JSON bruto foi salvo no banco de dados. Consulte result_json para ver DNS, IP/rota, ICMP, TCP, UDP, HTTP/HTTPS, hosting, MTR, MTU ou range scan conforme o modo usado.";
        }

        $repo->complete($id, $result, $analysis);
        echo "Job {$id} concluído\n";
    } catch (Throwable $e) {
        if ($task === 'ai_analysis') {
            $repo->failAiAnalysis($id, $e->getMessage());
        } else {
            $repo->fail($id, $e->getMessage());
        }
        echo "Job {$id} falhou: {$e->getMessage()}\n";
    }

    if (!$loop) exit(0);
}
