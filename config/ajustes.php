<?php
// Lo que el asistente tiene que saber y que NO está en las fichas de la web.
// Estas reglas son de EJEMPLO: reemplazalas por las de tu negocio.
// El asistente SOLO usa las reglas con 'confirmada' => true. El cambio vale en el próximo mensaje.
return [
    'nombre'        => 'Inmobiliaria Ejemplo',
    'activo'        => true, // false = el asistente deja de contestar
    'dias_cerradas' => 30, // días que sigue contando que una propiedad se alquiló o vendió

    'reglas' => [
        [
            'id' => 'alquiler_requisitos',
            'titulo' => 'Requisitos para alquilar',
            'texto' => 'Para alquilar se piden comprobantes de ingresos y una garantía. El detalle lo confirma un asesor.',
            'confirmada' => true,
        ],
        [
            'id' => 'alquiler_plazo',
            'titulo' => 'Plazo del contrato de alquiler',
            'texto' => 'Los contratos de alquiler son a 24 meses.',
            'confirmada' => true,
        ],
        [
            'id' => 'alquiler_ajuste',
            'titulo' => 'Ajuste del alquiler',
            'texto' => 'El alquiler se actualiza periódicamente. La periodicidad y el índice los confirma un asesor.',
            'confirmada' => true,
        ],
        [
            'id' => 'alquiler_comision',
            'titulo' => 'Comisión inmobiliaria del alquiler',
            'texto' => 'El valor de la comisión lo informa un asesor.',
            'confirmada' => true,
        ],
        [
            'id' => 'venta_apto_credito',
            'titulo' => 'Venta: apto crédito',
            'texto' => 'Si en la ficha no consta que la propiedad es apta para crédito, decí que un asesor lo confirma.',
            'confirmada' => true,
        ],
        [
            'id' => 'derivacion',
            'titulo' => 'Cuándo pasar con una persona',
            'texto' => 'Si no sabés algo, NO lo inventes: decí que lo confirma un asesor y avisá al equipo.',
            'confirmada' => true,
        ],
    ],
];
