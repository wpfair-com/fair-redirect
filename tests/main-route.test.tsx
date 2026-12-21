// @vitest-environment jsdom
import {
	act,
	cleanup,
	fireEvent,
	render,
	screen,
	waitFor,
	within,
} from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import type { APIFetchOptions } from '@wordpress/api-fetch';
import { dispatch, select } from '@wordpress/data';
import { store as preferencesStore } from '@wordpress/preferences';
import { store as noticesStore } from '@wordpress/notices';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { stage as Main } from '../routes/main/stage';
import { clearCache } from '../src/patterns';
import { shortUrl } from '../routes/main/trace';
import { ServerExport } from '../routes/main/server-export';
import type { BrokenLink, Redirect } from '../routes/main/api';
import { editUrl } from '../routes/main/links';
import { csvRows, exampleLabel } from '../routes/main/import';
import { codeLabel, originLabel, queryHelp } from '../routes/main/labels';
import { skippedText } from '../routes/main/diagnose';
import { DayChart, fillDays } from '../routes/main/stats';
import { filterNextList, limitsNote } from '../routes/main/redirects';
import { DEFAULTS, toStored } from '../routes/main/settings';
import type { StoredSettings } from '../routes/main/settings';

const ADMIN_URL = '/wp-admin/admin.php?page=wpfair-redirect-wp-admin';

// jsdom has no ResizeObserver; the @wordpress/ui tab list measures itself with one.
globalThis.ResizeObserver ??= class {
	observe() {}
	unobserve() {}
	disconnect() {}
};

const row = ( patch: Partial< Redirect > ): Redirect => ( {
	id: 1,
	source: '/old',
	match_type: 'exact',
	ignore_case: true,
	ignore_slash: true,
	query_mode: 'pass',
	target_type: 'url',
	target: '/new',
	target_id: 0,
	target_url: 'http://example.org/new',
	source_url: 'http://example.org/old',
	target_title: '',
	status_code: 301,
	conditions: [],
	group_name: '',
	note: '',
	enabled: true,
	position: 0,
	starts_at: null,
	ends_at: null,
	max_hits: 0,
	fallback: '',
	target_status: 0,
	target_checked: null,
	rotation: null,
	hits: 12,
	last_hit: '2026-11-03T10:00:00Z',
	origin: 'manual',
	kind: 'redirect',
	nofollow: false,
	created_at: '2026-11-01T10:00:00Z',
	updated_at: '2026-11-01T10:00:00Z',
	...patch,
} );

// A fake wpfair-redirect/v1 and /wp/v2/settings.
let stored: StoredSettings;
let redirects: Redirect[];
// The last redirect a POST created or changed.
let lastUpdate: Partial< Redirect > | undefined;
let posts: { path: string; data: unknown }[];
/** Queries the statistics page sent (#141). */
let statsQueries: URLSearchParams[] = [];
/** The IDs of a query: apiFetch writes ids[] as ids[0], ids[1], WordPress reads both. */
const idsOf = ( query: URLSearchParams ) =>
	[ ...query.entries() ]
		.filter( ( [ key ] ) => key.startsWith( 'ids[' ) )
		.map( ( [ , value ] ) => value );
let keepPrefix: boolean;
/** Prefixes the prefix check refuses, with the reason (#179); null: the check fails. */
let prefixRefusals: Record< string, string > | null;
/** The list of redirects answers with an error (#141). */
let listFails = false;
/** While set, the list of redirects answers only once it resolves (#141). */
let listGate: Promise< void > | null = null;
/** While set, creating a redirect answers only once it resolves (#181). */
let createGate: Promise< void > | null = null;
let tracing: boolean;
let slowApache = false;
let stillActive = false;
// Steps of the link scan the fake has answered (#89).
let linkSteps = 0;
// Only links that pass a redirect: every broken link was fixed.
let onlyRedirectLinks = false;
// The broken link is a missing upload under /wp-content, which wpfair Redirect never redirects (#105).
let protectedLink = false;
// File import (#112): the second batch fails once; the runs the import batches sent.
let failSecondBatch = false;
// The list of earlier file imports fails once, as on a dropped connection (#183).
let failRuns = false;
let runsSent: string[] = [];
// /wp/v2/settings answers 403, as for a user without manage_options.
let settingsDenied = false;
// wpfair-redirect/v1/system-info fails once, as on a dropped connection.
let systemInfoFails = false;
// Every path the page asked for.
let requested: string[] = [];
// The 404 log (#181), and whether its next batch fails.
let errorEntries: Record< string, unknown >[] = [];
let errorBatchFails = false;

const handler = async ( options: APIFetchOptions ) => {
	// apiFetch sends DELETE and PUT as POST with an override header.
	const method =
		( options.headers as Record< string, string > | undefined )?.[
			'X-HTTP-Method-Override'
		] ??
		options.method ??
		'GET';
	const path = ( options.path ?? '' ).replace( /[?&]_locale=user/, '' );
	requested.push( path );
	if ( method !== 'GET' ) {
		posts.push( { path, data: options.data } );
	}
	if ( path.startsWith( '/wp/v2/settings' ) ) {
		if ( settingsDenied ) {
			throw {
				code: 'rest_forbidden',
				message: 'Sorry, you are not allowed to do that.',
				data: { status: 403 },
			};
		}
		if ( method === 'POST' ) {
			const sent = (
				options.data as { wpfair_redirect_settings: StoredSettings }
			 ).wpfair_redirect_settings;
			stored = {
				...sent,
				short_prefix: keepPrefix
					? stored.short_prefix
					: sent.short_prefix,
			};
		}
		return { wpfair_redirect_settings: stored };
	}
	if ( path.startsWith( '/wpfair-redirect/v1/overview' ) ) {
		// Without redirects the site is new: nothing fixed, nothing counted (#206).
		const fresh = ! redirects.length;
		return {
			redirects: redirects.filter( ( r ) => r.kind === 'redirect' )
				.length,
			short: redirects.filter( ( r ) => r.kind === 'short' ).length,
			disabled: 0,
			errors: { open: 7, ignored: 0, fixed: fresh ? 0 : 2 },
			stats: {
				hits: fresh ? 0 : 1234,
				mobile: fresh ? 0 : 600,
				bots: fresh ? 0 : 100,
				short: fresh ? 0 : 99,
				// One hit yesterday and the rest today, so the chart has a singular and a plural day (#206).
				days: fresh
					? []
					: [
							{
								day: utcDay( -1 ),
								hits: 1,
								mobile: 0,
								bots: 0,
							},
							{
								day: utcDay( 0 ),
								hits: 1233,
								mobile: 600,
								bots: 100,
							},
						],
				top: fresh ? [] : [ { id: 1, source: '/old', hits: 1234 } ],
			},
			links: { open: 3, scanned: true },
			settings: { stats: true, log_404: true, check_links: false },
			still_active: stillActive
				? [
						{
							id: 'rank-math',
							label: 'Rank Math',
							redirects: 12,
							imported: 12,
							turn_off:
								'In Rank Math › Dashboard, turn off the module Redirections.',
							turn_off_url: '/wp-admin/admin.php?page=rank-math',
						},
					]
				: [],
		};
	}
	if ( path.startsWith( '/wpfair-redirect/v1/settings/prefix' ) ) {
		const prefix = new URLSearchParams( path.split( '?' )[ 1 ] ).get(
			'prefix'
		);
		if ( ! prefixRefusals ) {
			throw { code: 'internal_server_error', message: 'Check failed.' };
		}
		return { message: prefixRefusals[ prefix ?? '' ] ?? '' };
	}
	if ( path === '/wpfair-redirect/v1/system-info' ) {
		if ( systemInfoFails ) {
			systemInfoFails = false;
			throw { code: 'fetch_error', message: 'You are probably offline.' };
		}
		return { text: 'WordPress: 7.1\nRedirects: 3\n' };
	}
	if ( path.startsWith( '/wpfair-redirect/v1/trace' ) ) {
		if ( method === 'POST' ) {
			tracing = true;
		}
		if ( method === 'DELETE' ) {
			tracing = false;
		}
		return {
			active: tracing,
			until: tracing ? '2026-11-03T10:30:00Z' : null,
			started: tracing ? '2026-11-03T10:00:00Z' : null,
			now: '2026-11-03T10:00:00Z',
			entries: tracing
				? [
						{
							id: 'a',
							time: '2026-11-03T10:00:05Z',
							method: 'GET',
							url: 'http://example.org/old',
							target: 'http://example.org/new',
							code: 301,
							by: 'Some Plugin',
							context: 'front',
							logged_in: false,
							redirect_id: 0,
							origin: {
								type: 'plugin',
								slug: 'some-plugin',
								name: 'Some Plugin',
								file: 'wp-content/plugins/some-plugin/x.php',
								line: 12,
								function: 'go',
							},
							frames: [],
						},
					]
				: [],
		};
	}
	if ( path.startsWith( '/wpfair-redirect/v1/export' ) ) {
		const params = new URLSearchParams( path.split( '?' )[ 1 ] );
		const format = params.get( 'format' );
		if ( slowApache && format === 'htaccess' ) {
			await new Promise( ( resolve ) => setTimeout( resolve, 80 ) );
		}
		return {
			filename: `wpfair-redirect.${ format }`,
			type: 'text/plain',
			// apiFetch writes ids[] as ids[0], ids[1]; WordPress reads both.
			content: `# rules for ${ format } and ${ [ ...params.entries() ]
				.filter( ( [ key ] ) => key.startsWith( 'ids[' ) )
				.map( ( [ , value ] ) => value )
				.join( ',' ) }`,
			count: 1,
			skipped: 1,
			left_out: [
				{
					id: 2,
					source: '/mobile',
					reason: 'It has conditions, and a web server cannot check them.',
				},
			],
		};
	}
	// The file import (#112): the first batch that imports answers with a run, Undo takes it.
	if ( path.startsWith( '/wpfair-redirect/v1/import/file' ) ) {
		// The latest file imports that still have rows (#183).
		if ( ! method || method === 'GET' ) {
			if ( failRuns ) {
				failRuns = false;
				throw {
					code: 'fetch_error',
					message: 'You are probably offline.',
				};
			}
			const runs = [
				...new Set(
					redirects
						.filter( ( r ) =>
							r.origin.startsWith( 'import-file:' )
						)
						.map( ( r ) => r.origin.slice( 12 ) )
				),
			];
			return {
				runs: runs.map( ( run ) => ( {
					run,
					redirect: redirects.filter(
						( r ) =>
							r.origin === `import-file:${ run }` &&
							r.kind === 'redirect'
					).length,
					short: redirects.filter(
						( r ) =>
							r.origin === `import-file:${ run }` &&
							r.kind === 'short'
					).length,
				} ) ),
			};
		}
		if ( method === 'DELETE' ) {
			redirects = redirects.filter(
				( r ) => ! r.origin.startsWith( 'import-file:' )
			);
			return { deleted: 2 };
		}
		const data = options.data as {
			rows: { source: string; target: string; kind?: string }[];
			offset: number;
			dry_run: boolean;
			run?: string;
		};
		const run = data.run ?? '20261111102000-ab12';
		if ( ! data.dry_run ) {
			runsSent.push( data.run ?? '' );
			// The second batch fails once, as on a dropped connection.
			if ( failSecondBatch && data.offset > 0 ) {
				failSecondBatch = false;
				throw {
					code: 'fetch_error',
					message: 'You are probably offline.',
				};
			}
			// What is there already counts as present, like on the server.
			const fresh = data.rows.filter(
				( r ) => ! redirects.some( ( x ) => x.source === r.source )
			);
			redirects = [
				...redirects,
				...fresh.map( ( r, i ) =>
					row( {
						id: 50 + data.offset + i,
						source: r.source,
						target: r.target,
						kind: r.kind === 'short' ? 'short' : 'redirect',
						origin: `import-file:${ run }`,
					} )
				),
			];
			return {
				processed: data.rows.length,
				created: fresh.length,
				exists: data.rows.length - fresh.length,
				skipped: 0,
				reasons: {},
				examples: [],
				run,
			};
		}
		return {
			processed: data.rows.length,
			created: data.rows.length,
			exists: 0,
			skipped: 0,
			reasons: {},
			examples: [],
			...( data.dry_run ? {} : { run } ),
		};
	}
	if ( path.startsWith( '/wpfair-redirect/v1/import/sources' ) ) {
		return [
			{
				id: 'simple-301',
				label: 'Simple 301 Redirects',
				redirects: 3,
				errors: 0,
				imported: 0,
				drops_data: false,
				notes: '',
			},
		];
	}
	if ( path === '/wpfair-redirect/v1/import/simple-301/items' ) {
		const items = ( options.data as { items: unknown[] } ).items;
		return {
			processed: items.length,
			created: items.length,
			exists: 0,
			skipped: 0,
			reasons: {},
			examples: [],
			next: 0,
			done: true,
			total: items.length,
		};
	}
	if ( path === '/wpfair-redirect/v1/import/simple-301' ) {
		const item = ( source: string, status: string ) => ( {
			source,
			target: '/new/',
			code: 301,
			match_type: 'exact',
			kind: 'redirect',
			status,
			reason: '',
			item: status === 'new' ? { source, target: '/new/' } : null,
		} );
		return {
			processed: 3,
			created: 2,
			exists: 1,
			skipped: 0,
			reasons: {},
			examples: [],
			next: 3,
			done: true,
			total: 3,
			items: [
				item( '/one', 'new' ),
				item( '/two', 'new' ),
				item( '/three', 'exists' ),
			],
		};
	}
	if ( path.startsWith( '/wpfair-redirect/v1/health' ) ) {
		return { problems: [], checked_at: '2026-11-03T10:00:00Z' };
	}
	if ( path.startsWith( '/wpfair-redirect/v1/conditions' ) ) {
		return {
			role: {
				label: 'User role',
				operators: [ 'is' ],
				values: { administrator: 'Administrator', editor: 'Editor' },
			},
		};
	}
	// The statistics page (#141): what it asked for, answered with one rotating short link.
	if ( path.startsWith( '/wpfair-redirect/v1/stats?' ) ) {
		statsQueries.push( new URLSearchParams( path.split( '?' )[ 1 ] ) );
		const query = statsQueries[ statsQueries.length - 1 ];
		const today = new Date().toISOString().slice( 0, 10 );
		return {
			from: query.get( 'from' ),
			to: query.get( 'to' ),
			totals: { hits: 5, mobile: 2, bots: 1, links: 1 },
			days: [ { day: today, hits: 5, mobile: 2, bots: 1 } ],
			links: [
				{
					id: 2,
					hits: 5,
					mobile: 2,
					bots: 1,
				},
			],
			breakdown: {
				device: [
					{ value: 'mobile', hits: 3 },
					{ value: 'desktop', hits: 2 },
				],
				browser: [ { value: 'safari', hits: 5 } ],
				country: [
					{ value: 'AT', hits: 4 },
					{ value: 'unknown', hits: 1 },
				],
			},
			sites: [ { host: 'www.google.com', hits: 4 } ],
			pages: [
				{
					host: 'www.google.com',
					path: '/search/results/',
					hits: 3,
				},
				{ host: 'www.google.com', path: '/', hits: 1 },
			],
			direct: 1,
			targets: idsOf( query ).length
				? [
						{ url: 'https://a.example/', weight: 100, hits: 7 },
						{ url: 'https://b.example/', weight: 100, hits: 5 },
					]
				: [],
			enabled: true,
			retention: 365,
		};
	}
	if ( /\/redirects\/\d+\/stats/.test( path ) ) {
		return {
			days: [
				{
					day: new Date().toISOString().slice( 0, 10 ),
					hits: 5,
					mobile: 2,
					bots: 1,
				},
			],
			referrers: [
				{
					host: 'www.google.com',
					hits: 4,
					last_seen: '2026-11-03 10:00:00',
				},
			],
			referred: 4,
			targets: [
				{ url: 'https://a.example/', weight: 100, hits: 7 },
				{ url: 'https://b.example/', weight: 100, hits: 5 },
			],
			breakdown: {
				device: [
					{ value: 'mobile', hits: 3 },
					{ value: 'desktop', hits: 2 },
				],
				browser: [ { value: 'safari', hits: 5 } ],
				country: [
					{ value: 'AT', hits: 4 },
					{ value: 'unknown', hits: 1 },
				],
			},
		};
	}
	if ( path === '/wpfair-redirect/v1/redirects/batch' ) {
		const { action, ids, value } = options.data as {
			action: string;
			ids: number[];
			value?: string;
		};
		redirects = redirects
			.filter( ( r ) => action !== 'delete' || ! ids.includes( r.id ) )
			.map( ( r ) => {
				if ( ! ids.includes( r.id ) ) {
					return r;
				}
				if ( action === 'group' ) {
					return { ...r, group_name: value ?? '' };
				}
				return action === 'enable' || action === 'disable'
					? { ...r, enabled: action === 'enable' }
					: r;
			} );
		return { changed: ids.length };
	}
	if ( path.startsWith( '/wpfair-redirect/v1/redirects' ) ) {
		if ( method === 'PUT' ) {
			lastUpdate = options.data as Partial< Redirect >;
			// A further target without https:// is refused with its position and the fix (#104).
			if (
				lastUpdate.rotation?.targets[ 0 ]?.url === 'second.example/x'
			) {
				throw {
					code: 'wpfair_redirect_target_invalid',
					message:
						'This looks like the address of a site. Did you mean https://second.example/x?',
					data: {
						status: 400,
						field: 'rotation',
						index: 0,
						suggestion: 'https://second.example/x',
					},
				};
			}
			const id = Number( path.split( '/' ).pop() );
			const changed = row( {
				...redirects.find( ( r ) => r.id === id ),
				...lastUpdate,
			} );
			redirects = redirects.map( ( r ) => ( r.id === id ? changed : r ) );
			return changed;
		}
		if ( method === 'POST' ) {
			const data = options.data as Partial< Redirect >;
			lastUpdate = data;
			if ( createGate ) {
				await createGate;
			}
			// The server refuses an address without https:// and offers the fix (#104).
			if ( data.target === 'example.com/x' ) {
				throw {
					code: 'wpfair_redirect_target_invalid',
					message:
						'This looks like the address of a site. Did you mean https://example.com/x?',
					data: {
						status: 400,
						field: 'target',
						suggestion: 'https://example.com/x',
					},
				};
			}
			// One redirect per source: the server names the existing one and sends its ID (#181).
			const same = redirects.find(
				( r ) => r.kind === data.kind && r.source === data.source
			);
			if ( same && data.source === '/old' ) {
				throw {
					code: 'wpfair_redirect_duplicate',
					message: `A redirect for this source already exists (ID ${ same.id }). Edit that one or change the source.`,
					data: { status: 409, id: same.id },
				};
			}
			const created = row( {
				...data,
				id: redirects.length + 10,
				hits: 0,
				last_hit: null,
				// A path of this site that does not exist: saved with a warning (#104).
				...( data.target === 'Bananenbrot'
					? {
							target: '/Bananenbrot',
							target_warning:
								'Saved, but /Bananenbrot does not exist on this site.',
						}
					: {} ),
			} );
			redirects = [ created, ...redirects ];
			return created;
		}
		if ( listGate ) {
			await listGate;
		}
		if ( listFails ) {
			throw { code: 'error', message: 'The list is not available.' };
		}
		const kind = new URLSearchParams( path.split( '?' )[ 1 ] ).get(
			'kind'
		);
		return redirects.filter( ( r ) => r.kind === kind );
	}
	if ( path.startsWith( '/wp/v2/search' ) ) {
		return [
			{ id: 42, title: 'Contact', url: 'http://example.org/contact/' },
		];
	}
	if ( path === '/wpfair-redirect/v1/404s/batch' ) {
		if ( errorBatchFails ) {
			errorBatchFails = false;
			throw { code: 'error', message: 'The log could not be changed.' };
		}
		return { changed: ( options.data as { ids: number[] } ).ids.length };
	}
	if ( path.startsWith( '/wpfair-redirect/v1/404s?' ) ) {
		return errorEntries;
	}
	if ( path === '/wpfair-redirect/v1/links/batch' ) {
		const { action, ids } = options.data as {
			action: string;
			ids: number[];
		};
		// Redirect creates one redirect and closes one 404 log entry (#223). Ignore changes every link to the
		// URL: it is in 3 posts.
		if ( action === 'redirect' ) {
			return { changed: 1, created: [ 77 ], fixed: [ 31 ], errors: [] };
		}
		return { changed: action === 'ignore' ? 3 : ids.length, remaining: [] };
	}
	if ( path.startsWith( '/wpfair-redirect/v1/test' ) ) {
		// A redirect that exists but is turned off, and a short link that ended (#223).
		return {
			steps: [],
			final: 'http://example.org/summer-sale',
			result: 'none',
			exists: false,
			skipped: [
				{
					id: 4,
					source: '/summer-sale',
					kind: 'redirect',
					reason: 'off',
					date: '',
					max_hits: 0,
				},
				{
					id: 5,
					source: '/go/sale',
					kind: 'short',
					reason: 'limit',
					date: '',
					max_hits: 100,
				},
			],
		};
	}
	if ( path === '/wpfair-redirect/v1/links/scan' ) {
		linkSteps++;
		// The first step reads the content, the second checks and ends.
		return {
			phase: linkSteps === 1 ? 'posts' : 'done',
			running: linkSteps === 1,
			started: '2026-11-09T10:00:00Z',
			finished: linkSteps === 1 ? null : '2026-11-09T10:00:05Z',
			external: false,
			local: false,
			scanned: 3,
			checked: linkSteps === 1 ? 0 : 4,
			remaining: 0,
		};
	}
	if ( path === '/wpfair-redirect/v1/links' ) {
		const done = linkSteps > 1;
		return {
			items: ( done
				? [
						{
							id: 5,
							url: protectedLink
								? 'http://example.org/wp-content/uploads/old.jpg'
								: 'http://example.org/lost-page/',
							internal: true,
							redirectable: ! protectedLink,
							kind: protectedLink ? 'image' : 'link',
							text: protectedLink
								? 'Team photo'
								: 'our price list',
							field: '',
							status: 404,
							problem: 'broken',
							location: '',
							checked: '2026-11-09T10:00:05Z',
							ignored: false,
							found_in: {
								type: 'post',
								id: 1,
								title: 'Hello world',
								edit_url:
									'/wp-admin/post.php?post=1&action=edit',
								view_url: 'http://example.org/hello-world/',
							},
						},
						{
							// A link that passes a redirect, e.g. after "Redirect": not under the default filter.
							id: 6,
							url: 'http://example.org/moved-page/',
							internal: true,
							redirectable: true,
							kind: 'link',
							status: 301,
							problem: 'redirect',
							location: 'http://example.org/new-page/',
							checked: '2026-11-09T10:00:05Z',
							ignored: false,
							found_in: {
								type: 'post',
								id: 1,
								title: 'Hello world',
								edit_url:
									'/wp-admin/post.php?post=1&action=edit',
								view_url: 'http://example.org/hello-world/',
							},
						},
					]
				: []
			).filter(
				( item ) => ! onlyRedirectLinks || item.problem === 'redirect'
			),
			summary: {
				links: done ? 4 : 0,
				urls: done ? 4 : 0,
				unchecked: done ? 1 : 0,
				external_unchecked: done ? 1 : 0,
				external_pending: done ? 2 : 0,
			},
			state: {
				phase: done ? 'done' : 'idle',
				running: false,
				started: null,
				finished: null,
				external: false,
				local: false,
				scanned: 0,
				checked: 0,
			},
		};
	}
	return [];
};

const snackbars = () =>
	select( noticesStore )
		.getNotices()
		.map( ( notice ) => notice.content );

/** Y-m-d of today plus `offset` days in UTC, as the statistics store days. */
function utcDay( offset: number ) {
	const date = new Date();
	date.setUTCDate( date.getUTCDate() + offset );
	return date.toISOString().slice( 0, 10 );
}

const open = ( tab: string ) => {
	window.history.replaceState( null, '', `${ ADMIN_URL }&tab=${ tab }` );
	render( <Main /> );
};

beforeEach( () => {
	clearCache();
	// The first-visit tour (#139) covers the page; its own tests turn it back on.
	dispatch( preferencesStore ).set( 'wpfair-redirect', 'tour-main', true );
	stored = toStored( DEFAULTS );
	settingsDenied = false;
	lastUpdate = undefined;
	errorEntries = [];
	errorBatchFails = false;
	redirects = [
		row( {} ),
		row( {
			id: 2,
			kind: 'short',
			source: '/go/partner',
			target: 'https://example.com/?ref=1',
			target_url: 'https://example.com/?ref=1',
			status_code: 307,
			hits: 99,
		} ),
	];
	posts = [];
	statsQueries = [];
	keepPrefix = false;
	prefixRefusals = {
		shop: 'The prefix /shop/ is the URL of a page of this site, so short links would hide it. Choose another prefix.',
		'wp-admin':
			'WordPress uses /wp-admin itself, so wpfair Redirect cannot redirect it. Choose another prefix.',
	};
	listFails = false;
	listGate = null;
	createGate = null;
	tracing = false;
	linkSteps = 0;
	onlyRedirectLinks = false;
	failSecondBatch = false;
	failRuns = false;
	runsSent = [];
	protectedLink = false;
	systemInfoFails = false;
	requested = [];
	// `loadAll` asks with `parse: false` for the response itself, as apiFetch's fetch handler gives it.
	apiFetch.setFetchHandler( async ( options ) =>
		options.parse === false
			? new Response( JSON.stringify( await handler( options ) ) )
			: handler( options )
	);
} );
afterEach( cleanup );

/** Chooses an option of an open `@wordpress/ui` select, which reacts to the pointer, not to a bare click. */
function pick( option: HTMLElement ) {
	fireEvent.pointerDown( option );
	fireEvent.mouseDown( option );
	fireEvent.pointerUp( option );
	fireEvent.mouseUp( option );
	fireEvent.click( option );
}

test( 'the overview shows the numbers of the site', async () => {
	open( 'overview' );
	expect(
		( await screen.findAllByText( /^1[,.]234$/ ) ).length
	).toBeGreaterThan( 0 );
	expect( screen.getByText( '7' ) ).toBeTruthy();
	expect( screen.queryByText( /Redirects are being traced/ ) ).toBeNull();
	// One card per main function in the order of the tabs, each a link to its tab; no hits card.
	const cards = screen
		.getAllByRole( 'link' )
		.filter( ( link ) => link.classList.contains( 'fair-stat-link' ) );
	expect(
		cards.map( ( card ) =>
			new URL( card.getAttribute( 'href' )! ).searchParams.get( 'tab' )
		)
	).toEqual( [ 'redirects', 'errors', 'broken-links', 'links' ] );
	expect( cards[ 2 ].textContent ).toContain(
		'Broken links3The weekly scan is off'
	);
	expect( screen.queryByText( 'Hits in 30 days' ) ).toBeNull();
	fireEvent.click( cards[ 1 ] );
	expect( new URL( window.location.href ).searchParams.get( 'tab' ) ).toBe(
		'errors'
	);
} );

test( 'the overview names hits and clicks together, without a space before the percent sign (#206)', async () => {
	open( 'overview' );
	expect(
		( await screen.findAllByText( 'Hits and clicks per day' ) ).length
	).toBeGreaterThan( 0 );
	expect(
		screen.getByText(
			/^1[,.]234 hits and clicks in 30 days, 49% mobile, 8% bots, counted without IP addresses or cookies\.$/
		)
	).toBeTruthy();
	// The chart under it says the same: legend, the tip of each day (singular and plural) and the table for screen readers.
	expect(
		screen.getByText( /^1[,.]234 hits and clicks in the last 30 days$/ )
	).toBeTruthy();
	expect( screen.getByText( '1 hit or click' ) ).toBeTruthy();
	expect( screen.getByText( /^1[,.]233 hits and clicks$/ ) ).toBeTruthy();
	const table = document.querySelector(
		'.fair-chart table'
	) as HTMLTableElement;
	expect( table.caption?.textContent ).toBe( 'Hits and clicks per day' );
	expect(
		[ ...table.querySelectorAll( 'th' ) ].map( ( th ) => th.textContent )
	).toEqual( [ 'Day', 'Hits and clicks', 'Bots' ] );
	expect( screen.queryByText( /\bhits? in the last 30 days$/ ) ).toBeNull();
	expect(
		screen.getByText(
			'The redirects and short links with the most hits and clicks.'
		)
	).toBeTruthy();
	// Cards with something to say keep their line; the Short links card keeps "clicks".
	expect( screen.getByText( 'All active' ) ).toBeTruthy();
	expect( screen.getByText( '2 fixed' ) ).toBeTruthy();
	expect( screen.getByText( '99 clicks in 30 days' ) ).toBeTruthy();
} );

test( 'on a new site the overview has one action, Create redirect, and no empty hint lines (#206)', async () => {
	redirects = [];
	open( 'overview' );
	expect( await screen.findByText( 'No redirects yet.' ) ).toBeTruthy();
	expect( screen.getByText( 'Create the first redirect.' ) ).toBeTruthy();
	expect(
		screen.queryByRole( 'button', { name: 'Import redirects' } )
	).toBeNull();
	// The value stays, a line that would say "0" or "All active" of nothing goes.
	expect( screen.queryByText( 'All active' ) ).toBeNull();
	expect( screen.queryByText( /fixed$/ ) ).toBeNull();
	expect( screen.queryByText( /clicks? in 30 days$/ ) ).toBeNull();
	expect( screen.getByText( 'The weekly scan is off' ) ).toBeTruthy();
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Create redirect' } )
	);
	const url = new URL( window.location.href );
	expect( url.searchParams.get( 'tab' ) ).toBe( 'redirects' );
	expect( url.hash ).toBe( '#quick-add' );
	const source = await screen.findByRole( 'textbox', { name: 'Source' } );
	await waitFor( () =>
		expect( source.ownerDocument.activeElement ).toBe( source )
	);
} );

test( 'on phones a link to the quick add opens its form and focuses the first field (#206)', async () => {
	const own = window.matchMedia;
	window.matchMedia = ( query: string ) =>
		( {
			matches: query === '(max-width: 599px)',
			media: query,
			addEventListener: () => {},
			removeEventListener: () => {},
		} ) as unknown as MediaQueryList;
	try {
		window.history.replaceState(
			null,
			'',
			`${ ADMIN_URL }&tab=redirects#quick-add`
		);
		render( <Main /> );
		const source = await screen.findByRole( 'textbox', { name: 'Source' } );
		await waitFor( () =>
			expect( source.ownerDocument.activeElement ).toBe( source )
		);
	} finally {
		window.matchMedia = own;
	}
} );

test( 'the tools tab has one group per tool in a fixed order and lists them on the left', async () => {
	open( 'tools' );
	const titles = [
		'Trace redirects',
		'Test URL',
		'Health check',
		'Import from plugins',
		'Import from file',
		'Export',
	];
	const nav = await screen.findByRole( 'navigation', { name: 'Sections' } );
	expect(
		[ ...nav.querySelectorAll( 'a' ) ].map( ( a ) => a.textContent )
	).toEqual( titles );
	expect(
		[
			...document.querySelectorAll< HTMLElement >(
				'[data-fair-settings-group]'
			),
		].map( ( group ) => group.id )
	).toEqual( [
		'trace-redirects',
		'test-url',
		'health-check',
		'import-from-plugins',
		'import-from-file',
		'export',
	] );
	expect( screen.queryByText( 'Troubleshoot' ) ).toBeNull();
	expect( screen.queryByText( 'Import and export' ) ).toBeNull();
	expect(
		document.querySelector( '.fair-plugin__panel--narrow' )
	).toBeTruthy();
} );

test( 'the tools tab has the trace, the check and the import', async () => {
	open( 'tools' );
	expect(
		await screen.findByText( 'No loops, chains or broken targets found.' )
	).toBeTruthy();
	fireEvent.click(
		await screen.findByRole( 'button', { name: 'Start trace' } )
	);
	expect(
		await screen.findByText( /Tracing redirects, 30 minutes left/ )
	).toBeTruthy();
	expect( await screen.findByText( 'Some Plugin' ) ).toBeTruthy();
	expect(
		screen.getAllByText( /Tracing redirects, 30 min/ ).length
	).toBeGreaterThan( 0 );
	fireEvent.click( screen.getByRole( 'button', { name: 'Stop trace' } ) );
	await waitFor( () =>
		expect(
			screen.queryByText( /Tracing redirects, 30 minutes/ )
		).toBeNull()
	);
} );

test( 'on phones a tap on a traced request opens its details, in the list layout too', async () => {
	const own = window.matchMedia;
	window.matchMedia = ( query: string ) =>
		( {
			matches: query === '(max-width: 599px)',
			media: query,
			addEventListener: () => {},
			removeEventListener: () => {},
		} ) as unknown as MediaQueryList;
	try {
		open( 'tools' );
		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Start trace' } )
		);
		expect( await screen.findByText( 'Some Plugin' ) ).toBeTruthy();
		expect(
			document.querySelector( '.fair-list .dataviews-view-list' )
		).toBeTruthy();
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
		fireEvent.click( screen.getByRole( 'button', { name: /\/old$/ } ) );
		const details = await screen.findByRole( 'dialog' );
		expect( within( details ).getByText( 'Redirect' ) ).toBeTruthy();
	} finally {
		window.matchMedia = own;
	}
} );

test( 'on phones the quick add of Short links is one button that opens the form (boilerplate #194)', async () => {
	const own = window.matchMedia;
	window.matchMedia = ( query: string ) =>
		( {
			matches: query === '(max-width: 599px)',
			media: query,
			addEventListener: () => {},
			removeEventListener: () => {},
		} ) as unknown as MediaQueryList;
	try {
		open( 'links' );
		expect( await screen.findByText( '/go/partner' ) ).toBeTruthy();
		expect( screen.queryByRole( 'textbox', { name: 'Name' } ) ).toBeNull();
		const button = screen.getByRole( 'button', { name: 'Quick add' } );
		expect( button.getAttribute( 'aria-expanded' ) ).toBe( 'false' );
		fireEvent.click( button );
		const name = screen.getByRole( 'textbox', { name: 'Name' } );
		await waitFor( () =>
			expect( name.ownerDocument.activeElement ).toBe( name )
		);
		expect(
			screen.getByRole( 'textbox', { name: 'Target URL' } )
		).toBeTruthy();
	} finally {
		window.matchMedia = own;
	}
} );

test( 'the redirects tab lists redirects and adds one with the quick form', async () => {
	open( 'redirects' );
	expect( await screen.findByText( '/old' ) ).toBeTruthy();
	expect( screen.queryByText( /go\/partner/ ) ).toBeNull();
	const form = screen
		.getByRole( 'button', { name: 'Quick add' } )
		.closest( 'form' ) as HTMLFormElement;
	// "Default" is an option of its own and names the code from the settings.
	expect( await within( form ).findByText( 'Default (301)' ) ).toBeTruthy();
	fireEvent.change(
		within( form ).getByRole( 'textbox', { name: 'Source' } ),
		{
			target: { value: '/older' },
		}
	);
	fireEvent.change(
		within( form ).getByRole( 'textbox', { name: 'Target URL' } ),
		{
			target: { value: '/newer' },
		}
	);
	// Another code first, then back to "Default": the request carries no code, so the setting applies.
	const code = within( form ).getByRole( 'combobox', {
		name: 'Status code',
	} );
	fireEvent.click( code );
	pick( await screen.findByRole( 'option', { name: /^302/ } ) );
	await waitFor( () => expect( code.textContent ).toContain( '302' ) );
	fireEvent.click( code );
	pick( await screen.findByRole( 'option', { name: 'Default (301)' } ) );
	await waitFor( () =>
		expect( code.textContent ).toContain( 'Default (301)' )
	);
	fireEvent.submit( form );
	expect( await screen.findByText( '/older' ) ).toBeTruthy();
	expect( posts[ 0 ].data ).toMatchObject( {
		kind: 'redirect',
		source: '/older',
		target: '/newer',
	} );
	expect( posts[ 0 ].data ).not.toHaveProperty( 'status_code' );
	expect( snackbars() ).toContain( '1 redirect created.' );
} );

test( 'the drawer only edits; its statistics open in a new browser tab (#141)', async () => {
	open( 'links' );
	await screen.findByText( /\/go\/partner/ );
	fireEvent.click(
		screen.getAllByRole( 'button', { name: '/go/partner' } )[ 0 ]
	);
	await screen.findByText( 'Edit short link' );
	expect( screen.queryByText( 'Where visitors came from' ) ).toBeNull();
	const link = screen.getByRole( 'link', { name: /^Open statistics/ } );
	// A new browser tab, so the drawer and its unsaved changes stay.
	expect( link.getAttribute( 'target' ) ).toBe( '_blank' );
	const url = new URL( link.getAttribute( 'href' )! );
	expect( url.searchParams.get( 'page' ) ).toBe( 'wpfair-redirect-wp-admin' );
	expect( url.searchParams.get( 'tab' ) ).toBe( 'statistics' );
	expect( url.searchParams.get( 'kind' ) ).toBe( 'links' );
	expect( url.searchParams.get( 'link' ) ).toBe( '2' );
} );

test( 'the total in the list is a link to the statistics of the row, with a 30-day chart (#141)', async () => {
	redirects = [
		row( {
			id: 2,
			kind: 'short',
			source: '/go/partner',
			hits: 99,
			spark: [ ...Array( 29 ).fill( 0 ), 5 ],
		} ),
		row( {
			id: 3,
			kind: 'short',
			source: '/go/quiet',
			hits: 0,
			spark: [],
			group_name: 'Partners',
		} ),
	];
	open( 'links' );
	const total = await screen.findByRole( 'link', {
		name: '99 clicks of /go/partner, open statistics',
	} );
	expect(
		new URL( total.getAttribute( 'href' )! ).searchParams.get( 'link' )
	).toBe( '2' );
	expect( total.querySelector( 'polyline' ) ).toBeTruthy();
	const quiet = screen.getByRole( 'link', {
		name: '0 clicks of /go/quiet, open statistics',
	} );
	expect( quiet.querySelector( 'svg' ) ).toBeNull();
	// A click switches to the Statistics tab on this page, without a reload, on that link; a group chosen
	// there before does not narrow it.
	const url = new URL( window.location.href );
	url.searchParams.set( 'group', 'Partners' );
	window.history.replaceState( null, '', url );
	fireEvent.click( total );
	await waitFor( () =>
		expect(
			screen.getByRole( 'tab', { name: 'Statistics', selected: true } )
		).toBeTruthy()
	);
	await waitFor( () => expect( statsQueries.length ).toBeGreaterThan( 0 ) );
	expect( idsOf( statsQueries[ statsQueries.length - 1 ] ) ).toEqual( [
		'2',
	] );
	expect( statsQueries[ statsQueries.length - 1 ].get( 'group' ) ).toBeNull();
} );

test( 'the statistics page opens on one link and shows its days, devices, sources and targets (#141)', async () => {
	window.history.replaceState(
		null,
		'',
		'/wp-admin/admin.php?page=wpfair-redirect-wp-admin&tab=statistics&kind=links&link=2'
	);
	render( <Main /> );
	expect(
		( await screen.findAllByText( 'Clicks per day' ) ).length
	).toBeGreaterThan( 0 );
	expect( screen.getByText( '5 clicks in this period' ) ).toBeTruthy();
	expect( statsQueries[ 0 ].get( 'kind' ) ).toBe( 'short' );
	expect( idsOf( statsQueries[ 0 ] ) ).toEqual( [ '2' ] );
	// 30 days up to today, UTC like the stored days.
	expect( statsQueries[ 0 ].get( 'to' ) ).toBe(
		new Date().toISOString().slice( 0, 10 )
	);
	expect(
		await screen.findByText( 'Showing only /go/partner.' )
	).toBeTruthy();
	expect( screen.getByText( 'Clicks per target' ) ).toBeTruthy();
	expect( screen.getByText( 'https://b.example/' ) ).toBeTruthy();
	expect( screen.getByText( 'Safari' ) ).toBeTruthy();
	expect( screen.getByText( 'Austria' ) ).toBeTruthy();
	// Sites and pages of the period (#155): the page links to itself, in a new tab.
	expect( screen.getAllByText( 'www.google.com' ).length ).toBeGreaterThan(
		0
	);
	const page = screen.getByRole( 'link', {
		name: /www\.google\.com\/search\/results\//,
	} );
	expect( page.getAttribute( 'href' ) ).toBe(
		'https://www.google.com/search/results/'
	);
	expect( page.getAttribute( 'target' ) ).toBe( '_blank' );
	expect( screen.getByText( 'Direct or unknown' ) ).toBeTruthy();
	// Back to every short link: no ID in the query, none in the URL, the list of links shows.
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Show all short links' } )
	);
	await waitFor( () =>
		expect( idsOf( statsQueries[ statsQueries.length - 1 ] ) ).toEqual( [] )
	);
	expect(
		new URLSearchParams( window.location.search ).get( 'link' )
	).toBeNull();
	expect( await screen.findByText( 'Short links used' ) ).toBeTruthy();
} );

test( 'a link of the other tab is dropped before anything is asked; a failed list can be tried again (#141)', async () => {
	// The URL still names short link 2 after switching to Redirects.
	window.history.replaceState(
		null,
		'',
		'/wp-admin/admin.php?page=wpfair-redirect-wp-admin&tab=statistics&kind=redirects&link=2'
	);
	let release: () => void = () => {};
	listGate = new Promise( ( resolve ) => ( release = resolve ) );
	render( <Main /> );
	// A period chosen while the list still loads stays when the stale link goes; nothing is asked before.
	fireEvent.click( screen.getByRole( 'combobox', { name: 'Period' } ) );
	pick( await screen.findByRole( 'option', { name: 'Last 7 days' } ) );
	expect( statsQueries ).toEqual( [] );
	act( () => release() );
	await waitFor( () => expect( statsQueries.length ).toBeGreaterThan( 0 ) );
	expect( statsQueries.map( ( q ) => q.get( 'kind' ) ) ).toEqual( [
		'redirect',
	] );
	expect(
		new URLSearchParams( window.location.search ).get( 'period' )
	).toBe( '7' );
	const seven = new Date();
	seven.setUTCDate( seven.getUTCDate() - 6 );
	expect( statsQueries[ 0 ].get( 'from' ) ).toBe(
		seven.toISOString().slice( 0, 10 )
	);
	expect( idsOf( statsQueries[ 0 ] ) ).toEqual( [] );
	expect(
		new URLSearchParams( window.location.search ).get( 'link' )
	).toBeNull();
	cleanup();
	listFails = true;
	window.history.replaceState(
		null,
		'',
		'/wp-admin/admin.php?page=wpfair-redirect-wp-admin&tab=statistics&kind=links'
	);
	render( <Main /> );
	expect(
		await screen.findByText( 'The list is not available.' )
	).toBeTruthy();
	expect( screen.queryByText( 'No short links yet' ) ).toBeNull();
	listFails = false;
	fireEvent.click( screen.getByRole( 'button', { name: 'Try again' } ) );
	await waitFor( () =>
		expect( screen.queryByText( 'The list is not available.' ) ).toBeNull()
	);
} );

test( 'the redirects tab asks for redirects, last month and a custom range (#141)', async () => {
	window.history.replaceState(
		null,
		'',
		'/wp-admin/admin.php?page=wpfair-redirect-wp-admin&tab=statistics&kind=redirects&period=month'
	);
	render( <Main /> );
	expect(
		( await screen.findAllByText( 'Hits per day' ) ).length
	).toBeGreaterThan( 0 );
	const query = statsQueries[ statsQueries.length - 1 ];
	expect( query.get( 'kind' ) ).toBe( 'redirect' );
	const today = new Date();
	const first = new Date(
		Date.UTC( today.getUTCFullYear(), today.getUTCMonth() - 1, 1 )
	);
	const last = new Date(
		Date.UTC( today.getUTCFullYear(), today.getUTCMonth(), 0 )
	);
	expect( [ query.get( 'from' ), query.get( 'to' ) ] ).toEqual( [
		first.toISOString().slice( 0, 10 ),
		last.toISOString().slice( 0, 10 ),
	] );
	cleanup();
	window.history.replaceState(
		null,
		'',
		'/wp-admin/admin.php?page=wpfair-redirect-wp-admin&tab=statistics&kind=redirects&period=custom&from=2026-03-01&to=2026-02-01'
	);
	const asked = statsQueries.length;
	render( <Main /> );
	expect(
		await screen.findByText(
			'The date range is not valid. Choose a start day before the end day.'
		)
	).toBeTruthy();
	expect( statsQueries.length ).toBe( asked );
} );

test( 'a short link gets further targets in the drawer', async () => {
	open( 'links' );
	await screen.findByText( /\/go\/partner/ );
	fireEvent.click(
		screen.getAllByRole( 'button', { name: '/go/partner' } )[ 0 ]
	);
	await screen.findByText( 'Edit short link' );
	fireEvent.click(
		screen.getByRole( 'switch', { name: 'Rotate between several targets' } )
	);
	fireEvent.change( screen.getByRole( 'textbox', { name: 'Target 2' } ), {
		target: { value: 'https://second.example/' },
	} );
	fireEvent.change( screen.getByRole( 'spinbutton', { name: 'Weight' } ), {
		target: { value: '300' },
	} );
	fireEvent.click( screen.getByRole( 'button', { name: 'Save changes' } ) );
	await waitFor( () =>
		expect( lastUpdate?.rotation ).toEqual( {
			mode: 'random',
			weight: 100,
			targets: [ { url: 'https://second.example/', weight: 300 } ],
		} )
	);
} );

test( 'settings: an invalid number blocks saving, a valid one is stored as a number', async () => {
	open( 'settings' );
	const days = ( await screen.findByRole( 'spinbutton', {
		name: 'Keep entries for (days)',
	} ) ) as HTMLInputElement;
	fireEvent.change( days, { target: { value: '0' } } );
	expect(
		await screen.findAllByText( 'Enter a whole number from 1 to 3650.' )
	).toBeTruthy();
	// The save bar names the setting that holds Save back (boilerplate #194).
	const bar = () =>
		document.querySelector( '.fair-savebar [role="status"]' )?.textContent;
	expect( bar() ).toBe(
		'Fix “Keep entries for (days)” to save your changes.'
	);
	const save = screen.getByRole( 'button', { name: 'Save changes' } );
	expect(
		save.hasAttribute( 'disabled' ) ||
			save.getAttribute( 'aria-disabled' ) === 'true'
	).toBe( true );
	// The first setting with an error in the order of the tab: the prefix comes before the statistics.
	fireEvent.change( days, { target: { value: '90' } } );
	fireEvent.change( screen.getByRole( 'textbox', { name: 'Prefix' } ), {
		target: { value: 'Go Links' },
	} );
	fireEvent.change(
		screen.getByRole( 'spinbutton', {
			name: 'Keep statistics for (days)',
		} ),
		{ target: { value: '0' } }
	);
	expect( bar() ).toBe( 'Fix “Prefix” to save your changes.' );
	fireEvent.change( screen.getByRole( 'textbox', { name: 'Prefix' } ), {
		target: { value: stored.short_prefix },
	} );
	fireEvent.change(
		screen.getByRole( 'spinbutton', {
			name: 'Keep statistics for (days)',
		} ),
		{ target: { value: String( stored.stats_days ) } }
	);
	expect( bar() ).not.toMatch( /^Fix/ );
	fireEvent.click( screen.getByRole( 'button', { name: 'Save changes' } ) );
	await waitFor( () => expect( stored.log_days ).toBe( 90 ) );
	expect( snackbars() ).toContain( 'Settings saved.' );
} );

test( 'settings: a prefix that hides a page or WordPress uses is refused before the move is asked (#179)', async () => {
	open( 'settings' );
	const prefix = await screen.findByRole( 'textbox', { name: 'Prefix' } );
	const save = screen.getByRole( 'button', { name: 'Save changes' } );
	for ( const [ value, message ] of [
		[ 'shop', /The prefix \/shop\/ is the URL of a page/ ],
		[ 'wp-admin', /WordPress uses \/wp-admin itself/ ],
	] as const ) {
		fireEvent.change( prefix, { target: { value } } );
		fireEvent.click( save );
		expect( await screen.findByText( message ) ).toBeTruthy();
		expect( prefix.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( screen.queryByRole( 'alertdialog' ) ).toBeNull();
	}
	expect( posts ).toEqual( [] );
	// Another prefix clears the message.
	fireEvent.change( prefix, { target: { value: 'links' } } );
	expect( screen.queryByText( /WordPress uses/ ) ).toBeNull();
} );

test( 'settings: a refused prefix is checked again once the conflict is gone (#179)', async () => {
	open( 'settings' );
	const prefix = await screen.findByRole( 'textbox', { name: 'Prefix' } );
	const save = screen.getByRole( 'button', { name: 'Save changes' } );
	fireEvent.change( prefix, { target: { value: 'shop' } } );
	fireEvent.click( save );
	expect( await screen.findByText( /is the URL of a page/ ) ).toBeTruthy();
	// The page is renamed in another tab; the user types the prefix again and saves.
	delete prefixRefusals!.shop;
	fireEvent.change( prefix, { target: { value: 'sho' } } );
	fireEvent.change( prefix, { target: { value: 'shop' } } );
	expect( screen.queryByText( /is the URL of a page/ ) ).toBeNull();
	expect( prefix.getAttribute( 'aria-invalid' ) ).not.toBe( 'true' );
	fireEvent.click( save );
	expect( await screen.findByRole( 'alertdialog' ) ).toBeTruthy();
} );

test( 'settings: a failed prefix check saves nothing and offers a retry (#179)', async () => {
	prefixRefusals = null;
	open( 'settings' );
	const prefix = await screen.findByRole( 'textbox', { name: 'Prefix' } );
	fireEvent.change( prefix, { target: { value: 'wp-admin' } } );
	fireEvent.click( screen.getByRole( 'button', { name: 'Save changes' } ) );
	expect(
		await screen.findByText(
			'The new prefix could not be checked, so nothing was saved.'
		)
	).toBeTruthy();
	expect( screen.queryByRole( 'alertdialog' ) ).toBeNull();
	expect( screen.queryByText( /is the URL of a page/ ) ).toBeNull();
	expect( stored.short_prefix ).toBe( 'go' );
	expect( posts ).toEqual( [] );
	// The retry asks again; now the check answers with the real reason.
	prefixRefusals = {
		'wp-admin':
			'WordPress uses /wp-admin itself, so wpfair Redirect cannot redirect it. Choose another prefix.',
	};
	fireEvent.click( screen.getByRole( 'button', { name: 'Try again' } ) );
	expect(
		await screen.findByText( /WordPress uses \/wp-admin itself/ )
	).toBeTruthy();
	expect(
		screen.queryByText(
			'The new prefix could not be checked, so nothing was saved.'
		)
	).toBeNull();
} );

test( 'settings: a prefix the save still refuses is reported', async () => {
	keepPrefix = true;
	open( 'settings' );
	const prefix = await screen.findByRole( 'textbox', { name: 'Prefix' } );
	fireEvent.change( prefix, { target: { value: 'taken' } } );
	fireEvent.click( screen.getByRole( 'button', { name: 'Save changes' } ) );
	// Asked first (#106); refused afterwards, so no redirect for the old links is made.
	const dialog = await screen.findByRole( 'alertdialog' );
	fireEvent.click(
		within( dialog ).getByRole( 'button', { name: 'Move short links' } )
	);
	expect(
		await screen.findByText( /The prefix \/taken\/ is the URL of a page/ )
	).toBeTruthy();
	expect(
		posts.some( ( p ) => p.path === '/wpfair-redirect/v1/redirects' )
	).toBe( false );
} );

test( 'settings: a new prefix asks first and redirects the old links (#106)', async () => {
	open( 'settings' );
	const prefix = ( await screen.findByRole( 'textbox', {
		name: 'Prefix',
	} ) ) as HTMLInputElement;
	fireEvent.change( prefix, { target: { value: 'link' } } );
	fireEvent.click( screen.getByRole( 'button', { name: 'Save changes' } ) );
	const dialog = await screen.findByRole( 'alertdialog' );
	expect( dialog.textContent ).toContain(
		'1 short link moves from /go/ to /link/.'
	);
	const keep = within( dialog ).getByRole( 'checkbox', {
		name: 'Redirect links with /go/ to /link/',
	} );
	expect( keep.getAttribute( 'aria-checked' ) ?? '' ).not.toBe( 'false' );
	expect( stored.short_prefix ).toBe( 'go' );
	fireEvent.click(
		within( dialog ).getByRole( 'button', { name: 'Move short links' } )
	);
	await waitFor( () => expect( stored.short_prefix ).toBe( 'link' ) );
	await waitFor( () =>
		expect(
			posts.find( ( p ) => p.path === '/wpfair-redirect/v1/redirects' )
				?.data
		).toMatchObject( {
			source: '/go/*',
			match_type: 'wildcard',
			target: '/link/*',
			status_code: 301,
			query_mode: 'pass',
		} )
	);
	await waitFor( () =>
		expect( snackbars() ).toContain(
			'Settings saved. Links with /go/ now redirect to /link/.'
		)
	);
	expect( prefix.value ).toBe( 'link' );
} );

test( 'settings: Cancel keeps the old prefix, unchecked creates no redirect (#106)', async () => {
	open( 'settings' );
	const prefix = ( await screen.findByRole( 'textbox', {
		name: 'Prefix',
	} ) ) as HTMLInputElement;
	fireEvent.change( prefix, { target: { value: 'link' } } );
	fireEvent.click( screen.getByRole( 'button', { name: 'Save changes' } ) );
	let dialog = await screen.findByRole( 'alertdialog' );
	fireEvent.click(
		within( dialog ).getByRole( 'button', { name: 'Cancel' } )
	);
	await waitFor( () => expect( prefix.value ).toBe( 'go' ) );
	expect( stored.short_prefix ).toBe( 'go' );

	fireEvent.change( prefix, { target: { value: 'out' } } );
	fireEvent.click( screen.getByRole( 'button', { name: 'Save changes' } ) );
	dialog = await screen.findByRole( 'alertdialog' );
	fireEvent.click(
		within( dialog ).getByRole( 'checkbox', {
			name: 'Redirect links with /go/ to /out/',
		} )
	);
	expect( dialog.textContent ).toContain(
		'Links with /go/ stop working and end on a 404 page.'
	);
	fireEvent.click(
		within( dialog ).getByRole( 'button', { name: 'Move short links' } )
	);
	await waitFor( () => expect( stored.short_prefix ).toBe( 'out' ) );
	expect(
		posts.some( ( p ) => p.path === '/wpfair-redirect/v1/redirects' )
	).toBe( false );
} );

test( 'settings: the system information loads with the tab and comes before the danger zone, the last block', async () => {
	open( 'settings' );
	const field = ( await screen.findByRole( 'textbox', {
		name: 'System information',
	} ) ) as HTMLTextAreaElement;
	expect( field.value ).toBe( 'WordPress: 7.1\nRedirects: 3\n' );
	expect( field.readOnly ).toBe( true );
	const groups = [
		...document.querySelectorAll< HTMLElement >(
			'[data-fair-settings-group]'
		),
	].map( ( group ) => group.dataset.fairSettingsGroup );
	expect( groups.slice( -2 ) ).toEqual( [
		'System information',
		'Danger zone',
	] );
} );

test( 'settings: the system information loads once when the tab opens and again after a save', async () => {
	open( 'settings' );
	await screen.findByRole( 'textbox', { name: 'System information' } );
	const count = () =>
		requested.filter( ( p ) => p === '/wpfair-redirect/v1/system-info' )
			.length;
	expect( count() ).toBe( 1 );
	fireEvent.click( screen.getByRole( 'switch', { name: 'Log bots too' } ) );
	fireEvent.click( screen.getByRole( 'button', { name: 'Save changes' } ) );
	await waitFor( () => expect( stored.log_bots ).toBe( true ) );
	await waitFor( () => expect( count() ).toBe( 2 ) );
} );

test( 'settings: a failed system information request shows the error and Try again loads it', async () => {
	systemInfoFails = true;
	open( 'settings' );
	expect(
		await screen.findByText( 'You are probably offline.' )
	).toBeTruthy();
	expect(
		screen.queryByRole( 'textbox', { name: 'System information' } )
	).toBeNull();
	fireEvent.click( screen.getByRole( 'button', { name: /Try again/ } ) );
	expect(
		await screen.findByRole( 'textbox', { name: 'System information' } )
	).toBeTruthy();
} );

test( 'other tabs do not request the system information', async () => {
	open( 'overview' );
	await screen.findByRole( 'tab', { name: 'Overview' } );
	await new Promise( ( resolve ) => setTimeout( resolve, 50 ) );
	expect( requested ).not.toContain( '/wpfair-redirect/v1/system-info' );
} );

test( 'settings: Clear log and Delete statistics send all=true, without it the routes delete nothing', async () => {
	open( 'settings' );
	const run = async ( action: string, word: string ) => {
		fireEvent.click(
			await screen.findByRole( 'button', { name: action } )
		);
		const dialog = await screen.findByRole( 'alertdialog' );
		fireEvent.change( within( dialog ).getByRole( 'textbox' ), {
			target: { value: word },
		} );
		fireEvent.click(
			[ ...dialog.querySelectorAll( 'button' ) ].find(
				( b ) => b.textContent === action
			) as HTMLButtonElement
		);
		await waitFor( () =>
			expect( screen.queryByRole( 'alertdialog' ) ).toBeNull()
		);
	};
	await run( 'Clear log', 'clear' );
	await run( 'Delete statistics', 'delete' );
	const deletes = posts.map( ( p ) => p.path );
	expect( deletes ).toContain( '/wpfair-redirect/v1/404s?all=true' );
	expect( deletes ).toContain( '/wpfair-redirect/v1/stats?all=true' );
} );

const deleteSwitch = () =>
	screen.getByRole( 'switch', {
		name: 'Delete data when the plugin is deleted',
	} );

test( 'settings: turning on Delete data asks for the typed word; Cancel and a wrong word keep it off', async () => {
	open( 'settings' );
	// While the dialog is open the page behind it is hidden from the accessibility tree: keep the element.
	const remove = await screen.findByRole( 'switch', {
		name: 'Delete data when the plugin is deleted',
	} );
	// Switch and dialog name the same data; the section says what happens while the plugin is off (#108).
	const list = 'redirects, short links, 404 log, statistics and settings';
	expect( document.body.textContent ).toContain(
		`deleting wpfair Redirect removes its ${ list }`
	);
	expect( document.body.textContent ).toContain(
		'While wpfair Redirect is deactivated, its redirects and short links do not work.'
	);
	fireEvent.click( remove );
	let dialog = await screen.findByRole( 'alertdialog' );
	expect( dialog.textContent ).toContain( `${ list } are removed for good` );
	expect( dialog.textContent ).toContain(
		'This takes effect when you save the settings.'
	);
	fireEvent.click(
		within( dialog ).getByRole( 'button', { name: 'Cancel' } )
	);
	await waitFor( () =>
		expect( screen.queryByRole( 'alertdialog' ) ).toBeNull()
	);
	expect( remove.getAttribute( 'aria-checked' ) ).toBe( 'false' );

	fireEvent.click( remove );
	dialog = await screen.findByRole( 'alertdialog' );
	fireEvent.change( within( dialog ).getByRole( 'textbox' ), {
		target: { value: 'nope' },
	} );
	fireEvent.click(
		within( dialog ).getByRole( 'button', { name: 'Turn on deletion' } )
	);
	await within( dialog ).findByText( 'Type delete to confirm.' );
	expect( remove.getAttribute( 'aria-checked' ) ).toBe( 'false' );
	fireEvent.change( within( dialog ).getByRole( 'textbox' ), {
		target: { value: 'delete' },
	} );
	fireEvent.click(
		within( dialog ).getByRole( 'button', { name: 'Turn on deletion' } )
	);
	await waitFor( () =>
		expect( screen.queryByRole( 'alertdialog' ) ).toBeNull()
	);
	fireEvent.click( screen.getByRole( 'button', { name: 'Save changes' } ) );
	await waitFor( () => expect( stored.delete_data ).toBe( true ) );
} );

test( 'settings: turning Delete data off asks nothing', async () => {
	stored = { ...toStored( DEFAULTS ), delete_data: true };
	open( 'settings' );
	await screen.findByRole( 'switch', {
		name: 'Delete data when the plugin is deleted',
	} );
	expect( deleteSwitch().getAttribute( 'aria-checked' ) ).toBe( 'true' );
	fireEvent.click( deleteSwitch() );
	expect( screen.queryByRole( 'alertdialog' ) ).toBeNull();
	expect( deleteSwitch().getAttribute( 'aria-checked' ) ).toBe( 'false' );
	// Back to the saved state: no question either.
	fireEvent.click( deleteSwitch() );
	expect( screen.queryByRole( 'alertdialog' ) ).toBeNull();
	expect( deleteSwitch().getAttribute( 'aria-checked' ) ).toBe( 'true' );
} );

test( 'the import action in a row menu imports that row only', async () => {
	open( 'tools' );
	fireEvent.click(
		await screen.findByRole( 'button', { name: 'Import redirects' } )
	);
	const dialog = await screen.findByRole( 'dialog' );
	const line = ( await within( dialog ).findByText( '/two' ) ).closest(
		'tr'
	)!;
	// Both new rows are checked; the row menu still imports its own row, not the selection.
	fireEvent.click(
		within( line ).getByRole( 'button', { name: 'Actions' } )
	);
	fireEvent.click(
		await screen.findByRole( 'menuitem', { name: 'Import' } )
	);
	await waitFor( () =>
		expect(
			posts.find(
				( p ) =>
					p.path === '/wpfair-redirect/v1/import/simple-301/items'
			)?.data
		).toEqual( { items: [ { source: '/two', target: '/new/' } ] } )
	);
} );

test( 'the trace shortens URLs of this site only, an HTTPS redirect keeps both URLs', () => {
	const { origin, host, protocol } = window.location;
	expect( shortUrl( `${ origin }/old?x=1` ) ).toBe( '/old?x=1' );
	const other = `${ protocol === 'https:' ? 'http' : 'https' }://${ host }/old`;
	expect( shortUrl( other ) ).toBe( other );
	expect( shortUrl( 'https://example.com/a' ) ).toBe(
		'https://example.com/a'
	);
} );

test( 'the server export shows the rules of the chosen redirects and why some are left out', async () => {
	render( <ServerExport ids={ [ 1, 2 ] } onClose={ () => {} } /> );
	const rules = ( await screen.findByLabelText(
		'Rules'
	) ) as HTMLTextAreaElement;
	expect( rules.value ).toBe( '# rules for htaccess and 1,2' );
	expect( screen.getByText( '1 redirect is left out' ) ).toBeTruthy();
	expect( screen.getByText( /a web server cannot check them/ ) ).toBeTruthy();
	fireEvent.click( screen.getByRole( 'radio', { name: 'Nginx' } ) );
	await waitFor( () =>
		expect(
			( screen.getByLabelText( 'Rules' ) as HTMLTextAreaElement ).value
		).toBe( '# rules for nginx and 1,2' )
	);
} );

test( 'a late answer for the format chosen before does not replace the current rules', async () => {
	slowApache = true;
	try {
		render( <ServerExport ids={ [ 1 ] } onClose={ () => {} } /> );
		fireEvent.click( screen.getByRole( 'radio', { name: 'Nginx' } ) );
		await waitFor( () =>
			expect(
				( screen.getByLabelText( 'Rules' ) as HTMLTextAreaElement )
					.value
			).toBe( '# rules for nginx and 1' )
		);
		await new Promise( ( resolve ) => setTimeout( resolve, 150 ) );
		expect(
			( screen.getByLabelText( 'Rules' ) as HTMLTextAreaElement ).value
		).toBe( '# rules for nginx and 1' );
	} finally {
		slowApache = false;
	}
} );

test( 'the overview warns while a plugin whose redirects were imported still redirects them', async () => {
	stillActive = true;
	try {
		open( 'overview' );
		expect(
			await screen.findByText( 'Rank Math still redirects 12 URLs' )
		).toBeTruthy();
		expect(
			screen
				.getByRole( 'link', { name: 'Open Rank Math' } )
				.getAttribute( 'href' )
		).toBe( '/wp-admin/admin.php?page=rank-math' );
		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'I turned these redirects off',
			} )
		);
		await waitFor( () =>
			expect(
				posts.some(
					( p ) =>
						p.path ===
						'/wpfair-redirect/v1/import/rank-math/dismiss'
				)
			).toBe( true )
		);
	} finally {
		stillActive = false;
	}
} );

test( 'a redirect row: the source opens the drawer, the icon opens the URL, the rest is in the menu', async () => {
	open( 'redirects' );
	const line = ( await screen.findByText( '/old' ) ).closest( 'tr' )!;
	const link = within( line ).getByRole( 'link', {
		name: 'Open /old in a new tab',
	} );
	expect( link.getAttribute( 'href' ) ).toBe( 'http://example.org/old' );
	expect( link.getAttribute( 'target' ) ).toBe( '_blank' );
	// No inline row actions: Edit and Open in a new tab live in the "…" menu.
	expect(
		within( line ).queryByRole( 'button', { name: 'Edit' } )
	).toBeNull();
	expect(
		within( line ).queryByRole( 'button', { name: 'Open in a new tab' } )
	).toBeNull();
	fireEvent.click( within( line ).getByRole( 'button', { name: '/old' } ) );
	expect( await screen.findByText( 'Edit redirect' ) ).toBeTruthy();
} );

test( 'the 404 tab shows only the 404 log, broken links have their own tab', async () => {
	open( 'errors' );
	expect( await screen.findByText( 'No 404 errors' ) ).toBeTruthy();
	expect( screen.queryByText( 'No scan yet' ) ).toBeNull();
	expect( screen.queryByRole( 'button', { name: 'Scan links' } ) ).toBeNull();
	expect(
		screen.getAllByRole( 'tab' ).map( ( tab ) => tab.textContent )
	).toEqual( [
		'Overview',
		'Redirects',
		'404 errors',
		'Broken links',
		'Short links',
		'Statistics',
		'Tools',
		'Settings',
	] );
} );

test( 'Ignore says what happened and offers Undo; a failure keeps the row and says why (#181)', async () => {
	errorEntries = [
		{
			id: 31,
			url: '/menu',
			full_url: 'http://example.org/menu',
			hits: 4,
			first_seen: '2026-11-20T10:00:00Z',
			last_seen: '2026-11-25T10:00:00Z',
			referrer: '',
			agent: '',
			status: 'open',
			redirect_id: 0,
			redirectable: true,
		},
	];
	open( 'errors' );
	const menu = async ( name: string ) => {
		const line = ( await screen.findByText( '/menu' ) ).closest( 'tr' )!;
		fireEvent.click(
			within( line ).getByRole( 'button', { name: 'Actions' } )
		);
		fireEvent.click( await screen.findByRole( 'menuitem', { name } ) );
	};
	const batches = () =>
		posts
			.filter( ( p ) => p.path === '/wpfair-redirect/v1/404s/batch' )
			.map( ( p ) => p.data );

	// A failure says why, and the row stays.
	errorBatchFails = true;
	await menu( 'Ignore' );
	await waitFor( () =>
		expect( snackbars() ).toContain( 'The log could not be changed.' )
	);
	expect( screen.getByText( '/menu' ) ).toBeTruthy();

	await menu( 'Ignore' );
	await waitFor( () =>
		expect( snackbars() ).toContain( '1 entry ignored.' )
	);
	const notice = select( noticesStore )
		.getNotices()
		.filter( ( n ) => n.content === '1 entry ignored.' )
		.pop()!;
	expect( notice.actions[ 0 ].label ).toBe( 'Undo' );
	await act( () =>
		( notice.actions[ 0 ].onClick as () => Promise< void > )()
	);
	expect( await screen.findByText( '/menu' ) ).toBeTruthy();
	expect( batches() ).toEqual( [
		{ action: 'ignore', ids: [ 31 ] },
		{ action: 'ignore', ids: [ 31 ] },
		{ action: 'open', ids: [ 31 ] },
	] );
} );

test( 'the broken links tab sends to the weekly scan setting while it is off, and marks it', async () => {
	open( 'broken-links' );
	expect( await screen.findByText( 'The weekly scan is off.' ) ).toBeTruthy();
	fireEvent.click( screen.getByRole( 'button', { name: 'Open settings' } ) );
	expect( screen.getByRole( 'tab', { selected: true } ).textContent ).toBe(
		'Settings'
	);
	expect( window.location.hash ).toBe( '#weekly-checks' );
	await waitFor( () =>
		expect(
			document
				.getElementById( 'weekly-checks' )
				?.classList.contains( 'is-highlighted' )
		).toBe( true )
	);
	expect( document.getElementById( 'weekly-checks' )?.textContent ).toContain(
		'Scan links every week'
	);
} );

test( 'no "scan is off" notice while the settings load, with the weekly scan on, or without the settings', async () => {
	open( 'broken-links' );
	expect( screen.queryByText( 'The weekly scan is off.' ) ).toBeNull();
	cleanup();

	stored = toStored( { ...DEFAULTS, check_links: true } );
	open( 'broken-links' );
	await screen.findByText( 'No scan yet' );
	expect( screen.queryByText( 'The weekly scan is off.' ) ).toBeNull();
	cleanup();

	settingsDenied = true;
	open( 'broken-links' );
	await screen.findByText( 'No scan yet' );
	await waitFor( () =>
		expect( screen.queryByRole( 'tab', { name: 'Settings' } ) ).toBeNull()
	);
	expect( screen.queryByText( 'The weekly scan is off.' ) ).toBeNull();
} );

test( 'the broken links tab scans the content', async () => {
	open( 'broken-links' );
	expect( await screen.findByText( 'No scan yet' ) ).toBeTruthy();
	const buttons = await screen.findAllByRole( 'button', {
		name: 'Scan links',
	} );
	// A second click before the first answer starts no second scan.
	fireEvent.click( buttons[ 0 ] );
	fireEvent.click( buttons[ buttons.length - 1 ] );
	expect( await screen.findByText( 'Not found (404)' ) ).toBeTruthy();
	// Links to other sites that failed once are not listed yet; a line says so (#143).
	expect(
		screen.getByText(
			/^2 links to other sites did not work in a check\. .* still fail on another day\.$/
		)
	).toBeTruthy();
	// The list opens on the broken links; one that passes a redirect waits under its filter (#110).
	expect( screen.queryByText( 'Redirects (301)' ) ).toBeNull();
	expect( screen.getByText( 'This site' ) ).toBeTruthy();
	// Where on the page: the text the visitor sees (#166).
	expect( screen.getByText( 'Link text: our price list' ) ).toBeTruthy();
	// The link and the post it is in both open the editor in a new tab, at the link (#120): the post as a
	// link, the link's title as the row's main action. Its icon opens the link itself (#183).
	const editorUrl = ( url: string ) => {
		const href = new URL( url );
		expect( href.pathname ).toBe( '/wp-admin/post.php' );
		expect( href.searchParams.get( 'action' ) ).toBe( 'edit' );
		expect( href.searchParams.get( 'wpfair-redirect-link' ) ).toBe(
			'http://example.org/lost-page/'
		);
	};
	const edits = screen
		.getAllByRole( 'link' )
		.filter( ( link ) =>
			link.getAttribute( 'href' )?.includes( 'post.php?post=1' )
		);
	expect( edits.map( ( link ) => link.textContent ) ).toEqual( [
		expect.stringContaining( 'Hello world' ),
	] );
	editorUrl( edits[ 0 ].getAttribute( 'href' )! );
	expect( edits[ 0 ].getAttribute( 'target' ) ).toBe( '_blank' );
	const opened = vi.spyOn( window, 'open' ).mockReturnValue( null );
	fireEvent.click(
		screen.getByRole( 'button', {
			name: 'http://example.org/lost-page/ Edit Hello world',
		} )
	);
	expect( opened ).toHaveBeenCalledWith(
		expect.any( String ),
		'_blank',
		'noopener'
	);
	editorUrl( opened.mock.calls[ 0 ][ 0 ] as string );
	opened.mockRestore();
	const own = screen.getByRole( 'link', {
		name: 'Open http://example.org/lost-page/ in a new tab',
	} );
	expect( own.getAttribute( 'href' ) ).toBe(
		'http://example.org/lost-page/'
	);
	expect( own.getAttribute( 'target' ) ).toBe( '_blank' );
	expect(
		screen.getByText( /1 link to another site is not checked/ )
	).toBeTruthy();
	// The scan starts once, then continues until it is done; the setting decides about other sites.
	expect(
		posts
			.filter(
				( post ) => post.path === '/wpfair-redirect/v1/links/scan'
			)
			.map( ( post ) => post.data )
	).toEqual( [ { start: true }, { start: false } ] );
	await waitFor( () =>
		expect( snackbars() ).toContain( 'Scan done, 4 links checked.' )
	);
} );

test( 'links to other sites: a setting instead of a checkbox, linked from the tab', async () => {
	open( 'broken-links' );
	await screen.findByText( 'No scan yet' );
	expect( screen.queryByRole( 'checkbox' ) ).toBeNull();
	fireEvent.click(
		screen.getAllByRole( 'button', { name: 'Scan links' } )[ 0 ]
	);
	await waitFor( () =>
		expect( snackbars() ).toContain( 'Scan done, 4 links checked.' )
	);
	fireEvent.click(
		await screen.findByRole( 'link', { name: 'Change in settings' } )
	);
	expect( screen.getByRole( 'tab', { selected: true } ).textContent ).toBe(
		'Settings'
	);
	expect( window.location.hash ).toBe( '#weekly-checks' );
	await waitFor( () =>
		expect(
			document
				.getElementById( 'weekly-checks' )
				?.classList.contains( 'is-highlighted' )
		).toBe( true )
	);
	fireEvent.click(
		screen.getByRole( 'switch', {
			name: 'Also check links to other sites',
		} )
	);
	fireEvent.click( screen.getByRole( 'button', { name: 'Save changes' } ) );
	await waitFor( () => expect( stored.check_external ).toBe( true ) );
	cleanup();

	// With the setting on, the tab no longer says they are not checked (the fake still counts one waiting).
	open( 'broken-links' );
	await screen.findByText( 'Not found (404)' );
	expect( screen.queryByText( /not checked/ ) ).toBeNull();
} );

test( 'when every broken link is fixed, the list says so instead of "No items match"', async () => {
	onlyRedirectLinks = true;
	open( 'broken-links' );
	await screen.findByText( 'No scan yet' );
	fireEvent.click(
		( await screen.findAllByRole( 'button', { name: 'Scan links' } ) )[ 0 ]
	);
	expect( await screen.findByText( 'No broken links' ) ).toBeTruthy();
	expect( screen.queryByText( 'No items match' ) ).toBeNull();
	onlyRedirectLinks = false;
} );

test( 'a broken link under /wp-content offers no Redirect, only the editor (#105)', async () => {
	protectedLink = true;
	open( 'broken-links' );
	await screen.findByText( 'No scan yet' );
	fireEvent.click(
		( await screen.findAllByRole( 'button', { name: 'Scan links' } ) )[ 0 ]
	);
	const line = (
		await screen.findByText( /wp-content\/uploads\/old\.jpg/ )
	).closest( 'tr' )!;
	expect( within( line ).getByText( 'Alt text: Team photo' ) ).toBeTruthy();
	fireEvent.click(
		within( line ).getByRole( 'button', { name: 'Actions' } )
	);
	expect(
		await screen.findByRole( 'menuitem', { name: 'Edit post' } )
	).toBeTruthy();
	expect( screen.queryByRole( 'menuitem', { name: 'Redirect' } ) ).toBeNull();
} );

test( 'broken links: every action answers like the 404 log, Redirect and Ignore with Undo (#223)', async () => {
	open( 'broken-links' );
	await screen.findByText( 'No scan yet' );
	fireEvent.click(
		( await screen.findAllByRole( 'button', { name: 'Scan links' } ) )[ 0 ]
	);
	const menu = async ( name: string ) => {
		const line = (
			await screen.findByText( 'http://example.org/lost-page/' )
		).closest( 'tr' )!;
		fireEvent.click(
			within( line ).getByRole( 'button', { name: 'Actions' } )
		);
		fireEvent.click( await screen.findByRole( 'menuitem', { name } ) );
	};
	const last = ( content: string ) =>
		select( noticesStore )
			.getNotices()
			.filter( ( n ) => n.content === content )
			.pop()!;
	const batches = () =>
		posts
			.filter( ( p ) => p.path.startsWith( '/wpfair-redirect/v1/' ) )
			.filter( ( p ) =>
				[ 'links/batch', 'batch', '404s/batch' ].some(
					( end ) =>
						p.path === `/wpfair-redirect/v1/${ end }` ||
						p.path === `/wpfair-redirect/v1/redirects/${ end }`
				)
			)
			.map( ( p ) => ( { path: p.path, data: p.data } ) );

	await menu( 'Check again' );
	await waitFor( () =>
		expect( snackbars() ).toContain( '1 link checked again.' )
	);
	// Nothing to undo after a check.
	expect( last( '1 link checked again.' ).actions ).toEqual( [] );

	// The selected link's URL is in 3 posts: the server ignores all 3 and the snackbar counts them.
	await menu( 'Ignore' );
	await waitFor( () =>
		expect( snackbars() ).toContain( '3 links ignored.' )
	);
	const ignored = last( '3 links ignored.' );
	expect( ignored.actions.map( ( a ) => a.label ) ).toEqual( [ 'Undo' ] );
	await act( () =>
		( ignored.actions[ 0 ].onClick as () => Promise< void > )()
	);

	await menu( 'Redirect' );
	const drawer = await screen.findByRole( 'dialog' );
	fireEvent.change(
		within( drawer ).getByRole( 'textbox', { name: 'Target URL' } ),
		{ target: { value: '/new-page' } }
	);
	fireEvent.click(
		within( drawer ).getByRole( 'button', { name: 'Create redirect' } )
	);
	await waitFor( () =>
		expect( snackbars() ).toContain( '1 redirect created.' )
	);
	const created = last( '1 redirect created.' );
	expect( created.actions.map( ( a ) => a.label ) ).toEqual( [ 'Undo' ] );
	await act( () =>
		( created.actions[ 0 ].onClick as () => Promise< void > )()
	);
	// Undo deletes the redirect, opens the 404 entry it closed and checks the link again.
	expect( batches().map( ( b ) => b.data ) ).toEqual( [
		{ action: 'recheck', ids: [ 5 ] },
		{ action: 'ignore', ids: [ 5 ] },
		{ action: 'open', ids: [ 5 ] },
		{
			action: 'redirect',
			ids: [ 5 ],
			target: '/new-page',
			target_id: 0,
			anyway: false,
		},
		{ action: 'delete', ids: [ 77 ] },
		{ action: 'open', ids: [ 31 ] },
		{ action: 'recheck', ids: [ 5 ] },
	] );
} );

test( 'deleting a 404 log entry says so (#223)', async () => {
	errorEntries = [
		{
			id: 31,
			url: '/menu',
			full_url: 'http://example.org/menu',
			hits: 4,
			first_seen: '2026-11-20T10:00:00Z',
			last_seen: '2026-11-25T10:00:00Z',
			referrer: '',
			agent: '',
			status: 'open',
			redirect_id: 0,
			redirectable: true,
		},
	];
	open( 'errors' );
	const line = ( await screen.findByText( '/menu' ) ).closest( 'tr' )!;
	fireEvent.click(
		within( line ).getByRole( 'button', { name: 'Actions' } )
	);
	fireEvent.click(
		await screen.findByRole( 'menuitem', { name: 'Delete' } )
	);
	fireEvent.click(
		await screen.findByRole( 'button', { name: 'Delete entry' } )
	);
	await waitFor( () =>
		expect( snackbars() ).toContain( '1 entry deleted.' )
	);
} );

test( 'Test URL names a redirect that exists but did not answer, and why (#223)', async () => {
	open( 'tools' );
	fireEvent.change(
		await screen.findByRole( 'textbox', { name: 'URL or path' } ),
		{ target: { value: '/summer-sale' } }
	);
	fireEvent.click( screen.getByRole( 'button', { name: 'Test URL' } ) );
	expect(
		await screen.findByText(
			/A redirect from \/summer-sale exists but did not answer\. It is turned off\./
		)
	).toBeTruthy();
	expect(
		screen.getByText(
			/The short link \/go\/sale exists but did not answer\. It ended after 100 clicks\./
		)
	).toBeTruthy();
	expect( screen.queryByText( /has no redirect for this URL/ ) ).toBeNull();
} );

test( 'the tester says why for every reason, in words of the kind (#223)', () => {
	const item = {
		id: 1,
		source: '/menu',
		kind: 'redirect' as const,
		reason: 'off' as const,
		date: '',
		max_hits: 0,
	};
	expect( skippedText( { ...item, reason: 'page_exists' } ) ).toBe(
		'A redirect from /menu exists but did not answer. It applies only when the page does not exist, and this page exists.'
	);
	expect( skippedText( { ...item, reason: 'condition' } ) ).toContain(
		'Its conditions do not apply to this test'
	);
	expect( skippedText( { ...item, reason: 'limit', max_hits: 1 } ) ).toBe(
		'A redirect from /menu exists but did not answer. It ended after 1 hit.'
	);
	expect(
		skippedText( {
			...item,
			reason: 'ended',
			date: '2026-11-30 10:00:00',
		} )
	).toMatch(
		/^A redirect from \/menu exists but did not answer\. It ended on .*2026|26.*\.$/
	);
	expect( skippedText( { ...item, reason: 'target' } ) ).toContain(
		'The post or page it leads to does not exist any more.'
	);
} );

const CHANGES_HINT = /302 or 307 fit better/;

test( 'a 301 with an end date suggests 302 or 307 in the drawer (#103)', async () => {
	redirects = [ row( { ends_at: '2026-12-01T00:00:00Z' } ) ];
	open( 'redirects' );
	fireEvent.click(
		( await screen.findAllByRole( 'button', { name: '/old' } ) )[ 0 ]
	);
	expect( await screen.findByText( CHANGES_HINT ) ).toBeTruthy();
} );

test( 'a 301 with only "the page does not exist" shows no such hint (#103)', async () => {
	// Automatic redirects carry this condition on a lasting 301.
	redirects = [
		row( {
			conditions: [ { type: 'not_found', operator: 'is', value: 'yes' } ],
		} ),
	];
	open( 'redirects' );
	fireEvent.click(
		( await screen.findAllByRole( 'button', { name: '/old' } ) )[ 0 ]
	);
	await screen.findByText( 'Edit redirect' );
	expect( screen.queryByText( CHANGES_HINT ) ).toBeNull();
} );

test( 'quick add offers https:// for a site address at its row and warns about a target that does not exist (#104, #181)', async () => {
	open( 'redirects' );
	await screen.findByText( '/old' );
	const form = screen
		.getByRole( 'button', { name: 'Quick add' } )
		.closest( 'form' ) as HTMLFormElement;
	const target = within( form ).getByRole( 'textbox', {
		name: 'Target URL',
	} ) as HTMLInputElement;
	fireEvent.change(
		within( form ).getByRole( 'textbox', { name: 'Source' } ),
		{ target: { value: '/issue-a' } }
	);
	fireEvent.change( target, { target: { value: 'example.com/x' } } );
	const before = snackbars().length;
	fireEvent.submit( form );
	// At the row, not as a snackbar (#181).
	expect( ( await screen.findByRole( 'alert' ) ).textContent ).toContain(
		'This looks like the address of a site. Did you mean https://example.com/x?'
	);
	expect( snackbars() ).toHaveLength( before );
	expect( target.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
	fireEvent.click( screen.getByRole( 'button', { name: 'Add https://' } ) );
	expect( target.value ).toBe( 'https://example.com/x' );
	expect( screen.queryByRole( 'alert' ) ).toBeNull();

	fireEvent.change( target, { target: { value: 'Bananenbrot' } } );
	const count = snackbars().length;
	fireEvent.submit( form );
	// Created with Undo like every new redirect; the warning stays at the row with Edit (#223), since quick
	// add has no "Post or page".
	const warning = await screen.findByText(
		'Saved, but /Bananenbrot does not exist on this site.'
	);
	expect( snackbars().slice( count ) ).toEqual( [ '1 redirect created.' ] );
	const notice = select( noticesStore ).getNotices().at( -1 )!;
	expect( notice.actions.map( ( a ) => a.label ) ).toEqual( [ 'Undo' ] );
	fireEvent.click(
		within(
			warning.closest( '[class*="notice"], div' )!.parentElement!
		).getAllByRole( 'button', { name: 'Edit' } )[ 0 ]
	);
	expect( await screen.findByText( 'Edit redirect' ) ).toBeTruthy();
	expect(
		screen.queryByText(
			'Saved, but /Bananenbrot does not exist on this site.'
		)
	).toBeNull();
} );

test( 'a late quick-add error never overwrites a target edited meanwhile (#181)', async () => {
	open( 'redirects' );
	await screen.findByText( '/old' );
	const form = screen
		.getByRole( 'button', { name: 'Quick add' } )
		.closest( 'form' ) as HTMLFormElement;
	const target = within( form ).getByRole( 'textbox', {
		name: 'Target URL',
	} ) as HTMLInputElement;
	fireEvent.change(
		within( form ).getByRole( 'textbox', { name: 'Source' } ),
		{ target: { value: '/issue-b' } }
	);
	fireEvent.change( target, { target: { value: 'example.com/x' } } );
	let release = () => {};
	createGate = new Promise( ( resolve ) => ( release = resolve ) );
	fireEvent.submit( form );
	fireEvent.change( target, { target: { value: '/edited' } } );
	release();
	fireEvent.click(
		await screen.findByRole( 'button', { name: 'Add https://' } )
	);
	expect( target.value ).toBe( '/edited' );
} );

test( 'quick add of an existing source offers to edit that row, and a change clears the error (#181)', async () => {
	open( 'redirects' );
	await screen.findByText( '/old' );
	const form = screen
		.getByRole( 'button', { name: 'Quick add' } )
		.closest( 'form' ) as HTMLFormElement;
	const source = within( form ).getByRole( 'textbox', { name: 'Source' } );
	fireEvent.change( source, { target: { value: '/old' } } );
	fireEvent.change(
		within( form ).getByRole( 'textbox', { name: 'Target URL' } ),
		{ target: { value: '/elsewhere' } }
	);
	fireEvent.submit( form );
	expect( ( await screen.findByRole( 'alert' ) ).textContent ).toContain(
		'already exists'
	);
	expect( source.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
	fireEvent.change( source, { target: { value: '/old-2' } } );
	expect( screen.queryByRole( 'alert' ) ).toBeNull();
	fireEvent.change( source, { target: { value: '/old' } } );
	fireEvent.submit( form );
	fireEvent.click( await screen.findByRole( 'button', { name: 'Edit' } ) );
	expect( await screen.findByText( 'Edit redirect' ) ).toBeTruthy();
	expect(
		(
			within( screen.getByRole( 'dialog' ) ).getByRole( 'textbox', {
				name: 'Source',
			} ) as HTMLInputElement
		 ).value
	).toBe( '/old' );
} );

test( 'a redirect from quick add shows on top with a badge (#181)', async () => {
	open( 'redirects' );
	await screen.findByText( '/old' );
	const form = screen
		.getByRole( 'button', { name: 'Quick add' } )
		.closest( 'form' ) as HTMLFormElement;
	fireEvent.change(
		within( form ).getByRole( 'textbox', { name: 'Source' } ),
		{ target: { value: '/zzz-last' } }
	);
	fireEvent.change(
		within( form ).getByRole( 'textbox', { name: 'Target URL' } ),
		{ target: { value: '/new' } }
	);
	fireEvent.submit( form );
	// Sorted by source it would be last; it is first, marked New.
	const rows = () => [ ...document.querySelectorAll( 'tbody tr' ) ];
	await waitFor( () =>
		expect( rows()[ 0 ].textContent ).toContain( '/zzz-last' )
	);
	expect( rows()[ 0 ].textContent ).toContain( 'New' );
	expect( rows()[ 1 ].textContent ).not.toContain( 'New' );
} );

test( 'Post or page: the hits are one list to choose from, the chosen one is marked and saved (#181)', async () => {
	open( 'redirects' );
	await screen.findByText( '/old' );
	fireEvent.click(
		screen.getAllByRole( 'button', { name: 'Create redirect' } )[ 0 ]
	);
	const drawer = await screen.findByRole( 'dialog' );
	fireEvent.change(
		within( drawer ).getByRole( 'textbox', { name: 'Source' } ),
		{ target: { value: '/opening-hours' } }
	);
	fireEvent.click(
		within( drawer ).getByRole( 'radio', { name: 'Post or page' } )
	);
	fireEvent.change(
		within( drawer ).getByRole( 'textbox', {
			name: 'Search posts and pages',
		} ),
		{ target: { value: 'contact' } }
	);
	const hit = await within( drawer ).findByRole( 'button', {
		name: /Contact/,
	} );
	// A row with title and path, not an outlined button.
	expect( hit.textContent ).toContain( '/contact/' );
	expect( hit.getAttribute( 'aria-pressed' ) ).toBe( 'false' );
	fireEvent.click( hit );
	expect( hit.getAttribute( 'aria-pressed' ) ).toBe( 'true' );
	expect( drawer.textContent ).toContain( 'Redirects to: Contact' );
	const save = within( drawer ).getAllByRole( 'button', {
		name: 'Create redirect',
	} );
	fireEvent.click( save[ save.length - 1 ] );
	await waitFor( () =>
		expect(
			posts.find( ( p ) => p.path === '/wpfair-redirect/v1/redirects' )
				?.data
		).toMatchObject( { target_type: 'post', target_id: 42 } )
	);
} );

test( 'the drawer puts https:// in front of a site address with one click (#104)', async () => {
	open( 'redirects' );
	await screen.findByText( '/old' );
	fireEvent.click(
		screen.getAllByRole( 'button', { name: 'Create redirect' } )[ 0 ]
	);
	const drawer = await screen.findByRole( 'dialog' );
	fireEvent.change(
		within( drawer ).getByRole( 'textbox', { name: 'Source' } ),
		{ target: { value: '/issue-b' } }
	);
	const target = within( drawer ).getByRole( 'textbox', {
		name: 'Target URL',
	} ) as HTMLInputElement;
	fireEvent.change( target, { target: { value: 'example.com/x' } } );
	const buttons = within( drawer ).getAllByRole( 'button', {
		name: 'Create redirect',
	} );
	fireEvent.click( buttons[ buttons.length - 1 ] );
	fireEvent.click(
		await within( drawer ).findByRole( 'button', { name: 'Add https://' } )
	);
	expect( target.value ).toBe( 'https://example.com/x' );
	expect( within( drawer ).queryByRole( 'alert' ) ).toBeNull();
} );

test( "the drawer focuses a failed save's message and a changed select clears it (#184)", async () => {
	open( 'redirects' );
	await screen.findByText( '/old' );
	fireEvent.click(
		screen.getAllByRole( 'button', { name: 'Create redirect' } )[ 0 ]
	);
	const drawer = await screen.findByRole( 'dialog' );
	fireEvent.change(
		within( drawer ).getByRole( 'textbox', { name: 'Source' } ),
		{ target: { value: '/issue-c' } }
	);
	fireEvent.change(
		within( drawer ).getByRole( 'textbox', { name: 'Target URL' } ),
		{ target: { value: 'example.com/x' } }
	);
	const buttons = within( drawer ).getAllByRole( 'button', {
		name: 'Create redirect',
	} );
	fireEvent.click( buttons[ buttons.length - 1 ] );
	const alert = await within( drawer ).findByRole( 'alert' );
	await waitFor( () =>
		expect( alert.ownerDocument.activeElement?.contains( alert ) ).toBe(
			true
		)
	);
	const code = within( drawer ).getByRole( 'combobox', {
		name: 'Status code',
	} );
	fireEvent.click( code );
	pick( await screen.findByRole( 'option', { name: /^302/ } ) );
	await waitFor( () =>
		expect( within( drawer ).queryByRole( 'alert' ) ).toBeNull()
	);
} );

test( 'a further target of a rotation gets https:// with one click too (#104)', async () => {
	open( 'links' );
	await screen.findByText( /\/go\/partner/ );
	fireEvent.click(
		screen.getAllByRole( 'button', { name: '/go/partner' } )[ 0 ]
	);
	await screen.findByText( 'Edit short link' );
	fireEvent.click(
		screen.getByRole( 'switch', { name: 'Rotate between several targets' } )
	);
	const second = screen.getByRole( 'textbox', {
		name: 'Target 2',
	} ) as HTMLInputElement;
	fireEvent.change( second, { target: { value: 'second.example/x' } } );
	fireEvent.click( screen.getByRole( 'button', { name: 'Save changes' } ) );
	fireEvent.click(
		await screen.findByRole( 'button', { name: 'Add https://' } )
	);
	expect( second.value ).toBe( 'https://second.example/x' );

	// Changed after the error: the fix no longer belongs to this entry and changes nothing.
	fireEvent.change( second, { target: { value: 'second.example/x' } } );
	fireEvent.click( screen.getByRole( 'button', { name: 'Save changes' } ) );
	const add = await screen.findByRole( 'button', { name: 'Add https://' } );
	fireEvent.change( second, { target: { value: 'https://third.example/' } } );
	fireEvent.click( add );
	expect( second.value ).toBe( 'https://third.example/' );

	fireEvent.change( second, {
		target: { value: 'https://second.example/x' },
	} );
	fireEvent.click( screen.getByRole( 'button', { name: 'Save changes' } ) );
	await waitFor( () =>
		expect( lastUpdate?.rotation?.targets[ 0 ].url ).toBe(
			'https://second.example/x'
		)
	);
} );

/** Puts the script module data src/settings.php embeds into the page. */
const embed = ( data: object ) => {
	const script = document.createElement( 'script' );
	script.type = 'application/json';
	script.id = 'wp-script-module-data-wpfair-redirect-wp-admin';
	script.text = JSON.stringify( data );
	document.body.appendChild( script );
	return () => script.remove();
};

test( 'access offers the roles sent with the page, administrators fixed (#97)', async () => {
	const remove = embed( {
		roles: [
			{ value: 'editor', label: 'Editor' },
			{ value: 'author', label: 'Author' },
		],
	} );
	try {
		open( 'settings' );
		const admin = await screen.findByRole( 'checkbox', {
			name: 'Administrator',
		} );
		expect( admin.getAttribute( 'aria-checked' ) ?? '' ).not.toBe(
			'false'
		);
		expect(
			screen.queryByRole( 'checkbox', { name: 'Subscriber' } )
		).toBeNull();
		fireEvent.click( screen.getByRole( 'checkbox', { name: 'Author' } ) );
		fireEvent.click( screen.getByRole( 'checkbox', { name: 'Editor' } ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Save changes' } )
		);
		// In the order of the list, without administrator.
		await waitFor( () =>
			expect( stored.roles ).toEqual( [ 'editor', 'author' ] )
		);
	} finally {
		remove();
	}
} );

test( 'without manage_options the short link drawer uses the settings sent with the page (#97)', async () => {
	const remove = embed( {
		settings: { short_prefix: 'go', short_nofollow: false },
	} );
	settingsDenied = true;
	try {
		open( 'links' );
		await screen.findByText( /\/go\/partner/ );
		fireEvent.click(
			screen.getAllByRole( 'button', { name: 'Create short link' } )[ 0 ]
		);
		await screen.findByRole( 'dialog' );
		await waitFor( () =>
			expect(
				screen
					.getByRole( 'switch', { name: 'Hide from search engines' } )
					.getAttribute( 'aria-checked' )
			).toBe( 'false' )
		);
	} finally {
		remove();
	}
} );

test( 'users the page says may not read the settings cause no request that fails (boilerplate #194)', async () => {
	const remove = embed( {
		settings: { short_prefix: 'go', short_nofollow: false },
		can_read_settings: false,
	} );
	requested = [];
	try {
		open( 'links' );
		await screen.findByText( /\/go\/partner/ );
		fireEvent.click(
			screen.getAllByRole( 'button', { name: 'Create short link' } )[ 0 ]
		);
		await screen.findByRole( 'dialog' );
		await waitFor( () =>
			expect(
				screen
					.getByRole( 'switch', { name: 'Hide from search engines' } )
					.getAttribute( 'aria-checked' )
			).toBe( 'false' )
		);
		expect( screen.queryByRole( 'tab', { name: 'Settings' } ) ).toBeNull();
		expect(
			requested.filter( ( path ) => path.startsWith( '/wp/v2/settings' ) )
		).toEqual( [] );
	} finally {
		remove();
	}
} );

test( 'settings: the prefix confirmed in the dialog is saved, not one typed while it loaded (#106)', async () => {
	open( 'settings' );
	const prefix = ( await screen.findByRole( 'textbox', {
		name: 'Prefix',
	} ) ) as HTMLInputElement;
	fireEvent.change( prefix, { target: { value: 'link' } } );
	fireEvent.click( screen.getByRole( 'button', { name: 'Save changes' } ) );
	// Typed before the number of short links arrived.
	fireEvent.change( prefix, { target: { value: 'out' } } );
	const dialog = await screen.findByRole( 'alertdialog' );
	expect( dialog.textContent ).toContain( '/link/' );
	fireEvent.click(
		within( dialog ).getByRole( 'button', { name: 'Move short links' } )
	);
	await waitFor( () => expect( stored.short_prefix ).toBe( 'link' ) );
	await waitFor( () =>
		expect(
			posts.find( ( p ) => p.path === '/wpfair-redirect/v1/redirects' )
				?.data
		).toMatchObject( { source: '/go/*', target: '/link/*' } )
	);
	// The later edit stays as an unsaved change.
	expect( prefix.value ).toBe( 'out' );
} );

test( 'a file import offers Show redirects and Undo import for exactly its rows (#112)', async () => {
	open( 'tools' );
	const input = ( await waitFor( () => {
		const found = document.querySelector( 'input[type="file"]' );
		expect( found ).toBeTruthy();
		return found;
	} ) ) as HTMLInputElement;
	fireEvent.change( input, {
		target: {
			files: [
				new File(
					[
						JSON.stringify( {
							redirects: [
								{ source: '/from-file-a', target: '/new' },
								{ source: '/from-file-b', target: '/new' },
							],
						} ),
					],
					'moved.json',
					{ type: 'application/json' }
				),
			],
		},
	} );
	fireEvent.click(
		await screen.findByRole( 'button', { name: 'Import 2 redirects' } )
	);
	await screen.findByRole( 'button', { name: 'Undo import' } );
	// Every batch that imports carries no run until the first answered; the DELETE names it.
	fireEvent.click( screen.getByRole( 'button', { name: 'Undo import' } ) );
	const dialog = await screen.findByRole( 'alertdialog' );
	expect( dialog.textContent ).toContain( 'Undo the import of moved.json?' );
	expect( dialog.textContent ).toContain( 'Earlier imports stay.' );
	fireEvent.click(
		within( dialog ).getByRole( 'button', { name: 'Undo import' } )
	);
	await waitFor( () =>
		expect(
			posts.some(
				( p ) =>
					p.path ===
					'/wpfair-redirect/v1/import/file?run=20261111102000-ab12'
			)
		).toBe( true )
	);
	await waitFor( () =>
		expect( snackbars() ).toContain( '2 imported redirects deleted.' )
	);
} );

test( 'Show redirects after a file import opens the list filtered to that file (#112)', async () => {
	redirects = [
		row( {} ),
		row( {
			id: 60,
			source: '/from-file',
			origin: 'import-file:20261111102000-ab12',
		} ),
	];
	filterNextList( 'import-file:20261111102000-ab12' );
	open( 'redirects' );
	expect( await screen.findByText( '/from-file' ) ).toBeTruthy();
	expect( screen.queryByText( '/old' ) ).toBeNull();
	// The filter names the import by the time it started.
	expect( originLabel( 'import-file:20261111102000-ab12' ) ).toMatch(
		/^File import, 11\/11\/26/
	);
	cleanup();
	// Taken once: the next visit shows the whole list.
	open( 'redirects' );
	expect( await screen.findByText( '/old' ) ).toBeTruthy();
} );

const chooseFile = async ( name: string, rows: object[] ) => {
	const input = ( await waitFor( () => {
		const found = document.querySelector( 'input[type="file"]' );
		expect( found ).toBeTruthy();
		return found;
	} ) ) as HTMLInputElement;
	fireEvent.change( input, {
		target: {
			files: [
				new File( [ JSON.stringify( { redirects: rows } ) ], name, {
					type: 'application/json',
				} ),
			],
		},
	} );
};

test( 'a file import that fails halfway keeps its run: Undo for what came in, Import again continues (#112)', async () => {
	failSecondBatch = true;
	open( 'tools' );
	await chooseFile(
		'big.json',
		Array.from( { length: 600 }, ( _, i ) => ( {
			source: `/big-${ i }`,
			target: '/new',
		} ) )
	);
	fireEvent.click(
		await screen.findByRole( 'button', { name: 'Import 600 redirects' } )
	);
	expect(
		await screen.findByText( 'You are probably offline.' )
	).toBeTruthy();
	// The first 500 came in and can be undone.
	expect(
		await screen.findByRole( 'button', { name: 'Undo import' } )
	).toBeTruthy();
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Import 600 redirects' } )
	);
	// While it runs, the result of the first attempt cannot be undone.
	const undoButton = screen.getByRole( 'button', { name: 'Undo import' } );
	expect(
		undoButton.hasAttribute( 'disabled' ) ||
			undoButton.getAttribute( 'aria-disabled' ) === 'true'
	).toBe( true );
	await waitFor( () => expect( runsSent ).toHaveLength( 4 ) );
	// First batch without a run, then always the run it answered with, also after the failure.
	expect( runsSent ).toEqual( [
		'',
		'20261111102000-ab12',
		'20261111102000-ab12',
		'20261111102000-ab12',
	] );
	// Done: the preview is gone, the result counts every redirect of the file over both attempts.
	await waitFor( () =>
		expect(
			screen.queryByRole( 'button', { name: 'Import 600 redirects' } )
		).toBeNull()
	);
	fireEvent.click( screen.getByRole( 'button', { name: 'Undo import' } ) );
	const dialog = await screen.findByRole( 'alertdialog' );
	expect( dialog.textContent ).toContain( 'Deletes the 600 redirects' );
} );

test( 'a file of short links offers Show short links, filtered to that file (#112)', async () => {
	open( 'tools' );
	await chooseFile( 'links.json', [
		{
			source: '/go/from-file',
			target: 'https://example.com/',
			kind: 'short',
		},
	] );
	fireEvent.click(
		await screen.findByRole( 'button', { name: 'Import 1 redirects' } )
	);
	const show = await screen.findByRole( 'button', {
		name: 'Show short links',
	} );
	expect(
		screen.queryByRole( 'button', { name: 'Show redirects' } )
	).toBeNull();
	fireEvent.click( show );
	expect(
		( await screen.findAllByRole( 'button', { name: '/go/from-file' } ) )
			.length
	).toBeGreaterThan( 0 );
	expect(
		screen.queryAllByRole( 'button', { name: '/go/partner' } )
	).toHaveLength( 0 );
	// Leaves nothing behind for the next test.
	fireEvent.click( screen.getByRole( 'tab', { name: 'Tools' } ) );
	fireEvent.click(
		await screen.findByRole( 'button', { name: 'Undo import' } )
	);
	fireEvent.click(
		within( await screen.findByRole( 'alertdialog' ) ).getByRole(
			'button',
			{
				name: 'Undo import',
			}
		)
	);
	await waitFor( () =>
		expect( screen.queryByRole( 'alertdialog' ) ).toBeNull()
	);
} );

test( 'undoing a half import and importing again counts from zero (#112)', async () => {
	failSecondBatch = true;
	open( 'tools' );
	await chooseFile(
		'again.json',
		Array.from( { length: 600 }, ( _, i ) => ( {
			source: `/again-${ i }`,
			target: '/new',
		} ) )
	);
	fireEvent.click(
		await screen.findByRole( 'button', { name: 'Import 600 redirects' } )
	);
	fireEvent.click(
		await screen.findByRole( 'button', { name: 'Undo import' } )
	);
	fireEvent.click(
		within( await screen.findByRole( 'alertdialog' ) ).getByRole(
			'button',
			{
				name: 'Undo import',
			}
		)
	);
	await waitFor( () =>
		expect( screen.queryByRole( 'alertdialog' ) ).toBeNull()
	);
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Import 600 redirects' } )
	);
	fireEvent.click(
		await screen.findByRole( 'button', { name: 'Undo import' } )
	);
	expect(
		( await screen.findByRole( 'alertdialog' ) ).textContent
	).toContain( 'Deletes the 600 redirects' );
	fireEvent.click(
		within( screen.getByRole( 'alertdialog' ) ).getByRole( 'button', {
			name: 'Undo import',
		} )
	);
	await waitFor( () =>
		expect( screen.queryByRole( 'alertdialog' ) ).toBeNull()
	);
} );

test( 'a new short link shows on top with a badge, the preview uses hyphens like the server (#114)', async () => {
	redirects = [
		row( {
			id: 2,
			kind: 'short',
			source: '/go/partner',
			target: 'https://example.com/',
			status_code: 307,
			hits: 99,
		} ),
	];
	open( 'links' );
	await screen.findAllByRole( 'button', { name: '/go/partner' } );
	fireEvent.click(
		screen.getAllByRole( 'button', { name: 'Create short link' } )[ 0 ]
	);
	const drawer = await screen.findByRole( 'dialog' );
	fireEvent.change(
		within( drawer ).getByRole( 'textbox', { name: 'Name' } ),
		{
			target: { value: 'Casual Apfelkuchen Insta' },
		}
	);
	expect( drawer.textContent ).toContain( '/go/Casual-Apfelkuchen-Insta.' );
	fireEvent.change(
		within( drawer ).getByRole( 'textbox', { name: 'Target URL' } ),
		{ target: { value: 'https://example.org/cake' } }
	);
	const save = within( drawer ).getAllByRole( 'button', {
		name: 'Create short link',
	} );
	fireEvent.click( save[ save.length - 1 ] );
	await waitFor( () => expect( screen.queryByRole( 'dialog' ) ).toBeNull() );
	// Sorted by clicks the new link (0) would be last; it is first, marked New.
	const rows = () => [ ...document.querySelectorAll( 'tbody tr' ) ];
	await waitFor( () => expect( rows() ).toHaveLength( 2 ) );
	expect( rows()[ 0 ].textContent ).toContain( 'New' );
	expect( rows()[ 1 ].textContent ).toContain( '/go/partner' );
	expect( rows()[ 1 ].textContent ).not.toContain( 'New' );
} );

test( 'a new short link offers Copy in its snackbar, copied like from the row menu (#167)', async () => {
	const writeText = vi.fn().mockResolvedValue( undefined );
	Object.assign( navigator, { clipboard: { writeText } } );
	redirects = [
		row( {
			id: 2,
			kind: 'short',
			source: '/go/partner',
			source_url: 'http://example.org/go/partner',
		} ),
	];
	open( 'links' );
	await screen.findAllByRole( 'button', { name: '/go/partner' } );
	fireEvent.click(
		screen.getAllByRole( 'button', { name: 'Create short link' } )[ 0 ]
	);
	const drawer = await screen.findByRole( 'dialog' );
	fireEvent.change(
		within( drawer ).getByRole( 'textbox', { name: 'Name' } ),
		{ target: { value: 'offer' } }
	);
	fireEvent.change(
		within( drawer ).getByRole( 'textbox', { name: 'Target URL' } ),
		{ target: { value: 'https://example.org/offer' } }
	);
	const save = within( drawer ).getAllByRole( 'button', {
		name: 'Create short link',
	} );
	fireEvent.click( save[ save.length - 1 ] );
	await waitFor( () =>
		expect( snackbars() ).toContain( '1 short link created.' )
	);
	const notice = select( noticesStore )
		.getNotices()
		.filter( ( n ) => n.content === '1 short link created.' )
		.pop()!;
	// One action, Copy (design.md: one action per notice); it copies the full short URL.
	expect( notice.actions.map( ( a ) => a.label ) ).toEqual( [ 'Copy' ] );
	await act( async () => {
		await ( notice.actions[ 0 ].onClick as () => Promise< void > )();
	} );
	expect( writeText ).toHaveBeenLastCalledWith( redirects[ 0 ].source_url );
	expect( snackbars() ).toContain( 'Link copied.' );

	// The row menu copies through the same helper.
	const line = screen
		.getAllByRole( 'button', { name: '/go/partner' } )[ 0 ]
		.closest( 'tr' )!;
	fireEvent.click(
		within( line ).getByRole( 'button', { name: 'Actions' } )
	);
	fireEvent.click(
		await screen.findByRole( 'menuitem', { name: 'Copy link' } )
	);
	await waitFor( () =>
		expect( writeText ).toHaveBeenLastCalledWith(
			'http://example.org/go/partner'
		)
	);
} );

test( 'Copy explains how to copy by hand when the clipboard is missing or refused (#167)', async () => {
	redirects = [
		row( {
			id: 2,
			kind: 'short',
			source: '/go/partner',
			source_url: 'http://example.org/go/partner',
		} ),
	];
	open( 'links' );
	const copyFromRow = async () => {
		const line = screen
			.getAllByRole( 'button', { name: '/go/partner' } )[ 0 ]
			.closest( 'tr' )!;
		fireEvent.click(
			within( line ).getByRole( 'button', { name: 'Actions' } )
		);
		fireEvent.click(
			await screen.findByRole( 'menuitem', { name: 'Copy link' } )
		);
	};
	const manual =
		'Copying is not possible here. Select the link and copy it: http://example.org/go/partner';
	const errors = () =>
		select( noticesStore )
			.getNotices()
			.filter( ( n ) => n.status === 'error' )
			.map( ( n ) => n.content );
	await screen.findAllByRole( 'button', { name: '/go/partner' } );

	Object.assign( navigator, { clipboard: undefined } );
	await copyFromRow();
	await waitFor( () => expect( errors() ).toContain( manual ) );

	const copied = () =>
		snackbars().filter( ( c ) => c === 'Link copied.' ).length;
	const before = {
		copied: copied(),
		manual: errors().filter( ( c ) => c === manual ).length,
	};
	const writeText = vi.fn().mockRejectedValue( new Error( 'denied' ) );
	Object.assign( navigator, { clipboard: { writeText } } );
	await copyFromRow();
	await waitFor( () =>
		expect(
			errors().filter( ( c ) => c === manual ).length
		).toBeGreaterThan( before.manual )
	);
	expect( writeText ).toHaveBeenCalled();
	expect( copied() ).toBe( before.copied );
} );

test( 'a regex redirect has no trailing slash switch and a hint without ^/ (#117)', async () => {
	redirects = [ row( { id: 70, source: '(a+)+$', match_type: 'regex' } ) ];
	open( 'redirects' );
	fireEvent.click(
		( await screen.findAllByRole( 'button', { name: '(a+)+$' } ) )[ 0 ]
	);
	const drawer = await screen.findByRole( 'dialog' );
	expect( drawer.textContent ).toContain( 'does not start with ^/' );
	// A regex opens with its options shown: the match type waits there (#224).
	expect(
		within( drawer ).getByRole( 'button', { name: 'Hide more options' } )
	).toBeTruthy();
	// The case switch is there, the slash switch is not.
	expect(
		within( drawer ).getByRole( 'switch', {
			name: 'Ignore upper and lower case',
		} )
	).toBeTruthy();
	expect(
		within( drawer ).queryByRole( 'switch', {
			name: 'Ignore a trailing slash',
		} )
	).toBeNull();
} );

test( 'an exact redirect keeps its trailing slash switch and has no regex hint (#117)', async () => {
	redirects = [ row( { id: 71, source: '/plain', match_type: 'exact' } ) ];
	open( 'redirects' );
	fireEvent.click(
		( await screen.findAllByRole( 'button', { name: '/plain' } ) )[ 0 ]
	);
	const exact = await screen.findByRole( 'dialog' );
	fireEvent.click(
		within( exact ).getByRole( 'button', { name: 'Show more options' } )
	);
	expect(
		within( exact ).getByRole( 'switch', {
			name: 'Ignore a trailing slash',
		} )
	).toBeTruthy();
	expect( exact.textContent ).not.toContain( 'does not start with ^/' );
} );

test( 'the drawer keeps the match type under more options and opens them for a duplicate (#224)', async () => {
	redirects = [
		row( {
			id: 80,
			source: '/dup',
			target_type: 'post',
			target: '',
			target_id: 11,
			target_title: 'About us',
			conditions: [ { type: 'device', operator: 'is', value: 'mobile' } ],
			ends_at: '2030-01-01T00:00:00Z',
		} ),
	];
	open( 'redirects' );
	const line = ( await screen.findByText( '/dup' ) ).closest( 'tr' )!;
	// A post target reads as its title, not in the code font.
	expect( within( line ).getByText( 'About us' ).className ).not.toContain(
		'fair-code'
	);
	fireEvent.click(
		within( line ).getByRole( 'button', { name: 'Actions' } )
	);
	fireEvent.click(
		await screen.findByRole( 'menuitem', { name: 'Duplicate' } )
	);
	const drawer = await screen.findByRole( 'dialog' );
	expect( drawer.textContent ).toContain( 'Redirects to: About us' );
	expect( drawer.textContent ).not.toContain( '#11' );
	// The copied condition and end date are in sight, with the match type.
	expect(
		within( drawer ).getByRole( 'button', { name: 'Hide more options' } )
	).toBeTruthy();
	expect(
		within( drawer ).getByRole( 'combobox', { name: 'Match' } )
	).toBeTruthy();
} );

test( 'a new redirect asks for the match type only under more options (#224)', async () => {
	open( 'redirects' );
	await screen.findByText( '/old' );
	fireEvent.click(
		(
			await screen.findAllByRole( 'button', { name: 'Create redirect' } )
		)[ 0 ]
	);
	const drawer = await screen.findByRole( 'dialog' );
	expect(
		within( drawer ).queryByRole( 'combobox', { name: 'Match' } )
	).toBeNull();
	fireEvent.click(
		within( drawer ).getByRole( 'button', { name: 'Show more options' } )
	);
	expect(
		within( drawer ).getByRole( 'combobox', { name: 'Match' } )
	).toBeTruthy();
} );

test( 'an end before the start is marked at the date fields and not sent (#224)', async () => {
	open( 'redirects' );
	await screen.findByText( '/old' );
	fireEvent.click(
		(
			await screen.findAllByRole( 'button', { name: 'Create redirect' } )
		)[ 0 ]
	);
	const drawer = await screen.findByRole( 'dialog' );
	fireEvent.change(
		within( drawer ).getByRole( 'textbox', { name: 'Source' } ),
		{ target: { value: '/sale' } }
	);
	fireEvent.change(
		within( drawer ).getByRole( 'textbox', { name: 'Target URL' } ),
		{ target: { value: '/shop' } }
	);
	fireEvent.click(
		within( drawer ).getByRole( 'button', { name: 'Show more options' } )
	);
	const from = within( drawer ).getByLabelText( 'Active from' );
	const until = within( drawer ).getByLabelText( 'Active until' );
	fireEvent.change( from, { target: { value: '2030-02-01T10:00' } } );
	fireEvent.change( until, { target: { value: '2030-01-01T10:00' } } );
	expect( from.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
	expect( until.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
	expect( drawer.textContent ).toContain(
		'The end date is before the start date. Change one of them.'
	);
	const before = posts.length;
	const buttons = within( drawer ).getAllByRole( 'button', {
		name: 'Create redirect',
	} );
	fireEvent.click( buttons[ buttons.length - 1 ] );
	await waitFor( () =>
		expect( until.ownerDocument.activeElement ).toBe( until )
	);
	expect( posts.length ).toBe( before );
	// Fixed, the fields are no longer marked.
	fireEvent.change( until, { target: { value: '2030-03-01T10:00' } } );
	expect( until.getAttribute( 'aria-invalid' ) ).toBe( 'false' );
} );

test( 'the default status code in the settings describes the chosen code (#224)', async () => {
	open( 'settings' );
	const code = await screen.findByRole( 'combobox', { name: 'Status code' } );
	const group = code.closest( '.fair-setting' ) as HTMLElement;
	expect( group.textContent ).toContain( 'Search engines move the ranking.' );
	fireEvent.click( code );
	pick( await screen.findByRole( 'option', { name: /^302/ } ) );
	await waitFor( () =>
		expect( group.textContent ).toContain(
			'Temporary. Search engines keep the old URL.'
		)
	);
	expect( group.textContent ).not.toContain(
		'Search engines move the ranking.'
	);
} );

test( 'short links offer no export for the web server in their row menu (#224)', async () => {
	open( 'links' );
	const line = (
		await screen.findAllByRole( 'button', { name: '/go/partner' } )
	)[ 0 ].closest( 'tr' )!;
	fireEvent.click(
		within( line ).getByRole( 'button', { name: 'Actions' } )
	);
	expect(
		await screen.findByRole( 'menuitem', { name: 'Copy link' } )
	).toBeTruthy();
	expect(
		screen.queryByRole( 'menuitem', { name: 'Export for the web server' } )
	).toBeNull();
} );

test( 'a chart without clicks says so instead of drawing a flat line (#117)', () => {
	render( <DayChart days={ fillDays( [] ) } /> );
	expect( screen.getByText( 'No clicks in the last 30 days.' ) ).toBeTruthy();
	expect( document.querySelector( '.fair-chart' ) ).toBeNull();
	cleanup();
	render(
		<DayChart
			days={ fillDays( [
				{
					day: new Date().toISOString().slice( 0, 10 ),
					hits: 3,
					mobile: 0,
					bots: 0,
				},
			] ) }
		/>
	);
	expect( document.querySelector( '.fair-chart' ) ).toBeTruthy();
} );

test( 'snackbars of the list name count and object and undo what can be undone (#117)', async () => {
	redirects = [
		row( { id: 80, source: '/on', enabled: true, group_name: 'Shop' } ),
	];
	open( 'redirects' );
	const notice = ( text: string ) =>
		// The newest one: notices of earlier tests stay in the store.
		select( noticesStore )
			.getNotices()
			.filter( ( n ) => n.content === text )
			.pop()!;
	const undo = ( text: string ) =>
		act( () =>
			( notice( text ).actions[ 0 ].onClick as () => Promise< void > )()
		);
	// Turn off, then undo: the row is turned on again.
	const line = ( await screen.findByText( '/on' ) ).closest( 'tr' )!;
	fireEvent.click(
		within( line ).getByRole( 'button', { name: 'Actions' } )
	);
	fireEvent.click(
		await screen.findByRole( 'menuitem', { name: 'Turn off' } )
	);
	await waitFor( () =>
		expect( snackbars() ).toContain( '1 redirect turned off.' )
	);
	await undo( '1 redirect turned off.' );
	const batches = () =>
		posts
			.filter( ( p ) => p.path === '/wpfair-redirect/v1/redirects/batch' )
			.map( ( p ) => p.data );
	expect( batches() ).toEqual( [
		{ action: 'disable', ids: [ 80 ], value: undefined },
		{ action: 'enable', ids: [ 80 ], value: undefined },
	] );
	// Quick add, then undo: the new row is deleted again.
	const form = screen
		.getByRole( 'textbox', { name: 'Source' } )
		.closest( 'form' )!;
	fireEvent.change(
		within( form ).getByRole( 'textbox', { name: 'Source' } ),
		{
			target: { value: '/added' },
		}
	);
	fireEvent.change(
		within( form ).getByRole( 'textbox', { name: 'Target URL' } ),
		{ target: { value: '/elsewhere' } }
	);
	fireEvent.submit( form );
	expect( await screen.findByText( '/added' ) ).toBeTruthy();
	await undo( '1 redirect created.' );
	const rows = () =>
		[ ...document.querySelectorAll( 'tbody tr' ) ].map(
			( r ) => r.textContent ?? ''
		);
	await waitFor( () =>
		expect( rows().some( ( r ) => r.includes( '/added' ) ) ).toBe( false )
	);
	expect( batches()[ 2 ] ).toMatchObject( { action: 'delete', ids: [ 11 ] } );
} );

test( 'only a link in the content of a post names the link in the editor URL (#120)', () => {
	const link = {
		url: 'http://example.org/lost/',
		field: '',
		found_in: {
			type: 'post',
			id: 1,
			title: 'Hello',
			edit_url: 'http://example.org/wp-admin/post.php?post=1&action=edit',
			view_url: '',
		},
	} as unknown as BrokenLink;
	expect( editUrl( link ) ).toBe(
		'http://example.org/wp-admin/post.php?post=1&action=edit&wpfair-redirect-link=http%3A%2F%2Fexample.org%2Flost%2F'
	);
	// An ACF field or a menu: the editor opens as it is.
	expect( editUrl( { ...link, field: 'Teaser › Link' } ) ).toBe(
		link.found_in.edit_url
	);
	expect(
		editUrl( {
			...link,
			found_in: { ...link.found_in, type: 'menu' },
		} )
	).toBe( link.found_in.edit_url );
	expect(
		editUrl( { ...link, found_in: { ...link.found_in, edit_url: '' } } )
	).toBe( '' );
} );

test( 'a short link row opens its QR code with one click (#142)', async () => {
	redirects = [
		row( {} ),
		row( {
			id: 2,
			kind: 'short',
			source: '/go/partner',
			source_url: 'http://example.org/go/partner',
		} ),
	];
	open( 'links' );
	fireEvent.click(
		await screen.findByRole( 'button', {
			name: 'QR code for http://example.org/go/partner',
		} )
	);
	expect(
		await screen.findByAltText(
			'QR code for http://example.org/go/partner'
		)
	).toBeTruthy();
	// Redirects have no QR code.
	cleanup();
	open( 'redirects' );
	await screen.findAllByRole( 'button', { name: '/old' } );
	expect(
		screen.queryByRole( 'button', { name: /^QR code for/ } )
	).toBeNull();
} );

test( 'a drawer with changes asks before it drops them, one without closes at once (#111)', async () => {
	open( 'links' );
	fireEvent.click(
		( await screen.findAllByRole( 'button', { name: '/go/partner' } ) )[ 0 ]
	);
	const drawer = await screen.findByRole( 'dialog' );
	// Unchanged: Cancel closes without a question.
	fireEvent.click(
		within( drawer ).getByRole( 'button', { name: 'Cancel' } )
	);
	await waitFor( () => expect( screen.queryByRole( 'dialog' ) ).toBeNull() );
	expect( screen.queryByRole( 'alertdialog' ) ).toBeNull();

	fireEvent.click(
		( await screen.findAllByRole( 'button', { name: '/go/partner' } ) )[ 0 ]
	);
	const again = await screen.findByRole( 'dialog' );
	// A name changed and changed back is no change: Escape closes without a question.
	const name = within( again ).getByRole( 'textbox', { name: 'Name' } );
	fireEvent.change( name, { target: { value: '/partner' } } );
	const slash = new Event( 'beforeunload', { cancelable: true } );
	window.dispatchEvent( slash );
	expect( slash.defaultPrevented ).toBe( true );
	fireEvent.change( name, { target: { value: 'partner-edit' } } );
	fireEvent.change( name, { target: { value: 'partner' } } );
	fireEvent.keyDown( again, { key: 'Escape' } );
	await waitFor( () => expect( screen.queryByRole( 'dialog' ) ).toBeNull() );
	expect( screen.queryByRole( 'alertdialog' ) ).toBeNull();
	fireEvent.click(
		( await screen.findAllByRole( 'button', { name: '/go/partner' } ) )[ 0 ]
	);
	await screen.findByRole( 'dialog' );
	fireEvent.change(
		within( screen.getByRole( 'dialog' ) ).getByRole( 'textbox', {
			name: 'Target URL',
		} ),
		{ target: { value: 'https://example.com/changed' } }
	);
	// The browser warns before the page is left.
	const leave = new Event( 'beforeunload', { cancelable: true } );
	window.dispatchEvent( leave );
	expect( leave.defaultPrevented ).toBe( true );
	fireEvent.keyDown( screen.getByRole( 'dialog' ), { key: 'Escape' } );
	const ask = await screen.findByRole( 'alertdialog' );
	expect( ask.textContent ).toContain( 'Discard changes?' );
	fireEvent.click(
		within( ask ).getByRole( 'button', { name: 'Keep editing' } )
	);
	await waitFor( () =>
		expect( screen.queryByRole( 'alertdialog' ) ).toBeNull()
	);
	expect(
		(
			within( screen.getByRole( 'dialog' ) ).getByRole( 'textbox', {
				name: 'Target URL',
			} ) as HTMLInputElement
		 ).value
	).toBe( 'https://example.com/changed' );
	fireEvent.click(
		within( screen.getByRole( 'dialog' ) ).getByRole( 'button', {
			name: 'Cancel',
		} )
	);
	fireEvent.click(
		within( await screen.findByRole( 'alertdialog' ) ).getByRole(
			'button',
			{
				name: 'Discard changes',
			}
		)
	);
	await waitFor( () => expect( screen.queryByRole( 'dialog' ) ).toBeNull() );
	const after = new Event( 'beforeunload', { cancelable: true } );
	window.dispatchEvent( after );
	expect( after.defaultPrevented ).toBe( false );
	expect( lastUpdate ).toBeUndefined();
} );

test( 'leaving the page with unsaved settings warns, without changes it does not (#111)', async () => {
	open( 'settings' );
	const days = ( await screen.findByRole( 'spinbutton', {
		name: 'Keep entries for (days)',
	} ) ) as HTMLInputElement;
	const leaves = () => {
		const event = new Event( 'beforeunload', { cancelable: true } );
		window.dispatchEvent( event );
		return event.defaultPrevented;
	};
	expect( leaves() ).toBe( false );
	fireEvent.change( days, { target: { value: '90' } } );
	await waitFor( () => expect( leaves() ).toBe( true ) );

	// Another tab asks too; "Keep editing" stays, "Discard changes" drops the draft and switches.
	fireEvent.click( screen.getByRole( 'tab', { name: 'Overview' } ) );
	fireEvent.click(
		within( await screen.findByRole( 'alertdialog' ) ).getByRole(
			'button',
			{
				name: 'Keep editing',
			}
		)
	);
	await waitFor( () =>
		expect( screen.queryByRole( 'alertdialog' ) ).toBeNull()
	);
	expect(
		screen.getByRole( 'tab', { name: 'Settings', selected: true } )
	).toBeTruthy();
	expect( days.value ).toBe( '90' );
	fireEvent.click( screen.getByRole( 'tab', { name: 'Overview' } ) );
	fireEvent.click(
		within( await screen.findByRole( 'alertdialog' ) ).getByRole(
			'button',
			{
				name: 'Discard changes',
			}
		)
	);
	await waitFor( () =>
		expect(
			screen.getByRole( 'tab', { name: 'Overview', selected: true } )
		).toBeTruthy()
	);
	expect( leaves() ).toBe( false );
} );

test( 'switching tabs while the settings save does not ask (#111)', async () => {
	open( 'settings' );
	const days = ( await screen.findByRole( 'spinbutton', {
		name: 'Keep entries for (days)',
	} ) ) as HTMLInputElement;
	fireEvent.change( days, { target: { value: '90' } } );
	fireEvent.click(
		await screen.findByRole( 'button', { name: 'Save changes' } )
	);
	fireEvent.click( screen.getByRole( 'tab', { name: 'Overview' } ) );
	expect( screen.queryByRole( 'alertdialog' ) ).toBeNull();
	await waitFor( () =>
		expect(
			screen.getByRole( 'tab', { name: 'Overview', selected: true } )
		).toBeTruthy()
	);
} );

test( 'the tour shows once on the Overview and walks the four main functions and Statistics (#139, #160)', async () => {
	dispatch( preferencesStore ).set( 'wpfair-redirect', 'tour-main', false );
	open( 'overview' );
	// No step for Overview, Tools or Settings (#160).
	const tour = await screen.findByRole( 'dialog', { name: 'Redirects' } );
	expect( tour.textContent ).toContain( 'Step 1 of 5' );
	// The four functions point at their card, so the step sits below the cards, not over them (#183).
	expect(
		document.querySelector( '.fair-stat-link[href*="tab=redirects"]' )
			?.textContent
	).toContain( 'Redirects' );
	const titles = [
		'404 errors',
		'Broken links',
		'Short links',
		'Statistics',
	];
	for ( const title of titles ) {
		fireEvent.click( screen.getByRole( 'button', { name: 'Next' } ) );
		expect(
			( await screen.findByRole( 'dialog', { name: title } ) ).textContent
		).toContain( `Step ${ titles.indexOf( title ) + 2 } of 5` );
	}
	fireEvent.click( screen.getByRole( 'button', { name: 'Finish tour' } ) );
	await waitFor( () =>
		expect(
			screen.queryByRole( 'dialog', { name: 'Statistics' } )
		).toBeNull()
	);
	expect(
		select( preferencesStore ).get( 'wpfair-redirect', 'tour-main' )
	).toBe( true );
	// Done for this user: the next visit shows no tour.
	cleanup();
	open( 'overview' );
	await screen.findAllByText( /^1[,.]234$/ );
	expect( screen.queryByText( /Step 1 of 5/ ) ).toBeNull();
} );

test( 'skipping ends the tour; a visit from the import notice shows none (#139)', async () => {
	dispatch( preferencesStore ).set( 'wpfair-redirect', 'tour-main', false );
	window.history.replaceState(
		null,
		'',
		`${ ADMIN_URL }&tab=tools#import-from-plugins`
	);
	render( <Main /> );
	fireEvent.click( await screen.findByRole( 'tab', { name: 'Overview' } ) );
	await screen.findAllByText( /^1[,.]234$/ );
	expect( screen.queryByText( /Step 1 of 5/ ) ).toBeNull();
	cleanup();

	open( 'overview' );
	await screen.findByText( 'Step 1 of 5' );
	fireEvent.click( screen.getByRole( 'button', { name: 'Skip tour' } ) );
	await waitFor( () =>
		expect( screen.queryByText( /Step 1 of 5/ ) ).toBeNull()
	);
	expect(
		select( preferencesStore ).get( 'wpfair-redirect', 'tour-main' )
	).toBe( true );
} );

test( 'Statistics is a tab after Short links and shows short links or redirects (#141)', async () => {
	open( 'overview' );
	const tabs = ( await screen.findAllByRole( 'tab' ) ).map(
		( tab ) => tab.textContent
	);
	expect( tabs.indexOf( 'Statistics' ) ).toBe(
		tabs.indexOf( 'Short links' ) + 1
	);
	fireEvent.click( screen.getByRole( 'tab', { name: 'Statistics' } ) );
	await waitFor( () => expect( statsQueries.length ).toBeGreaterThan( 0 ) );
	expect( statsQueries[ statsQueries.length - 1 ].get( 'kind' ) ).toBe(
		'short'
	);
	// No second row of tabs: short links or redirects is the first filter.
	expect( screen.getAllByRole( 'tablist' ) ).toHaveLength( 1 );
	fireEvent.click( screen.getByRole( 'combobox', { name: 'Show' } ) );
	pick( await screen.findByRole( 'option', { name: 'Redirects' } ) );
	await waitFor( () =>
		expect( statsQueries[ statsQueries.length - 1 ].get( 'kind' ) ).toBe(
			'redirect'
		)
	);
	expect( new URLSearchParams( window.location.search ).get( 'kind' ) ).toBe(
		'redirects'
	);
	// The plugin's own tabs stay.
	expect(
		screen.getByRole( 'tab', { name: 'Statistics', selected: true } )
	).toBeTruthy();
	expect( screen.getByRole( 'tab', { name: 'Overview' } ) ).toBeTruthy();
} );

test( 'a row names its conditions and schedule under the source (#183)', () => {
	const now = Date.parse( '2026-12-01T12:00:00Z' );
	const base = {
		conditions: [],
		starts_at: null,
		ends_at: null,
		max_hits: 0,
		hits: 0,
	};
	expect( limitsNote( base, false, now ) ).toBe( '' );
	// "Only when the page does not exist" of automatic redirects is no news.
	expect(
		limitsNote(
			{
				...base,
				conditions: [
					{ type: 'not_found', operator: 'is', value: 'yes' },
				],
			},
			false,
			now
		)
	).toBe( '' );
	expect(
		limitsNote(
			{
				...base,
				conditions: [
					{ type: 'device', operator: 'is', value: 'mobile' },
					{ type: 'not_found', operator: 'is', value: 'yes' },
				],
				starts_at: '2026-12-10 00:00:00',
				max_hits: 1000,
			},
			false,
			now
		)
	).toMatch( /^1 condition · Starts .+ · Ends after 1,000 hits$/ );
	expect( limitsNote( { ...base, max_hits: 5 }, true, now ) ).toBe(
		'Ends after 5 clicks'
	);
	// A reached end is the Status column's Ended badge, not a line here.
	expect(
		limitsNote( { ...base, ends_at: '2026-11-01 00:00:00' }, false, now )
	).toBe( '' );
} );

test( 'status codes and the query string are explained in plain words (#183)', async () => {
	// One name per code, the same in the list, the dropdowns, the filter and the tester (#223).
	expect( codeLabel( 301 ) ).toBe( '301 Permanent' );
	expect( codeLabel( 302 ) ).toBe( '302 Temporary' );
	expect( codeLabel( 307 ) ).toBe( '307 Temporary' );
	expect( codeLabel( 308 ) ).toBe( '308 Permanent' );
	expect( codeLabel( 410 ) ).toBe( '410 Gone' );
	// A code wpfair Redirect does not send, such as another plugin's in the trace, stays a number.
	expect( codeLabel( 300 ) ).toBe( '300' );
	expect( queryHelp( 'ignore' ) ).toBe(
		'The query string is the part of a URL after the ?, such as ?ref=news. Ignore the query string and drop it.'
	);
	redirects = [
		row( {
			id: 80,
			source: '/scheduled',
			status_code: 307,
			conditions: [ { type: 'device', operator: 'is', value: 'mobile' } ],
		} ),
	];
	open( 'redirects' );
	expect( await screen.findByText( '307 Temporary' ) ).toBeTruthy();
	expect( screen.getByText( '1 condition' ) ).toBeTruthy();
	// The drawer opens its further options by itself when the redirect has values there; the button says so.
	fireEvent.click(
		( await screen.findAllByRole( 'button', { name: '/scheduled' } ) )[ 0 ]
	);
	const drawer = await screen.findByRole( 'dialog' );
	const toggle = within( drawer ).getByRole( 'button', {
		name: 'Hide more options',
	} );
	expect( toggle.getAttribute( 'aria-expanded' ) ).toBe( 'true' );
	// The match type names itself: "Exact URL", not "Exact" (#183).
	expect( drawer.textContent ).toContain( 'Exact URL' );
} );

test( 'earlier file imports that cannot be loaded say so with Retry (#183)', async () => {
	redirects = [
		row( {
			id: 62,
			source: '/from-before',
			origin: 'import-file:20261111102000-ab12',
		} ),
	];
	failRuns = true;
	try {
		open( 'tools' );
		expect(
			await screen.findByText(
				'The earlier file imports could not be loaded.'
			)
		).toBeTruthy();
		expect( screen.getByText( 'You are probably offline.' ) ).toBeTruthy();
		expect( screen.queryByText( 'Earlier file imports' ) ).toBeNull();
		fireEvent.click( screen.getByRole( 'button', { name: 'Try again' } ) );
		expect(
			await screen.findByText( 'Earlier file imports' )
		).toBeTruthy();
		expect(
			screen.queryByText(
				'The earlier file imports could not be loaded.'
			)
		).toBeNull();
	} finally {
		failRuns = false;
	}
} );

test( 'an earlier file import keeps Undo import after a reload (#183)', async () => {
	redirects = [
		row( {} ),
		row( {
			id: 61,
			source: '/from-yesterday',
			origin: 'import-file:20261111102000-ab12',
		} ),
	];
	open( 'tools' );
	await screen.findByText( 'Earlier file imports' );
	expect( screen.getByText( '1 redirect' ) ).toBeTruthy();
	fireEvent.click( screen.getByRole( 'button', { name: 'Undo import' } ) );
	const dialog = await screen.findByRole( 'alertdialog' );
	expect( dialog.textContent ).toMatch(
		/Undo the file import from 11\/11\/26.*\?/
	);
	fireEvent.click(
		within( dialog ).getByRole( 'button', { name: 'Undo import' } )
	);
	await waitFor( () =>
		expect(
			posts.some(
				( p ) =>
					p.path ===
					'/wpfair-redirect/v1/import/file?run=20261111102000-ab12'
			)
		).toBe( true )
	);
	// Undone: the list of earlier imports is empty again.
	await waitFor( () =>
		expect( screen.queryByText( 'Earlier file imports' ) ).toBeNull()
	);
} );

test( 'skipped CSV rows name their row in the spreadsheet (#183)', () => {
	const named = csvRows( 'source,target\n/a,/b\n,/c\n' );
	expect( named.ok && named.rows.map( ( r ) => r._row ) ).toEqual( [
		'2',
		'3',
	] );
	// Without a header the first line is row 1.
	const plain = csvRows( '/a,/b,301\n' );
	expect( plain.ok && plain.rows[ 0 ]._row ).toBe( '1' );
	// Blank lines are rows in a spreadsheet too, leading and between records; a quoted cell with line breaks
	// is one row (Codex pass 1).
	const gaps = csvRows(
		'\nsource,target,note\r\n/a,/b,x\n\n   \n,/c,"two\nlines"\n/d,/e,\n'
	);
	expect( gaps.ok && gaps.rows.map( ( r ) => r._row ) ).toEqual( [
		'3',
		'6',
		'7',
	] );
	expect( gaps.ok && gaps.rows[ 1 ].note ).toBe( 'two\nlines' );
	expect( exampleLabel( { source: '/x', reason: 'r', row: 4 } ) ).toBe(
		'Row 4: /x'
	);
	expect( exampleLabel( { source: '', reason: 'r', row: 3 } ) ).toBe(
		'Row 3'
	);
	expect( exampleLabel( { source: '/x', reason: 'r' } ) ).toBe( '/x' );
} );
