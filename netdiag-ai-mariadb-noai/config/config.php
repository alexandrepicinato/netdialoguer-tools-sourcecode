<?php
return [
    'app' => ['name' => getenv('APP_NAME') ?: 'NetDiag AI NOC', 'timezone' => getenv('APP_TIMEZONE') ?: 'America/Sao_Paulo', 'debug' => getenv('APP_DEBUG') === 'true'],
    'database' => ['host' => getenv('DB_HOST') ?: '127.0.0.1', 'port' => (int)(getenv('DB_PORT') ?: 3306), 'database' => getenv('DB_DATABASE') ?: 'netdiag_ai', 'username' => getenv('DB_USERNAME') ?: 'netdiag', 'password' => getenv('DB_PASSWORD') ?: 'troque_essa_senha', 'charset' => getenv('DB_CHARSET') ?: 'utf8mb4'],
    'ollama' => [
        'base_url' => rtrim(getenv('OLLAMA_BASE_URL') ?: 'http://127.0.0.1:11434', '/'),
        'model' => getenv('OLLAMA_MODEL') ?: 'qwen2.5:1.5b',
        // 0 = sem timeout total de cURL. Evita Operation timed out em modelos lentos.
        'timeout_seconds' => (int)(getenv('OLLAMA_TIMEOUT') === false ? 0 : getenv('OLLAMA_TIMEOUT')),
        'connect_timeout_seconds' => (int)(getenv('OLLAMA_CONNECT_TIMEOUT') ?: 15),
        'stream' => getenv('OLLAMA_STREAM') !== 'false',
        'temperature' => (float)(getenv('OLLAMA_TEMPERATURE') ?: 0.1),
        'num_ctx' => (int)(getenv('OLLAMA_NUM_CTX') ?: 4096),
        'num_predict' => (int)(getenv('OLLAMA_NUM_PREDICT') ?: 900),
        // false = envia um JSON compactado para IA. O JSON bruto continua salvo no banco.
        'send_full_json' => getenv('OLLAMA_SEND_FULL_JSON') === 'true',
        'max_prompt_json_chars' => (int)(getenv('OLLAMA_MAX_PROMPT_JSON_CHARS') ?: 30000),
    ],
    'security' => [
        'allowed_cidrs' => array_values(array_filter(array_map('trim', explode(',', getenv('NETDIAG_ALLOWED_CIDRS') ?: '10.0.0.0/8,172.16.0.0/12,192.168.0.0/16,100.64.0.0/10,127.0.0.0/8,::1/128,fc00::/7')))),
        'blocked_cidrs' => ['0.0.0.0/8','169.254.0.0/16','224.0.0.0/4','240.0.0.0/4','::/128','ff00::/8'],
        'max_cidr_hosts' => (int)(getenv('NETDIAG_MAX_CIDR_HOSTS') ?: 256),
        'max_ports_per_job' => (int)(getenv('NETDIAG_MAX_PORTS') ?: 256),
        'max_udp_ports_per_job' => (int)(getenv('NETDIAG_MAX_UDP_PORTS') ?: 32),
        'tcp_timeout_ms' => (int)(getenv('NETDIAG_TCP_TIMEOUT_MS') ?: 900),
        'udp_timeout_ms' => (int)(getenv('NETDIAG_UDP_TIMEOUT_MS') ?: 1000),
        'command_timeout_seconds' => (int)(getenv('NETDIAG_COMMAND_TIMEOUT') ?: 60),
        'ping_count' => (int)(getenv('NETDIAG_PING_COUNT') ?: 4),
        'ping_timeout_seconds' => (int)(getenv('NETDIAG_PING_TIMEOUT') ?: 2),
        'traceroute_max_hops' => (int)(getenv('NETDIAG_MAX_HOPS') ?: 20),
        'range_ping_first' => getenv('NETDIAG_RANGE_PING_FIRST') !== 'false',
        'range_top_ports' => [22,53,80,443,8080,8291,8728]
    ],
    'profiles' => [
        'basic' => [80,443], 'web' => [80,443,8080,8443], 'dns' => [53], 'mikrotik' => [22,80,443,8291,8728,8729],
        'isp' => [22,23,53,80,443,161,179,8080,8291,8728,8729],
        'full_common' => [20,21,22,23,25,53,80,110,123,143,161,179,389,443,445,465,587,993,995,3306,5432,6379,8080,8443,8291,8728,8729]
    ],
    'general' => [
        'dns_domains' => ['google.com','cloudflare.com','youtube.com'],
        'ping_targets' => [['label'=>'Cloudflare DNS','host'=>'1.1.1.1'],['label'=>'Google DNS','host'=>'8.8.8.8'],['label'=>'Quad9 DNS','host'=>'9.9.9.9']],
        'tcp_services' => [['label'=>'Cloudflare TCP/53','host'=>'1.1.1.1','port'=>53],['label'=>'Google HTTPS','host'=>'google.com','port'=>443]],
        'http_urls' => ['https://www.google.com/generate_204','https://cloudflare.com/cdn-cgi/trace']
    ]
];
