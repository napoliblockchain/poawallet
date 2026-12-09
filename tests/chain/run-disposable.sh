#!/bin/sh
# Esegue tests/chain/erc20-integration.php, tests/chain/sip045-browser-sign.mjs, tests/ui/layout.php, l'indicizzatore wallet-realtime e il suo push SSE (SIP-029)
# su MySQL e chain Besu usa-e-getta (rete interna, nessuna porta host).
# Immagine wallet costruita da questo checkout (target dev); mai la sandbox o la chain condivise.
# Richiede le immagini locali napay/chain-tools:dev e hyperledger/besu:26.9.0.
set -eu
root=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)
docker image inspect napay/chain-tools:dev hyperledger/besu:26.9.0 >/dev/null
umask 077
work=$(mktemp -d)
project="poawallet-chain-test-$(basename "$work" | tr '[:upper:].' '[:lower:]-')"
image="$project-wallet:test"
realtime_image="$project-realtime:test"
compose() { docker compose -p "$project" -f "$work/compose.yml" "$@"; }
cleanup() {
    code=$?
    trap - EXIT
    compose down -v --timeout 10 >/dev/null 2>&1 || true
    docker image rm "$image" "$realtime_image" >/dev/null 2>&1 || true
    rm -rf "$work"
    exit "$code"
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM
docker build -q --target dev -t "$image" "$root" >/dev/null
docker build -q -t "$realtime_image" "$root/realtime" >/dev/null
db_password=$(openssl rand -hex 24)
root_password=$(openssl rand -hex 24)
indexer_password=$(openssl rand -hex 24)
# chiave dei ticket /events (SIP-029 passo 2): file letto dal servizio Go (utente non root) e dal test PHP
mkdir "$work/push"
# SIP-032: token dell'indicizzatore, scritto dopo il deploy
: > "$work/realtime.env"
openssl rand -hex 32 > "$work/push/key"
chmod 644 "$work/push/key"
cat > "$work/wallet.env" <<ENV
DB_DSN=mysql:host=mysql;dbname=wallet_test
DB_USERNAME=wallet_test
DB_PASSWORD=$db_password
COOKIE_VALIDATION_KEY=$(openssl rand -hex 32)
ENCRYPT_SECRET_KEY=$(openssl rand -hex 32)
ENCRYPT_SECRET_IV=$(openssl rand -hex 16)
ENCRYPT_METHOD=AES-256-CBC
CRYPTO_ACCEPT_LEGACY=true
MAIL_USE_FILE_TRANSPORT=true
TRUSTED_PROXIES=
APP_ADMIN_NAME=chain-test
APP_WEBSITE=https://wallet.example.invalid
MAIL_ADMIN=admin@example.invalid
MAIL_SUPPORT=support@example.invalid
MAIL_FROM_NAME=chain-test
MAIL_USERNAME=fixture-only
MAIL_PASSWORD=fixture-only
MAIL_HOST=mail.example.invalid
MAIL_PORT=587
MAIL_ENCRYPTION=tls
NOTIFY_CHANNEL=poawallet:notify-test
VAPID_PUBLIC_KEY=fixture-only
VAPID_PRIVATE_KEY=fixture-only
VAPID_SUBJECT=mailto:admin@example.invalid
CHAIN_DATA_DIR=/chain
CHAIN_RPC_URL=http://besu:8545
CHAIN_ID=2118
CHAIN_NAME=Besu QBFT (test)
CHAIN_SYMBOL=ETH
CHAIN_ZERO_GAS=1
TTS_TOKEN_SYMBOL=TTS
TTS_TOKEN_DECIMALS=2
ENV
cat > "$work/compose.yml" <<YAML
services:
  mysql:
    image: mysql:8.0
    environment:
      MYSQL_ROOT_PASSWORD: "$root_password"
      MYSQL_DATABASE: wallet_test
      MYSQL_USER: wallet_test
      MYSQL_PASSWORD: "$db_password"
    healthcheck:
      test: ["CMD", "mysqladmin", "ping", "-h", "127.0.0.1", "--silent"]
      interval: 3s
      retries: 60
    networks: [internal]
  chain-init:
    image: napay/chain-tools:dev
    command: ["node", "init.mjs"]
    environment: { CHAIN_ID: "2118" }
    volumes: [chain:/data]
    networks: [internal]
  besu:
    image: hyperledger/besu:26.9.0
    user: "1000:1000"
    command: ["--data-path=/data/db", "--genesis-file=/data/genesis.json", "--node-private-key-file=/data/key", "--rpc-http-enabled",
      "--rpc-http-host=0.0.0.0", "--rpc-http-api=ETH,NET,WEB3", "--host-allowlist=*", "--min-gas-price=0",
      "--discovery-enabled=false", "--sync-mode=FULL", "--sync-min-peers=0"]
    volumes: [chain:/data]
    networks: [internal]
    healthcheck:
      test: ["CMD", "bash", "-c", "exec 3<>/dev/tcp/127.0.0.1/8545"]
      interval: 3s
      retries: 40
  chain-deploy:
    image: napay/chain-tools:dev
    command: ["node", "deploy.mjs"]
    environment: { CHAIN_RPC_URL: "http://besu:8545", CHAIN_ID: "2118" }
    volumes: [chain:/data]
    networks: [internal]
  wallet:
    image: $image
    env_file: [$work/wallet.env]
    volumes: ["chain:/chain:ro", "$root/tests:/var/www/tests:ro"]
    tmpfs: [/var/www/runtime]
    networks: [internal]
  realtime:
    image: $realtime_image
    env_file: [$work/realtime.env]
    environment:
      CHAIN_RPC_URL: http://besu:8545
      CHAIN_ID: "2118"
      DB_HOST: mysql
      DB_NAME: wallet_test
      DB_USER: wallet_indexer
      DB_PASSWORD: "$indexer_password"
      PUSH_KEY_FILE: /run/push-key
    volumes: ["$work/push/key:/run/push-key:ro"]
    read_only: true
    tmpfs: [/tmp]
    cap_drop: [ALL]
    security_opt: ["no-new-privileges:true"]
    networks: [internal]
volumes:
  chain:
networks:
  internal:
    internal: true
YAML
compose run --rm chain-init >/dev/null
compose up -d --wait --wait-timeout 180 mysql besu
compose run --rm chain-deploy >/dev/null
# SIP-032: indirizzo del token appena deployato, nell'ambiente del wallet
token=$(compose run --rm --no-deps -T --entrypoint cat chain-deploy /data/tts.json | sed -n 's/.*"address": *"\(0x[0-9a-fA-F]\{40\}\)".*/\1/p')
case "$token" in 0x*) echo "TTS_TOKEN_ADDRESS=$token" >> "$work/wallet.env"; echo "TTS_TOKEN_ADDRESS=$token" >> "$work/realtime.env" ;; *) echo 'FAIL: token address not readable'; exit 1 ;; esac
compose run --rm --no-deps wallet php yii migrate --interactive=0 >/dev/null
compose run --rm --no-deps wallet php tests/chain/erc20-integration.php
# SIP-045 passo C: firma con la libreria del browser accettata dalla chain
compose run --rm --no-deps -T -v "$root:/app:ro" chain-deploy node --input-type=module - < "$root/tests/chain/sip045-browser-sign.mjs"
compose run --rm --no-deps wallet php tests/ui/layout.php
# SIP-029: indicizzatore Go con utente DB a permessi minimi, due giri sugli stessi blocchi (nessun doppione)
compose run --rm --no-deps -T chain-deploy node --input-type=module - < "$root/tests/chain/realtime-transfers.mjs" > "$work/transfers.json"
compose run --rm --no-deps -T wallet php tests/chain/realtime-indexer.php setup < "$work/transfers.json"
compose exec -T -e MYSQL_PWD="$root_password" mysql mysql -uroot wallet_test <<SQL
CREATE USER 'wallet_indexer'@'%' IDENTIFIED BY '$indexer_password';
GRANT SELECT ON wallet_test.mp_wallets TO 'wallet_indexer'@'%';
GRANT SELECT, INSERT, UPDATE ON wallet_test.transactions TO 'wallet_indexer'@'%';
GRANT SELECT, INSERT ON wallet_test.mp_notifications TO 'wallet_indexer'@'%';
GRANT SELECT, INSERT ON wallet_test.mp_notifications_readers TO 'wallet_indexer'@'%';
GRANT SELECT, INSERT, UPDATE ON wallet_test.chain_index_cursors TO 'wallet_indexer'@'%';
SQL
compose run --rm --no-deps realtime --once
compose run --rm --no-deps realtime --once
compose run --rm --no-deps -T wallet php tests/chain/realtime-indexer.php verify < "$work/transfers.json"
# SIP-029 passo 2: flusso /events aperto per mittente, destinatario ed estraneo, poi un trasferimento reale
compose up -d --wait --wait-timeout 90 --no-deps realtime
receiver=$(sed -n 's/.*"receiver":"\(0x[0-9a-fA-F]\{40\}\)".*/\1/p' "$work/transfers.json")
compose run --rm --no-deps -T -v "$work/push:/push" wallet php tests/chain/realtime-push.php listen > "$work/push.log" 2>&1 &
listener=$!
for _ in $(seq 1 60); do [ -f "$work/push/ready" ] && break; sleep 1; done
compose run --rm --no-deps -T -e RECEIVER="$receiver" chain-deploy node --input-type=module - < "$root/tests/chain/realtime-push-transfer.mjs" > "$work/push/transfer.json"
push_status=0
wait "$listener" || push_status=$?
# solo righe di esito: mai l'output grezzo (niente segreti nei log dei test)
grep -oE '^(  ok  .*|PASS .*)|FAIL: .{0,200}|Fatal error: .{0,200}' "$work/push.log" || true
[ "$push_status" -eq 0 ]
if compose logs realtime 2>&1 | grep -qF "$(cat "$work/push/key")"; then echo "FAIL: push key in realtime logs"; exit 1; fi
echo "PASS realtime logs hold no push key"
