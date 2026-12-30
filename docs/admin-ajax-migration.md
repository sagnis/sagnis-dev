# `admin-ajax.php` compatibility migration

Sagnis no longer ships a physical `wp-admin/admin-ajax.php` file. Standard
WordPress front-controller rewrites send that historical URL to the root
`index.php`, where Sagnis returns an HTTP `307 Temporary Redirect` to:

```text
../wp-json/sagnis/v1/legacy-ajax
```

The `307` status preserves the original HTTP method, request body, cookies,
query string, authentication, and nonce values. The compatibility route
dispatches the original `wp_ajax_{action}` or `wp_ajax_nopriv_{action}` hook, so
existing plugins and themes retain their callback and response behavior.
The redirect also emits `Deprecation: true`, an `X-Sagnis-Deprecation` message,
and a `Link` header pointing to the REST successor.

Unknown actions continue to return the legacy `400`/`0` response. Sagnis does
not intercept, rename, or rewrite third-party actions.

The root front controllers (`index.php` and `_index.php`) remain pristine
upstream files: Sagnis never defines `WP_ADMIN` or `DOING_AJAX` before WordPress
loads, and non-REST URLs (including arbitrary paths ending in
`/wp-json/sagnis/v1/legacy-ajax`) render as normal front-end requests with
`is_admin()` false. `DOING_AJAX` and `WP_ADMIN` are defined only inside the REST
route callback (`sagnis_dispatch_legacy_ajax`), after REST routing has already
been selected and plugins have bootstrapped.

Inside that callback, legacy superglobals are rebuilt without conflating
sources: `$_GET` contains only query string parameters, `$_POST` contains only
body parameters (parsed form bodies, JSON object bodies, and PHP-populated POST
fields — never query parameters), and `$_REQUEST` merges them according to
PHP's `request_order` so POST overrides GET. Core POST-only AJAX actions are
registered only when their action arrives in `$_POST`, not via a GET query
parameter.

New Sagnis asynchronous code must use versioned REST routes directly. The
compatibility route exists for existing callers and is not a new API contract.
Deployments that do not route missing pretty-permalink requests to the WordPress
front controller must add the equivalent web-server rewrite before this
compatibility behavior can work.
