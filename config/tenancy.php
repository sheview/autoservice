<?php

return [

    /*
    | Hosts of the platform itself. A request to {sub}.{central domain} is resolved
    | to the tenant whose "subdomain" column equals {sub}.
    */
    'central_domains' => array_filter(array_map('trim', explode(',', env('TENANCY_CENTRAL_DOMAINS', 'localhost')))),

    /*
    | How links given to customers (tracking link, QR codes) name the company:
    |   subdomain  https://{subdomain}.{first central domain}/track/{token}  (when companies have their own host)
    |   path       {APP_URL}/t/{company code}/track/{token}               (one shared host: development, early days)
    | Switch it here when going live; every link is built by PublicUrl::forTenant().
    */
    'public_links' => env('TENANCY_PUBLIC_LINKS', 'path'),

    /*
    | The companies (by company code) that issue and lend parts and assets to one another
    | (Platform\CrossTenant\CheckoutGroup): their staff pick one of them on the issue/loan form and
    | the request is made in that company, which approves it, hands it out and takes it back into
    | its own stock. No other company sees or asks for another's parts and assets.
    | Whoever works in several of them is asked which one a ticket is for (Platform\Actions\TicketCompanies).
    | e.g. CHECKOUT_GROUP_COMPANIES=001,002,004
    */
    'checkout_group' => array_values(array_filter(array_map('trim', explode(',', (string) env('CHECKOUT_GROUP_COMPANIES', ''))))),

    /*
    | The company of the group that buys for all of it (central purchasing), by company code: what
    | no company of the group has, the others ask it to buy; it buys, takes it into its own stock
    | and hands it to whoever asked. Empty = each company buys for itself.
    | e.g. CHECKOUT_GROUP_PURCHASER=001
    */
    'checkout_group_purchaser' => trim((string) env('CHECKOUT_GROUP_PURCHASER', '')),

];
