# Waffy

Manage IP blocks in an Nginx include file, a Cloudflare WAF IP list, or both.
Waffy works in standalone PHP 8.2+ and integrates with Laravel 13 through package discovery.

```sh
composer require turbo124/waffy
```

## Laravel

Set `WAFFY_DRIVER` to `nginx` (default), `cloudflare`, or `both`. Configure the selected
backends below. Optionally publish the [configuration](config/waffy.php) with
`php artisan vendor:publish --tag=waffy-config`. Rebuild cached configuration after changes.

Inject `Turbo124\Waffy\Waffy` into a job or resolve it from the container.

```php
use Turbo124\Waffy\Waffy;

$waffy = app(Waffy::class);
$waffy->addDeny('192.0.2.1');
$waffy->addDeny('2001:db8::/48');
$waffy->removeDeny('192.0.2.1');
```

Mutations return true on success and throw on failure. IPs and CIDRs are normalized,
so `192.0.2.33/24` blocks the entire `192.0.2.0/24` network. Removal matches an exact
entry. Removing one host leaves any covering network in place.
**`clearDenyList()` empties every selected list**, including entries added outside Waffy.

With `both`, Cloudflare runs first. A Cloudflare failure stops the local update.
If the Nginx step fails, the Cloudflare change remains. Serialize updates in a
queue, inspect both lists after failures, and retry the desired change if needed.
Selecting both applies future operations only. Existing entries are never copied automatically.

## Nginx

Use a dedicated local directory and a regular file containing only Waffy entries.
Create the empty file before including it in Nginx. The default path is
`/etc/nginx/blacklist/denylist.conf`. Override it with `WAFFY_NGINX_PATH`.

Run updates in a trusted worker. It needs write access to the directory for
a lock file and atomic replacements. Replacements keep permission bits and are
owned by the writer. Make sure Nginx can read them. Keep configuration write
access and reload privileges away from public web processes. Include the exact
file path so temporary and lock files are excluded.

### Respond with HTTP 403

The default format writes `deny 192.0.2.1;`. Include it in the relevant `http`,
`server` or `location` block. Check [access rule order and inheritance](https://nginx.org/en/docs/http/ngx_http_access_module.html)
when other allow or deny directives exist.

```nginx
include /etc/nginx/blacklist/denylist.conf;
```

### Close the connection without a response

Set `WAFFY_NGINX_DROP=true` and use a separate empty file, for example
`WAFFY_NGINX_PATH=/etc/nginx/blacklist/drop.conf`. This mode writes `192.0.2.1 1;`.
Use a [geo map](https://nginx.org/en/docs/http/ngx_http_geo_module.html) and
[return 444](https://nginx.org/en/docs/http/ngx_http_rewrite_module.html#return)
in each protected server. This closes an HTTP connection at Nginx. Packet filtering happens at the network layer.

```nginx
http {
    geo $waffy_blocked {
        default 0;
        include /etc/nginx/blacklist/drop.conf;
    }

    server {
        if ($waffy_blocked) { return 444; }
        # Existing site configuration
    }
}
```

Behind Cloudflare or another proxy, configure [trusted proxies and real client IPs](https://nginx.org/en/docs/http/ngx_http_realip_module.html)
before relying on either mode. Trust forwarded addresses only from verified proxy ranges.

### Apply changes

File writes take effect after a successful Nginx reload. By default, group changes
and run `nginx -t && nginx -s reload` from a privileged deployment process.
For automatic checks and reloads after changed writes, set `WAFFY_NGINX_RELOAD=true`.
The worker must be able to run `WAFFY_NGINX_BINARY` (default `/usr/sbin/nginx`).
`WAFFY_NGINX_SUDO=true` opts into non-interactive sudo. If the check or reload
command fails, Waffy restores the previous file and throws. Verify the running
configuration in the Nginx logs after signalling a reload.

## Cloudflare WAF

1. Create a dedicated account-level [custom IP list](https://developers.cloudflare.com/waf/tools/lists/custom-lists/) named `waffy`.
2. Deploy a WAF custom rule with expression `ip.src in $waffy` and action **Block** on each protected zone. List changes alone do not enforce a block.
3. Create an API token scoped to the account with **Account Filter Lists Edit**. Supply the account ID, list ID and token through your environment.

```dotenv
WAFFY_DRIVER=both
WAFFY_CLOUDFLARE_ACCOUNT_ID=
WAFFY_CLOUDFLARE_LIST_ID=
WAFFY_CLOUDFLARE_TOKEN=
```

Cloudflare accepts IPv4 prefixes /8–/32 and IPv6 prefixes /12–/128.
Waffy polls [asynchronous list operations](https://developers.cloudflare.com/waf/tools/lists/lists-api/endpoints/)
for completion. A timeout can leave a change pending. Check its status before retrying.
Keep tokens out of source control and resolve the service inside the worker.

## Standalone PHP

```php
use Turbo124\Waffy\Cloudflare;
use Turbo124\Waffy\Deny;
use Turbo124\Waffy\Nginx;
use Turbo124\Waffy\Waffy;

$nginx = new Deny('/etc/nginx/blacklist/denylist.conf');
$cloudflare = new Cloudflare($accountId, $listId, $token);
$waffy = new Waffy($nginx, $cloudflare);
$waffy->addDeny('192.0.2.1');

Nginx::reload(sudo: false); // Tests the configuration first.
$lines = $nginx->getDenyList(); // Raw Nginx lines
$ips = $cloudflare->getDenyList(); // Normalized addresses
```

Either backend can be used directly. Existing `(new Deny())->setDenyPath($path)`
calls still work. For automatic reloads in PHP, pass
`reload: static fn () => Nginx::reload(sudo: false)` to `Deny`.
The standalone `Nginx` helpers default to sudo for compatibility.

## Development

Run `composer install`, `vendor/bin/phpunit` and `vendor/bin/phpstan analyse`.
Tests use temporary files, a fake Nginx executable and mocked Cloudflare responses.
