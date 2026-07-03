<?php
declare(strict_types=1);

require __DIR__ . '/../../src/bootstrap.php';

use NetDiag\Database;
use NetDiag\JobRepository;

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        json_response(['ok' => false, 'error' => 'Use POST.'], 405);
    }

    $input = json_input();
    $id = trim((string)($input['id'] ?? $input['job_id'] ?? ''));
    if ($id === '') {
        throw new InvalidArgumentException('Informe id/job_id.');
    }

    $repo = new JobRepository(Database::pdo(app_config('database')));
    $job = $repo->find($id);
    if (!$job) {
        json_response(['ok' => false, 'error' => 'Job não encontrado.'], 404);
    }
    if (($job['status'] ?? '') !== 'done') {
        throw new InvalidArgumentException('O job precisa estar concluído para enviar para IA. Status atual: ' . ($job['status'] ?? 'N/D'));
    }
    if (empty($job['result_json'])) {
        throw new InvalidArgumentException('Job concluído sem result_json.');
    }

    // Não chama Ollama dentro do request HTTP para não causar timeout no navegador/PHP-FPM.
    // Coloca em fila e o worker faz a análise em background.
    $repo->queueAiAnalysis($id);

    json_response([
        'ok' => true,
        'queued' => true,
        'message' => 'Resultado técnico colocado na fila da IA. O worker chamará o Ollama em background.',
        'job' => $repo->find($id),
    ]);
} catch (Throwable $e) {
    api_exception_response($e);
}
