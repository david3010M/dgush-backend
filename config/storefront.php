<?php

return [
    'show_out_of_stock' => (bool) env('STOREFRONT_SHOW_OUT_OF_STOCK', false),

    // 360Sys marca la mayoría de productos con status=false aunque estén activos y con stock
    // en TIENDA VIRTUAL; por defecto la tienda se guía por estar en la API y por el stock.
    'respect_360_product_status' => (bool) env('STOREFRONT_RESPECT_360_PRODUCT_STATUS', false),
];
