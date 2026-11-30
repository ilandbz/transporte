<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Reglas de Negocio - Conductores
    |--------------------------------------------------------------------------
    |
    | Límites operativos diarios para usuarios con rol 'conductor'.
    |
    */
    'conductor' => [
        'max_tickets_diarios' => (int) env('CONDUCTOR_MAX_TICKETS_DIA', 10),
        'max_monto_diario'    => (float) env('CONDUCTOR_MAX_MONTO_DIA', 600.00),
    ],

    /*
    |--------------------------------------------------------------------------
    | Reglas SUNAT y Emisión
    |--------------------------------------------------------------------------
    */
    'sunat' => [
        // Monto a partir del cual SUNAT exige consignar DNI obligatoriamente en boletas
        'monto_minimo_dni_obligatorio' => 700.00,

        // Días máximos permitidos por SUNAT hacia atrás para fecha de emisión
        'dias_maximos_retroactivos'   => (int) env('SUNAT_DIAS_MAX_RETROACTIVOS', 3),
    ],

];
