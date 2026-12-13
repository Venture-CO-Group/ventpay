<?php

declare(strict_types=1);

// The guest's payment-link page (/m/pay, Connect V4c). Every product locale
// carries the same keys (PaymentLinkTranslationsTest).
return [
    'title' => ':merchant — pago',
    'button' => 'Pagar :amount',
    'test_mode' => 'Modo de prueba: no se mueve dinero real.',
    'mandate_heading' => 'Guardar la tarjeta',
    'mandate_accept' => 'Acepto que :merchant cargue esta tarjeta más adelante, según lo descrito arriba.',
    'mandate_checkout' => 'Acepto que :merchant guarde esta tarjeta y la cargue más adelante por :purposes, como máximo :cap por cargo y :per_day, según las condiciones (versión :version) mostradas íntegramente en la página anterior.',
    'mandate_daily_limit' => 'como máximo :count cargo al día|como máximo :count cargos al día',
    'purposes' => [
        'deposit' => 'Depósito',
        'balance' => 'Saldo pendiente',
        'full' => 'Pago completo',
        'pass' => 'Bono',
    ],
    'states' => [
        'paid' => 'Este pago ya se ha realizado. Gracias.',
        'processing' => 'Se está procesando un pago de este enlace. No vuelva a pagar.',
        'expired' => 'Este enlace de pago ha caducado. Pida uno nuevo al comercio.',
        'revoked' => 'Este enlace de pago ya no es válido. Pida uno nuevo al comercio.',
    ],
    'messages' => [
        'exhausted' => ['title' => 'Enlace de pago agotado', 'body' => 'Este enlace ya abrió todas las páginas de pago permitidas. Pide uno nuevo al comercio.'],
        'done' => ['title' => 'Pago recibido', 'body' => 'Gracias. Puede cerrar esta página.'],
        'canceled' => ['title' => 'Pago no completado', 'body' => 'No se ha cobrado nada. Abra de nuevo el enlace recibido para pagar.'],
        'unavailable' => ['title' => 'El pago no puede iniciarse ahora', 'body' => 'No se ha cobrado nada. Inténtelo de nuevo en unos minutos.'],
        'challenge' => ['title' => 'Verificación con su banco', 'body' => 'Su banco quiere verificar este pago. Todavía no se ha cobrado nada. Continúe para completar la verificación.', 'button' => 'Continuar con la verificación del banco'],
        'not_found' => ['title' => 'Enlace de pago no encontrado', 'body' => 'Compruebe el enlace o pida uno nuevo al comercio.'],
    ],
    // Connect V6b (HUMAN-QUEUE #169 (b)): paying with a saved platform card.
    'cards_heading' => 'Pagar con una tarjeta guardada',
    'cards_intro' => 'Use una tarjeta guardada con nosotros. Solo se comparte con :merchant si acepta a continuación.',
    'card_label' => ':brand terminada en :last4, caduca :expiry',
    'card_label_no_expiry' => ':brand terminada en :last4',
    'card_button' => 'Pagar :amount con esta tarjeta',
    'card_accept' => 'Acepto que :merchant pueda cobrar esta tarjeta más adelante, tal como se describe en las condiciones de guardado de tarjeta anteriores.',
    'card_errors' => [
        'mandate_not_accepted' => 'Marque la casilla para aceptar las condiciones antes de pagar.',
        'card_not_available' => 'Esta tarjeta no se puede usar para este pago. Elija otra.',
        'card_declined' => 'La tarjeta fue rechazada. No se cobró nada. Pruebe con otra tarjeta.',
    ],
];
