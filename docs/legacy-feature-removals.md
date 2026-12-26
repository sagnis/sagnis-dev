# Removed legacy features

## Update Services

Sagnis no longer ships WordPress Update Services or outbound `ping_sites`
notifications. The Writing Settings section, Ping-O-Matic defaults,
`generic_ping()`, and the related configuration and migration code are absent.

Existing `ping_sites` values are not deleted or rewritten by this change. They
remain inert data so administrators can inspect or remove them during a normal
migration. Pingbacks, trackbacks, enclosures, and the shared `do_all_pings`
dispatch remain available.

## Post via Email

Sagnis no longer ships WordPress Post via Email. The `/wp-mail.php` endpoint,
POP3 mailbox processors, Writing Settings controls, and related installation
defaults are absent from new packages.

Existing `mailserver_*` and `default_email_category` database options are not
deleted or rewritten by this change. They remain inert data so an administrator
can inspect or remove them during a normal migration. No mail is processed from
those options, and ordinary `wp_mail()` notifications remain available.

Sites that need inbound publishing must use a maintained authenticated webhook,
REST endpoint, or plugin that explicitly implements that workflow.
