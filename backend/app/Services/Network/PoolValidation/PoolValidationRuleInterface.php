<?php

declare(strict_types=1);

namespace App\Services\Network\PoolValidation;

/**
 * Contract for a single IP pool configuration validation rule.
 */
interface PoolValidationRuleInterface
{
    public function validate(PoolValidationContext $context): void;
}
