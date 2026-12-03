# Asistente de WhatsApp para inmobiliarias

Atiende consultas por WhatsApp con IA: responde sobre las propiedades publicadas, entiende audios,
agenda visitas, deriva a una persona cuando hace falta y avisa al equipo.

Hecho en **PHP 8** (SQLite propio), con **Groq** (texto y Whisper para audios) y la **Cloud API de WhatsApp** de Meta.

## Qué necesitás

- Hosting con PHP 8.2 o más, extensiones `curl`, `gd`, `mbstring`, `openssl`, `pdo_sqlite` y `pdo_mysql`, HTTPS y tareas cron.
- Una cuenta de desarrollador de Meta con una app de WhatsApp Business.
- Una clave de [Groq](https://console.groq.com).
- Una web con las propiedades en MySQL.

## Instalación

1. Copiá `config/config.example.php` como `config/config.php` y completá los datos. No lo subas a Git.
2. Editá `config/ajustes.php` con el nombre y las reglas de tu negocio.
3. **Adaptá `src/FuenteBaseWeb.php` a la base de tu web.** Hoy lee las tablas `propiedad`, `tipo_propiedad`,
   `zona`, `foto`, `configuracion`, `servicio`, `faq` y `punto_interes`. El acceso es de solo lectura.
4. Subí `bin`, `config`, `src` y `public` al hosting. `bin/desplegar.sh` lo hace por SSH
   (definí antes `ASISTENTE_HOST`, `ASISTENTE_PUERTO` y `ASISTENTE_USUARIO`).
   La carpeta `storage/` tiene que poder escribirse y no debe ser accesible desde la web.
5. Publicá `public/webhook.php` en una dirección HTTPS.
6. En Meta: configurá el webhook con esa dirección y el mismo `verify_token`, y suscribite al campo `messages`.
7. Cargá los cron:
   - `php bin/sincronizar.php` (lee la web, 2 o 3 veces por día)
   - `php bin/tarea.php` (cada hora)
   - `php bin/espera.php` (cada 5 minutos)
8. Revisá que esté todo con `php bin/estado.php --red`.

Para probar sin WhatsApp (IA real, mensajes simulados): `php bin/chatear.php`.

## Cosas para revisar antes de usarlo

- Los textos de `src/Prompt.php` hablan de una inmobiliaria de Santa Fe y derivan a un asesor llamado "Alex"
  (se puede cambiar con `equipo.asesor` en la configuración y en el prompt).
- El plan gratuito de Groq tiene un límite bajo de tokens por minuto.
- Fuera de las 24 h desde el último mensaje del cliente, Meta solo permite plantillas aprobadas (`bin/crear-plantilla.php`).
