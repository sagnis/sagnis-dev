# WordPress Playground scoped redirect patch

Sagnis identified a WordPress Playground scope-routing bug while validating
legacy `admin-ajax.php` compatibility. When a request from a scoped site used
an unscoped same-origin URL, the Playground service worker created a default
`302` redirect back into the scope. Browsers can convert a `POST` to `GET` when
following that redirect, discarding the request body and breaking AJAX calls.

The proposed upstream fix changes this synthetic scope redirect to `307`,
which preserves the original method, body, credentials/cookies, and query
string. It also adds a regression test covering those request properties.

The patch is courtesy of the Sagnis project and is tracked upstream in:

- Issue: [WordPress/wordpress-playground#5025](https://github.com/WordPress/wordpress-playground/issues/5025)

This is separate from Sagnis's own legacy AJAX compatibility route:
`/wp-json/sagnis/v1/legacy-ajax`.
