<?php
declare(strict_types=1);

namespace EggO\Payments;

final class Problem extends \RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
