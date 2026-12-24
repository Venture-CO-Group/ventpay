<?php

declare(strict_types=1);

// The hosted cancellation page (/p/cancel, M7.5, ADR 0009). Same keys and
// placeholders as lang/en/cancel.php (CancellationFlowTest).
return [
    'title' => ':service – cancelar la suscripción',
    'test_mode' => 'Modo de prueba: no afecta a ninguna suscripción real ni a dinero real.',
    'heading' => 'Cancelar tu suscripción',
    'plan' => 'Plan: :plan',
    'access' => [
        'default' => 'Si cancelas, tu suscripción termina el :date. Hasta entonces puedes usarlo todo como antes.',
        'paused' => 'Tu suscripción está en pausa. Si cancelas, no se reanudará y terminará el :date.',
    ],
    'money' => [
        'none' => 'Después de cancelar no cobraremos más cargos. Los cargos de los periodos ya pagados no se reembolsan.',
        'period' => 'El cargo del periodo actual se facturará todavía al final del periodo; después no cobraremos más cargos.',
        'usage' => 'Tu consumo del periodo actual se facturará todavía al final del periodo; después no cobraremos más cargos. Los cargos ya pagados no se reembolsan.',
    ],
    'money_past_due' => 'La cancelación no elimina los cargos ya vencidos y aún no pagados.',
    'statutory' => 'La cancelación no afecta a tu derecho de desistimiento ni a otros derechos que te reconozca la ley.',
    'reason' => [
        'label' => '¿Por qué cancelas? (opcional)',
        'none' => 'Prefiero no decirlo',
        'text_label' => 'Comentario (opcional)',
        'text_hint' => 'Hasta 500 caracteres. Por favor, no incluyas datos personales. Conservamos el comentario dos años y después lo eliminamos.',
    ],
    'reasons' => [
        'too_expensive' => 'Demasiado caro',
        'not_using' => 'No lo uso lo suficiente',
        'missing_features' => 'Falta una función que necesito',
        'switching_service' => 'Me cambio a otro servicio',
        'technical_issues' => 'Problemas técnicos',
        'temporary_pause' => 'Solo necesito una pausa',
        'other' => 'Otro',
    ],
    'offer' => [
        'heading' => 'Una oferta si te quedas',
        'intro' => 'Si no cancelas, te ofrecemos este descuento: :discount. No tienes que aceptarlo: cancelar sigue siendo un solo botón.',
        'discount' => ':benefit :duration',
        'percent' => ':percent de descuento',
        'amount' => ':amount de descuento',
        'duration' => [
            'once' => 'en tu próxima factura',
            'repeating' => 'durante el próximo periodo de facturación|durante los próximos :count periodos de facturación',
            'forever' => 'mientras dure la suscripción',
        ],
        'accept' => 'Me quedo con el descuento',
        'unavailable' => 'Esta oferta ya no está disponible. Puedes cancelar igualmente.',
    ],
    'cancel_button' => 'Cancelar mi suscripción',
    'back' => 'Volver sin cancelar',
    'done' => [
        'cancelled' => [
            'title' => 'Tu suscripción está cancelada',
            'body' => 'Tu suscripción termina el :date. Hasta entonces puedes usarlo todo como antes.',
            'resume' => 'Si cambias de opinión, la cancelación puede retirarse antes de esa fecha. Para ello, contacta con el proveedor.',
        ],
        'offer_accepted' => [
            'title' => 'Gracias por quedarte',
            'body' => 'Tu descuento ha quedado registrado: :discount. Tu suscripción continúa sin cambios.',
        ],
        'close' => 'Puedes cerrar esta página.',
        'back' => 'Volver al servicio',
    ],
    'states' => [
        'used' => ['title' => 'Este enlace ya se ha usado', 'body' => 'Con este enlace ya se registró una cancelación o una oferta aceptada. Para cambiar algo, pide un enlace nuevo al proveedor.'],
        'expired' => ['title' => 'El enlace ha caducado', 'body' => 'Por seguridad, el enlace solo es válido durante poco tiempo. Pide un enlace nuevo al proveedor; con él, cancelar sigue siendo un solo paso.'],
        'not_found' => ['title' => 'Enlace no encontrado', 'body' => 'Comprueba el enlace o pide uno nuevo al proveedor.'],
    ],
];
