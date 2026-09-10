<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Eloquent;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A tenant is the boundary itself, so this table is not tenant-scoped.
 *
 * @property string $id
 * @property string $slug
 * @property string $name
 * @property string $timezone
 * @property string $default_currency
 */
final class Tenant extends Model
{
    use HasUuids;

    protected $table = 'tenants';

    protected $fillable = ['slug', 'name', 'timezone', 'default_currency'];

    protected $attributes = [
        'timezone' => 'Europe/Budapest',
        'default_currency' => 'HUF',
    ];
}
