# WordPress upstream synchronization

Sagnis treats WordPress and Gutenberg updates as an intake-and-review process.
Automation may detect releases, validate immutable metadata, prepare candidate
branches, and open pull requests. It must not merge protected branches, create
tags, sign releases, or publish artifacts.

## Probe for a stable WordPress release

From the repository root:

```bash
bash tools/sagnis/upstream-intake.sh probe
```

The probe reads `WordPress/wordpress-develop` tags and returns the newest
stable tag, its immutable commit SHA, the current canonical baseline, and the
classified change (`patch`, `minor`, or `major`). RC and beta tags are ignored.

To inspect a specific tag:

```bash
bash tools/sagnis/upstream-intake.sh report --tag 7.2.1
```

## Validate a candidate without changing the repository

`prepare-branch` creates a temporary detached checkout of the exact upstream
tag and applies the current Sagnis patch set to a candidate tree:

```bash
bash tools/sagnis/upstream-intake.sh \
  prepare-branch --tag 7.2.1 --branch main \
  --output-dir /tmp/sagnis-candidate-7.2.1
```

The output contains the pristine upstream tree with every Sagnis patch applied
in order plus `.sagnis-upstream-candidate.json`, recording the upstream tag and
full commit. The command fails closed on the first patch conflict, refuses to
overwrite an existing output directory, and never writes to a Git branch.

## Resolve and verify the Gutenberg lock

Gutenberg locks are explicit per WordPress stable tag. A missing lock fails
closed rather than selecting a mutable `trunk` or release tag:

```bash
node tools/sagnis/verify-gutenberg-lock.mjs --tag 7.2.0
```

The verifier checks the pinned source SHA, fetches the anonymous GHCR manifest,
compares the first layer's immutable `sha256` digest, and cross-checks the
published source revision annotation when present. `--offline` validates the
lock format without claiming registry verification.

## Promotion and release policy

After review, candidate PRs are opened for the applicable branch matrix:

```text
main → alpha → beta → stable
```

Maintenance branches receive security and maintenance patches only. Each PR
must record the upstream tag, full commit, WordPress version, Gutenberg commit
and digest, patch-application result, and compatibility-test evidence.

For an active unreleased Sagnis train, an upstream patch keeps the same base
Sagnis version and receives a new Alpha/Beta build ID. After Stable has shipped,
an upstream patch starts a new Sagnis patch train.

Conflicts stop the affected candidate and produce an actionable report. They
must never result in conflict markers, an automatic merge, or an unpublished
release.

## Plan the branch matrix and validate a candidate

The matrix planner reports which target branches need a candidate and which
already have an upstream PR. It is intentionally report-only:

```bash
bash tools/sagnis/upstream-matrix.sh report --tag 7.2.1
```

Candidate trees are validated before they are used to prepare a reviewed PR:

```bash
bash tools/sagnis/validate-upstream-candidate.sh \
  /tmp/sagnis-candidate-7.2.1 7.2.1
```

Validation rejects missing Sagnis bootstrap files, the removed physical
`admin-ajax.php` entrypoint, missing provenance, and unresolved conflict
markers.

## Rehearse the complete intake matrix

Before enabling any future PR automation, run the full non-published rehearsal:

```bash
bash tools/sagnis/upstream-rehearsal.sh \
  --tag 7.2.0 --targets main,alpha,beta,stable
```

The rehearsal plans the branch matrix, generates one immutable candidate,
validates it, and emits a report marked `mutations: false` and `published: false`.
An explicit `--output-dir` can preserve the candidate for inspection; existing
directories are never overwritten.
