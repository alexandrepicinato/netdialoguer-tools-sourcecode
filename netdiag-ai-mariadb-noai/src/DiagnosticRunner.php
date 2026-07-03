<?php
declare(strict_types=1);

namespace NetDiag;

use InvalidArgumentException;

final class DiagnosticRunner
{
    private SecurityPolicy $policy;

    public function __construct(private array $config)
    {
        $this->policy = new SecurityPolicy($config['security']);
    }

    public function run(array $job, callable $progress): array
    {
        $mode = (string) $job['mode'];
        $ports = $this->dec($job['ports_json'] ?? null, []);
        $udpPorts = $this->dec($job['udp_ports_json'] ?? null, []);
        $options = $this->dec($job['options_json'] ?? null, []);
        $resolver = $this->policy->normalizeResolver((string) ($job['resolver'] ?? ''));

        return match ($mode) {
            'host_full' => $this->host((string) $job['target'], $resolver, $ports, $udpPorts, $progress),
            'port_scan' => $this->portScan((string) $job['target'], $ports, $udpPorts, $progress),
            'range_scan' => $this->range((string) $job['cidr'], $ports, $options, $progress),
            'general_full' => $this->general($resolver, $progress),
            'unit_test' => $this->unitTest((string) ($job['target'] ?? ''), $resolver, $ports, $udpPorts, $options, $progress),
            default => throw new InvalidArgumentException('Modo inválido: ' . $mode),
        };
    }

    private function unitTest(string $targetInput, ?string $resolver, array $ports, array $udpPorts, array $options, callable $progress): array
    {
        $start = microtime(true);
        $unitType = (string) ($options['unit_type'] ?? 'ping');
        $needsTarget = !in_array($unitType, ['system_snapshot', 'local_network', 'general_dns', 'general_latency'], true);
        $target = null;

        if ($needsTarget) {
            $target = $this->policy->normalizeHost($targetInput);
            $this->policy->assertTargetAllowed($target);
        }
        $this->policy->assertResolverAllowed($resolver);

        $progress(10, 'Preparando teste unitário: ' . $unitType);
        $result = null;

        switch ($unitType) {
            case 'dns':
                $progress(35, 'Executando DNS unitário');
                $result = $this->dns((string) $target, $resolver);
                break;

            case 'route':
                $progress(30, 'Resolvendo destino para rota');
                $dns = $this->dns((string) $target, $resolver);
                $progress(60, 'Consultando rota local até o destino');
                $result = ['dns' => $dns, 'route' => $this->route((string) ($dns['primary_ip'] ?? $target))];
                break;

            case 'ping':
                $progress(50, 'Executando ping unitário');
                $result = $this->ping((string) $target);
                break;

            case 'traceroute':
                $progress(50, 'Executando traceroute unitário');
                $result = $this->trace((string) $target);
                break;

            case 'tcp_port':
                $port = (int) ($ports[0] ?? ($options['port'] ?? 443));
                if ($port < 1 || $port > 65535) {
                    throw new InvalidArgumentException('Porta TCP inválida.');
                }
                $progress(50, 'Testando porta TCP ' . $port);
                $result = $this->tcp((string) $target, $port);
                break;

            case 'tcp_scan':
                $ports = $this->policy->parsePorts($ports, $this->config['profiles']['isp'] ?? [22, 80, 443]);
                $progress(50, 'Executando TCP scan unitário');
                $result = $this->tcpScan((string) $target, $ports);
                break;

            case 'udp_probe':
                $udpPorts = $this->policy->parseUdpPorts($udpPorts, [53, 123, 161]);
                $progress(50, 'Executando UDP probe unitário');
                $result = $this->udpProbe((string) $target, $udpPorts);
                break;

            case 'http_https':
                $progress(50, 'Executando HTTP/HTTPS unitário');
                $result = $this->httpChecks($targetInput, (string) $target);
                break;

            case 'hosting':
                $progress(30, 'Coletando DNS para hosting');
                $dns = $this->dns((string) $target, $resolver);
                $progress(60, 'Coletando HTTP/HTTPS para hosting');
                $http = $this->httpChecks($targetInput, (string) $target);
                $result = ['dns' => $dns, 'http_https' => $http, 'hosting' => $this->hosting($dns, $http)];
                break;

            case 'mtr':
                $progress(50, 'Executando MTR unitário');
                $result = $this->mtr((string) $target);
                break;

            case 'mtu_probe':
                $progress(50, 'Executando MTU probe unitário');
                $result = $this->mtu((string) $target);
                break;

            case 'system_snapshot':
                $progress(50, 'Coletando snapshot do sistema');
                $result = $this->systemSnapshot();
                break;

            case 'local_network':
                $progress(50, 'Coletando interfaces e rotas locais');
                $result = $this->localNetwork();
                break;

            case 'general_dns':
                $progress(50, 'Executando DNS geral unitário');
                $result = [];
                foreach ($this->config['general']['dns_domains'] ?? [] as $domain) {
                    $result[] = $this->dns((string) $domain, $resolver);
                }
                break;

            case 'general_latency':
                $progress(50, 'Executando latência geral unitária');
                $result = [];
                foreach ($this->config['general']['ping_targets'] ?? [] as $item) {
                    $host = (string) ($item['host'] ?? '');
                    if ($host !== '') {
                        $result[] = ['label' => $item['label'] ?? $host, 'host' => $host, 'ping' => $this->ping($host)];
                    }
                }
                break;

            default:
                throw new InvalidArgumentException('Teste unitário inválido: ' . $unitType);
        }

        $response = [
            'ok' => true,
            'mode' => 'unit_test',
            'unit_type' => $unitType,
            'scope' => 'Teste unitário individual executado pelo worker PHP.',
            'target_input' => $targetInput !== '' ? $targetInput : null,
            'target' => $target,
            'resolver' => $resolver ?: 'system',
            'started_at' => date('c', (int) $start),
            'unit_result' => $result,
        ];
        $response['summary_flags'] = $this->summarizeUnit($unitType, $result);
        $response['finished_at'] = date('c');
        $response['duration_ms'] = round((microtime(true) - $start) * 1000, 2);
        $progress(100, 'Teste unitário finalizado');
        return $response;
    }

    private function host(string $targetInput, ?string $resolver, array $ports, array $udp, callable $progress): array
    {
        $start = microtime(true);
        $target = $this->policy->normalizeHost($targetInput);
        $this->policy->assertTargetAllowed($target);
        $this->policy->assertResolverAllowed($resolver);
        $ports = $this->policy->parsePorts($ports, $this->config['profiles']['isp'] ?? [22,80,443]);
        $udp = $this->policy->parseUdpPorts($udp, [53,123,161]);

        $progress(5, 'DNS');
        $dns = $this->dns($target, $resolver);
        $progress(20, 'Rota local');
        $route = $this->route((string) ($dns['primary_ip'] ?? $target));
        $progress(32, 'Ping');
        $ping = $this->ping($target);
        $progress(45, 'Traceroute');
        $trace = $this->trace($target);
        $progress(58, 'TCP scan');
        $tcp = $this->tcpScan($target, $ports);
        $progress(70, 'UDP probe');
        $udpRes = $this->udpProbe($target, $udp);
        $progress(80, 'HTTP/HTTPS e hosting');
        $http = $this->httpChecks($targetInput, $target);
        $hosting = $this->hosting($dns, $http);
        $progress(90, 'MTR/MTU');
        $mtr = $this->mtr($target);
        $mtu = $this->mtu($target);

        $r = [
            'ok' => true,
            'mode' => 'host_full',
            'scope' => 'Análise completa de host sem depender de IA.',
            'target_input' => $targetInput,
            'target' => $target,
            'resolver' => $resolver ?: 'system',
            'started_at' => date('c', (int) $start),
            'dns' => $dns,
            'route' => $route,
            'ping' => $ping,
            'traceroute' => $trace,
            'tcp_scan' => $tcp,
            'udp_probe' => $udpRes,
            'http_https' => $http,
            'hosting' => $hosting,
            'mtr' => $mtr,
            'mtu_probe' => $mtu,
        ];
        $r['summary_flags'] = $this->sum($r);
        $r['finished_at'] = date('c');
        $r['duration_ms'] = round((microtime(true) - $start) * 1000, 2);
        $progress(100, 'Coleta finalizada');
        return $r;
    }

    private function portScan(string $targetInput, array $ports, array $udp, callable $progress): array
    {
        $start = microtime(true);
        $target = $this->policy->normalizeHost($targetInput);
        $this->policy->assertTargetAllowed($target);
        $ports = $this->policy->parsePorts($ports, $this->config['profiles']['isp'] ?? [22,80,443]);
        $udp = $this->policy->parseUdpPorts($udp, []);
        $progress(20, 'Ping pré-scan');
        $ping = $this->ping($target);
        $progress(40, 'TCP scan');
        $tcp = $this->tcpScan($target, $ports);
        $progress(80, 'UDP probe');
        $udpRes = $this->udpProbe($target, $udp);
        $r = ['ok' => true, 'mode' => 'port_scan', 'scope' => 'Port scan autorizado com latência por porta.', 'target' => $target, 'ports' => $ports, 'udp_ports' => $udp, 'started_at' => date('c', (int) $start), 'ping' => $ping, 'tcp_scan' => $tcp, 'udp_probe' => $udpRes];
        $r['summary_flags'] = $this->sum($r);
        $r['finished_at'] = date('c');
        $r['duration_ms'] = round((microtime(true) - $start) * 1000, 2);
        $progress(100, 'Port scan finalizado');
        return $r;
    }

    private function range(string $cidr, array $ports, array $opts, callable $progress): array
    {
        $start = microtime(true);
        $hosts = $this->policy->expandIpv4Cidr($cidr);
        $ports = $this->policy->parsePorts($ports, $this->config['security']['range_top_ports'] ?? [22,80,443]);
        $out = [];
        $n = max(1, count($hosts));
        $i = 0;
        foreach ($hosts as $h) {
            $i++;
            $progress((int) min(95, round($i / $n * 90)), 'Varrendo ' . $h);
            $ping = $this->ping($h);
            $up = ($ping['ok'] ?? false) || (($ping['parsed']['received'] ?? 0) > 0);
            $tcp = $up ? $this->tcpScan($h, $ports) : ['skipped' => true, 'reason' => 'Sem resposta ICMP'];
            $open = [];
            foreach ($tcp['checks'] ?? [] as $c) {
                if (($c['status'] ?? '') === 'open') {
                    $open[] = $c['port'];
                }
            }
            $out[] = ['host' => $h, 'is_up' => $up, 'ping' => $ping, 'tcp_scan' => $tcp, 'open_ports' => $open];
        }
        $hostsUp = count(array_filter($out, fn($x) => $x['is_up']));
        $r = ['ok' => true, 'mode' => 'range_scan', 'cidr' => $cidr, 'host_count' => count($hosts), 'ports' => $ports, 'started_at' => date('c', (int) $start), 'summary' => ['hosts_up' => $hostsUp], 'results' => $out];
        $r['summary_flags'] = ['severity' => $hostsUp > 0 ? 'OK' : 'Atenção', 'flags' => $hostsUp > 0 ? [] : ['no_hosts_responded']];
        $r['finished_at'] = date('c');
        $r['duration_ms'] = round((microtime(true) - $start) * 1000, 2);
        $progress(100, 'Range scan finalizado');
        return $r;
    }

    private function general(?string $resolver, callable $progress): array
    {
        $start = microtime(true);
        $this->policy->assertResolverAllowed($resolver);
        $progress(10, 'Snapshot local');
        $sys = $this->systemSnapshot();
        $local = $this->localNetwork();
        $progress(30, 'DNS geral');
        $dns = [];
        foreach ($this->config['general']['dns_domains'] ?? [] as $d) {
            $dns[] = $this->dns((string) $d, $resolver);
        }
        $progress(50, 'Latência geral');
        $lat = [];
        foreach ($this->config['general']['ping_targets'] ?? [] as $t) {
            $host = (string) ($t['host'] ?? '');
            if ($host !== '') {
                $lat[] = ['label' => $t['label'] ?? $host, 'host' => $host, 'ping' => $this->ping($host)];
            }
        }
        $progress(70, 'TCP/HTTP geral');
        $tcp = [];
        foreach ($this->config['general']['tcp_services'] ?? [] as $s) {
            $tcp[] = ['label' => $s['label'] ?? '', 'result' => $this->tcp((string) $s['host'], (int) $s['port'])];
        }
        $http = [];
        foreach ($this->config['general']['http_urls'] ?? [] as $u) {
            $http[] = $this->curl((string) $u);
        }
        $r = ['ok' => true, 'mode' => 'general_full', 'resolver' => $resolver ?: 'system', 'started_at' => date('c', (int) $start), 'system' => $sys, 'local_network' => $local, 'dns_checks' => $dns, 'latency_checks' => $lat, 'tcp_services' => $tcp, 'http_services' => $http];
        $r['summary_flags'] = ['severity' => 'OK', 'flags' => [], 'limits' => ['viewpoint' => 'Servidor PHP']];
        $r['finished_at'] = date('c');
        $r['duration_ms'] = round((microtime(true) - $start) * 1000, 2);
        $progress(100, 'Diagnóstico geral finalizado');
        return $r;
    }

    private function dns(string $target, ?string $resolver): array
    {
        $st = microtime(true);
        if (filter_var($target, FILTER_VALIDATE_IP)) {
            return ['ok' => true, 'target' => $target, 'is_ip' => true, 'primary_ip' => $target, 'resolved_ips' => [$target], 'reverse_dns' => @gethostbyaddr($target), 'duration_ms' => round((microtime(true) - $st) * 1000, 2)];
        }
        $records = [];
        $ips = [];
        $cmds = [];
        if (CommandRunner::binaryExists('dig')) {
            foreach (['A','AAAA','CNAME','MX','NS','TXT'] as $type) {
                $cmd = ['dig', '+time=2', '+tries=1', '+short'];
                if ($resolver) {
                    $cmd[] = '@' . $resolver;
                }
                $cmd[] = $target;
                $cmd[] = $type;
                $run = CommandRunner::run($cmd, 8);
                $cmds[$type] = $run;
                $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $run['stdout'] ?? '') ?: [])));
                $records[$type] = $lines;
                foreach ($lines as $l) {
                    if (filter_var(trim($l, '"'), FILTER_VALIDATE_IP)) {
                        $ips[] = trim($l, '"');
                    }
                }
            }
        } else {
            $recs = @dns_get_record($target, DNS_A + DNS_AAAA + DNS_CNAME + DNS_MX + DNS_NS + DNS_TXT);
            if (is_array($recs)) {
                foreach ($recs as $r) {
                    $type = $r['type'] ?? 'UNK';
                    $records[$type][] = $r;
                    if (!empty($r['ip'])) {
                        $ips[] = $r['ip'];
                    }
                    if (!empty($r['ipv6'])) {
                        $ips[] = $r['ipv6'];
                    }
                }
            }
        }
        $ips = array_values(array_unique($ips));
        return ['ok' => !empty($ips) || !empty(array_filter($records)), 'target' => $target, 'resolver' => $resolver ?: 'system', 'primary_ip' => $ips[0] ?? null, 'resolved_ips' => $ips, 'records' => $records, 'commands' => $cmds, 'duration_ms' => round((microtime(true) - $st) * 1000, 2)];
    }

    private function route(string $target): array
    {
        return PHP_OS_FAMILY === 'Windows' ? CommandRunner::run(['route','print'], 20) : (CommandRunner::binaryExists('ip') ? CommandRunner::run(['ip','route','get',$target], 12) : ['ok' => false, 'error' => 'iproute2 ausente']);
    }

    private function ping(string $t): array
    {
        $c = (int) $this->config['security']['ping_count'];
        $w = (int) $this->config['security']['ping_timeout_seconds'];
        $cmd = PHP_OS_FAMILY === 'Windows' ? ['ping','-n',(string) $c,'-w',(string) ($w * 1000),$t] : ['ping','-c',(string) $c,'-W',(string) $w,$t];
        $r = CommandRunner::run($cmd, max(10, $c * ($w + 2)));
        $r['parsed'] = $this->parsePing($r['stdout'] ?? '');
        return $r;
    }

    private function trace(string $t): array
    {
        $m = (string) $this->config['security']['traceroute_max_hops'];
        if (PHP_OS_FAMILY === 'Windows') {
            $r = CommandRunner::run(['tracert','-d','-h',$m,'-w','2000',$t], 60);
        } elseif (CommandRunner::binaryExists('traceroute')) {
            $r = CommandRunner::run(['traceroute','-n','-w','2','-q','1','-m',$m,$t], 60);
        } elseif (CommandRunner::binaryExists('tracepath')) {
            $r = CommandRunner::run(['tracepath','-n','-m',$m,$t], 60);
        } else {
            $r = ['ok' => false, 'stdout' => '', 'stderr' => 'traceroute/tracepath ausente'];
        }
        $r['parsed'] = $this->parseTrace($r['stdout'] ?? '');
        return $r;
    }

    private function tcpScan(string $t, array $ports): array
    {
        $checks = [];
        foreach ($ports as $p) {
            $checks[] = $this->tcp($t, (int) $p);
        }
        $open = array_values(array_filter($checks, fn($c) => $c['status'] === 'open'));
        return ['protocol' => 'tcp', 'count' => count($checks), 'open_count' => count($open), 'open_ports' => array_map(fn($c) => (int) $c['port'], $open), 'checks' => $checks];
    }

    private function tcp(string $t, int $p): array
    {
        $st = microtime(true);
        $e = 0;
        $es = '';
        $fp = @fsockopen($t, $p, $e, $es, ((int) $this->config['security']['tcp_timeout_ms']) / 1000);
        $ms = round((microtime(true) - $st) * 1000, 2);
        if (is_resource($fp)) {
            fclose($fp);
            return ['host' => $t, 'port' => $p, 'status' => 'open', 'ok' => true, 'latency_ms' => $ms, 'error' => null];
        }
        return ['host' => $t, 'port' => $p, 'status' => 'closed_or_filtered', 'ok' => false, 'latency_ms' => $ms, 'error' => $es ?: ('errno=' . $e)];
    }

    private function udpProbe(string $t, array $ports): array
    {
        $checks = [];
        foreach ($ports as $p) {
            $p = (int) $p;
            if ($p === 53 && CommandRunner::binaryExists('dig')) {
                $run = CommandRunner::run(['dig','+time=2','+tries=1','@' . $t,'google.com','A'], 8);
                $checks[] = ['host' => $t, 'port' => 53, 'application' => 'dns', 'status' => ($run['ok'] ?? false) ? 'responded' : 'no_dns_response', 'ok' => (bool) ($run['ok'] ?? false), 'command' => $run];
                continue;
            }
            $checks[] = $this->udp($t, $p);
        }
        return ['protocol' => 'udp', 'note' => 'UDP é inconclusivo sem resposta da aplicação.', 'count' => count($checks), 'checks' => $checks];
    }

    private function udp(string $t, int $p): array
    {
        $st = microtime(true);
        $e = 0;
        $es = '';
        $fp = @fsockopen('udp://' . $t, $p, $e, $es, ((int) $this->config['security']['udp_timeout_ms']) / 1000);
        if (!is_resource($fp)) {
            return ['host' => $t, 'port' => $p, 'status' => 'error_or_unreachable', 'ok' => false, 'latency_ms' => round((microtime(true) - $st) * 1000, 2), 'error' => $es ?: ('errno=' . $e)];
        }
        stream_set_timeout($fp, 0, ((int) $this->config['security']['udp_timeout_ms']) * 1000);
        fwrite($fp, "\x00");
        $resp = fread($fp, 64);
        $meta = stream_get_meta_data($fp);
        fclose($fp);
        return ['host' => $t, 'port' => $p, 'status' => $resp ? 'responded' : 'open_or_filtered', 'ok' => $resp ? true : null, 'latency_ms' => round((microtime(true) - $st) * 1000, 2), 'timed_out' => (bool) ($meta['timed_out'] ?? false), 'response_hex' => $resp ? bin2hex($resp) : null];
    }

    private function httpChecks(string $input, string $target): array
    {
        $urls = preg_match('#^https?://#i', $input) ? [$input] : ['http://' . $target . '/', 'https://' . $target . '/'];
        return ['checks' => array_map(fn($u) => $this->curl($u), $urls)];
    }

    private function curl(string $u): array
    {
        $st = microtime(true);
        if (!function_exists('curl_init')) {
            return ['url' => $u, 'ok' => false, 'error' => 'php-curl ausente'];
        }
        $ch = curl_init($u);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 12, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0, CURLOPT_USERAGENT => 'NetDiag/1.0']);
        $body = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $ip = curl_getinfo($ch, CURLINFO_PRIMARY_IP);
        $dns = curl_getinfo($ch, CURLINFO_NAMELOOKUP_TIME);
        $conn = curl_getinfo($ch, CURLINFO_CONNECT_TIME);
        $ttfb = curl_getinfo($ch, CURLINFO_STARTTRANSFER_TIME);
        $tot = curl_getinfo($ch, CURLINFO_TOTAL_TIME);
        curl_close($ch);
        return ['url' => $u, 'ok' => $body !== false && $status >= 200 && $status < 500, 'status_code' => $status, 'primary_ip' => $ip ?: null, 'curl_error' => $err ?: null, 'headers_raw' => is_string($body) ? substr($body, 0, $hs) : '', 'body_preview' => is_string($body) ? substr($body, $hs, 500) : null, 'timings_ms' => ['dns' => round($dns * 1000, 2), 'tcp_connect' => round($conn * 1000, 2), 'ttfb' => round($ttfb * 1000, 2), 'total' => round($tot * 1000, 2), 'measured_total' => round((microtime(true) - $st) * 1000, 2)]];
    }

    private function hosting(array $dns, array $http): array
    {
        $servers = [];
        foreach ($http['checks'] ?? [] as $c) {
            $raw = $c['headers_raw'] ?? '';
            if (preg_match('/^Server:\s*(.+)$/mi', $raw, $m)) {
                $servers[] = trim($m[1]);
            }
            if (preg_match('/^X-Powered-By:\s*(.+)$/mi', $raw, $m)) {
                $servers[] = 'X-Powered-By: ' . trim($m[1]);
            }
        }
        return ['primary_ip' => $dns['primary_ip'] ?? null, 'reverse_dns' => isset($dns['primary_ip']) ? @gethostbyaddr($dns['primary_ip']) : null, 'server_headers' => array_values(array_unique($servers))];
    }

    private function mtr(string $t): array
    {
        return CommandRunner::binaryExists('mtr') ? CommandRunner::run(['mtr','-r','-n','-c','5','-w',$t], 45) : ['ok' => false, 'skipped' => true, 'reason' => 'mtr ausente'];
    }

    private function mtu(string $t): array
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return ['ok' => false, 'skipped' => true];
        }
        $checks = [];
        foreach ([1200, 1472] as $s) {
            $checks[] = ['payload_size' => $s, 'result' => CommandRunner::run(['ping','-c','1','-W','2','-M','do','-s',(string) $s,$t], 8)];
        }
        return ['checks' => $checks];
    }

    private function systemSnapshot(): array
    {
        return ['hostname' => gethostname(), 'php' => PHP_VERSION, 'time' => date('c'), 'load' => function_exists('sys_getloadavg') ? sys_getloadavg() : null];
    }

    private function localNetwork(): array
    {
        return PHP_OS_FAMILY === 'Windows' ? ['ipconfig' => CommandRunner::run(['ipconfig','/all'], 20)] : ['interfaces' => CommandRunner::run(['ip','-brief','addr'], 15), 'routes_v4' => CommandRunner::run(['ip','-4','route','show'], 15), 'routes_v6' => CommandRunner::run(['ip','-6','route','show'], 15), 'resolv_conf' => is_readable('/etc/resolv.conf') ? file_get_contents('/etc/resolv.conf') : null];
    }

    private function parsePing(string $o): array
    {
        $p = ['packet_loss_percent' => null, 'min_ms' => null, 'avg_ms' => null, 'max_ms' => null, 'jitter_mdev_ms' => null, 'received' => null, 'transmitted' => null];
        if (preg_match('/(\d+)\s+packets transmitted,\s+(\d+)\s+(?:packets )?received.*?(\d+(?:\.\d+)?)%\s+packet loss/s', $o, $m)) {
            $p['transmitted'] = (int) $m[1];
            $p['received'] = (int) $m[2];
            $p['packet_loss_percent'] = (float) $m[3];
        }
        if (preg_match('/rtt min\/avg\/max\/(?:mdev|stddev) = ([\d.]+)\/([\d.]+)\/([\d.]+)\/([\d.]+) ms/', $o, $m)) {
            $p['min_ms'] = (float) $m[1];
            $p['avg_ms'] = (float) $m[2];
            $p['max_ms'] = (float) $m[3];
            $p['jitter_mdev_ms'] = (float) $m[4];
        }
        return $p;
    }

    private function parseTrace(string $o): array
    {
        $h = [];
        foreach (preg_split('/\R/', $o) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && preg_match('/^\s*(\d+)\s+(.+)$/', $line, $m)) {
                $h[] = ['hop' => (int) $m[1], 'raw' => trim($m[2]), 'timeout' => str_contains($m[2], '*')];
            }
        }
        return ['hop_count' => count($h), 'hops' => $h, 'has_timeouts' => array_reduce($h, fn($c, $x) => $c || $x['timeout'], false)];
    }

    private function summarizeUnit(string $unitType, mixed $result): array
    {
        $severity = 'OK';
        $flags = [];
        if (is_array($result)) {
            if (($result['ok'] ?? true) === false) {
                $severity = 'Atenção';
                $flags[] = $unitType . '_failed_or_filtered';
            }
            if (isset($result['parsed']['packet_loss_percent']) && $result['parsed']['packet_loss_percent'] > 0) {
                $severity = $result['parsed']['packet_loss_percent'] >= 20 ? 'Crítico' : 'Atenção';
                $flags[] = 'packet_loss';
            }
            if (isset($result['open_count']) && $result['open_count'] === 0 && $unitType === 'tcp_scan') {
                $severity = 'Atenção';
                $flags[] = 'no_tcp_ports_open';
            }
        }
        return ['severity' => $severity, 'flags' => array_values(array_unique($flags)), 'limits' => ['viewpoint' => 'Servidor PHP', 'type' => 'unit_test']];
    }

    private function sum(array $r): array
    {
        $flags = [];
        $sev = 'OK';
        $loss = $r['ping']['parsed']['packet_loss_percent'] ?? null;
        $avg = $r['ping']['parsed']['avg_ms'] ?? null;
        if (($r['ping']['ok'] ?? false) === false) {
            $flags[] = 'ping_failed_or_filtered';
            $sev = 'Atenção';
        }
        if ($loss !== null && $loss > 0) {
            $flags[] = 'packet_loss';
            $sev = $loss >= 20 ? 'Crítico' : 'Atenção';
        }
        if ($avg !== null && $avg > 100) {
            $flags[] = 'high_latency';
            if ($sev !== 'Crítico') {
                $sev = 'Atenção';
            }
        }
        if (isset($r['tcp_scan']) && ($r['tcp_scan']['open_count'] ?? 0) === 0) {
            $flags[] = 'no_tcp_ports_open_in_profile';
            if ($sev !== 'Crítico') {
                $sev = 'Atenção';
            }
        }
        return ['severity' => $sev, 'flags' => array_values(array_unique($flags)), 'limits' => ['viewpoint' => 'Servidor PHP']];
    }

    private function dec(mixed $json, array $def): array
    {
        if (is_array($json)) return $json;
        if (!is_string($json) || trim($json) === '') return $def;
        $d = json_decode($json, true);
        return is_array($d) ? $d : $def;
    }
}
