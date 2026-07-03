<?php
declare(strict_types=1);

namespace NetDiag;

use PDO;

final class JobRepository
{
    public function __construct(private PDO $pdo) {}

    public function create(array $data): array
    {
        $id = Uuid::v4();
        $stmt = $this->pdo->prepare("INSERT INTO diagnostic_jobs (id,mode,target,cidr,resolver,use_ai,ports_json,udp_ports_json,options_json,prompt,created_by_ip) VALUES (:id,:mode,:target,:cidr,:resolver,:use_ai,:ports,:udp,:opts,:prompt,:ip)");
        $stmt->execute([
            ':id' => $id,
            ':mode' => $data['mode'],
            ':target' => $data['target'] ?? null,
            ':cidr' => $data['cidr'] ?? null,
            ':resolver' => $data['resolver'] ?? null,
            ':use_ai' => !empty($data['use_ai']) ? 1 : 0,
            ':ports' => json_encode($data['ports'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':udp' => json_encode($data['udp_ports'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':opts' => json_encode($data['options'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':prompt' => $data['prompt'] ?? null,
            ':ip' => $data['created_by_ip'] ?? null,
        ]);
        $this->event($id, 'info', 'Job criado e colocado na fila.', ['use_ai' => !empty($data['use_ai'])]);
        return $this->find($id) ?? ['id' => $id];
    }

    public function find(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM diagnostic_jobs WHERE id=:id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        if (!$row) return null;
        $row['events'] = $this->events($id);
        $row['ai_pending'] = $this->isAiPendingRow($row);
        return $row;
    }

    public function list(int $limit = 30): array
    {
        $limit = max(1, min(100, $limit));
        return $this->pdo->query('SELECT id,mode,target,cidr,resolver,use_ai,status,progress,current_step,created_at,started_at,finished_at,updated_at,error_text FROM diagnostic_jobs ORDER BY created_at DESC LIMIT ' . $limit)->fetchAll();
    }

    public function claimNext(): ?array
    {
        $this->pdo->beginTransaction();
        try {
            $job = $this->pdo->query("SELECT * FROM diagnostic_jobs WHERE status='queued' ORDER BY created_at ASC LIMIT 1 FOR UPDATE")->fetch();
            if (!$job) {
                $this->pdo->commit();
                return null;
            }
            $stmt = $this->pdo->prepare("UPDATE diagnostic_jobs SET status='running',started_at=NOW(),progress=1,current_step='Iniciando worker' WHERE id=:id");
            $stmt->execute([':id' => $job['id']]);
            $this->pdo->commit();
            $this->event($job['id'], 'info', 'Worker assumiu processamento.');
            $job = $this->find($job['id']);
            if ($job) $job['__worker_task'] = 'diagnostic';
            return $job;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function claimNextAiAnalysis(): ?array
    {
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->query("SELECT * FROM diagnostic_jobs WHERE status='done' AND use_ai=1 AND current_step='IA aguardando worker' AND result_json IS NOT NULL ORDER BY updated_at ASC LIMIT 1 FOR UPDATE");
            $job = $stmt->fetch();
            if (!$job) {
                $this->pdo->commit();
                return null;
            }
            $update = $this->pdo->prepare("UPDATE diagnostic_jobs SET progress=97,current_step='IA em processamento pelo worker' WHERE id=:id");
            $update->execute([':id' => $job['id']]);
            $this->pdo->commit();
            $this->event($job['id'], 'info', 'Worker assumiu análise manual da IA.');
            $job = $this->find($job['id']);
            if ($job) $job['__worker_task'] = 'ai_analysis';
            return $job;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function queueAiAnalysis(string $id): void
    {
        $stmt = $this->pdo->prepare("UPDATE diagnostic_jobs SET use_ai=1,current_step='IA aguardando worker',error_text=NULL,updated_at=NOW() WHERE id=:id AND status='done' AND result_json IS NOT NULL");
        $stmt->execute([':id' => $id]);
        $this->event($id, 'info', 'Resultado técnico colocado na fila da IA.');
    }

    public function progress(string $id, int $progress, string $step): void
    {
        $progress = max(0, min(100, $progress));
        $stmt = $this->pdo->prepare('UPDATE diagnostic_jobs SET progress=:p,current_step=:s WHERE id=:id');
        $stmt->execute([':p' => $progress, ':s' => $step, ':id' => $id]);
        $this->event($id, 'info', $step, ['progress' => $progress]);
    }

    public function complete(string $id, array $result, string $ai): void
    {
        $stmt = $this->pdo->prepare("UPDATE diagnostic_jobs SET status='done',progress=100,current_step='Concluído',result_json=:r,ai_response=:ai,finished_at=NOW() WHERE id=:id");
        $stmt->execute([
            ':r' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT),
            ':ai' => $ai,
            ':id' => $id,
        ]);
        $this->event($id, 'info', 'Job concluído.');
    }

    public function saveAiResponse(string $id, string $ai): void
    {
        $stmt = $this->pdo->prepare("UPDATE diagnostic_jobs SET use_ai=1,ai_response=:ai,progress=100,current_step='Análise da IA salva',updated_at=NOW() WHERE id=:id");
        $stmt->execute([':ai' => $ai, ':id' => $id]);
        $this->event($id, 'info', 'Resultado enviado para IA e análise salva.');
    }

    public function failAiAnalysis(string $id, string $error): void
    {
        $stmt = $this->pdo->prepare("UPDATE diagnostic_jobs SET current_step='Falha na análise da IA',error_text=:e,updated_at=NOW() WHERE id=:id");
        $stmt->execute([':e' => $error, ':id' => $id]);
        $this->event($id, 'error', 'Análise da IA falhou.', ['error' => $error]);
    }

    public function fail(string $id, string $error): void
    {
        $stmt = $this->pdo->prepare("UPDATE diagnostic_jobs SET status='failed',current_step='Falhou',error_text=:e,finished_at=NOW() WHERE id=:id");
        $stmt->execute([':e' => $error, ':id' => $id]);
        $this->event($id, 'error', 'Job falhou.', ['error' => $error]);
    }

    public function event(string $id, string $level, string $message, ?array $context = null): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO diagnostic_job_events (job_id,level,message,context_json) VALUES (:id,:l,:m,:c)');
        $stmt->execute([
            ':id' => $id,
            ':l' => $level,
            ':m' => $message,
            ':c' => $context ? json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
        ]);
    }

    public function events(string $id): array
    {
        $stmt = $this->pdo->prepare('SELECT level,message,context_json,created_at FROM diagnostic_job_events WHERE job_id=:id ORDER BY id ASC LIMIT 200');
        $stmt->execute([':id' => $id]);
        return $stmt->fetchAll();
    }

    private function isAiPendingRow(array $row): bool
    {
        return ($row['status'] ?? '') === 'done' && (int)($row['use_ai'] ?? 0) === 1 && in_array((string)($row['current_step'] ?? ''), ['IA aguardando worker','IA em processamento pelo worker'], true);
    }
}
