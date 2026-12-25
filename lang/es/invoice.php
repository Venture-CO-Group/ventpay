<?php

declare(strict_types=1);

// The public document page (/p/invoice, M7.7, ADR 0007). Same keys as `en`;
// every product locale carries the same keys and
// placeholders (TranslationsCoverEveryKeyTest).
return [
    'title' => ':issuer – factura',
    'test_mode' => 'Modo de prueba: esta no es una factura real y no se mueve dinero real.',
    'heading' => 'Factura',
    'number' => 'Número de factura',
    'issued_on' => 'Fecha de emisión',
    'due_on' => 'Fecha de vencimiento',
    'status_label' => 'Estado',
    'not_issued' => 'El documento se está emitiendo. El número de factura y el PDF aparecerán aquí cuando se emita.',
    'items' => 'Conceptos',
    'net' => 'Neto',
    'tax' => 'IVA',
    'gross' => 'Bruto',
    'net_total' => 'Total neto',
    'tax_total' => 'Total IVA',
    'gross_total' => 'Total (bruto)',
    'download' => 'Descargar la factura (PDF)',
    'pdf_not_ready' => 'El PDF de la factura se está preparando. Vuelva a comprobarlo un poco más tarde con el mismo enlace.',
    'buyer_note' => 'Esta página solo muestra lo necesario para identificar el documento. Los datos del comprador y del vendedor están en el PDF.',
    'status' => [
        'open' => 'Pendiente de pago',
        'paid' => 'Pagada',
        'void' => 'Anulada',
        'uncollectible' => 'Incobrable',
        'credited' => 'Abonada',
        'draft' => 'En preparación',
    ],
    'kind' => [
        'subscription' => 'Suscripción',
        'proration_credit' => 'Abono prorrateado',
        'proration_debit' => 'Cargo prorrateado',
        'usage' => 'Consumo',
        'one_time' => 'Cargo único',
        'discount' => 'Descuento',
        'token_package' => 'Paquete de tokens',
    ],
    'states' => [
        'not_found' => ['title' => 'Enlace no encontrado', 'body' => 'Compruebe el enlace o pida uno nuevo al proveedor. Los enlaces son válidos durante 90 días.'],
        'pdf_unavailable' => ['title' => 'El PDF aún no está disponible', 'body' => 'La factura todavía no se ha emitido o archivado. No hay ningún error: inténtelo de nuevo un poco más tarde con el mismo enlace.'],
    ],
];
