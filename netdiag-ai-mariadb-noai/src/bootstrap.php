<?php
declare(strict_types=1);
$config = require __DIR__ . '/../config/config.php';
date_default_timezone_set($config['app']['timezone'] ?? 'America/Sao_Paulo');
spl_autoload_register(function (string $class): void {
    $prefix = 'NetDiag\\';
    if (strncmp($prefix, $class, strlen($prefix)) !== 0) return;
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) require $file;
});
function app_config(?string $key = null, mixed $default = null): mixed { global $config; if ($key === null) return $config; $v=$config; foreach(explode('.',$key) as $p){ if(!is_array($v)||!array_key_exists($p,$v)) return $default; $v=$v[$p]; } return $v; }
function json_input(): array { $raw=file_get_contents('php://input') ?: ''; if($raw==='') return $_POST ?: []; $d=json_decode($raw,true); if(!is_array($d)) throw new InvalidArgumentException('JSON inválido.'); return $d; }
function json_response(array $data, int $status=200): never { http_response_code($status); header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); echo json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT); exit; }
function api_exception_response(Throwable $e): never { json_response(['ok'=>false,'error'=>$e->getMessage(),'type'=>(new ReflectionClass($e))->getShortName(),'trace'=>app_config('app.debug',false)?$e->getTraceAsString():null], $e instanceof InvalidArgumentException ? 422 : 500); }
