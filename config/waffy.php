<?php

return [
    'driver' => env('WAFFY_DRIVER', 'nginx'),
    'nginx_driver' => env('WAFFY_NGINX_DRIVER', 'file'),
    'crowdsec_url' => env('WAFFY_CROWDSEC_URL', 'http://127.0.0.1:8080'),
    'crowdsec_machine' => env('WAFFY_CROWDSEC_MACHINE', ''),
    'crowdsec_password' => env('WAFFY_CROWDSEC_PASSWORD', ''),
    'crowdsec_seconds' => (int) env('WAFFY_CROWDSEC_SECONDS', 14400),
    'policy_path' => env('WAFFY_POLICY_PATH', '/var/lib/waffy/policy.sqlite'),
    'fleet_path' => env('WAFFY_FLEET_PATH', '/var/lib/waffy/fleet.sqlite'),
    'native_socket' => env('WAFFY_NATIVE_SOCKET', '/run/waffy/native.sock'),
    'njs_socket' => env('WAFFY_NJS_SOCKET', '/run/waffy/waffy.sock'),
    'path' => env('WAFFY_NGINX_PATH', '/etc/nginx/blacklist/denylist.conf'),
    'drop' => env('WAFFY_NGINX_DROP', false),
    'reload' => env('WAFFY_NGINX_RELOAD', false),
    'binary' => env('WAFFY_NGINX_BINARY', '/usr/sbin/nginx'),
    'sudo' => env('WAFFY_NGINX_SUDO', false),
    'account_id' => env('WAFFY_CLOUDFLARE_ACCOUNT_ID', ''),
    'list_id' => env('WAFFY_CLOUDFLARE_LIST_ID', ''),
    'token' => env('WAFFY_CLOUDFLARE_TOKEN', ''),
];
