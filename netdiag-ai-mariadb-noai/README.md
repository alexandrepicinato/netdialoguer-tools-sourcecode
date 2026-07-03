# NetDiag AI NOC — com IA opcional

Projeto PHP + MariaDB/MySQL + worker para diagnóstico de rede. O sistema salva cada análise no banco e permite executar os testes **com ou sem chamar o Ollama**.

## Fluxo com IA

```text
Frontend → POST /api/jobs.php → MariaDB queued → worker executa testes → salva JSON → chama Ollama → salva resposta
```

## Fluxo sem IA

```text
Frontend → POST /api/jobs.php → MariaDB queued → worker executa testes → salva JSON → NÃO chama Ollama → finaliza job
```

A opção fica na interface como **Chamar Ollama após os testes**. Desmarque para gastar menos recurso e apenas coletar os dados técnicos.

## Testes suportados

- DNS com resolver especificado
- Ping, perda, latência e jitter
- Traceroute
- Port scan TCP com latência por porta
- UDP probe, incluindo DNS/53
- HTTP/HTTPS com tempos DNS, connect, TTFB e total
- Fingerprint básico de hosting
- Range IP scan autorizado
- MTR e MTU probe quando disponível

## Segurança

Port scan e range scan são bloqueados fora dos CIDRs autorizados em `NETDIAG_ALLOWED_CIDRS`.

## API sem IA

```json
{
  "mode": "host_full",
  "target": "192.168.0.1",
  "use_ai": false
}
```

Ou:

```json
{
  "mode": "port_scan",
  "target": "192.168.0.1",
  "ports": [22,80,443,8291,8728],
  "use_ai": false
}
```

## Worker

```bash
php cli/worker.php --loop
```

## Testes unitários individuais

Além das análises completas, a interface agora possui o modo **Teste unitário individual**.

Funções unitárias disponíveis:

```text
DNS completo
Rota local até destino
Ping / ICMP
TraceRoute
TCP porta única
TCP scan
UDP probe
HTTP/HTTPS
Hosting fingerprint
MTR
MTU probe
Snapshot do sistema
Interfaces e rotas locais
DNS geral
Latência geral
```

O modo unitário é útil para rodar apenas uma função sem executar todo o anel de diagnóstico.

Exemplo pela API:

```bash
curl -s -X POST http://127.0.0.1/api/jobs.php \
  -H 'Content-Type: application/json' \
  -d '{"mode":"unit_test","unit_type":"ping","target":"192.168.0.1","use_ai":false}'
```

TraceRoute unitário:

```bash
curl -s -X POST http://127.0.0.1/api/jobs.php \
  -H 'Content-Type: application/json' \
  -d '{"mode":"unit_test","unit_type":"traceroute","target":"192.168.0.1","use_ai":false}'
```

DNS unitário usando servidor específico:

```bash
curl -s -X POST http://127.0.0.1/api/jobs.php \
  -H 'Content-Type: application/json' \
  -d '{"mode":"unit_test","unit_type":"dns","target":"exemplo.com.br","resolver":"1.1.1.1","use_ai":false}'
```

TCP porta única:

```bash
curl -s -X POST http://127.0.0.1/api/jobs.php \
  -H 'Content-Type: application/json' \
  -d '{"mode":"unit_test","unit_type":"tcp_port","target":"192.168.0.1","ports":[8291],"use_ai":false}'
```

## Enviar resultado para IA depois de finalizar

Agora existe o botão **Enviar resultado para IA** no painel de resultado.

Fluxo recomendado:

```text
1. Rode o teste com IA automática desligada.
2. Aguarde o worker finalizar e salvar o JSON técnico.
3. Clique em Enviar resultado para IA.
4. A API /api/analyze-job.php envia o JSON salvo para o Ollama.
5. A resposta da IA é salva no mesmo job.
```

Também é possível enviar um job finalizado para a IA pela API:

```bash
curl -s -X POST http://127.0.0.1/api/analyze-job.php \
  -H 'Content-Type: application/json' \
  -d '{"id":"COLE_O_JOB_ID_AQUI"}'
```

As análises completas continuam funcionando nos modos:

```text
host_full
general_full
port_scan
range_scan
```

## Correção anti-timeout do Ollama

Esta versão evita timeout de três formas:

1. O botão **Enviar resultado para IA** não chama o Ollama dentro do request HTTP. Ele coloca o job em fila e o worker chama o Ollama em background.
2. O `OllamaClient` usa streaming por padrão e `OLLAMA_TIMEOUT=0`, ou seja, sem timeout total de cURL.
3. O JSON enviado para IA é compactado/truncado para reduzir tempo de prefill. O JSON bruto completo continua salvo no banco e pode ser exportado normalmente.

Variáveis recomendadas:

```env
OLLAMA_TIMEOUT=0
OLLAMA_CONNECT_TIMEOUT=15
OLLAMA_STREAM=true
OLLAMA_NUM_CTX=4096
OLLAMA_NUM_PREDICT=900
OLLAMA_SEND_FULL_JSON=false
OLLAMA_MAX_PROMPT_JSON_CHARS=30000
```

Se o servidor for fraco, use modelo menor:

```env
OLLAMA_MODEL=qwen2.5:1.5b
```

ou:

```env
OLLAMA_MODEL=llama3.2:1b
```

O worker agora também processa análises manuais pendentes da IA com `current_step = 'IA aguardando worker'`.
