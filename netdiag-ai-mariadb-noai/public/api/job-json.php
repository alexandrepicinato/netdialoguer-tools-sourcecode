<?php
declare(strict_types=1);
require __DIR__.'/../../src/bootstrap.php';
use NetDiag\Database; use NetDiag\JobRepository;
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        json_response(['ok'=>false,'error'=>'Use GET.'],405);
    }
    $id = trim((string)($_GET['id'] ?? $_GET['job_id'] ?? ''));
    if ($id === '') {
        json_response(['ok'=>false,'error'=>'Informe id/job_id.'],422);
    }
    $repo = new JobRepository(Database::pdo(app_config('database')));
    $job = $repo->find($id);
    if (!$job) {
        json_response(['ok'=>false,'error'=>'Job não encontrado.'],404);
    }
    if (empty($job['result_json'])) {
        json_response(['ok'=>false,'error'=>'Este job ainda não possui result_json para exportar.'],422);
    }

    $decoded = json_decode((string)$job['result_json'], true);
    $json = is_array($decoded)
        ? json_encode($decoded, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT)
        : (string)$job['result_json'];

    $safeId = preg_replace('/[^a-zA-Z0-9_-]/', '_', $id) ?: 'job';
    $filename = 'netdiag_' . $safeId . '.json';

    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="'.$filename.'"');
    header('Cache-Control: no-store');
    echo $json;
    exit;
} catch (Throwable $e) {
    api_exception_response($e);
}
