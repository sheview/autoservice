<?php

/*
 * The SLA a ticket gets when its contract does not give one: a job out of contract, or a contract
 * with nothing entered for the ticket's priority (Service\Support\TicketSla). Minutes, counted in
 * the service window: the contract's, else "window" below.
 */
return [
    'defaults' => [
        'critical' => ['response_minutes' => 30, 'resolve_minutes' => 4 * 60],
        'high' => ['response_minutes' => 60, 'resolve_minutes' => 8 * 60],
        'medium' => ['response_minutes' => 4 * 60, 'resolve_minutes' => 24 * 60],
        'low' => ['response_minutes' => 8 * 60, 'resolve_minutes' => 72 * 60],
    ],

    // Business hours of a job with no contract (one of Contract::SERVICE_WINDOWS).
    'window' => '8x5',
];
