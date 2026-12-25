# Sagnis sponsorship readiness brief

This brief is for potential infrastructure and open-source program sponsors. It is
deliberately factual about the project's current maturity: Sagnis is an early
Alpha and is **not production-ready**.

## Project summary

Sagnis is an enhancement layer on top of WordPress Core, packaged as a complete
WordPress-compatible release. It improves WordPress in ways that hooks and
filters alone cannot reach while maintaining compatibility with the broader
WordPress ecosystem.

Sagnis is currently developed as an independent, noncommercial open-source
project. It is not endorsed by, sponsored by, or affiliated with the WordPress
Foundation.

## Public project evidence

- **Source repository:** [sagnis/sagnis-dev](https://github.com/sagnis/sagnis-dev)
- **Project website:** [sagnis.org](https://sagnis.org)
- **License:** Sagnis-owned code is [GPL-2.0-or-later](../LICENSE); WordPress
  Core retains its upstream GPL-2.0-or-later license and attribution.
- **Build and source offer:** the repository contains the source, pinned
  dependency locks, build scripts, packaging automation, and reproducible-build
  instructions.
- **Security:** vulnerabilities are handled through the
  [private security policy](../SECURITY.md), not public issues.
- **Contributing:** contribution rules, code of conduct, issue templates, and
  release documentation are public.
- **Current maturity:** early Alpha on the `1.0.0` version train; not
  production-ready.

## What sponsorship would fund

Infrastructure support is intended for public Sagnis work, not private client
hosting or unrelated commercial workloads:

- CI build and test environments for the supported PHP, database, and browser
  matrix.
- WordPress Playground verification of exact release artifacts.
- Release packaging, checksums, signed manifests, and public artifact
  distribution.
- Public documentation, demos, staging, and project QA environments.
- Future Sagnis-operated update, metadata, or demo infrastructure.

Sagnis retains administrative control and must be able to migrate away from a
provider. Sponsorship does not grant governance votes, feature priority, merge
guarantees, support SLAs, or early access to non-public security fixes. See the
[sponsorship and funding policy](funding.md).

## Illustrative initial resource envelope

The figures below are **illustrative planning ranges, not measured Sagnis
usage**. They are included to communicate the approximate scale of a modest
initial sponsorship request while the project establishes real usage data.
They are not a commitment to consume a provider's full allocation. See the
backoffice measurement ticket for the work required to replace these ranges
with a measured baseline and growth scenario.

| Workload | Initial estimate | Notes |
| --- | ---: | --- |
| CI and release validation | 100–300 vCPU-hours/month | Ephemeral jobs; matrix size may grow with supported PHP/database versions |
| Browser and Playground smoke tests | 50–150 vCPU-hours/month | Release and change verification, not a permanent public service |
| Artifact and cache storage | 20–100 GB | ZIPs, checksums, manifests, test fixtures, and build caches |
| Public demo or staging service | 1 small VM or equivalent | Optional initial workload; can remain intermittent while Sagnis is Alpha |
| Egress | 100–500 GB/month | Release downloads and public demo traffic; expected to grow with adoption |

The first priority is reproducible builds and release verification. Persistent
hosting is secondary until the project has a demonstrated need for it.

## Public benefit and success measures

Sponsorship would reduce the cost of testing and distributing a transparent,
reproducible WordPress-compatible distribution. We would measure the benefit by
tracking:

- successful CI and release-verification runs;
- supported environment coverage;
- release artifact availability and verification;
- public demo/staging uptime when a persistent service is justified; and
- documentation and contributor workflows enabled by the infrastructure.

Any approved in-kind support, provider restrictions, and material terms will be
recorded transparently in the project's backoffice and reflected publicly when
appropriate. Provider name or logo recognition is opt-in and does not imply
endorsement.

## Maintainer and contact path

Project development and issue triage happen in the
[sagnis-dev issue tracker](https://github.com/sagnis/sagnis-dev/issues). Security
reports must use the [private security advisory form](https://github.com/sagnis/sagnis-dev/security/advisories/new).
General sponsorship inquiries can begin with a maintainer through the public
repository or the project's GitHub organization profile.
