/**
 * Types and requests of the REST routes under fair-redirect/v1 (src/rest/). Every request goes through
 * apiFetch, which sends the REST nonce.
 */
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

export const NS = '/fair-redirect/v1';

export type Condition = { type: string; operator: string; value: string };

export type Redirect = {
	id: number;
	source: string;
	match_type: 'exact' | 'wildcard' | 'regex';
	ignore_case: boolean;
	ignore_slash: boolean;
	query_mode: 'pass' | 'ignore' | 'exact';
	target_type: 'url' | 'post' | 'term' | 'none';
	target: string;
	target_id: number;
	target_url: string;
	/** URL of an exact source, to try the redirect; '' for patterns. */
	source_url: string;
	target_title: string;
	status_code: number;
	conditions: Condition[];
	group_name: string;
	note: string;
	enabled: boolean;
	position: number;
	starts_at: string | null;
	ends_at: string | null;
	/** Hits after which the redirect ends; 0 for no limit. */
	max_hits: number;
	/** Where visitors go after the end; '' for nowhere. */
	fallback: string;
	/** Further targets of a short link; null for one target (#64). */
	rotation: Rotation | null;
	/** Answer of the external target at the last check (#60): HTTP status, 1 no answer, 2 not checked, 0 never. */
	target_status: number;
	target_checked: string | null;
	hits: number;
	last_hit: string | null;
	origin: string;
	kind: 'redirect' | 'short';
	nofollow: boolean;
	created_at: string;
	updated_at: string;
};

export type RedirectInput = Partial<
	Omit<
		Redirect,
		| 'id'
		| 'hits'
		| 'last_hit'
		| 'created_at'
		| 'updated_at'
		| 'target_url'
		| 'target_title'
		| 'target_status'
		| 'target_checked'
	>
>;

export type ErrorEntry = {
	id: number;
	url: string;
	full_url: string;
	hits: number;
	first_seen: string;
	last_seen: string;
	referrer: string;
	agent: string;
	status: 'open' | 'ignored' | 'fixed';
	redirect_id: number;
};

export type Suggestion = {
	id: number;
	title: string;
	url: string;
	type: string;
	score: number;
};

/** A link in the content whose answer is a problem (#89). */
export type BrokenLink = {
	id: number;
	url: string;
	internal: boolean;
	kind: 'link' | 'image';
	/** HTTP status, 1 for no answer. */
	status: number;
	problem: 'broken' | 'redirect';
	/** Where a redirecting link leads; '' otherwise. */
	location: string;
	/** null while it waits for the next check. */
	checked: string | null;
	ignored: boolean;
	/** The ACF field or block the link sits in; '' for the content (#93). */
	field: string;
	found_in: {
		type: 'post' | 'menu' | 'option';
		id: number;
		title: string;
		edit_url: string;
		view_url: string;
	};
};

export type LinkScanState = {
	phase: 'idle' | 'posts' | 'menus' | 'prune' | 'check' | 'done';
	running: boolean;
	started: string | null;
	finished: string | null;
	external: boolean;
	/** The site could not reach itself; internal links were checked on the site only. */
	local: boolean;
	scanned: number;
	checked: number;
	remaining?: number;
};

export type LinkData = {
	items: BrokenLink[];
	summary: {
		links: number;
		urls: number;
		unchecked: number;
		external_unchecked: number;
	};
	state: LinkScanState;
};

export type Overview = {
	redirects: number;
	short: number;
	disabled: number;
	errors: { open: number; ignored: number; fixed: number };
	stats: {
		hits: number;
		mobile: number;
		bots: number;
		short: number;
		days: DayStat[];
		top: { id: number; source: string; hits: number }[];
	};
	settings: { stats: boolean; log_404: boolean };
	still_active: StillActive[];
};

export type DayStat = {
	day: string;
	hits: number;
	mobile: number;
	bots: number;
};
export type RedirectStats = {
	days: DayStat[];
	referrers: { host: string; hits: number; last_seen: string }[];
	/** Hits that came with a referring site, all of them, not only the listed ones. */
	referred: number;
	/** Hits per target of a rotating short link (#64); empty without rotation. */
	targets: { url: string; weight: number; hits: number }[];
	/** Hits in the window by device type, browser family and country (#65). */
	breakdown?: Record<
		'device' | 'browser' | 'country',
		{ value: string; hits: number }[]
	>;
};

/** Further targets of a short link (#64). */
export type Rotation = {
	mode: 'random' | 'turn';
	/** Weight of the short link's own target. */
	weight: number;
	targets: { url: string; weight: number }[];
};

export type Problem = {
	type: 'expired' | 'target_missing' | 'loop' | 'chain' | 'hides_page';
	id: number;
	source: string;
	message: string;
	fixable: boolean;
};

export type Trace = {
	steps: {
		url: string;
		id: number;
		source: string;
		code: number;
		target: string;
		external: boolean;
	}[];
	final: string;
	result: 'none' | 'ok' | 'gone' | 'loop' | 'external' | 'too_long';
	exists: boolean;
};

export type ImportSource = {
	id: string;
	label: string;
	redirects: number;
	errors: number;
	imported: number;
	drops_data: boolean;
	notes: string;
	/** The plugin is active; it keeps redirecting what was imported, perhaps before Fair Redirect. */
	active: boolean;
	/** How to turn its redirects off, and where. */
	turn_off: string;
	turn_off_url: string;
};

/** A plugin whose redirects were imported and that still redirects them. */
export type StillActive = {
	id: string;
	label: string;
	redirects: number;
	imported: number;
	turn_off: string;
	turn_off_url: string;
};

export type TraceEntry = {
	id: string;
	time: string;
	method: string;
	url: string;
	target: string;
	code: number;
	by: string;
	context: string;
	logged_in: boolean;
	redirect_id: number;
	origin: {
		type: string;
		slug: string;
		name?: string;
		file?: string;
		line?: number;
		function?: string;
	};
	frames: string[];
};

export type TraceState = {
	active: boolean;
	until: string | null;
	started: string | null;
	now: string;
	entries: TraceEntry[];
};

/** One line of a dry run: what the redirect will be, and the item to send back when it is chosen. */
export type PreviewItem = {
	key: string;
	source: string;
	target: string;
	code: number;
	match_type: string;
	kind: string;
	status: 'new' | 'exists' | 'skipped';
	reason: string;
	item: Record< string, unknown > | null;
};

export type ExportFile = {
	filename: string;
	type: string;
	content: string;
	count: number;
	skipped: number;
	/** Redirects a server format leaves out, with the reason. */
	left_out: { id: number; source: string; reason: string }[];
};

export type BatchResult = {
	processed: number;
	created: number;
	exists: number;
	skipped: number;
	reasons: Record< string, number >;
	examples: { source: string; reason: string }[];
	next: number;
	done: boolean;
	total: number;
	items?: Omit< PreviewItem, 'key' >[];
};

/**
 * The message of a failed request. For invalid input WordPress says only "Invalid parameter(s)" and puts
 * the real message per field in data.params.
 */
export const message = ( error: unknown ): string => {
	const { message: text, data } = ( error ?? {} ) as {
		message?: string;
		data?: { params?: unknown };
	};
	// For missing input `params` is a list of names, not messages; then the summary is the better text.
	const params = data?.params;
	const field =
		params && typeof params === 'object' && ! Array.isArray( params )
			? Object.values( params as Record< string, unknown > ).find(
					( value ) => typeof value === 'string' && value !== ''
				)
			: undefined;
	return (
		( field as string | undefined ) ||
		text ||
		__( 'The server did not answer.', 'fair-redirect' )
	);
};

/**
 * Every row of a list route, in pages of 1000.
 * shortcut: loads the whole list into the browser for ListView; fine for tens of thousands of rows,
 * server-side paging through DataViews once a site has more.
 *
 * @param path Route with query, without page arguments.
 */
export async function loadAll< T >( path: string ): Promise< T[] > {
	const rows: T[] = [];
	for ( let page = 1; page < 200; page++ ) {
		const glue = path.includes( '?' ) ? '&' : '?';
		const batch = await apiFetch< T[] >( {
			path: `${ path }${ glue }per_page=1000&page=${ page }`,
		} );
		rows.push( ...batch );
		if ( batch.length < 1000 ) {
			break;
		}
	}
	return rows;
}

export const api = {
	redirects: ( kind: 'redirect' | 'short' ) =>
		loadAll< Redirect >( `${ NS }/redirects?kind=${ kind }` ),
	create: ( data: RedirectInput ) =>
		apiFetch< Redirect >( {
			path: `${ NS }/redirects`,
			method: 'POST',
			data,
		} ),
	update: ( id: number, data: RedirectInput ) =>
		apiFetch< Redirect >( {
			path: `${ NS }/redirects/${ id }`,
			method: 'PUT',
			data,
		} ),
	batch: (
		action: 'enable' | 'disable' | 'delete' | 'group' | 'status_code',
		ids: number[],
		value?: string | number
	) =>
		apiFetch< { changed: number } >( {
			path: `${ NS }/redirects/batch`,
			method: 'POST',
			data: { action, ids, value },
		} ),
	stats: ( id: number, days = 30 ) =>
		apiFetch< RedirectStats >( {
			path: `${ NS }/redirects/${ id }/stats?days=${ days }`,
		} ),
	overview: () => apiFetch< Overview >( { path: `${ NS }/overview` } ),
	health: ( fresh = false ) =>
		apiFetch< { problems: Problem[]; checked_at: string } >( {
			path: `${ NS }/health${ fresh ? '?fresh=1' : '' }`,
		} ),
	/** One batch of the target check (#60); without `since` it starts a check and returns its start. */
	checkTargets: ( since?: string ) =>
		apiFetch< { checked: number; remaining: number; since: string } >( {
			path: `${ NS }/health/targets`,
			method: 'POST',
			data: since ? { since } : {},
		} ),
	shorten: ( id: number ) =>
		apiFetch( { path: `${ NS }/health/${ id }/shorten`, method: 'POST' } ),
	test: ( url: string ) =>
		apiFetch< Trace >( {
			path: `${ NS }/test?url=${ encodeURIComponent( url ) }`,
		} ),
	errors: () => loadAll< ErrorEntry >( `${ NS }/404s` ),
	errorBatch: (
		action: 'ignore' | 'open' | 'delete' | 'redirect',
		ids: number[],
		extra: Record< string, unknown > = {}
	) =>
		apiFetch< {
			changed: number;
			created?: number[];
			fixed?: number[];
			errors?: { url: string; message: string }[];
		} >( {
			path: `${ NS }/404s/batch`,
			method: 'POST',
			data: { action, ids, ...extra },
		} ),
	clearErrors: () =>
		apiFetch< { deleted: number } >( {
			path: `${ NS }/404s`,
			method: 'DELETE',
		} ),
	suggestions: ( id: number ) =>
		apiFetch< Suggestion[] >( {
			path: `${ NS }/404s/${ id }/suggestions`,
		} ),
	links: () => apiFetch< LinkData >( { path: `${ NS }/links` } ),
	/** One step of the link scan (#89), at most 15 seconds; `start` begins a new scan. */
	scanLinks: ( start: boolean, external: boolean ) =>
		apiFetch< LinkScanState >( {
			path: `${ NS }/links/scan`,
			method: 'POST',
			data: { start, external },
		} ),
	linkBatch: (
		action: 'ignore' | 'open' | 'recheck' | 'redirect',
		ids: number[],
		extra: Record< string, unknown > = {}
	) =>
		apiFetch< {
			changed: number;
			created?: number[];
			/** Links a recheck did not reach in time. */
			remaining?: number[];
			errors?: { url: string; message: string }[];
		} >( {
			path: `${ NS }/links/batch`,
			method: 'POST',
			data: { action, ids, ...extra },
		} ),
	linkSuggestions: ( id: number ) =>
		apiFetch< Suggestion[] >( {
			path: `${ NS }/links/${ id }/suggestions`,
		} ),
	sources: ( all = false ) =>
		apiFetch< ImportSource[] >( {
			path: `${ NS }/import/sources${ all ? '?all=1' : '' }`,
		} ),
	importBatch: (
		source: string,
		phase: 'redirects' | '404s',
		offset: number,
		dryRun: boolean
	) =>
		apiFetch< BatchResult >( {
			path: `${ NS }/import/${ source }`,
			method: 'POST',
			data: { phase, offset, limit: 500, dry_run: dryRun },
		} ),
	dismissStillActive: ( source: string ) =>
		apiFetch< StillActive[] >( {
			path: `${ NS }/import/${ source }/dismiss`,
			method: 'POST',
		} ),
	importItems: ( source: string, items: Record< string, unknown >[] ) =>
		apiFetch< BatchResult >( {
			path: `${ NS }/import/${ source }/items`,
			method: 'POST',
			data: { items },
		} ),
	trace: () => apiFetch< TraceState >( { path: `${ NS }/trace` } ),
	startTrace: ( minutes: number ) =>
		apiFetch< TraceState >( {
			path: `${ NS }/trace`,
			method: 'POST',
			data: { minutes },
		} ),
	stopTrace: () =>
		apiFetch< TraceState >( { path: `${ NS }/trace`, method: 'DELETE' } ),
	clearTrace: () =>
		apiFetch< TraceState >( {
			path: `${ NS }/trace/log`,
			method: 'DELETE',
		} ),
	undoImport: ( source: string ) =>
		apiFetch< { deleted: number } >( {
			path: `${ NS }/import/${ source }`,
			method: 'DELETE',
		} ),
	importFile: (
		rows: Record< string, unknown >[],
		offset: number,
		dryRun: boolean
	) =>
		apiFetch< BatchResult >( {
			path: `${ NS }/import/file`,
			method: 'POST',
			data: { rows, offset, dry_run: dryRun },
		} ),
	export: ( format: string, ids: number[] = [] ) =>
		apiFetch< ExportFile >( {
			path: `${ NS }/export?format=${ format }${ ids
				.map( ( id ) => `&ids[]=${ id }` )
				.join( '' ) }`,
		} ),
	searchPosts: ( search: string ) =>
		apiFetch<
			{ id: number; title: string; url: string; subtype: string }[]
		>( {
			path: `/wp/v2/search?type=post&per_page=10&search=${ encodeURIComponent(
				search
			) }`,
		} ),
};

/**
 * Imports every batch of a source or a dry run of it; reports progress after each batch.
 *
 * @param run        One batch from an offset.
 * @param onProgress Called with the totals so far.
 */
export async function runBatches(
	run: ( offset: number ) => Promise< BatchResult >,
	onProgress: ( totals: BatchResult ) => void
): Promise< BatchResult & { preview: PreviewItem[] } > {
	const preview: PreviewItem[] = [];
	const totals: BatchResult = {
		processed: 0,
		created: 0,
		exists: 0,
		skipped: 0,
		reasons: {},
		examples: [],
		next: 0,
		done: false,
		total: 0,
	};
	let offset = 0;
	for ( let i = 0; i < 1000; i++ ) {
		const batch = await run( offset );
		totals.processed += batch.processed;
		totals.created += batch.created;
		totals.exists += batch.exists;
		totals.skipped += batch.skipped;
		totals.total = batch.total;
		for ( const [ reason, count ] of Object.entries( batch.reasons ) ) {
			totals.reasons[ reason ] =
				( totals.reasons[ reason ] ?? 0 ) + count;
		}
		totals.examples = [ ...totals.examples, ...batch.examples ].slice(
			0,
			20
		);
		( batch.items ?? [] ).forEach( ( item ) =>
			preview.push( { ...item, key: String( preview.length ) } )
		);
		offset = batch.next;
		onProgress( { ...totals } );
		if ( batch.done ) {
			break;
		}
	}
	totals.done = true;
	return { ...totals, preview };
}

/** Saves a text file or a binary (a Blob) in the browser. */
export function download(
	filename: string,
	type: string,
	content: string | Blob
) {
	const url = URL.createObjectURL(
		content instanceof Blob ? content : new Blob( [ content ], { type } )
	);
	const link = document.createElement( 'a' );
	link.href = url;
	link.download = filename;
	document.body.appendChild( link );
	link.click();
	link.remove();
	URL.revokeObjectURL( url );
}
