#!/usr/bin/env bash
# Sube el asistente al hosting y revisa que el servidor tenga todo lo necesario.
#
#   bash bin/desplegar.sh            sube el código (no pisa config/config.php ni storage/ del servidor)
#   bash bin/desplegar.sh --revisar  no sube nada: solo revisa el servidor
#
# Necesita la clave SSH ~/.ssh/asistente_deploy autorizada en hPanel (Avanzado > Acceso SSH > Agregar clave SSH).
set -euo pipefail

HOST="${ASISTENTE_HOST:-TU_SERVIDOR}"
PUERTO="${ASISTENTE_PUERTO:-22}"
USUARIO="${ASISTENTE_USUARIO:-TU_USUARIO}"
CLAVE="${ASISTENTE_CLAVE:-$HOME/.ssh/asistente_deploy}"
DESTINO="${ASISTENTE_DESTINO:-asistente}"   # carpeta dentro del home del servidor

ssh_servidor() {
  ssh -i "$CLAVE" -p "$PUERTO" -o BatchMode=yes -o StrictHostKeyChecking=accept-new "$USUARIO@$HOST" "$@"
}

cd "$(dirname "$0")/.."

if ! ssh_servidor 'echo conectado' >/dev/null 2>&1; then
  echo "No se pudo entrar por SSH. Falta autorizar la clave en hPanel (Acceso SSH > Agregar clave SSH):" >&2
  cat "$CLAVE.pub" >&2
  exit 1
fi

if [ "${1:-}" != "--revisar" ]; then
  tar czf - --exclude='config/config.php' --exclude='storage' --exclude='tests' --exclude='legado' --exclude='.git' \
    bin config src public | ssh_servidor "mkdir -p '$DESTINO' && tar xzf - -C '$DESTINO'"
  echo "Código subido a ~/$DESTINO"
  # Las dos direcciones públicas del asistente (webhook de Meta y API del panel de chats de la web) salen de la carpeta del sitio.
  DOCROOT="${ASISTENTE_DOCROOT:-domains/tu-sitio.example.com/public_html}"
  ssh_servidor "[ -d \"\$HOME/$DOCROOT\" ] && for f in webhook.php panel-api.php; do ln -sfn \"\$HOME/$DESTINO/public/\$f\" \"\$HOME/$DOCROOT/\$f\"; done; true"
fi

ssh_servidor "cd '$DESTINO' && echo '--- PHP' && php -v | head -1 && echo '--- extensiones' \
  && for e in curl gd mbstring pdo_sqlite pdo_mysql openssl; do php -m | grep -qix \$e && echo \"  ok  \$e\" || echo \"  FALTA \$e\"; done \
  && php -r 'echo \"  \", (function_exists(\"imagewebp\") ? \"ok  \" : \"FALTA \"), \"WebP en GD\n\";' \
  && echo '--- hora del servidor' && date && echo '--- config' && { [ -f config/config.php ] && echo '  config/config.php existe' || echo '  falta config/config.php'; }"
