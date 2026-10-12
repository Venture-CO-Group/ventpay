<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Issuing;

/**
 * The company that issues an invoice (számlakibocsátó).
 *
 * Company facts from config/issuers/<key>.php, never secrets. A value still
 * reading `<KITÖLTENDŐ>` (or empty) is unfilled: `missing()` names it, so a
 * preview can say what is not there instead of printing a placeholder as if
 * it were a tax number.
 */
final readonly class Issuer
{
    public const PLACEHOLDER = '<KITÖLTENDŐ>';

    /**
     * @param  array{postal_code: ?string, city: ?string, street: ?string, country: ?string}  $address
     */
    public function __construct(
        public string $key,
        public string $name,
        public array $address,
        public ?string $taxNumber,
        public ?string $euVatNumber,
        public ?string $companyRegistrationNumber,
        public ?string $bankAccount,
    ) {}

    /**
     * @return list<string> dotted field names that are not filled in
     */
    public function missing(): array
    {
        $missing = [];

        foreach ($this->address as $part => $value) {
            if (! self::filled($value)) {
                $missing[] = 'address.'.$part;
            }
        }

        foreach ([
            'tax_number' => $this->taxNumber,
            'eu_vat_number' => $this->euVatNumber,
            'company_registration_number' => $this->companyRegistrationNumber,
            'bank_account' => $this->bankAccount,
        ] as $field => $value) {
            if (! self::filled($value)) {
                $missing[] = $field;
            }
        }

        return $missing;
    }

    public static function filled(?string $value): bool
    {
        return $value !== null && trim($value) !== '' && trim($value) !== self::PLACEHOLDER;
    }

    /**
     * The facts as stored with a preview: unfilled fields as null.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $clean = static fn (?string $v): ?string => self::filled($v) ? $v : null;

        return [
            'key' => $this->key,
            'name' => $this->name,
            'address' => array_map($clean, $this->address),
            'tax_number' => $clean($this->taxNumber),
            'eu_vat_number' => $clean($this->euVatNumber),
            'company_registration_number' => $clean($this->companyRegistrationNumber),
            'bank_account' => $clean($this->bankAccount),
            'missing' => $this->missing(),
        ];
    }
}
