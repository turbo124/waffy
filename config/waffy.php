<?php

return [
    'driver' => env('WAFFY_DRIVER', 'nginx'),
    'path' => env('WAFFY_NGINX_PATH', '/etc/nginx/blacklist/denylist.conf'),
    'drop' => env('WAFFY_NGINX_DROP', false),
    'reload' => env('WAFFY_NGINX_RELOAD', false),
    'binary' => env('WAFFY_NGINX_BINARY', '/usr/sbin/nginx'),
    'sudo' => env('WAFFY_NGINX_SUDO', false),
    'account_id' => env('WAFFY_CLOUDFLARE_ACCOUNT_ID', ''),
    'list_id' => env('WAFFY_CLOUDFLARE_LIST_ID', ''),
    'token' => env('WAFFY_CLOUDFLARE_TOKEN', ''),
];
