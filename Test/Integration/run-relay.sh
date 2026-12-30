#!/usr/bin/env bash
set -euo pipefail

if [[ $# -ne 1 || ! -f "$1/vendor/autoload.php" ]]; then
    echo "Usage: bash run-relay.sh MAGENTO_ROOT" >&2
    exit 2
fi

directory="$(cd "$(dirname "$0")" && pwd)"
temporary="$(mktemp -d "${TMPDIR:-/tmp}/smtp-test.XXXXXXXX")"
trap 'rm -rf "$temporary"' EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

openssl req -x509 -newkey rsa:2048 -nodes -days 1 -sha256 \
    -subj '/CN=SMTP fixture CA' -keyout "$temporary/ca.key" -out "$temporary/ca.crt" \
    -addext 'basicConstraints=critical,CA:TRUE' -addext 'keyUsage=critical,keyCertSign,cRLSign' >/dev/null 2>&1
openssl req -new -newkey rsa:2048 -nodes -sha256 -subj '/CN=localhost' \
    -keyout "$temporary/server.key" -out "$temporary/server.csr" >/dev/null 2>&1
cat > "$temporary/server.ext" <<'EOF'
basicConstraints=critical,CA:FALSE
keyUsage=critical,digitalSignature,keyEncipherment
extendedKeyUsage=serverAuth
subjectAltName=DNS:localhost,IP:127.0.0.1
EOF
openssl x509 -req -in "$temporary/server.csr" -CA "$temporary/ca.crt" \
    -CAkey "$temporary/ca.key" -CAcreateserial -days 1 -sha256 \
    -extfile "$temporary/server.ext" -out "$temporary/server.crt" >/dev/null 2>&1
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -sha256 -subj '/CN=localhost' \
    -addext 'subjectAltName=DNS:localhost,IP:127.0.0.1' \
    -keyout "$temporary/untrusted.key" -out "$temporary/untrusted.crt" >/dev/null 2>&1

php -d "openssl.cafile=$temporary/ca.crt" "$directory/run-relay.php" "$1" "$temporary"
