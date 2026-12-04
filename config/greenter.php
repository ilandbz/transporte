<?php

return [
    'ruc'              => env('GREENTER_RUC', '20603371292'),
    'razon_social'     => env('GREENTER_RAZON_SOCIAL', 'ASOCIACION DE TRANSPORTISTAS SHINHUA DE PUÑOS'),
    'nombre_comercial' => env('GREENTER_NOMBRE_COMERCIAL', 'SHINHUA TRANSPORTES'),
    'cert_path'        => env('GREENTER_CERT_PATH', 'storage/app/private/sunat/cert.pem'),
    'cert_pass'        => env('GREENTER_CERT_PASS', ''),
    'sol_user'         => env('GREENTER_SOL_USER', ''),
    'sol_pass'         => env('GREENTER_SOL_PASS', ''),
    'produccion'       => filter_var(env('GREENTER_PRODUCCION', false), FILTER_VALIDATE_BOOLEAN),
    'serie_boleta'     => env('GREENTER_SERIE_BOLETA', 'B001'),
    'serie_factura'    => env('GREENTER_SERIE_FACTURA', 'F001'),
    'serie_nc_boleta'  => env('GREENTER_SERIE_NC_BOLETA', 'BC01'),
    'serie_nc_factura' => env('GREENTER_SERIE_NC_FACTURA', 'FC01'),
    'serie_gre'        => env('GREENTER_SERIE_GRE', 'T001'),

    // Piso mínimo de correlativo ya emitido en SUNAT por serie (respaldo ante reinicios de BD)
    'ultimo_correlativo_boleta'     => (int) env('GREENTER_ULTIMO_CORRELATIVO_BOLETA', 0),
    'ultimo_correlativo_factura'    => (int) env('GREENTER_ULTIMO_CORRELATIVO_FACTURA', 0),
    'ultimo_correlativo_nc_boleta'  => (int) env('GREENTER_ULTIMO_CORRELATIVO_NC_BOLETA', 0),
    'ultimo_correlativo_nc_factura' => (int) env('GREENTER_ULTIMO_CORRELATIVO_NC_FACTURA', 0),
    'ultimo_correlativo_gre'        => (int) env('GREENTER_ULTIMO_CORRELATIVO_GRE', 0),

    // Afectación IGV para pasajes (Catálogo N°07 SUNAT):
    // '20' = Exonerado - Operación Onerosa (transporte público terrestre de pasajeros, Apéndice II Ley del IGV)
    // '10' = Gravado - Operación Onerosa (18% IGV)
    'afectacion_igv'   => env('GREENTER_AFECTACION_IGV', '20'),

    // Datos fiscales del emisor (Ficha RUC / CIR)
    'ubigeo'           => env('GREENTER_UBIGEO', '100509'),
    'departamento'     => env('GREENTER_DEPARTAMENTO', 'HUANUCO'),
    'provincia'        => env('GREENTER_PROVINCIA', 'HUAMALIES'),
    'distrito'         => env('GREENTER_DISTRITO', 'PUÑOS'),
    'direccion'        => env('GREENTER_DIRECCION', 'JR. HUANUCO MZ. A3 LOTE 6 (Ref. A una cuadra de la Casa Comunal)'),
    'cod_local'        => env('GREENTER_COD_LOCAL', '0000'),

    // URLs SUNAT
    'url_fe_beta'  => 'https://e-beta.sunat.gob.pe/ol-ti-itcpfegem-beta/billService',
    'url_re_beta'  => 'https://e-beta.sunat.gob.pe/ol-ti-itemision-otroscpe-gem-beta/billService',
    'url_gre_beta' => 'https://e-beta.sunat.gob.pe/ol-ti-itemision-guia-gem-beta/billService',
    'url_fe_prod'  => 'https://e-factura.sunat.gob.pe/ol-ti-itcpfegem/billService',
    'url_re_prod'  => 'https://e-factura.sunat.gob.pe/ol-ti-itemision-otroscpe-gem/billService',
    'url_gre_prod' => 'https://e-guiaremision.sunat.gob.pe/ol-ti-itemision-guia-gem/billService',
];
