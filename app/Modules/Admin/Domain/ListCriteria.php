<?php

declare(strict_types=1);

namespace App\Modules\Admin\Domain;

use App\Modules\Platform\Domain\Listing\ListFilter;
use Carbon\CarbonImmutable;

/**
 * A list's validated question: which list, which filters, where the page
 * starts and how big it is (UI v2 U5).
 *
 * BUILT ONLY FROM VALIDATED INPUT — the form request, a saved view that was
 * re-validated, an export job that was handed a validated map. `params()` is
 * the normalised map those three share: only this list's keys, no empty
 * values, always the same order, so two equal questions are two equal maps
 * (which is how the screen knows which saved view is the active one).
 */
final readonly class ListCriteria
{
    public function __construct(
        public ListKind $kind,
        public ?string $state = null,
        public ListFilter $filter = new ListFilter,
        public ?string $cursor = null,
        public int $limit = 25,
        public ?string $open = null,
    ) {}

    /**
     * @param  array<string, mixed>  $validated  keys of `ListKind::paramKeys()`, possibly absent or empty
     */
    public static function from(ListKind $kind, array $validated, ?string $cursor = null, int $limit = 25, ?string $open = null): self
    {
        $string = function (string $key) use ($validated): ?string {
            $value = $validated[$key] ?? null;

            return is_string($value) && trim($value) !== '' ? trim($value) : null;
        };

        $stateKey = $kind->stateKey();
        $date = fn (?string $day): ?CarbonImmutable => $day === null ? null : CarbonImmutable::createFromFormat('!Y-m-d', $day, 'UTC');
        $keys = $kind->filterKeys();

        return new self(
            kind: $kind,
            state: $stateKey === null ? null : $string($stateKey),
            filter: new ListFilter(
                search: in_array('q', $keys, true) ? $string('q') : null,
                from: in_array('from', $keys, true) ? $date($string('from')) : null,
                to: in_array('to', $keys, true) ? $date($string('to')) : null,
                currency: in_array('currency', $keys, true) ? $string('currency') : null,
                lowBalance: in_array('low', $keys, true) && filter_var($validated['low'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ),
            cursor: $cursor,
            limit: $limit,
            open: $open,
        );
    }

    /**
     * The filters as the query string carries them.
     *
     * @return array<string, string>
     */
    public function params(): array
    {
        $params = [];
        $stateKey = $this->kind->stateKey();

        if ($stateKey !== null && $this->state !== null) {
            $params[$stateKey] = $this->state;
        }

        if ($this->filter->search !== null) {
            $params['q'] = trim($this->filter->search);
        }

        if ($this->filter->currency !== null) {
            $params['currency'] = $this->filter->currency;
        }

        if ($this->filter->from !== null) {
            $params['from'] = $this->filter->from->format('Y-m-d');
        }

        if ($this->filter->to !== null) {
            $params['to'] = $this->filter->to->format('Y-m-d');
        }

        if ($this->filter->lowBalance) {
            $params['low'] = '1';
        }

        // Fixed order, whatever the order the keys arrived in.
        $ordered = [];

        foreach ($this->kind->paramKeys() as $key) {
            if (isset($params[$key])) {
                $ordered[$key] = $params[$key];
            }
        }

        return $ordered;
    }

    public function withCursor(?string $cursor, int $limit): self
    {
        return new self($this->kind, $this->state, $this->filter, $cursor, $limit, $this->open);
    }
}
