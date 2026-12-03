<?php

declare(strict_types=1);

return [
    'max_excluded_ips' => (int) env('NETWORK_MAX_EXCLUDED_IPS', 1024),
    'ipv6_accept_ra' => (bool) env('NETWORK_IPV6_ACCEPT_RA', false),
];
