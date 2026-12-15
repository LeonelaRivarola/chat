#!/usr/bin/env bash
# Pruebas automaticas: levanta el Evolution simulado (8082), Gestion Real simulado (8084), OLT Cloud (8085), Cerebras (8086) y dos instancias de la app (8081 y 8083) y corre tests/e2e.php.
# Requiere una base de prueba (.env con DB_NAME=chat_test y WEBHOOK_TOKEN de 32 caracteres: ver tests/test.env.example).
# ADVERTENCIA: borra los datos de la base configurada en .env.
set -u
cd "$(dirname "$0")/.."
export FAKE_LOG="${FAKE_LOG:-/tmp/fake_evolution.jsonl}"
export GR_FAKE_LOG="${GR_FAKE_LOG:-/tmp/fake_gr.jsonl}"
export OLT_FAKE_LOG="${OLT_FAKE_LOG:-/tmp/fake_olt.jsonl}"
export AI_FAKE_LOG="${AI_FAKE_LOG:-/tmp/fake_ai.jsonl}"
rm -f "$FAKE_LOG" "$GR_FAKE_LOG" "$GR_FAKE_LOG.os.json" "$OLT_FAKE_LOG" "$AI_FAKE_LOG"
PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8082 tests/fake_evolution.php >/tmp/fake_evo.out 2>&1 &
P1=$!
PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8084 tests/fake_gestionreal.php >/tmp/fake_gr.out 2>&1 &
P4=$!
PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8085 tests/fake_oltcloud.php >/tmp/fake_olt.out 2>&1 &
P5=$!
PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8086 tests/fake_cerebras.php >/tmp/fake_ai.out 2>&1 &
P6=$!
PHP_CLI_SERVER_WORKERS=4 php -d upload_max_filesize=16M -d post_max_size=20M -S 127.0.0.1:8081 -t public tests/router.php >/tmp/app.out 2>&1 &
P2=$!
# segunda instancia de la aplicacion (simula el segundo servidor web sobre la misma base)
PHP_CLI_SERVER_WORKERS=4 php -d upload_max_filesize=16M -d post_max_size=20M -S 127.0.0.1:8083 -t public tests/router.php >/tmp/app2.out 2>&1 &
P3=$!
trap 'kill $P1 $P2 $P3 $P4 $P5 $P6 2>/dev/null' EXIT
sleep 1.5
php tests/e2e.php
