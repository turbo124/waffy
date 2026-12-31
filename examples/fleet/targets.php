<?php

declare(strict_types=1);

use Turbo124\Waffy\Cloudflare;
use Turbo124\Waffy\CrowdSec;
use Turbo124\Waffy\Fleet\Edge;
use Turbo124\Waffy\Fleet\Origin;

// Each worker receives only its own secrets. Local port pairs terminate
// authenticated tunnels to the corresponding origin's private listeners.
$origin = static fn (int $api, int $status) => static fn () => new Origin(
    new CrowdSec("http://127.0.0.1:$api", (string) getenv('WAFFY_CROWDSEC_MACHINE'),
        (string) getenv('WAFFY_CROWDSEC_PASSWORD')),
    (string) getenv('WAFFY_CROWDSEC_READER_KEY'),
    "http://127.0.0.1:$status",
);

return [
    'canary' => $origin(18080, 19080),
    'east' => $origin(18081, 19081),
    'west' => $origin(18082, 19082),
    'edge' => static fn () => new Edge(new Cloudflare(
        (string) getenv('WAFFY_CLOUDFLARE_ACCOUNT_ID'),
        (string) getenv('WAFFY_CLOUDFLARE_LIST_ID'),
        (string) getenv('WAFFY_CLOUDFLARE_TOKEN'),
    )),
];
