<?php

namespace App\Modules\Change\Actions;

use App\Modules\Tenancy\Support\Counter;
use App\Modules\Tenancy\Support\TenantContext;

/** The next change number of the current tenant: "CR-2569-00001" (Buddhist year). */
class GenerateChangeNumber
{
    public function __construct(private TenantContext $context) {}

    public function handle(): string
    {
        $prefix = 'CR-'.(now()->year + 543);

        return sprintf('%s-%05d', $prefix, Counter::next('change_request_sequences', 'prefix', $prefix, $this->context->id()));
    }
}
