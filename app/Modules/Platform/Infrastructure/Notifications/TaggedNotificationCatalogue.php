<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Notifications;

use App\Modules\Platform\Domain\Contracts\NotificationCatalogue;
use App\Modules\Platform\Domain\Contracts\NotificationSource;
use App\Modules\Platform\Domain\Notifications\NotificationDefinition;
use Illuminate\Contracts\Container\Container;

final readonly class TaggedNotificationCatalogue implements NotificationCatalogue
{
    public const TAG = 'ventpay.notifications';

    public function __construct(private Container $container) {}

    public function all(): array
    {
        $all = [];

        /** @var iterable<NotificationSource> $sources */
        $sources = $this->container->tagged(self::TAG);

        foreach ($sources as $source) {
            foreach ($source->notifications() as $definition) {
                $all[$definition->event] = $definition;
            }
        }

        ksort($all);

        return array_values($all);
    }

    public function find(string $event): ?NotificationDefinition
    {
        foreach ($this->all() as $definition) {
            if ($definition->event === $event) {
                return $definition;
            }
        }

        return null;
    }
}
