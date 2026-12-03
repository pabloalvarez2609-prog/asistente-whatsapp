<?php
declare(strict_types=1);

namespace Asistente;

/** Arma el asistente completo con lo que dice config/config.php. */
final class Aplicacion
{
    public static function webhook(?Transporte $http = null): Webhook
    {
        $http ??= new TransporteCurl();
        $almacen = new Almacen(carpetaAlmacen() . '/asistente.sqlite');
        $espera = (int) Config::get('espera_segundos', 3);

        $atender = static function (string $contacto, ?string $nombre, array $entrantes) use ($http, $almacen): void {
            $ajustes = ajustes();
            if (!($ajustes['activo'] ?? true)) {
                return; // interruptor general en config/ajustes.php
            }
            $copia = static fn (): Instantanea => Instantanea::desdeArchivo(carpetaAlmacen() . '/catalogo.json', $ajustes);
            $whatsapp = self::whatsapp($http, $almacen);
            $equipoNumeros = (array) Config::get('equipo.admins', Config::get('equipo.avisar', []));
            $sincronizar = static function () use ($ajustes): array {
                $fuente = new FuenteBaseWeb(FuenteBaseWeb::conectar((array) Config::get('web_db')), (int) ($ajustes['dias_cerradas'] ?? 30));
                return (new Sincronizador($fuente, carpetaAlmacen()))->ejecutar();
            };
            if ((new Comandos($whatsapp, $almacen, $equipoNumeros, $sincronizar, $copia))->atiende($contacto, $entrantes)) {
                return;
            }
            $control = new Equipo($whatsapp, (array) Config::get('equipo.admins', []), Config::get('equipo.plantilla_aviso'), $almacen);
            try {
                [$asistente, , $duenos] = self::asistente($http, $almacen);
                if ($duenos->atiende($contacto, $entrantes)) {
                    return; // un dueño contestó lo que se le había preguntado: se guardó el dato y se le avisó al cliente
                }
                $asistente->atender($contacto, $nombre, $entrantes);
                if ($asistente->quedoPendiente) {
                    // La IA no contestó: ya se le pidió al cliente que espere. Se reintenta enseguida (suele volver en un minuto);
                    // si sigue caída, lo retoma la tarea horaria (bin/tarea.php) o el siguiente mensaje del cliente.
                    $asistente->retomarConReintentos($contacto, array_map('intval', (array) Config::get('reintento_segundos', [30, 60])));
                }
                self::espera($http, $almacen)->revisar(); // aprovecha cada mensaje que entra para cuidar a los que esperan a una persona
            } catch (\Throwable $error) {
                $control->avisar("🔧 CONTROL: ERROR del asistente\nCliente: +$contacto\n" . get_class($error) . ': ' . mb_substr($error->getMessage(), 0, 200) . ' en ' . basename($error->getFile()) . ':' . $error->getLine());
                throw $error;
            }
        };

        // Meta acepta un aviso al equipo aunque hayan pasado más de 24 h y después avisa que no lo entregó: se reenvía con la plantilla.
        $fallo = static function (string $waId, int $codigo) use ($http, $almacen): void {
            if ($codigo !== WhatsApp::FUERA_DE_VENTANA) {
                return;
            }
            $aviso = $almacen->tomarAvisoFallido($waId);
            if ($aviso === null) {
                return;
            }
            $plantilla = Config::get('equipo.plantilla_aviso');
            if (!is_string($plantilla) || $plantilla === '') {
                Util::registrar('equipo', 'aviso fuera de las 24 h a ...' . substr($aviso['numero'], -4) . ' y sin plantilla aprobada: no se entregó');
                return;
            }
            $r = self::whatsapp($http, $almacen)->enviarPlantilla($aviso['numero'], $plantilla, [Equipo::paraPlantilla($aviso['texto'])]);
            if (!$r['ok']) {
                Util::registrar('equipo', 'la plantilla de aviso no salió a ...' . substr($aviso['numero'], -4) . ' codigo=' . ($r['codigo'] ?? '-'));
            }
        };

        // Un mensaje que llega horas después (la web estuvo caída, o Meta lo reintentó) no se contesta solo: una respuesta
        // fuera de tiempo parece un mensaje que nadie pidió. Se le avisa al de control para que decida si escribirle.
        $tarde = static function (array $mensaje) use ($http, $almacen): void {
            $control = new Equipo(self::whatsapp($http, $almacen), (array) Config::get('equipo.admins', []), Config::get('equipo.plantilla_aviso'), $almacen);
            $minutos = max(1, intdiv(time() - $mensaje['hora'], 60));
            $control->avisar("🔧 CONTROL: Llegó un mensaje fuera de tiempo y no se contestó (hace " . ($minutos >= 120 ? intdiv($minutos, 60) . ' h' : $minutos . ' min') . ")\nCliente: +" . $mensaje['de']
                . "\n" . ($mensaje['texto'] !== null && $mensaje['texto'] !== '' ? 'Escribió: "' . mb_substr($mensaje['texto'], 0, 200) . '"' : 'Mandó un ' . $mensaje['tipo']) . "\nEscribile vos si hace falta.");
        };

        return new Webhook($almacen, $atender, (string) Config::get('whatsapp.verify_token', ''), (string) Config::get('whatsapp.app_secret', ''), $espera, fallo: $fallo, tarde: $tarde, estado: static fn (string $id, string $estado) => $almacen->estadoMensaje($id, $estado));
    }

    /** Revisa los clientes que esperan que una persona les conteste (ver Espera). */
    public static function espera(Transporte $http, Almacen $almacen): Espera
    {
        $whatsapp = self::whatsapp($http, $almacen);
        return new Espera(
            $almacen,
            $whatsapp,
            new Equipo($whatsapp, (array) Config::get('equipo.avisar', []), Config::get('equipo.plantilla_aviso'), $almacen, new WebApi($http, (string) Config::get('web_api.url', ''), (string) Config::get('web_api.clave', ''))),
            new Equipo($whatsapp, (array) Config::get('equipo.admins', []), Config::get('equipo.plantilla_aviso'), $almacen),
        );
    }

    public static function whatsapp(Transporte $http, Almacen $almacen): WhatsApp
    {
        return new WhatsApp($http, $almacen, (string) Config::get('whatsapp.token'), (string) Config::get('whatsapp.id_numero'), (string) Config::get('whatsapp.version', 'v21.0'));
    }

    /**
     * El asistente con todo lo que necesita, y el aviso de control (quien sigue el funcionamiento, equipo.admins:
     * recibe las fallas y lo que no supo; los dueños, equipo.avisar, solo las consultas).
     * @return array{0: Asistente, 1: Equipo, 2: RespuestasDuenos} el asistente, el aviso de control y lo que atiende las respuestas de los dueños
     */
    public static function asistente(Transporte $http, Almacen $almacen): array
    {
        $ajustes = ajustes();
        $whatsapp = self::whatsapp($http, $almacen);
        $groq = new Groq($http, $almacen, (string) Config::get('groq.clave'), (array) Config::get('groq.modelos', ['openai/gpt-oss-120b', 'openai/gpt-oss-20b', 'llama-3.3-70b-versatile']));
        $fotos = new Fotos($http, $almacen, $whatsapp, (string) Config::get('sitio.url_base'), Config::get('fotos.carpeta'));
        $web = new WebApi($http, (string) Config::get('web_api.url', ''), (string) Config::get('web_api.clave', ''));
        $equipo = new Equipo($whatsapp, (array) Config::get('equipo.avisar', []), Config::get('equipo.plantilla_aviso'), $almacen, $web);
        $control = new Equipo($whatsapp, (array) Config::get('equipo.admins', []), Config::get('equipo.plantilla_aviso'), $almacen);
        $copia = Instantanea::desdeArchivo(carpetaAlmacen() . '/catalogo.json', $ajustes);
        $asistente = new Asistente($almacen, $groq, $whatsapp, $fotos, $equipo, $copia, (string) ($ajustes['nombre'] ?? 'la inmobiliaria'), $control);
        // Con el chat de dueños hablan los dueños y también los administradores (quienes están armando y probando el asistente).
        $conChat = array_values(array_unique(array_merge((array) Config::get('equipo.avisar', []), (array) Config::get('equipo.admins', []))));
        $releerLaWeb = static function () use ($ajustes): void {
            $fuente = new FuenteBaseWeb(FuenteBaseWeb::conectar((array) Config::get('web_db')), (int) ($ajustes['dias_cerradas'] ?? 30));
            (new Sincronizador($fuente, carpetaAlmacen()))->ejecutar();
        };
        $duenos = new RespuestasDuenos($almacen, $groq, $whatsapp, $asistente, $copia, $conChat, $control, new ResumenDueno($almacen, $copia), (string) ($ajustes['nombre'] ?? 'la inmobiliaria'), $web, $releerLaWeb);
        return [$asistente, $control, $duenos];
    }
}
