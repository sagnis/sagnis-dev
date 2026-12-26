#!/usr/bin/env node

import fs from 'node:fs';
import path from 'node:path';
import process from 'node:process';

const root = path.resolve(import.meta.dirname, '../..');
const lockFile = path.join(root, 'tools/sagnis/gutenberg-locks.json');
const args = process.argv.slice(2);
const tagIndex = args.indexOf('--tag');
const tag = tagIndex === -1 ? '' : args[tagIndex + 1];
const offline = args.includes('--offline');

if (!tag || !/^[0-9]+\.[0-9]+\.[0-9]+$/.test(tag)) {
	console.error(
		'Usage: verify-gutenberg-lock.mjs --tag <stable-wordpress-tag> [--offline]'
	);
	process.exit(1);
}

const locks = JSON.parse(fs.readFileSync(lockFile, 'utf8'));
const lock = locks[tag];
if (!lock) {
	console.error(`No Gutenberg lock exists for WordPress ${tag}; failing closed.`);
	process.exit(1);
}

if (
	!/^[a-f0-9]{40}$/i.test(lock.sha) ||
	!/^sha256:[a-f0-9]{64}$/i.test(lock.digest) ||
	typeof lock.ghcrRepo !== 'string'
) {
	console.error(`Invalid Gutenberg lock for WordPress ${tag}.`);
	process.exit(1);
}

if (offline) {
	console.log(JSON.stringify({ tag, ...lock, verified: false, mode: 'offline' }, null, 2));
	process.exit(0);
}

const tokenResponse = await fetch(
	`https://ghcr.io/token?scope=repository:${lock.ghcrRepo}:pull&service=ghcr.io`
);
if (!tokenResponse.ok) {
	throw new Error(`Failed to obtain GHCR token: ${tokenResponse.status}`);
}
const { token } = await tokenResponse.json();

const manifestResponse = await fetch(
	`https://ghcr.io/v2/${lock.ghcrRepo}/manifests/${lock.sha}`,
	{
		headers: {
			Authorization: `Bearer ${token}`,
			Accept: 'application/vnd.oci.image.manifest.v1+json',
		},
	}
);
if (!manifestResponse.ok) {
	throw new Error(`Failed to fetch Gutenberg manifest: ${manifestResponse.status}`);
}

const manifest = await manifestResponse.json();
const layer = manifest?.layers?.[0];
if (!layer?.digest || layer.digest.toLowerCase() !== lock.digest.toLowerCase()) {
	throw new Error(
		`Gutenberg digest mismatch: expected ${lock.digest}, got ${layer?.digest ?? 'none'}`
	);
}

const revision = manifest?.annotations?.['org.opencontainers.image.revision'];
if (revision && revision.toLowerCase() !== lock.sha.toLowerCase()) {
	throw new Error(
		`Gutenberg source SHA mismatch: expected ${lock.sha}, got ${revision}`
	);
}

console.log(JSON.stringify({ tag, ...lock, verified: true, mode: 'online' }, null, 2));
