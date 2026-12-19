<?php
return [
    // Activar únicamente después de auditar ventas históricas sin NIT identificable.
    // Si estaban todas bajo el NIT original, habilita la secuencia del nuevo NIT.
    'legacy_facturas_nit_original' => env('BROKEN_LEGACY_FACTURAS_NIT_ORIGINAL', false),
];
