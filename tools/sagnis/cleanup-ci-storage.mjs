#!/usr/bin/env node
/**
 * Cleanup of ephemeral GitHub Actions artifacts and caches for sagnis-dev.
 *
 * Removes only superseded or closed-PR Playground preview bundles and test
 * package ZIPs, plus caches scoped to closed PR merge refs and superseded npm
 * cache keys on main. Official release assets are never touched (the script
 * never calls any releases API); sagnis-release-* workflow artifacts and small
 * validation report JSONs are left to their workflow-level retention.
 *
 * Usage:
 *   node tools/sagnis/cleanup-ci-storage.mjs --self-test   # offline fixture tests
 *   node tools/sagnis/cleanup-ci-storage.mjs               # dry-run summary
 *   node tools/sagnis/cleanup-ci-storage.mjs --execute     # delete reviewed classes
 */

import { execFileSync } from 'node:child_process';
import { appendFileSync } from 'node:fs';
import assert from 'node:assert/strict';

const DEFAULT_REPO = 'sagnis/sagnis-dev';
const MIN_AGE_MS = 2 * 60 * 60 * 1000; // Never touch artifacts/caches touched in the last 2 hours.
const KEEP_MAIN_NPM_CACHES = 2;
const ARTIFACT_WARN_BYTES = 20 * 1024 ** 3; // 20 GiB
const CACHE_WARN_BYTES = 8 * 1024 ** 3; // 8 GiB (10 GB per-repo cache eviction threshold)

const PREVIEW_RE = /^wp-playground-preview-pr([1-9][0-9]*)-[0-9a-f]{40}$/i;
const KEEP_TEST_BRANCHES = new Set([ 'main', 'alpha', 'beta', 'stable' ]);

/**
 * Pure selection logic, exported for unit testing.
 *
 * @param {object}   input
 * @param {Array}    input.artifacts      Non-expired Actions artifact objects (id, name, size_in_bytes, created_at, workflow_run.head_branch).
 * @param {Array}    input.caches         Actions cache objects (id, key, ref, size_in_bytes, last_accessed_at).
 * @param {Set}      input.openPrNumbers  Open PR numbers.
 * @param {Set}      input.openBranches   Open PR head branch names.
 * @param {number}   input.nowMs          Current epoch ms.
 * @returns {{artifactIdsToDelete: Array, cacheIdsToDelete: Array, stats: object}}
 */
export function planCleanup( {
	artifacts,
	caches,
	openPrNumbers,
	openBranches,
	nowMs,
	minAgeMs = MIN_AGE_MS,
} ) {
	const keepBranches = new Set( [ ...openBranches, ...KEEP_TEST_BRANCHES ] );
	const ageMs = ( iso ) => nowMs - Date.parse( iso );
	const lastAccessAgeMs = ( iso ) => nowMs - Date.parse( iso );

	const previewGroups = new Map();
	const testGroups = new Map();
	let untouchedArtifactBytes = 0;
	let untouchedArtifactCount = 0;

	for ( const a of artifacts ) {
		if ( a.expired ) {
			continue;
		}
		const previewMatch = PREVIEW_RE.exec( a.name );
		if ( previewMatch ) {
			const prNumber = Number( previewMatch[ 1 ] );
			if ( ! previewGroups.has( prNumber ) ) {
				previewGroups.set( prNumber, [] );
			}
			previewGroups.get( prNumber ).push( a );
		} else if ( a.name.startsWith( 'sagnis-test-' ) ) {
			const branch = a.workflow_run?.head_branch || '';
			if ( ! testGroups.has( branch ) ) {
				testGroups.set( branch, [] );
			}
			testGroups.get( branch ).push( a );
		}
	}

	const artifactsToDelete = [];
	const keepId = ( a ) => {
		untouchedArtifactBytes += a.size_in_bytes || 0;
		untouchedArtifactCount += 1;
	};

	// Walk all artifacts once for untouched totals of non-preview/non-test classes.
	for ( const a of artifacts ) {
		if ( a.expired || PREVIEW_RE.test( a.name ) || a.name.startsWith( 'sagnis-test-' ) ) {
			continue;
		}
		keepId( a );
	}

	for ( const [ prNumber, group ] of previewGroups ) {
		group.sort( ( x, y ) => Date.parse( y.created_at ) - Date.parse( x.created_at ) );
		const isOpen = openPrNumbers.has( prNumber );
		group.forEach( ( a, index ) => {
			if ( ageMs( a.created_at ) < minAgeMs || ( isOpen && index === 0 ) ) {
				keepId( a );
			} else {
				artifactsToDelete.push( a );
			}
		} );
	}

	for ( const [ branch, group ] of testGroups ) {
		group.sort( ( x, y ) => Date.parse( y.created_at ) - Date.parse( x.created_at ) );
		const isKeepBranch = keepBranches.has( branch );
		group.forEach( ( a, index ) => {
			if ( ageMs( a.created_at ) < minAgeMs || ( isKeepBranch && index === 0 ) ) {
				keepId( a );
			} else {
				artifactsToDelete.push( a );
			}
		} );
	}

	const cachesToDelete = [];
	const mainNpmCaches = [];

	for ( const c of caches ) {
		const prRefMatch = /^refs\/pull\/(\d+)\//.exec( c.ref || '' );
		if ( prRefMatch ) {
			const prNumber = Number( prRefMatch[ 1 ] );
			if ( ! openPrNumbers.has( prNumber ) && lastAccessAgeMs( c.last_accessed_at ) >= minAgeMs ) {
				cachesToDelete.push( c );
			}
			continue;
		}
		if ( c.ref === 'refs/heads/main' && ( c.key || '' ).startsWith( 'npm-cache-' ) ) {
			mainNpmCaches.push( c );
		}
	}

	mainNpmCaches.sort( ( x, y ) => Date.parse( y.created_at ) - Date.parse( x.created_at ) );
	mainNpmCaches.forEach( ( c, index ) => {
		if ( index >= KEEP_MAIN_NPM_CACHES && lastAccessAgeMs( c.last_accessed_at ) >= minAgeMs ) {
			cachesToDelete.push( c );
		}
	} );

	const cacheDeleteIds = new Set( cachesToDelete.map( ( c ) => c.id ) );
	const keptCacheBytes = caches
		.filter( ( c ) => ! cacheDeleteIds.has( c.id ) )
		.reduce( ( sum, c ) => sum + ( c.size_in_bytes || 0 ), 0 );
	const currentArtifactBytes = artifacts
		.filter( ( a ) => ! a.expired )
		.reduce( ( sum, a ) => sum + ( a.size_in_bytes || 0 ), 0 );
	const deletedArtifactBytes = artifactsToDelete.reduce( ( sum, a ) => sum + ( a.size_in_bytes || 0 ), 0 );
	const deletedCacheBytes = cachesToDelete.reduce( ( sum, c ) => sum + ( c.size_in_bytes || 0 ), 0 );
	const currentCacheBytes = caches.reduce( ( sum, c ) => sum + ( c.size_in_bytes || 0 ), 0 );

	return {
		artifactIdsToDelete: artifactsToDelete.map( ( a ) => a.id ),
		cacheIdsToDelete: cachesToDelete.map( ( c ) => c.id ),
		stats: {
			currentArtifactCount: artifacts.filter( ( a ) => ! a.expired ).length,
			currentArtifactBytes,
			currentCacheCount: caches.length,
			currentCacheBytes,
			deletedArtifactCount: artifactsToDelete.length,
			deletedArtifactBytes,
			deletedCacheCount: cachesToDelete.length,
			deletedCacheBytes,
			keptCacheBytes,
			untouchedArtifactCount,
			untouchedArtifactBytes,
		},
	};
}

function runSelfTest() {
	const nowMs = Date.parse( '2027-01-01T12:00:00Z' );
	const hAgo = ( h ) => new Date( nowMs - h * 3600 * 1000 ).toISOString();
	const sha = ( ch ) => ch.repeat( 40 );
	let checks = 0;
	const check = ( cond, msg ) => {
		checks += 1;
		assert.ok( cond, msg );
	};

	const artifacts = [
		// Open PR #10: newest preview + newest test kept, older deleted (all > 2h old).
		{ id: 101, name: `wp-playground-preview-pr10-${ sha( 'a' ) }`, size_in_bytes: 60, created_at: hAgo( 5 ) },
		{ id: 102, name: `wp-playground-preview-pr10-${ sha( 'b' ) }`, size_in_bytes: 60, created_at: hAgo( 10 ) },
		{ id: 103, name: 'sagnis-test-20-1', size_in_bytes: 60, created_at: hAgo( 5 ), workflow_run: { head_branch: 'feat-a' } },
		{ id: 104, name: 'sagnis-test-19-1', size_in_bytes: 60, created_at: hAgo( 9 ), workflow_run: { head_branch: 'feat-a' } },
		// Closed PR #20: all preview and test deleted.
		{ id: 201, name: `wp-playground-preview-pr20-${ sha( 'c' ) }`, size_in_bytes: 60, created_at: hAgo( 30 ) },
		{ id: 202, name: 'sagnis-test-15-1', size_in_bytes: 60, created_at: hAgo( 30 ), workflow_run: { head_branch: 'closed-branch' } },
		// Fresh (< 2h) artifacts are never deleted even on closed PRs.
		{ id: 301, name: `wp-playground-preview-pr20-${ sha( 'd' ) }`, size_in_bytes: 60, created_at: hAgo( 1 ) },
		// Never touch release workflow artifacts or small validation reports.
		{ id: 401, name: 'sagnis-release-1.0.0-123', size_in_bytes: 60, created_at: hAgo( 200 ) },
		{ id: 402, name: 'issue228-native-db-report-123', size_in_bytes: 5, created_at: hAgo( 200 ) },
		// Strict pattern: preview-looking suffix must be full 40-char sha.
		{ id: 403, name: 'wp-playground-preview-pr10-short', size_in_bytes: 60, created_at: hAgo( 200 ) },
	];

	const caches = [
		{ id: 1, key: 'npm-cache-Linux-X64-lock-a', ref: 'refs/pull/20/merge', size_in_bytes: 100, last_accessed_at: hAgo( 10 ) }, // closed PR -> delete
		{ id: 2, key: 'npm-cache-Linux-X64-lock-b', ref: 'refs/pull/10/merge', size_in_bytes: 100, last_accessed_at: hAgo( 10 ) }, // open PR -> keep
		{ id: 3, key: 'npm-cache-Linux-X64-lock-c', ref: 'refs/pull/20/merge', size_in_bytes: 100, last_accessed_at: hAgo( 0.5 ) }, // closed PR but fresh -> keep
		{ id: 4, key: 'npm-cache-Linux-X64-lock-d', ref: 'refs/heads/main', size_in_bytes: 100, created_at: hAgo( 1 ), last_accessed_at: hAgo( 0.2 ) },
		{ id: 5, key: 'npm-cache-Linux-X64-lock-e', ref: 'refs/heads/main', size_in_bytes: 100, created_at: hAgo( 5 ), last_accessed_at: hAgo( 1 ) },
		{ id: 6, key: 'npm-cache-Linux-X64-lock-f', ref: 'refs/heads/main', size_in_bytes: 100, created_at: hAgo( 10 ), last_accessed_at: hAgo( 3 ) }, // 3rd main lock cache -> delete
		{ id: 8, key: 'npm-cache-Linux-X64-lock-g', ref: 'refs/heads/main', size_in_bytes: 100, created_at: hAgo( 12 ), last_accessed_at: hAgo( 0.5 ) }, // older but accessed recently -> keep
		{ id: 7, key: 'gutenberg-Linux-abc', ref: 'refs/heads/main', size_in_bytes: 43, created_at: hAgo( 50 ), last_accessed_at: hAgo( 1 ) }, // non-npm -> keep
	];

	const { artifactIdsToDelete, cacheIdsToDelete, stats } = planCleanup( {
		artifacts,
		caches,
		openPrNumbers: new Set( [ 10 ] ),
		openBranches: new Set( [ 'feat-a' ] ),
		nowMs,
	} );

	check( artifactIdsToDelete.includes( 102 ), 'superseded open PR preview deleted' );
	check( ! artifactIdsToDelete.includes( 101 ), 'latest open PR preview kept' );
	check( artifactIdsToDelete.includes( 104 ), 'superseded open branch test zip deleted' );
	check( ! artifactIdsToDelete.includes( 103 ), 'latest open branch test zip kept' );
	check( artifactIdsToDelete.includes( 201 ), 'closed PR preview deleted' );
	check( artifactIdsToDelete.includes( 202 ), 'closed PR test zip deleted' );
	check( ! artifactIdsToDelete.includes( 301 ), 'fresh (<2h) artifact on closed PR kept' );
	check( ! artifactIdsToDelete.includes( 401 ), 'release workflow artifact kept' );
	check( ! artifactIdsToDelete.includes( 402 ), 'validation report artifact kept' );
	check( ! artifactIdsToDelete.includes( 403 ), 'non-matching preview-like name kept' );
	check( artifactIdsToDelete.length === 4, `exact artifact delete count (got ${ artifactIdsToDelete.length })` );

	check( cacheIdsToDelete.includes( 1 ), 'closed PR cache deleted' );
	check( ! cacheIdsToDelete.includes( 2 ), 'open PR cache kept' );
	check( ! cacheIdsToDelete.includes( 3 ), 'recently accessed closed PR cache kept (2h safety)' );
	check( ! cacheIdsToDelete.includes( 4 ) && ! cacheIdsToDelete.includes( 5 ), 'newest two main npm caches kept' );
	check( cacheIdsToDelete.includes( 6 ), 'older main npm lock cache deleted' );
	check( ! cacheIdsToDelete.includes( 8 ), 'main lock cache accessed in last 2h kept' );
	check( ! cacheIdsToDelete.includes( 7 ), 'non-npm cache (gutenberg) kept' );
	check( cacheIdsToDelete.length === 2, `exact cache delete count (got ${ cacheIdsToDelete.length })` );

	check( stats.deletedArtifactCount === 4, 'stats report correct deleted artifact count' );

	process.stdout.write( `CI storage cleanup self-tests passed (${ checks } assertions).\n` );
}

function ghJson( path ) {
	return JSON.parse( execFileSync( 'gh', [ 'api', path ], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 } ) );
}

function ghPaginated( path ) {
	// Collect per_page=100 pages.
	const all = [];
	let page = 1;
	const sep = path.includes( '?' ) ? '&' : '?';
	while ( true ) {
		const res = ghJson( `${ path }${ sep }per_page=100&page=${ page }` );
		const arr = Array.isArray( res ) ? res : res.artifacts || res.actions_caches || [];
		all.push( ...arr );
		if ( arr.length < 100 || ( ! Array.isArray( res ) && all.length >= ( res.total_count || all.length ) ) ) {
			break;
		}
		page += 1;
	}
	return all;
}

function ghDelete( path ) {
	execFileSync( 'gh', [ 'api', '-X', 'DELETE', path ], { stdio: 'pipe' } );
}

const GIB = ( n ) => `${ ( n / 1024 ** 3 ).toFixed( 2 ) } GiB`;

function main() {
	const args = process.argv.slice( 2 );
	if ( args.includes( '--self-test' ) ) {
		runSelfTest();
		return;
	}

	const execute = args.includes( '--execute' );
	const repo = process.env.GITHUB_REPOSITORY || DEFAULT_REPO;

	const prs = ghPaginated( `repos/${ repo }/pulls?state=open` );
	const openPrNumbers = new Set( prs.map( ( p ) => p.number ) );
	const openBranches = new Set( prs.map( ( p ) => p.head?.ref ).filter( Boolean ) );

	const artifacts = ghPaginated( `repos/${ repo }/actions/artifacts?state=active` ).filter( ( a ) => ! a.expired );
	const caches = ghPaginated( `repos/${ repo }/actions/caches` );

	const plan = planCleanup( { artifacts, caches, openPrNumbers, openBranches, nowMs: Date.now() } );
	const { stats } = plan;

	const summaryLines = [
		'## CI storage inventory & cleanup',
		'',
		`| Metric | Current | After cleanup (projected) |`,
		`| --- | ---: | ---: |`,
		`| Non-expired artifacts | ${ stats.currentArtifactCount } (${ GIB( stats.currentArtifactBytes ) }) | ${ stats.currentArtifactCount - stats.deletedArtifactCount } (${ GIB( stats.currentArtifactBytes - stats.deletedArtifactBytes ) }) |`,
		`| Actions caches | ${ stats.currentCacheCount } (${ GIB( stats.currentCacheBytes ) }) | ${ stats.currentCacheCount - stats.deletedCacheCount } (${ GIB( stats.currentCacheBytes - stats.deletedCacheBytes ) }) |`,
		'',
		`- Mode: ${ execute ? 'execute' : 'dry-run (no deletions)' }`,
		`- Retained: all open PR latest bundles, all artifacts <2h old, release staging artifacts, and small report JSONs. Releases are never touched.`,
	];

	for ( const line of summaryLines ) {
		process.stdout.write( line + '\n' );
	}
	if ( process.env.GITHUB_STEP_SUMMARY ) {
		appendFileSync( process.env.GITHUB_STEP_SUMMARY, summaryLines.join( '\n' ) + '\n' );
	}

	if ( stats.currentArtifactBytes > ARTIFACT_WARN_BYTES ) {
		process.stdout.write( `::warning::Artifact storage is ${ GIB( stats.currentArtifactBytes ) } (threshold ${ GIB( ARTIFACT_WARN_BYTES ) }). Review retention.\n` );
	}
	if ( stats.currentCacheBytes > CACHE_WARN_BYTES ) {
		process.stdout.write( `::warning::Cache storage is ${ GIB( stats.currentCacheBytes ) } (threshold ${ GIB( CACHE_WARN_BYTES ) }; GitHub evicts caches above 10 GB per repo).\n` );
	}

	if ( ! execute ) {
		return;
	}

	let failures = 0;
	for ( const id of plan.artifactIdsToDelete ) {
		try {
			ghDelete( `repos/${ repo }/actions/artifacts/${ id }` );
		} catch ( err ) {
			const msg = String( err.stderr || err.message );
			// 404 means already expired/deleted concurrently — not a failure.
			if ( msg.includes( '404' ) || msg.includes( 'Not Found' ) ) {
				continue;
			}
			failures += 1;
			process.stdout.write( `::warning::Could not delete artifact ${ id }: ${ msg.slice( 0, 200 ) }\n` );
		}
	}
	for ( const id of plan.cacheIdsToDelete ) {
		try {
			ghDelete( `repos/${ repo }/actions/caches/${ id }` );
		} catch ( err ) {
			const msg = String( err.stderr || err.message );
			if ( msg.includes( '404' ) || msg.includes( 'Not Found' ) ) {
				continue;
			}
			failures += 1;
			process.stdout.write( `::warning::Could not delete cache ${ id }: ${ msg.slice( 0, 200 ) }\n` );
		}
	}

	if ( failures > 0 ) {
		process.stdout.write( `::error::${ failures } cleanup deletion(s) failed.\n` );
		process.exit( 1 );
	}
}

main();
