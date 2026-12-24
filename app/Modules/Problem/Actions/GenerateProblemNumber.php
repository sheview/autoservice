<?php

namespace App\Modules\Problem\Actions;

use App\Modules\Tenancy\Support\Counter;
use App\Modules\Tenancy\Support\TenantContext;

/** The next problem number of the current tenant: "PB-2569-00001" (Buddhist year). */
class GenerateProblemNumber
{
    public function __construct(private TenantContext $context) {}

    public function handle(): string
    {
        $prefix = 'PB-'.(now()->year + 543);

        return sprintf('%s-%05d', $prefix, Counter::next('problem_sequences', 'prefix', $prefix, $this->context->id()));
    }
}
