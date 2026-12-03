#!/usr/bin/env bash
# Último paso: carga en el servidor lo que da Meta y los números del equipo, y revisa que todo ande.
#
#   bash bin/activar.sh            pregunta los datos y los carga (lo que se deja vacío no se toca)
#   bash bin/activar.sh --datos    solo muestra qué cargar en Meta (dirección del webhook y token de verificación)
#   bash bin/activar.sh --estado   solo revisa el estado, con internet
#
# Los datos viajan por SSH sin pasar por el historial ni quedar en pantalla.
set -euo pipefail

HOST="${ASISTENTE_HOST:-TU_SERVIDOR}"
PUERTO="${ASISTENTE_PUERTO:-22}"
USUARIO="${ASISTENTE_USUARIO:-TU_USUARIO}"
CLAVE="${ASISTENTE_CLAVE:-$HOME/.ssh/asistente_deploy}"
DESTINO="${ASISTENTE_DESTINO:-asistente}"
URL_WEBHOOK="${ASISTENTE_URL:-https://tu-sitio.example.com/webhook.php}"

servidor() { ssh -i "$CLAVE" -p "$PUERTO" -o BatchMode=yes "$USUARIO@$HOST" "$@"; }
php_servidor() { servidor "cd $DESTINO && php $*"; }
json_texto() { printf '%s' "$1" | sed -e 's/\/\\/g' -e 's/"/\\"/g'; }

mostrar_datos() {
  local verificacion
  verificacion=$(php_servidor "-r 'echo (require \"config/config.php\")[\"whatsapp\"][\"verify_token\"];'")
  echo
  echo "Cargar en Meta (app > WhatsApp > Configuración > Webhook > Editar):"
  echo "  URL de devolución de llamada:  $URL_WEBHOOK"
  echo "  Token de verificación:         $verificacion"
  echo "  Después de verificar: activar el campo  messages  (Administrar > messages > Suscribirse)."
  echo
}

if [ "${1:-}" = "--datos" ]; then mostrar_datos; exit 0; fi
if [ "${1:-}" = "--estado" ]; then php_servidor "bin/estado.php --red"; exit 0; fi

mostrar_datos
echo "Pegá cada dato y Enter. Si no lo tenés todavía, dejalo vacío (Enter)."
echo
declare -a pares=()
agregar() { [ -n "$2" ] && pares+=("\"$1\":\"$(json_texto "$2")\""); return 0; }

read -rsp "Token de acceso permanente (no se ve al pegar): " token; echo
read -rp  "Phone number ID (solo dígitos): " idnum
read -rsp "App Secret (no se ve al pegar): " secreto; echo
read -rp  "Números del equipo que reciben avisos, separados por coma (ej. 3420000001, 3424000000): " equipo
read -rp  "Nombre de la plantilla de aviso aprobada en Meta (opcional): " plantilla
read -rp  "Dirección real de la web, con https:// (opcional, ej. https://tu-inmobiliaria.example.com): " sitio

agregar whatsapp.token "$token"
agregar whatsapp.id_numero "$idnum"
agregar whatsapp.app_secret "$secreto"
agregar equipo.plantilla_aviso "$plantilla"
agregar sitio.url_base "$sitio"
if [ -n "$equipo" ]; then
  lista=$(printf '%s' "$equipo" | tr ',;' '\n\n' | sed -e 's/^ *//' -e 's/ *$//' -e '/^$/d' -e 's/"/\\"/g' -e 's/.*/"&"/' | paste -sd, -)
  pares+=("\"equipo.avisar\":[$lista]")
fi

if [ "${#pares[@]}" -eq 0 ]; then echo "No cargaste nada."; else
  cuerpo="{$(IFS=,; echo "${pares[*]}")}"
  printf '%s' "$cuerpo" | php_servidor "bin/configurar.php"
fi
echo
php_servidor "bin/estado.php --red" || true
