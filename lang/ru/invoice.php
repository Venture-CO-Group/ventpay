<?php

declare(strict_types=1);

// The public document page (/p/invoice, M7.7, ADR 0007). Same keys as `en`;
// every product locale carries the same keys and
// placeholders (TranslationsCoverEveryKeyTest).
return [
    'title' => ':issuer – счёт',
    'test_mode' => 'Тестовый режим: это не настоящий счёт, реальные деньги не задействованы.',
    'heading' => 'Счёт',
    'number' => 'Номер счёта',
    'issued_on' => 'Дата выставления',
    'due_on' => 'Срок оплаты',
    'status_label' => 'Статус',
    'not_issued' => 'Документ ещё выставляется. Номер счёта и PDF появятся здесь после выставления.',
    'items' => 'Позиции',
    'net' => 'Без НДС',
    'tax' => 'НДС',
    'gross' => 'С НДС',
    'net_total' => 'Итого без НДС',
    'tax_total' => 'Итого НДС',
    'gross_total' => 'Итого к оплате',
    'download' => 'Скачать счёт (PDF)',
    'pdf_not_ready' => 'PDF счёта ещё готовится. Загляните чуть позже по той же ссылке.',
    'buyer_note' => 'На этой странице показано только то, что нужно для опознания документа. Данные покупателя и продавца указаны в PDF.',
    'status' => [
        'open' => 'Ожидает оплаты',
        'paid' => 'Оплачен',
        'void' => 'Аннулирован',
        'uncollectible' => 'Безнадёжный',
        'credited' => 'Зачтён',
        'draft' => 'Готовится',
    ],
    'kind' => [
        'subscription' => 'Подписка',
        'proration_credit' => 'Пропорциональный зачёт',
        'proration_debit' => 'Пропорциональное списание',
        'usage' => 'Использование',
        'one_time' => 'Разовый платёж',
        'discount' => 'Скидка',
        'token_package' => 'Пакет токенов',
    ],
    'states' => [
        'not_found' => ['title' => 'Ссылка не найдена', 'body' => 'Проверьте ссылку или попросите у поставщика новую. Ссылки действуют 90 дней.'],
        'pdf_unavailable' => ['title' => 'PDF пока недоступен', 'body' => 'Счёт ещё не выставлен или не заархивирован. Ничего не сломано: повторите попытку чуть позже по той же ссылке.'],
    ],
];
