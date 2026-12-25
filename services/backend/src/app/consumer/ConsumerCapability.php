<?php
declare(strict_types=1);

namespace app\consumer;

/** Purchase-path flags stay on unless the process environment is explicitly 0. */
final class ConsumerCapability
{
    public static function enabledUnlessOff(string $name): bool
    {
        return getenv($name) !== '0';
    }
}
