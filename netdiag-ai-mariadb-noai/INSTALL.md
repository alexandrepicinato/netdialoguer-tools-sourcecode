# Instalação rápida

## Pacotes

```bash
sudo apt update
sudo apt install -y nginx mariadb-server unzip curl php php-fpm php-cli php-curl php-mysql iputils-ping traceroute dnsutils iproute2 mtr-tiny
```

## Banco

```bash
sudo mariadb
```

```sql
CREATE DATABASE IF NOT EXISTS netdiag_ai CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'netdiag'@'localhost' IDENTIFIED BY 'troque_essa_senha';
GRANT ALL PRIVILEGES ON netdiag_ai.* TO 'netdiag'@'localhost';
FLUSH PRIVILEGES;
EXIT;
```

Importe:

```bash
mysql -u netdiag -p netdiag_ai < /var/www/netdiag-ai-mariadb-noai/database/schema.sql
```

## Ollama opcional

Para usar com IA:

```bash
curl -fsSL https://ollama.com/install.sh | sh
sudo systemctl enable --now ollama
ollama pull qwen2.5:1.5b
```

Para usar sem IA, o Ollama não precisa estar ativo; basta desmarcar **Chamar Ollama após os testes**.

## PHP-FPM variáveis

No pool do PHP-FPM, configure:

```ini
env[DB_HOST] = 127.0.0.1
env[DB_PORT] = 3306
env[DB_DATABASE] = netdiag_ai
env[DB_USERNAME] = netdiag
env[DB_PASSWORD] = troque_essa_senha
env[OLLAMA_BASE_URL] = http://127.0.0.1:11434
env[OLLAMA_MODEL] = qwen2.5:1.5b
env[NETDIAG_ALLOWED_CIDRS] = 10.0.0.0/8,172.16.0.0/12,192.168.0.0/16,100.64.0.0/10,127.0.0.0/8
```

## Worker

```bash
php /var/www/netdiag-ai-mariadb-noai/cli/worker.php --loop
```

## Exemplo sem IA via API

```bash
curl -s -X POST http://127.0.0.1/api/jobs.php \
  -H 'Content-Type: application/json' \
  -d '{"mode":"host_full","target":"192.168.0.1","profile":"isp","use_ai":false}'
```

Consultar:

```bash
curl 'http://127.0.0.1/api/jobs.php?id=JOB_ID'
```

## Testes unitários individuais

Criar um Ping unitário sem IA:

```bash
curl -s -X POST http://127.0.0.1/api/jobs.php \
  -H 'Content-Type: application/json' \
  -d '{"mode":"unit_test","unit_type":"ping","target":"192.168.0.1","use_ai":false}'
```

Criar um TraceRoute unitário sem IA:

```bash
curl -s -X POST http://127.0.0.1/api/jobs.php \
  -H 'Content-Type: application/json' \
  -d '{"mode":"unit_test","unit_type":"traceroute","target":"192.168.0.1","use_ai":false}'
```

Criar DNS unitário com resolver especificado:

```bash
curl -s -X POST http://127.0.0.1/api/jobs.php \
  -H 'Content-Type: application/json' \
  -d '{"mode":"unit_test","unit_type":"dns","target":"google.com","resolver":"1.1.1.1","use_ai":false}'
```

Criar TCP porta única:

```bash
curl -s -X POST http://127.0.0.1/api/jobs.php \
  -H 'Content-Type: application/json' \
  -d '{"mode":"unit_test","unit_type":"tcp_port","target":"192.168.0.1","ports":[8291],"use_ai":false}'
```

## Enviar job finalizado para IA

Depois que um job estiver com status `done`, envie o JSON salvo para o Ollama:

```bash
curl -s -X POST http://127.0.0.1/api/analyze-job.php \
  -H 'Content-Type: application/json' \
  -d '{"id":"COLE_O_JOB_ID_AQUI"}'
```

Isso permite executar todos os testes sem IA e chamar o Ollama somente quando precisar da interpretação.

## Anti-timeout do Ollama

Atualize as variáveis do PHP-FPM e do worker systemd:

```ini
env[OLLAMA_TIMEOUT] = 0
env[OLLAMA_CONNECT_TIMEOUT] = 15
env[OLLAMA_STREAM] = true
env[OLLAMA_NUM_CTX] = 4096
env[OLLAMA_NUM_PREDICT] = 900
env[OLLAMA_SEND_FULL_JSON] = false
env[OLLAMA_MAX_PROMPT_JSON_CHARS] = 30000
```

No systemd:

```ini
Environment=OLLAMA_TIMEOUT=0
Environment=OLLAMA_CONNECT_TIMEOUT=15
Environment=OLLAMA_STREAM=true
Environment=OLLAMA_NUM_CTX=4096
Environment=OLLAMA_NUM_PREDICT=900
Environment=OLLAMA_SEND_FULL_JSON=false
Environment=OLLAMA_MAX_PROMPT_JSON_CHARS=30000
```

Reinicie:

```bash
sudo systemctl daemon-reload
sudo systemctl restart netdiag-ai-worker
sudo systemctl restart php8.3-fpm
sudo systemctl reload nginx
```

Agora o botão **Enviar resultado para IA** só coloca o job na fila. O worker chama o Ollama em background, sem travar o navegador.
