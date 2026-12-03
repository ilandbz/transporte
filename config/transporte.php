<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Datos de la Empresa (Presentación de Comprobantes)
    |--------------------------------------------------------------------------
    */
    'empresa' => [
        'nombre'       => env('EMPRESA_NOMBRE', 'TRANSPORTES SHINHUA'),
        'razon_social' => env('GREENTER_RAZON_SOCIAL', 'ASOCIACION DE TRANSPORTISTAS SHINHUA DE PUÑOS'),
        'ruc'          => env('GREENTER_RUC', '20603371292'),
        'direccion'    => env('EMPRESA_DIRECCION', 'Jr. Huánuco S/N, Puños - Huamalíes'),
    ],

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

        // Plazo en días calendario para Comunicación de Baja (RA) / Resumen Diario (RC);
        // pasado este plazo se debe emitir Nota de Crédito Electrónica (tipo 07, motivo 01)
        'dias_maximos_baja'           => (int) env('SUNAT_DIAS_MAX_BAJA', 7),
    ],

];
