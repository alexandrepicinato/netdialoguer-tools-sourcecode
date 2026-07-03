<?php
declare(strict_types=1);
require __DIR__.'/../../src/bootstrap.php';
try {
    json_response([
        'ok'=>true,
        'app'=>app_config('app.name'),
        'modes'=>[
            ['id'=>'host_full','label'=>'Análise completa de host'],
            ['id'=>'general_full','label'=>'Diagnóstico completo da rede'],
            ['id'=>'unit_test','label'=>'Teste unitário individual'],
            ['id'=>'port_scan','label'=>'Port scan autorizado'],
            ['id'=>'range_scan','label'=>'Range IP scan autorizado'],
        ],
        'unit_tests'=>[
            ['id'=>'dns','label'=>'DNS completo'],
            ['id'=>'route','label'=>'Rota local até destino'],
            ['id'=>'ping','label'=>'Ping / ICMP'],
            ['id'=>'traceroute','label'=>'TraceRoute'],
            ['id'=>'tcp_port','label'=>'TCP porta única'],
            ['id'=>'tcp_scan','label'=>'TCP scan'],
            ['id'=>'udp_probe','label'=>'UDP probe'],
            ['id'=>'http_https','label'=>'HTTP/HTTPS'],
            ['id'=>'hosting','label'=>'Hosting fingerprint'],
            ['id'=>'mtr','label'=>'MTR'],
            ['id'=>'mtu_probe','label'=>'MTU probe'],
            ['id'=>'system_snapshot','label'=>'Snapshot do sistema'],
            ['id'=>'local_network','label'=>'Interfaces e rotas locais'],
            ['id'=>'general_dns','label'=>'DNS geral'],
            ['id'=>'general_latency','label'=>'Latência geral'],
        ],
        'profiles'=>app_config('profiles'),
        'allowed_cidrs'=>app_config('security.allowed_cidrs'),
        'limits'=>[
            'max_cidr_hosts'=>app_config('security.max_cidr_hosts'),
            'max_ports_per_job'=>app_config('security.max_ports_per_job'),
            'max_udp_ports_per_job'=>app_config('security.max_udp_ports_per_job')
        ],
        'ollama_model'=>app_config('ollama.model'),
        'ai_optional'=>true,
        'manual_ai_after_done'=>true,
    ]);
} catch(Throwable $e){ api_exception_response($e); }
