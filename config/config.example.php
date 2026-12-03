<?php
// Copiar como config.php y completar. config.php no se sube al repositorio.
return [
    // Base de datos de la WEB, de la que el asistente solo LEE (sesión de solo lectura).
    // En el hosting: los datos salen de hPanel > Bases de datos.
    'web_db' => [
        'host'    => '127.0.0.1',
        'puerto'  => 3306,
        'nombre'  => 'sfp_web',
        'usuario' => 'sfp',
        'clave'   => 'CAMBIAR',
    ],
    // Dirección pública de la web (para mandar el link a cada ficha).
    'sitio' => [
        'url_base' => 'https://tu-inmobiliaria.example.com',
    ],
    // WhatsApp Business (Meta for Developers > tu app > WhatsApp > API Setup / Configuración).
    'whatsapp' => [
        'token'        => 'CAMBIAR', // token permanente del usuario del sistema
        'id_numero'    => 'CAMBIAR', // Phone number ID (no es el número de teléfono)
        'verify_token' => 'CAMBIAR', // lo inventás vos; el mismo que cargás en Meta al configurar el webhook
        'app_secret'   => 'CAMBIAR', // App Secret de la app: sirve para comprobar que los pedidos vienen de Meta
        'version'      => 'v21.0',
    ],
    // IA y transcripción de audios (console.groq.com). Si el primer modelo se agota, sigue con el siguiente.
    'groq' => [
        'clave'   => 'CAMBIAR',
        'modelos' => ['openai/gpt-oss-120b', 'openai/gpt-oss-20b', 'llama-3.3-70b-versatile'],
    ],
    // Quién recibe los avisos.
    'equipo' => [
        'avisar'          => [], // los dueños: visitas pedidas y clientes que piden hablar con una persona. Ej.: ['5493420000001']
        'admins'          => [], // quien controla el asistente: fallas, errores y lo que no supo contestar. También pueden escribirle "estado" y "actualizar"
        'plantilla_aviso' => null, // nombre de una plantilla aprobada, para avisar fuera de las 24 h (bin/crear-plantilla.php)
    ],
    // Panel de chats de la web (como WhatsApp): clave compartida con la web para que pueda leer los chats y escribir por el número.
    // Se carga con bin/configurar.php ("panel.clave"); la misma va en la web (config/config.php > asistente > clave).
    // 'panel' => ['clave' => 'CAMBIAR'],
    // Si la IA se cae, segundos de espera antes de cada reintento automático (después, cada hora por bin/tarea.php).
    // 'reintento_segundos' => [30, 60],
    // Si el asistente está en el mismo hosting que la web: carpeta uploads/propiedades de la web (lee las fotos del disco).
    // 'fotos' => ['carpeta' => '/home/usuario/public_html/uploads/propiedades'],

    // Segundos que espera por si el cliente manda varios mensajes seguidos antes de contestar.
    // 'espera_segundos' => 3,

    // Dónde queda la copia de la web y los datos del asistente. Por defecto, storage/ dentro del proyecto.
    // 'almacen' => '/home/usuario/asistente-storage',
];
