/**
 * Types and requests of the REST routes under wpfair-redirect/v1 (src/rest/). Every request goes through
 * apiFetch, which sends the REST nonce.
 */
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import { loadAll } from '../../src/patterns';

export const NS = '/wpfair-redirect/v1';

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
	/** Hits per day of the last 30 days, oldest first, for the small chart of the lists (#141); empty without hits. */
	spark?: number[];
	origin: string;
	kind: 'redirect' | 'short';
	nofollow: boolean;
	created_at: string;
	updated_at: string;
	/** Set by create and update when the target is a path of this site that does not exist (#104). */
	target_warning?: string;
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
	/** False for a path wpfair Redirect never redirects, such as /wp-content (#105). */
	redirectable: boolean;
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
	/** An internal link outside the paths wpfair Redirect never redirects, such as /wp-content (#105). */
	redirectable: boolean;
	kind: 'link' | 'image';
	/** Link text, or the image's alt; '' when there is none (#166). */
	text: string;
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
		/** Links to other sites that failed a check but are not listed yet (#143). */
		external_pending: number;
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
	/** Broken links (#117): open ones, and whether a scan ever ran. */
	links: { open: number; scanned: boolean };
	settings: { stats: boolean; log_404: boolean; check_links: boolean };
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

/** The statistics page (#141): the redirects or the short links in a range of days. */
export type RangeStats = {
	from: string;
	to: string;
	totals: { hits: number; mobile: number; bots: number; links: number };
	days: DayStat[];
	/** Every link with hits in the range, most first; names come from the list. */
	links: {
		id: number;
		hits: number;
		mobile: number;
		bots: number;
	}[];
	breakdown: NonNullable< RedirectStats[ 'breakdown' ] >;
	/** Sites of the referring pages in the range, most hits first; "other" beyond 200 pages per link (#155). */
	sites: { host: string; hits: number }[];
	/** The 500 referring pages with most hits in the range, without query string; path '' when only the site is known. */
	pages: { host: string; path: string; hits: number }[];
	/** Hits of the range without a referring page. */
	direct: number;
	targets: RedirectStats[ 'targets' ];
	/** Statistics are turned on in the settings. */
	enabled: boolean;
	/** Days the daily rows are kept. */
	retention: number;
};

/** Further targets of a short link (#64). */
export type Rotation = {
	mode: 'random' | 'turn';
	/** Weight of the short link's own target. */
	weight: number;
	targets: { url: string; weight: number }[];
};

export type Problem = {
	type:
		| 'protected'
		| 'expired'
		| 'target_missing'
		| 'target_failing'
		| 'loop'
		| 'chain'
		| 'hides_page';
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
	result:
		'none' | 'protected' | 'ok' | 'gone' | 'loop' | 'external' | 'too_long';
	exists: boolean;
	/** With `none`: redirects whose source fits but that did not answer, and why (#223). */
	skipped?: {
		id: number;
		source: string;
		kind: 'redirect' | 'short';
		reason:
			| 'off'
			| 'starts'
			| 'condition'
			| 'page_exists'
			| 'ended'
			| 'limit'
			| 'target';
		date: string;
		max_hits: number;
	}[];
};

export type ImportSource = {
	id: string;
	label: string;
	redirects: number;
	errors: number;
	imported: number;
	drops_data: boolean;
	notes: string;
	/** The plugin is active; it keeps redirecting what was imported, perhaps before wpfair Redirect. */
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
	/** Hits of the other plugin's statistics that come along with a new item (#207). */
	hits?: number;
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

/** One file import with the redirects and short links it brought that still exist (#183). */
export type FileRun = { run: string; redirect: number; short: number };

export type BatchResult = {
	processed: number;
	created: number;
	exists: number;
	skipped: number;
	reasons: Record< string, number >;
	/** `row`: the row of a CSV file (#183). */
	examples: { source: string; reason: string; row?: number }[];
	next: number;
	done: boolean;
	total: number;
	items?: Omit< PreviewItem, 'key' >[];
	/** Logged clicks of the other plugin: to come along (dry run) or taken over (#207). */
	hits?: number;
};

export const api = {
	redirects: ( kind: 'redirect' | 'short' ) =>
		loadAll< Redirect >( `${ NS }/redirects?kind=${ kind }`, 1000 ),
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
	rangeStats: ( query: {
		kind: 'redirect' | 'short';
		from: string;
		to: string;
		ids?: number[];
		group?: string;
	} ) => {
		const params = new URLSearchParams( {
			kind: query.kind,
			from: query.from,
			to: query.to,
		} );
		( query.ids ?? [] ).forEach( ( id ) =>
			params.append( 'ids[]', String( id ) )
		);
		if ( query.group ) {
			params.set( 'group', query.group );
		}
		return apiFetch< RangeStats >( {
			path: `${ NS }/stats?${ params.toString() }`,
		} );
	},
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
	errors: () => loadAll< ErrorEntry >( `${ NS }/404s`, 1000 ),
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
			path: `${ NS }/404s?all=true`,
			method: 'DELETE',
		} ),
	suggestions: ( id: number ) =>
		apiFetch< Suggestion[] >( {
			path: `${ NS }/404s/${ id }/suggestions`,
		} ),
	links: () => apiFetch< LinkData >( { path: `${ NS }/links` } ),
	/** One step of the link scan (#89), at most 15 seconds; `start` begins a new scan. Links to other sites follow the setting check_external. */
	scanLinks: ( start: boolean ) =>
		apiFetch< LinkScanState >( {
			path: `${ NS }/links/scan`,
			method: 'POST',
			data: { start },
		} ),
	linkBatch: (
		action: 'ignore' | 'open' | 'recheck' | 'redirect',
		ids: number[],
		extra: Record< string, unknown > = {}
	) =>
		apiFetch< {
			changed: number;
			created?: number[];
			/** 404 log entries the new redirects closed. */
			fixed?: number[];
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
	/** The system information for support (src/system-info.php); manage_options only. */
	systemInfo: () =>
		apiFetch< { text: string } >( { path: `${ NS }/system-info` } ),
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
		dryRun: boolean,
		// The file import the rows belong to; the first batch that imports answers with it (#112).
		run = ''
	) =>
		apiFetch< BatchResult & { run?: string } >( {
			path: `${ NS }/import/file`,
			method: 'POST',
			data: { rows, offset, dry_run: dryRun, ...( run ? { run } : {} ) },
		} ),
	/** The latest file imports that still have rows, for Undo after a reload (#183). */
	fileRuns: () =>
		apiFetch< { runs: FileRun[] } >( {
			path: `${ NS }/import/file`,
		} ).then( ( answer ) => answer.runs ),
	undoFileImport: ( run: string ) =>
		apiFetch< { deleted: number } >( {
			path: `${ NS }/import/file?run=${ encodeURIComponent( run ) }`,
			method: 'DELETE',
		} ),
	export: ( format: string, ids: number[] = [] ) =>
		apiFetch< ExportFile >( {
			path: `${ NS }/export?format=${ format }${ ids
				.map( ( id ) => `&ids[]=${ id }` )
				.join( '' ) }`,
		} ),
};

/**
 * Imports every batch of a source or a dry run of it; reports progress after each batch. Runs until a batch
 * says done, however many batches that takes (#207: a large click log needs many); a batch that does not
 * move on is an error, so it cannot loop.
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
	for (;;) {
		const batch = await run( offset );
		totals.processed += batch.processed;
		totals.created += batch.created;
		totals.exists += batch.exists;
		totals.skipped += batch.skipped;
		totals.hits = ( totals.hits ?? 0 ) + ( batch.hits ?? 0 );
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
		onProgress( { ...totals } );
		if ( batch.done ) {
			break;
		}
		if ( batch.next <= offset ) {
			throw new Error(
				__( 'The job did not move on. Try again.', 'wpfair-redirect' )
			);
		}
		offset = batch.next;
	}
	totals.done = true;
	return { ...totals, preview };
}

/**
 * The corrected target a save error offers (#104): `example.com/x` becomes `https://example.com/x`. The
 * field it belongs to, and for a further target of a rotation its position.
 *
 * @param error Error thrown by apiFetch.
 */
export const targetFix = (
	error: unknown
): {
	field: 'target' | 'fallback' | 'rotation';
	index: number;
	value: string;
} | null => {
	const data = (
		error as {
			data?: { field?: string; index?: number; suggestion?: string };
		}
	 )?.data;
	return data?.suggestion &&
		( data.field === 'target' ||
			data.field === 'fallback' ||
			data.field === 'rotation' )
		? { field: data.field, index: data.index ?? 0, value: data.suggestion }
		: null;
};
