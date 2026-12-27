# Mixed-address Multisite routing

Sagnis fresh installations are one-site WordPress-compatible Multisite
networks. Each site has a verified canonical mapping containing a domain,
path, scheme, status, and optional aliases.

## Supported address forms

| Form | Example |
| --- | --- |
| Subdomain | `https://site.example.com/` |
| Subdirectory | `https://example.com/site/` |
| Custom domain | `https://customer.example/` |
| Custom domain with a subdirectory | `https://customer.example/site/` |

The PHP resolver runs before Core selects the current site. It uses the
explicit Sagnis mapping rather than `SUBDOMAIN_INSTALL` to select the site.
Verified active mappings generate canonical home, site, admin, login, REST,
feed, sitemap, media, and cron URLs through Core's normal URL APIs. Aliases and
non-canonical schemes redirect to the canonical address.

## Deployment requirements

PHP routing happens after DNS and TLS negotiation. Sagnis does **not** create
DNS records, configure virtual hosts, provision certificates, or replace a
reverse proxy. Configure every canonical and alias hostname in DNS and the web
server, and include every HTTPS hostname in the certificate before adding a
mapping.

Requests must arrive at the Sagnis PHP entry point with the original host in
`HTTP_HOST`. Forwarded host headers are not trusted. If a TLS terminator is
used, configure the web server/PHP runtime so `HTTPS` accurately represents
the public scheme; do not pass an untrusted `X-Forwarded-Host`.

Static files are served by the web server and do not pass through the PHP
resolver. Configure document roots and static-file access for every vhost.
The resolver only selects WordPress requests that reach PHP.

## Security and failure behavior

- Hosts are lower-cased, default ports are normalized, and malformed hosts
  fail closed.
- Encoded slashes, backslashes, dot segments, NUL bytes, and ambiguous paths
  are rejected.
- Only active, verified mappings can select a site.
- Duplicate or ambiguous domain/path claims are rejected.
- Unknown hosts and paths return a safe 404; they are never selected by a
  closest-match fallback.
- Cookies are host-only and use the mapped site path, preventing credentials
  from leaking between custom domains.

## Operations and rollback

Create and verify mappings through the Sagnis REST mapping API as a network
administrator. A suspended or removed mapping immediately stops serving site
content. To disable mixed-address routing during Alpha testing, remove the
Sagnis domain-mapping metadata and restore the standard WordPress
`DOMAIN_CURRENT_SITE`/`PATH_CURRENT_SITE` request configuration; do not leave
an unverified mapping marked active.

The compatibility list in `docs/plugin-compatibility.md` remains authoritative
for plugins that assume stock Multisite table naming or do not support
Multisite. Test migration, backup, domain reassignment, and drop-ins before
using them in a production network.

## Alpha integration matrix

The release test matrix covers:

| Case | Expected result |
| --- | --- |
| Clean install | One-site Multisite network with a verified root mapping |
| Four address forms | Exactly one mapped site is selected |
| Admin/login/REST/cron/media | URLs remain on the mapped canonical host/path |
| Alias or wrong scheme | 301 to the canonical address |
| Suspended/removed/unverified mapping | 404; no site content |
| Unknown host, collision, malformed path, host-header injection | 404 or rejected validation |
| `switch_to_blog()` and network admin | Core site switching remains available |
