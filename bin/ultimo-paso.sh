#!/usr/bin/env bash
# Último paso, el día que el asistente pasa a atender el número real:
#
#   bash bin/ultimo-paso.sh
#
# Antes: avisar a los dueños, exportar los chats importantes y borrar la cuenta de WhatsApp Business del celular
# (Ajustes > Cuenta > Eliminar cuenta). Esto hace el resto: carga los números de los dueños, pasa el número a la
# API de Meta (código por SMS) y revisa que todo ande.
set -euo pipefail

HOST="${ASISTENTE_HOST:-TU_SERVIDOR}"
PUERTO="${ASISTENTE_PUERTO:-22}"
USUARIO="${ASISTENTE_USUARIO:-TU_USUARIO}"
CLAVE="${ASISTENTE_CLAVE:-$HOME/.ssh/asistente_deploy}"
DESTINO="${ASISTENTE_DESTINO:-asistente}"

servidor() { ssh -i "$CLAVE" -p "$PUERTO" -o BatchMode=yes "$USUARIO@$HOST" "$@"; }
php_servidor() { servidor "cd $DESTINO && php $*"; }

echo "¿Ya borraste la cuenta de WhatsApp Business del celular? (s/n)"
read -r listo
[ "$listo" = "s" ] || { echo "Primero eso. Después volvé a correr este script."; exit 1; }

read -rp "Números de los dueños que reciben las consultas, separados por coma (Enter = no cambiar): " duenos
if [ -n "$duenos" ]; then
  lista=$(printf '%s' "$duenos" | tr ',;' '\n\n' | sed -e 's/^ *//' -e 's/ *$//' -e '/^$/d' -e 's/"/\\"/g' -e 's/.*/"&"/' | paste -sd, -)
  printf '{"equipo.avisar":[%s]}' "$lista" | php_servidor "bin/configurar.php"
fi

echo "Pidiendo el código por SMS al número de la inmobiliaria..."
php_servidor "bin/registrar-numero.php pedir"
read -rp "Código de 6 dígitos que llegó por SMS: " codigo
php_servidor "bin/registrar-numero.php verificar '$codigo'"
php_servidor "bin/registrar-numero.php registrar"
# La plantilla de aviso (para escribirle al equipo pasadas las 24 h) solo se puede crear cuando el número ya está en la API.
php_servidor "bin/crear-plantilla.php" || echo "(la plantilla no se pudo crear: reintentar con  ssh ... 'cd asistente && php bin/crear-plantilla.php')"
echo
php_servidor "bin/estado.php --red" || true
echo
echo "Probá: desde otro teléfono escribí «Hola, ¿qué alquileres tienen?» al número."
