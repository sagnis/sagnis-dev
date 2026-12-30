#!/usr/bin/env node
/**
 * Generate a version-pinned Sagnis Verified Compatibility SVG badge.
 *
 * Badges are issued only for certifications backed by a merged public
 * verification report. Every badge bakes the package version into its pixels
 * and filename (<slug>-<version>.svg) so an image cannot be reused to imply a
 * newer untested package version is certified.
 */
import fs from 'node:fs';
import path from 'node:path';
import assert from 'node:assert/strict';
import process from 'node:process';
import { fileURLToPath } from 'node:url';

const SLUG_RE = /^[a-z0-9][a-z0-9-]{0,60}$/;
const VERSION_RE = /^[A-Za-z0-9][A-Za-z0-9.]{0,23}$/;

function escapeXml(value) {
	return String(value)
		.replace(/&/g, '&amp;')
		.replace(/</g, '&lt;')
		.replace(/>/g, '&gt;');
}

export function validateBadgeOptions(options) {
	const { slug, version, name = '' } = options;
	if (typeof slug !== 'string' || !SLUG_RE.test(slug)) {
		throw new Error(`Invalid --slug "${slug}" (expected lowercase letters, digits, hyphens; max 61 chars).`);
	}
	if (typeof version !== 'string' || !VERSION_RE.test(version)) {
		throw new Error(`Invalid --version "${version}" (expected alphanumerics and dots, e.g. 1.2.3; max 24 chars).`);
	}
	if (name.length > 42 || /[\x00-\x1F]/.test(name)) {
		throw new Error('Invalid --name (max 42 characters, no control characters or newlines).');
	}
	return {
		slug,
		version,
		name: (name || slug).trim(),
		specimen: Boolean(options.specimen),
	};
}

export function buildBadgeSvg(rawOptions) {
	const { version, name, specimen } = validateBadgeOptions(rawOptions);
	const label = escapeXml(name);
	const ver = escapeXml(version);
	const topLine = specimen ? 'SPECIMEN — NOT A CERTIFICATION' : 'Verified on Sagnis';
	const topColor = specimen ? '#5A3E2B' : '#254D2F';
	const title = specimen
		? `Specimen badge (not a certification): ${name} ${version}`
		: `Verified on Sagnis: ${name} ${version}`;

	return `<svg xmlns="http://www.w3.org/2000/svg" width="440" height="88" viewBox="0 0 440 88" role="img" aria-labelledby="badge-title">
  <title id="badge-title">${escapeXml(title)}</title>
  <rect x="1" y="1" width="438" height="86" rx="8" fill="#F5F1E8" stroke="#2F5D3A" stroke-width="2"/>
  <path d="M12 2H8A6 6 0 0 0 2 8V80A6 6 0 0 0 8 86H12Z" fill="#2F5D3A"/>
  <circle cx="32" cy="44" r="14" fill="#2F5D3A"/>
  <path d="M25 44.5l4.5 4.5 9-10" fill="none" stroke="#F5F1E8" stroke-width="2.8" stroke-linecap="round" stroke-linejoin="round"/>
  <text x="58" y="26" font-family="system-ui, sans-serif" font-size="12" font-weight="700" letter-spacing="0.4" fill="${topColor}">${escapeXml(topLine)}</text>
  <text x="58" y="48" font-family="system-ui, sans-serif" font-size="15" font-weight="700" fill="#3D2D22">${label}</text>
  <text x="58" y="68" font-family="system-ui, sans-serif" font-size="12" fill="#3D2D22">Package version: ${ver}</text>
</svg>
`;
}

export function badgeFileName(rawOptions) {
	const { slug, version } = validateBadgeOptions(rawOptions);
	return `${slug}-${version}.svg`;
}

function runSelfTest() {
	assert.throws(() => buildBadgeSvg({ slug: '../bad', version: '1.0' }));
	assert.throws(() => buildBadgeSvg({ slug: 'ok-plugin', version: '1.0/../x' }));
	assert.throws(() => buildBadgeSvg({ slug: 'ok-plugin', version: '1.0', name: 'x'.repeat(43) }));
	const svg = buildBadgeSvg({ slug: 'demo-plugin', version: '1.2.3', name: 'Demo & <Co>' });
	assert.ok(svg.startsWith('<svg xmlns="http://www.w3.org/2000/svg"'));
	assert.ok(svg.includes('Demo &amp; &lt;Co&gt;'));
	assert.ok(svg.includes('Package version: 1.2.3'));
	assert.ok(!/href=|<script/i.test(svg), 'badge must not reference external assets or scripts');
	const specimen = buildBadgeSvg({ slug: 'demo-plugin', version: '1.2.3', name: 'Demo', specimen: true });
	assert.ok(specimen.includes('SPECIMEN — NOT A CERTIFICATION'));
	assert.equal(badgeFileName({ slug: 'demo-plugin', version: '1.2.3' }), 'demo-plugin-1.2.3.svg');
	process.stdout.write('build-certification-badge self-test passed\n');
}

function parseArgs(argv) {
	const opts = { name: '', out: '', check: false, specimen: false, selfTest: false };
	for (let i = 0; i < argv.length; i++) {
		const a = argv[i];
		if (a === '--slug') opts.slug = argv[++i];
		else if (a === '--version') opts.version = argv[++i];
		else if (a === '--name') opts.name = argv[++i] ?? '';
		else if (a === '--out') opts.out = argv[++i];
		else if (a === '--check') opts.check = true;
		else if (a === '--specimen') opts.specimen = true;
		else if (a === '--self-test') opts.selfTest = true;
		else throw new Error(`Unknown argument: ${a}`);
	}
	return opts;
}

if (process.argv[1] && fs.realpathSync(process.argv[1]) === fs.realpathSync(fileURLToPath(import.meta.url))) {
	try {
		const opts = parseArgs(process.argv.slice(2));
		if (opts.selfTest) {
			runSelfTest();
		} else {
			const svg = buildBadgeSvg(opts);
			if (opts.check) {
				if (!opts.out) throw new Error('--check requires --out <existing-file>');
				const existing = fs.readFileSync(opts.out, 'utf8');
				assert.equal(existing, svg, `Badge at ${opts.out} does not match deterministic generator output`);
				process.stdout.write(`Verified deterministic badge match: ${opts.out}\n`);
			} else if (opts.out) {
				fs.mkdirSync(path.dirname(path.resolve(opts.out)), { recursive: true });
				fs.writeFileSync(opts.out, svg);
			} else {
				process.stdout.write(svg);
			}
		}
	} catch (err) {
		process.stderr.write(`${err.message}\n`);
		process.exitCode = 1;
	}
}
