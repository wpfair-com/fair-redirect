/**
 * The Redirects and Short links tabs (#7, #10): ListView with search, filters, sort, row and bulk
 * actions; quick add above the list; create and edit in a drawer.
 */
import { useDispatch } from '@wordpress/data';
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { copy, external, pencil, seen, trash, unseen } from '@wordpress/icons';
import { store as noticesStore } from '@wordpress/notices';
import {
	Badge,
	Button,
	InputControl,
	Notice,
	Stack,
	Text,
} from '@wordpress/ui';
import {
	ConfirmDialog,
	errorMessage,
	ErrorNotice,
	formatNumber,
	formatShortDate,
	ListView,
	QuickAdd,
	Panel,
	Select,
	useCached,
	useConfirmAction,
	RowTitle,
} from '../../src/patterns';
import type { Action, Field, View } from '../../src/patterns';
import { api, targetFix } from './api';
import type { Redirect, RedirectInput } from './api';
import { blank, Editor, GroupInput } from './editor';
import {
	cleanSource,
	cleanTarget,
	detectMatchType,
	foreignHost,
	isPaste,
	unanchored,
} from './input';
import {
	CODES,
	DEFAULT_CODE,
	UNANCHORED_HINT,
	MATCH_TYPES,
	REDIRECT_CODES,
	codeLabel,
	originLabel,
	withDefault,
} from './labels';
import { QrDialog } from './qr-dialog';
import { qrCode } from './qr-icon';
import { Sparkline } from './stats';
import { ServerExport } from './server-export';

/** One empty list for every render, so memos do not run again. */
const NONE: Redirect[] = [];

const codeIntent = ( code: number ) => {
	if ( code >= 400 ) {
		return 'draft';
	}
	return code === 301 || code === 308 ? 'stable' : 'informational';
};

/**
 * Initial source or target from the URL, set by the notices after trashing a post and after renaming a page
 * with more children than get a redirect (`/old/*` to `/new/*`, #195).
 *
 * @param key Query argument.
 */
const fromUrl = ( key: 'source' | 'target' ) =>
	new URLSearchParams( window.location.search ).get( key ) ?? '';

/**
 * An origin the Redirects list opens filtered to, set by "Show redirects" after a file import (#112) right
 * before it switches the tab. Kept in the page, not the URL: a change of the URL while the tab switches
 * starts a second view transition, and a reload should show the whole list again.
 */
let nextOrigin = '';

/**
 * Opens the Redirects list filtered to one origin, on the next switch to its tab.
 *
 * @param origin Origin, e.g. `import-file:20261111102000-ab12`.
 */
export const filterNextList = ( origin: string ): void => {
	nextOrigin = origin;
};

const takeOrigin = (): string => {
	const origin = nextOrigin;
	nextOrigin = '';
	return origin;
};

/** Whether a stored target answer means the target is broken (Target_Check::broken()). */
export const isFailing = ( status: number ): boolean =>
	status === 1 || status === 404 || status === 410 || status >= 500;

/** Badge text of a failing target: the status code, or that it did not answer. */
const targetFails = ( status: number ) =>
	status === 1
		? __( 'Target does not answer', 'wpfair-redirect' )
		: sprintf(
				/* translators: %d: HTTP status code, such as 404 */
				__( 'Target fails (%d)', 'wpfair-redirect' ),
				status
			);

/** Status for the list filter: off, failing target, ended, or active. */
const status = (
	item: Pick<
		Redirect,
		'enabled' | 'ends_at' | 'max_hits' | 'hits' | 'target_status'
	>
) => {
	if ( ! item.enabled ) {
		return 'off';
	}
	if ( ! hasEnded( item ) && isFailing( item.target_status ?? 0 ) ) {
		return 'failing';
	}
	return hasEnded( item ) ? 'ended' : 'on';
};

/** Whether a redirect is past its end date or its hit limit (Redirect_Store::ended()). */
export const hasEnded = (
	item: Pick< Redirect, 'ends_at' | 'max_hits' | 'hits' >,
	now = Date.now()
): boolean =>
	( !! item.ends_at && new Date( item.ends_at ).getTime() <= now ) ||
	( item.max_hits > 0 && item.hits >= item.max_hits );

/**
 * What else decides whether a row redirects, for a muted line under its source (#183): its conditions and its
 * schedule. "Only when the page does not exist" is left out, automatic redirects all carry it; an end that is
 * reached shows as Ended in the Status column instead.
 */
export const limitsNote = (
	item: Pick<
		Redirect,
		'conditions' | 'starts_at' | 'ends_at' | 'max_hits' | 'hits'
	>,
	isShort: boolean,
	now = Date.now()
): string => {
	const parts: string[] = [];
	const conditions = ( item.conditions ?? [] ).filter(
		( c ) => c.type !== 'not_found'
	).length;
	if ( conditions ) {
		parts.push(
			sprintf(
				/* translators: %d: number of conditions of a redirect */
				_n(
					'%d condition',
					'%d conditions',
					conditions,
					'wpfair-redirect'
				),
				conditions
			)
		);
	}
	if ( item.starts_at && new Date( item.starts_at ).getTime() > now ) {
		parts.push(
			sprintf(
				/* translators: %s: short date */
				__( 'Starts %s', 'wpfair-redirect' ),
				formatShortDate( item.starts_at )
			)
		);
	}
	if ( ! hasEnded( item, now ) ) {
		if ( item.ends_at ) {
			parts.push(
				sprintf(
					/* translators: %s: short date */
					__( 'Ends %s', 'wpfair-redirect' ),
					formatShortDate( item.ends_at )
				)
			);
		}
		if ( item.max_hits > 0 ) {
			parts.push(
				isShort
					? sprintf(
							/* translators: %s: number of clicks */
							_n(
								'Ends after %s click',
								'Ends after %s clicks',
								item.max_hits,
								'wpfair-redirect'
							),
							formatNumber( item.max_hits )
						)
					: sprintf(
							/* translators: %s: number of hits */
							_n(
								'Ends after %s hit',
								'Ends after %s hits',
								item.max_hits,
								'wpfair-redirect'
							),
							formatNumber( item.max_hits )
						)
			);
		}
	}
	return parts.join( ' · ' );
};

/** Snackbar after turning rows on or off: count and object (#117). */
function toggledMessage( isShort: boolean, enabled: boolean, n: number ) {
	if ( isShort && enabled ) {
		return sprintf(
			/* translators: %d: number of short links */
			_n(
				'%d short link turned on.',
				'%d short links turned on.',
				n,
				'wpfair-redirect'
			),
			n
		);
	}
	if ( isShort ) {
		return sprintf(
			/* translators: %d: number of short links */
			_n(
				'%d short link turned off.',
				'%d short links turned off.',
				n,
				'wpfair-redirect'
			),
			n
		);
	}
	if ( enabled ) {
		return sprintf(
			/* translators: %d: number of redirects */
			_n(
				'%d redirect turned on.',
				'%d redirects turned on.',
				n,
				'wpfair-redirect'
			),
			n
		);
	}
	return sprintf(
		/* translators: %d: number of redirects */
		_n(
			'%d redirect turned off.',
			'%d redirects turned off.',
			n,
			'wpfair-redirect'
		),
		n
	);
}

/** Snackbar after moving rows to a group, or out of one with an empty name (#117). */
function movedMessage( isShort: boolean, n: number, name: string ) {
	if ( isShort && name ) {
		return sprintf(
			/* translators: 1: number of short links, 2: group name */
			_n(
				'%1$d short link moved to %2$s.',
				'%1$d short links moved to %2$s.',
				n,
				'wpfair-redirect'
			),
			n,
			name
		);
	}
	if ( name ) {
		return sprintf(
			/* translators: 1: number of redirects, 2: group name */
			_n(
				'%1$d redirect moved to %2$s.',
				'%1$d redirects moved to %2$s.',
				n,
				'wpfair-redirect'
			),
			n,
			name
		);
	}
	if ( isShort ) {
		return sprintf(
			/* translators: %d: number of short links */
			_n(
				'%d short link taken out of its group.',
				'%d short links taken out of their groups.',
				n,
				'wpfair-redirect'
			),
			n
		);
	}
	return sprintf(
		/* translators: %d: number of redirects */
		_n(
			'%d redirect taken out of its group.',
			'%d redirects taken out of their groups.',
			n,
			'wpfair-redirect'
		),
		n
	);
}

export function RedirectList( {
	kind,
	prefix,
	defaultCode = 0,
	onChanged,
}: {
	kind: 'redirect' | 'short';
	prefix: string;
	/** Status code from the settings for "Default"; 0 while it is not known. */
	defaultCode?: number;
	onChanged?: () => void;
} ) {
	const isShort = kind === 'short';
	// The Overview's empty state opens the tab with `#quick-add` (#206): the quick add takes the focus once, through
	// what the pattern offers: its opener on phones (which then focuses the first field itself), else the first field.
	const quickAddRef = useRef< HTMLDivElement >( null );
	useEffect( () => {
		if ( window.location.hash !== '#quick-add' ) {
			return;
		}
		const box = quickAddRef.current;
		// The quick add is the first child of this column: its form's first field, or on phones its opener.
		const field = box?.querySelector< HTMLElement >( 'form input' );
		if ( field ) {
			field.focus();
		} else {
			// Phones: until it is opened, the quick add is only its button, the first one in this column.
			box?.querySelector< HTMLButtonElement >( 'button' )?.click();
		}
	}, [] );
	const { createSuccessNotice, createErrorNotice, createWarningNotice } =
		useDispatch( noticesStore );
	const cached = useCached(
		`redirects:${ kind }`,
		() => api.redirects( kind ),
		[ kind ]
	);
	const items = cached.data ?? NONE;
	const setItems = ( update: ( rows: Redirect[] ) => Redirect[] ) =>
		cached.setData( ( rows ) => update( rows ?? [] ) );
	const [ editing, setEditing ] = useState< Redirect | null >( null );
	// Short link whose QR code is shown (#62).
	const [ qr, setQr ] = useState< Redirect | null >( null );
	// Opened from a 404 (?source=) or, for short links, from "New › Short link" in the admin bar (?create=1).
	const [ creating, setCreating ] = useState( () =>
		isShort
			? new URLSearchParams( window.location.search ).get( 'create' ) ===
				'1'
			: !! fromUrl( 'source' )
	);
	// Opened from "Show redirects" or "Show short links" after a file import: only the rows of that file (#112).
	const [ origin ] = useState( takeOrigin );
	const [ initial, setInitial ] = useState( () =>
		isShort
			? blank( kind )
			: {
					...blank( kind, fromUrl( 'source' ) ),
					target: fromUrl( 'target' ),
					match_type: detectMatchType( fromUrl( 'source' ) ),
				}
	);
	const EMPTY_QUICK = {
		source: '',
		target: '',
		code: '',
		match: 'exact',
		matchTouched: false,
		// The domain taken from a pasted URL, so the row can say that only the path is used.
		stripped: '',
	};
	const [ quick, setQuick ] = useState( EMPTY_QUICK );
	// A refused quick add shows at its row, not as a snackbar (#181): the message, the row with the same
	// source to edit, or the target with https:// in front.
	const [ quickError, setQuickError ] = useState< {
		message: string;
		existing?: Redirect;
		fix?: string;
	} | null >( null );
	// A new row whose target is a path that does not exist (#104, #223): the warning stays at the row with Edit.
	const [ quickWarning, setQuickWarning ] = useState< {
		message: string;
		row: Redirect;
	} | null >( null );
	const [ moving, setMoving ] = useState< Redirect[] >( [] );
	const [ exporting, setExporting ] = useState< number[] >( [] );
	const [ group, setGroup ] = useState( '' );
	const [ adding, setAdding ] = useState( false );
	// Rows created in this visit of the list, newest first (#114, redirects too since #181).
	const [ fresh, setFresh ] = useState< number[] >( [] );

	// The row menu and the snackbar after creating a short link (#167) copy the same way.
	const copyLink = async ( url: string ) => {
		try {
			// Without a secure context or with the permission denied there is no clipboard (#167 review).
			await navigator.clipboard.writeText( url );
			createSuccessNotice( __( 'Link copied.', 'wpfair-redirect' ), {
				type: 'snackbar',
			} );
		} catch {
			// A notice that stays, so the link can be selected and copied by hand.
			createErrorNotice(
				sprintf(
					/* translators: %s: the full short link URL */
					__(
						'Copying is not possible here. Select the link and copy it: %s',
						'wpfair-redirect'
					),
					url
				)
			);
		}
	};

	const saved = ( row: Redirect, created: boolean ) => {
		// A new row stays on top with a badge until the user sorts or reloads (#114, #181): sorted by clicks
		// or source it would land out of sight, often on a later page.
		if ( created ) {
			setFresh( ( ids ) => [ row.id, ...ids ] );
		}
		setItems( ( list ) =>
			created
				? [ row, ...list ]
				: list.map( ( r ) => ( r.id === row.id ? row : r ) )
		);
		setEditing( null );
		setCreating( false );
		onChanged?.();
		// Saved, but the target is a path that does not exist (#104). A new row keeps its snackbar with Undo
		// and shows the warning at the quick add row, with Edit, which opens the drawer that has "Post or
		// page" (#223); a changed row answers with the warning alone, as before.
		if ( row.target_warning && ! created ) {
			createWarningNotice( row.target_warning, { type: 'snackbar' } );
			return;
		}
		setQuickWarning(
			row.target_warning ? { message: row.target_warning, row } : null
		);
		if ( ! created ) {
			createSuccessNotice(
				isShort
					? __( 'Short link saved.', 'wpfair-redirect' )
					: __( 'Redirect saved.', 'wpfair-redirect' ),
				{ type: 'snackbar' }
			);
			return;
		}
		// The one thing to do with a new short link is to share it, so Copy takes the place of Undo (#167).
		if ( isShort ) {
			createSuccessNotice(
				sprintf(
					/* translators: %d: number of short links */
					_n(
						'%d short link created.',
						'%d short links created.',
						1,
						'wpfair-redirect'
					),
					1
				),
				{
					type: 'snackbar',
					actions: [
						{
							label: __( 'Copy', 'wpfair-redirect' ),
							onClick: () => copyLink( row.source_url ),
						},
					],
				}
			);
			return;
		}
		createSuccessNotice(
			sprintf(
				/* translators: %d: number of redirects */
				_n(
					'%d redirect created.',
					'%d redirects created.',
					1,
					'wpfair-redirect'
				),
				1
			),
			{
				type: 'snackbar',
				actions: [
					{
						label: __( 'Undo', 'wpfair-redirect' ),
						onClick: async () => {
							try {
								await api.batch( 'delete', [ row.id ] );
								setItems( ( list ) =>
									list.filter( ( r ) => r.id !== row.id )
								);
								setQuickWarning( ( w ) =>
									w?.row.id === row.id ? null : w
								);
								onChanged?.();
							} catch ( e ) {
								createErrorNotice( errorMessage( e ), {
									type: 'snackbar',
								} );
							}
						},
					},
				],
			}
		);
	};

	// 410 and 451 send no visitor on, so they need no target; "Default" can be one of them.
	const quickGone = [ '410', '451' ].includes(
		quick.code || String( defaultCode )
	);

	const quickAdd = async () => {
		setAdding( true );
		setQuickError( null );
		setQuickWarning( null );
		try {
			const gone = quickGone;
			const row = await api.create( {
				kind,
				source: isShort
					? quick.source
					: cleanSource( quick.source, quick.match ),
				target: gone ? '' : quick.target,
				...( quick.code ? { status_code: Number( quick.code ) } : {} ),
				...( isShort
					? {}
					: {
							match_type: quick.match as Redirect[ 'match_type' ],
						} ),
			} );
			setQuick( EMPTY_QUICK );
			saved( row, true );
		} catch ( error ) {
			const fix = targetFix( error );
			const id = ( error as { data?: { id?: number } } )?.data?.id;
			setQuickError( {
				message: errorMessage( error ),
				existing: items.find( ( r ) => r.id === id ),
				// "example.com/x" as target: one click puts https:// in front (#104).
				fix: fix?.field === 'target' ? fix.value : undefined,
			} );
		} finally {
			setAdding( false );
		}
	};

	const groups = useMemo(
		() =>
			[
				...new Set(
					items.map( ( r ) => r.group_name ).filter( Boolean )
				),
			]
				.sort()
				.map( ( value ) => ( { value, label: value } ) ),
		[ items ]
	);
	const origins = useMemo(
		() =>
			[ ...new Set( items.map( ( r ) => r.origin ) ) ].map(
				( value ) => ( {
					value,
					label: originLabel( value ),
				} )
			),
		[ items ]
	);

	const fields: Field< Redirect >[] = [
		{
			id: 'source',
			label: isShort
				? __( 'Short link', 'wpfair-redirect' )
				: __( 'Source', 'wpfair-redirect' ),
			type: 'text',
			enableHiding: false,
			enableGlobalSearch: true,
			render: ( { item } ) => (
				<Stack direction="column" gap="xs">
					{ /* The badge of a new short link sits next to its name, at its own width (#114). */ }
					<Stack direction="row" gap="sm" align="center">
						<RowTitle
							onOpen={ () => setEditing( item ) }
							href={ item.source_url || undefined }
							hrefLabel={ sprintf(
								/* translators: %s: title of the row, or its URL */
								__( 'Open %s in a new tab', 'wpfair-redirect' ),
								item.source
							) }
							// The QR code is a main reason for short links; one click, not in the "…" menu (#142).
							icon={
								isShort
									? {
											icon: qrCode,
											label: sprintf(
												/* translators: %s: short link URL */
												__(
													'QR code for %s',
													'wpfair-redirect'
												),
												item.source_url
											),
											onClick: () => setQr( item ),
										}
									: undefined
							}
						>
							<span className="fair-code" title={ item.source }>
								{ item.source }
							</span>
						</RowTitle>
						{ fresh.includes( item.id ) && (
							<Badge intent="informational">
								{ __( 'New', 'wpfair-redirect' ) }
							</Badge>
						) }
					</Stack>
					{ item.note && (
						<Text variant="body-sm" className="fair-muted">
							{ item.note }
						</Text>
					) }
					{ limitsNote( item, isShort ) && (
						<Text variant="body-sm" className="fair-muted">
							{ limitsNote( item, isShort ) }
						</Text>
					) }
				</Stack>
			),
		},
		{
			id: 'target',
			label: __( 'Target', 'wpfair-redirect' ),
			type: 'text',
			enableGlobalSearch: true,
			getValue: ( { item } ) =>
				item.target_title || item.target_url || item.target,
			render: ( { item } ) =>
				item.target_type === 'none' ? (
					<span className="fair-muted">–</span>
				) : (
					// A post or page reads as its title, in the text font; a URL in the code font (#224).
					<span
						className={
							item.target_title
								? 'fair-truncate'
								: 'fair-code fair-truncate'
						}
						title={ item.target_url }
					>
						{ item.target_title ||
							( item.target_type === 'url'
								? item.target
								: item.target_url ) }
					</span>
				),
		},
		{
			id: 'status_code',
			label: __( 'Status code', 'wpfair-redirect' ),
			type: 'integer',
			elements: CODES.map( ( c ) => ( {
				value: Number( c.value ),
				label: c.label,
			} ) ),
			filterBy: { operators: [ 'isAny' ] },
			render: ( { item } ) => (
				<Badge
					className="fair-nowrap"
					intent={ codeIntent( item.status_code ) }
				>
					{ codeLabel( item.status_code ) }
				</Badge>
			),
		},
		{
			id: 'hits',
			label: isShort
				? __( 'Clicks in total', 'wpfair-redirect' )
				: __( 'Hits in total', 'wpfair-redirect' ),
			type: 'integer',
			// The total and a small chart of 30 days, one link to the statistics of the row (#141).
			render: ( { item } ) => (
				<Sparkline item={ item } total={ formatNumber( item.hits ) } />
			),
		},
		{
			id: 'last_hit',
			label: isShort
				? __( 'Last click', 'wpfair-redirect' )
				: __( 'Last hit', 'wpfair-redirect' ),
			type: 'datetime',
			getValue: ( { item } ) =>
				item.last_hit ? new Date( item.last_hit ) : null,
			render: ( { item } ) => <>{ formatShortDate( item.last_hit ) }</>,
		},
		{
			id: 'enabled',
			label: __( 'Status', 'wpfair-redirect' ),
			type: 'text',
			getValue: ( { item } ) => status( item ),
			elements: [
				{ value: 'on', label: __( 'Active', 'wpfair-redirect' ) },
				{
					value: 'failing',
					label: __( 'Target fails', 'wpfair-redirect' ),
				},
				{ value: 'ended', label: __( 'Ended', 'wpfair-redirect' ) },
				{ value: 'off', label: __( 'Off', 'wpfair-redirect' ) },
			],
			filterBy: { operators: [ 'isAny' ] },
			render: ( { item } ) => {
				if ( ! item.enabled ) {
					return (
						<Badge intent="draft">
							{ __( 'Off', 'wpfair-redirect' ) }
						</Badge>
					);
				}
				if ( 'failing' === status( item ) ) {
					return (
						<Badge intent="high">
							{ targetFails( item.target_status ) }
						</Badge>
					);
				}
				// After the end date or the hit limit; with a fallback URL it still sends visitors there.
				if ( hasEnded( item ) ) {
					return (
						<Badge
							intent={
								item.fallback ? 'informational' : 'medium'
							}
						>
							{ item.fallback
								? __( 'Ended, to fallback', 'wpfair-redirect' )
								: __( 'Ended', 'wpfair-redirect' ) }
						</Badge>
					);
				}
				return (
					<Badge intent="stable">
						{ __( 'Active', 'wpfair-redirect' ) }
					</Badge>
				);
			},
		},
		{
			id: 'group_name',
			label: __( 'Group', 'wpfair-redirect' ),
			type: 'text',
			elements: groups,
			filterBy: { operators: [ 'isAny' ] },
		},
		...( isShort
			? []
			: ( [
					{
						id: 'match_type',
						label: __( 'Match', 'wpfair-redirect' ),
						type: 'text',
						elements: MATCH_TYPES.map( ( m ) => ( {
							value: m.value,
							label: m.label,
						} ) ),
						filterBy: { operators: [ 'isAny' ] },
					},
				] as Field< Redirect >[] ) ),
		// Both lists: a file import can bring short links too (#112).
		{
			id: 'origin',
			label: __( 'Origin', 'wpfair-redirect' ),
			type: 'text',
			elements: origins,
			filterBy: { operators: [ 'isAny' ] },
		},
	];

	const view: View = {
		type: 'table',
		titleField: 'source',
		fields: isShort
			? [ 'target', 'group_name', 'hits', 'last_hit', 'enabled' ]
			: [ 'target', 'status_code', 'group_name', 'hits', 'enabled' ],
		sort: {
			field: isShort ? 'hits' : 'source',
			direction: isShort ? 'desc' : 'asc',
		},
		page: 1,
		perPage: 20,
		filters: origin
			? [ { field: 'origin', operator: 'isAny', value: [ origin ] } ]
			: [],
		layout: { density: 'balanced' },
	};

	const setEnabled = async ( ids: number[], enabled: boolean ) => {
		await api.batch( enabled ? 'enable' : 'disable', ids );
		setItems( ( list ) =>
			list.map( ( r ) =>
				ids.includes( r.id ) ? { ...r, enabled } : r
			)
		);
		onChanged?.();
	};

	const toggle = async ( selected: Redirect[], enabled: boolean ) => {
		const ids = selected.map( ( r ) => r.id );
		// Undo puts back only the rows this action changed.
		const changed = selected
			.filter( ( r ) => r.enabled !== enabled )
			.map( ( r ) => r.id );
		try {
			await setEnabled( ids, enabled );
			const n = ids.length;
			const message = toggledMessage( isShort, enabled, n );
			createSuccessNotice( message, {
				type: 'snackbar',
				actions: changed.length
					? [
							{
								label: __( 'Undo', 'wpfair-redirect' ),
								onClick: () =>
									setEnabled( changed, ! enabled ).catch(
										( e ) =>
											createErrorNotice(
												errorMessage( e ),
												{ type: 'snackbar' }
											)
									),
							},
						]
					: [],
			} );
		} catch ( error ) {
			createErrorNotice( errorMessage( error ), { type: 'snackbar' } );
		}
	};

	const del = useConfirmAction< Redirect >(
		{
			id: 'delete',
			label: __( 'Delete', 'wpfair-redirect' ),
			icon: trash,
			isDestructive: true,
			supportsBulk: true,
		},
		( selected ) => ( {
			title: isShort
				? sprintf(
						/* translators: %d: number of short links */
						_n(
							'Delete %d short link?',
							'Delete %d short links?',
							selected.length,
							'wpfair-redirect'
						),
						selected.length
					)
				: sprintf(
						/* translators: %d: number of redirects */
						_n(
							'Delete %d redirect?',
							'Delete %d redirects?',
							selected.length,
							'wpfair-redirect'
						),
						selected.length
					),
			description: _n(
				'The URL stops redirecting and its statistics are deleted. Export first if you may need them again.',
				'The URLs stop redirecting and their statistics are deleted. Export first if you may need them again.',
				selected.length,
				'wpfair-redirect'
			),
			confirmLabel: isShort
				? _n(
						'Delete short link',
						'Delete short links',
						selected.length,
						'wpfair-redirect'
					)
				: _n(
						'Delete redirect',
						'Delete redirects',
						selected.length,
						'wpfair-redirect'
					),
			irreversible: true,
			onConfirm: async () => {
				const ids = selected.map( ( r ) => r.id );
				await api.batch( 'delete', ids );
				setItems( ( list ) =>
					list.filter( ( r ) => ! ids.includes( r.id ) )
				);
				setQuickWarning( ( w ) =>
					w && ids.includes( w.row.id ) ? null : w
				);
				onChanged?.();
				// No Undo: deleting also deletes the statistics (the dialog says so).
				createSuccessNotice(
					isShort
						? sprintf(
								/* translators: %d: number of short links */
								_n(
									'%d short link deleted.',
									'%d short links deleted.',
									ids.length,
									'wpfair-redirect'
								),
								ids.length
							)
						: sprintf(
								/* translators: %d: number of redirects */
								_n(
									'%d redirect deleted.',
									'%d redirects deleted.',
									ids.length,
									'wpfair-redirect'
								),
								ids.length
							),
					{ type: 'snackbar' }
				);
			},
		} )
	);

	const actions: Action< Redirect >[] = [
		{
			id: 'edit',
			label: isShort
				? __( 'Edit and statistics', 'wpfair-redirect' )
				: __( 'Edit', 'wpfair-redirect' ),
			icon: pencil,
			callback: ( [ item ] ) => setEditing( item ),
		},
		{
			// One click to try a redirect: the source on this site in a new tab. Patterns have no single URL.
			id: 'open',
			label: __( 'Open in a new tab', 'wpfair-redirect' ),
			icon: external,
			isEligible: ( item ) => !! item.source_url,
			callback: ( [ item ] ) => {
				window.open( item.source_url, '_blank', 'noopener' );
			},
		},
		...( isShort
			? [
					{
						id: 'qr',
						label: __( 'QR code', 'wpfair-redirect' ),
						callback: ( [ item ]: Redirect[] ) => setQr( item ),
					},
					{
						id: 'copy',
						label: __( 'Copy link', 'wpfair-redirect' ),
						icon: copy,
						callback: ( [ item ]: Redirect[] ) =>
							copyLink( item.source_url ),
					},
				]
			: [
					{
						id: 'duplicate',
						label: __( 'Duplicate', 'wpfair-redirect' ),
						icon: copy,
						callback: ( [ item ]: Redirect[] ) => {
							setInitial( {
								// Read-only fields like id and hits are ignored by the route.
								...( item as RedirectInput ),
								source: '',
								origin: 'manual',
							} );
							setCreating( true );
						},
					},
				] ),
		// Rules for the web server are a tool for redirects; short links keep it in Tools › Export (#224).
		...( isShort
			? []
			: [
					{
						id: 'export-server',
						label: __(
							'Export for the web server',
							'wpfair-redirect'
						),
						supportsBulk: true,
						callback: ( selected: Redirect[] ) =>
							setExporting( selected.map( ( r ) => r.id ) ),
					},
				] ),
		{
			id: 'group',
			label: __( 'Move to group', 'wpfair-redirect' ),
			supportsBulk: true,
			callback: ( selected ) => {
				setGroup( selected[ 0 ]?.group_name ?? '' );
				setMoving( selected );
			},
		},
		{
			id: 'enable',
			label: __( 'Turn on', 'wpfair-redirect' ),
			icon: seen,
			supportsBulk: true,
			isEligible: ( item ) => ! item.enabled,
			callback: ( selected ) => toggle( selected, true ),
		},
		{
			id: 'disable',
			label: __( 'Turn off', 'wpfair-redirect' ),
			icon: unseen,
			supportsBulk: true,
			isEligible: ( item ) => item.enabled,
			callback: ( selected ) => toggle( selected, false ),
		},
		del.action as Action< Redirect >,
	];

	const openNew = () => {
		setInitial( blank( kind ) );
		setCreating( true );
	};

	return (
		<Panel
			title={
				isShort
					? __( 'Short links', 'wpfair-redirect' )
					: __( 'Redirects', 'wpfair-redirect' )
			}
			description={
				isShort
					? sprintf(
							/* translators: %s: example short link */
							__(
								'Short, memorable links like %s that send visitors on and count every click.',
								'wpfair-redirect'
							),
							`${ window.location.host }/${ prefix }/partner`
						)
					: __(
							'Old URLs that send visitors and search engines to a new address.',
							'wpfair-redirect'
						)
			}
			actions={
				<Button onClick={ openNew }>
					{ isShort
						? __( 'Create short link', 'wpfair-redirect' )
						: __( 'Create redirect', 'wpfair-redirect' ) }
				</Button>
			}
		>
			<Stack direction="column" gap="lg" ref={ quickAddRef }>
				<QuickAdd
					label={ __( 'Quick add', 'wpfair-redirect' ) }
					onSubmit={ quickAdd }
				>
					<InputControl
						className="fair-quick-add__text"
						label={
							isShort
								? __( 'Name', 'wpfair-redirect' )
								: __( 'Source', 'wpfair-redirect' )
						}
						placeholder={ isShort ? 'partner' : '/old-page' }
						value={ quick.source }
						aria-invalid={ !! quickError?.existing }
						onValueChange={ ( value ) => {
							setQuickError( null );
							if ( isShort ) {
								setQuick( { ...quick, source: value } );
								return;
							}
							// A pasted URL becomes its path; * and ^ pick the match type until the user does.
							const pasted = isPaste( quick.source, value );
							const source = pasted
								? cleanSource( value, quick.match )
								: value;
							setQuick( {
								...quick,
								source,
								stripped:
									pasted || ! value
										? foreignHost( value, quick.match )
										: quick.stripped,
								match: quick.matchTouched
									? quick.match
									: detectMatchType( source ),
							} );
						} }
						onBlur={ () => {
							const host = isShort
								? ''
								: foreignHost( quick.source, quick.match );
							if ( host ) {
								setQuick( {
									...quick,
									source: cleanSource(
										quick.source,
										quick.match
									),
									stripped: host,
								} );
							}
						} }
					/>
					{ ! isShort && (
						<div className="fair-quick-add__choice">
							<Select
								label={ __( 'Match', 'wpfair-redirect' ) }
								items={ MATCH_TYPES }
								value={ quick.match }
								onChange={ ( match ) =>
									setQuick( {
										...quick,
										match,
										matchTouched: true,
									} )
								}
							/>
						</div>
					) }
					<InputControl
						className="fair-quick-add__text"
						label={ __( 'Target URL', 'wpfair-redirect' ) }
						placeholder={
							isShort
								? 'https://example.com/?ref=you'
								: '/new-page'
						}
						value={ quick.target }
						disabled={ quickGone }
						aria-invalid={ !! quickError?.fix }
						onValueChange={ ( target ) => {
							setQuickError( null );
							setQuick( {
								...quick,
								target: cleanTarget( target ),
							} );
						} }
					/>
					<div className="fair-quick-add__choice">
						<Select
							label={ __( 'Status code', 'wpfair-redirect' ) }
							items={ withDefault(
								isShort ? REDIRECT_CODES : CODES,
								defaultCode
							) }
							value={ quick.code || DEFAULT_CODE }
							onChange={ ( code ) =>
								setQuick( {
									...quick,
									code: code === DEFAULT_CODE ? '' : code,
								} )
							}
						/>
					</div>
					<Button
						type="submit"
						variant="outline"
						loading={ adding }
						disabled={
							adding ||
							! quick.source.trim() ||
							( ! quick.target.trim() && ! quickGone )
						}
					>
						{ __( 'Quick add', 'wpfair-redirect' ) }
					</Button>
				</QuickAdd>
				{ quickError && (
					<Notice.Root intent="error" role="alert">
						<Notice.Description>
							{ quickError.message }
						</Notice.Description>
						{ ( quickError.existing || quickError.fix ) && (
							<Notice.Actions>
								<Notice.ActionButton
									onClick={ () => {
										const { existing, fix } = quickError;
										setQuickError( null );
										if ( existing ) {
											setEditing( existing );
										} else if ( fix ) {
											// Only while the field still holds what was refused.
											setQuick( ( q ) =>
												q.target.trim() ===
												fix.replace( /^https:\/\//, '' )
													? { ...q, target: fix }
													: q
											);
										}
									} }
								>
									{ quickError.existing
										? __( 'Edit', 'wpfair-redirect' )
										: __(
												'Add https://',
												'wpfair-redirect'
											) }
								</Notice.ActionButton>
							</Notice.Actions>
						) }
					</Notice.Root>
				) }
				{ quickWarning && ! quickError && (
					<Notice.Root intent="warning">
						<Notice.Description>
							{ quickWarning.message }
						</Notice.Description>
						<Notice.Actions>
							<Notice.ActionButton
								onClick={ () => {
									const { row } = quickWarning;
									setQuickWarning( null );
									setEditing(
										items.find(
											( r ) => r.id === row.id
										) ?? row
									);
								} }
							>
								{ __( 'Edit', 'wpfair-redirect' ) }
							</Notice.ActionButton>
						</Notice.Actions>
					</Notice.Root>
				) }
				{ ! isShort && unanchored( quick.source, quick.match ) && (
					<Text variant="body-sm" className="fair-muted">
						{ UNANCHORED_HINT }
					</Text>
				) }
				{ ! isShort && quick.stripped && (
					<Text variant="body-sm" className="fair-muted">
						{ sprintf(
							/* translators: %s: domain of the old site */
							__(
								'Only the path is used. The redirect works once %s points to this site.',
								'wpfair-redirect'
							),
							quick.stripped
						) }
					</Text>
				) }
				{ cached.error && ! cached.data ? (
					<ErrorNotice
						message={ cached.error }
						onRetry={ cached.reload }
					/>
				) : (
					<ListView< Redirect >
						items={ items }
						isLoading={ cached.loading }
						fields={ fields }
						actions={ actions }
						defaultView={ view }
						// The source and its status always stay; a redirect keeps its target, a short link its
						// clicks, which is what each list is read for.
						hideWhenNarrow={
							isShort
								? [ 'last_hit', 'group_name', 'target' ]
								: [ 'group_name', 'hits', 'status_code' ]
						}
						getItemId={ ( item ) => String( item.id ) }
						pinned={ fresh.map( String ) }
						onUnpin={ () => setFresh( [] ) }
						emptyTitle={
							isShort
								? __( 'No short links yet', 'wpfair-redirect' )
								: __( 'No redirects yet', 'wpfair-redirect' )
						}
						emptyDescription={
							isShort
								? __(
										'Short links make long or affiliate URLs easy to share, and show how often they were clicked.',
										'wpfair-redirect'
									)
								: __(
										'Redirects send visitors from an old URL to a new one. Create one, or import them from another plugin.',
										'wpfair-redirect'
									)
						}
						emptyActionLabel={
							isShort
								? __( 'Create short link', 'wpfair-redirect' )
								: __( 'Create redirect', 'wpfair-redirect' )
						}
						onEmptyAction={ openNew }
					/>
				) }
			</Stack>
			{ del.element }
			<ConfirmDialog
				open={ moving.length > 0 }
				onOpenChange={ ( next ) => ! next && setMoving( [] ) }
				title={
					isShort
						? sprintf(
								/* translators: %d: number of short links */
								_n(
									'Move %d short link to a group',
									'Move %d short links to a group',
									moving.length,
									'wpfair-redirect'
								),
								moving.length
							)
						: sprintf(
								/* translators: %d: number of redirects */
								_n(
									'Move %d redirect to a group',
									'Move %d redirects to a group',
									moving.length,
									'wpfair-redirect'
								),
								moving.length
							)
				}
				description={ __(
					'Choose a group or type a new name. Leave it empty to take them out of their group.',
					'wpfair-redirect'
				) }
				confirmLabel={ __( 'Move to group', 'wpfair-redirect' ) }
				onConfirm={ async () => {
					const ids = moving.map( ( r ) => r.id );
					const name = group.trim();
					// Undo puts each row back into the group it had.
					const before = new Map< string, number[] >();
					moving
						.filter( ( r ) => r.group_name !== name )
						.forEach( ( r ) =>
							before.set( r.group_name, [
								...( before.get( r.group_name ) ?? [] ),
								r.id,
							] )
						);
					const regroup = async ( rows: [ string, number[] ][] ) => {
						for ( const [ to, rowIds ] of rows ) {
							await api.batch( 'group', rowIds, to );
							setItems( ( list ) =>
								list.map( ( r ) =>
									rowIds.includes( r.id )
										? { ...r, group_name: to }
										: r
								)
							);
						}
					};
					await regroup( [ [ name, ids ] ] );
					const n = ids.length;
					const message = movedMessage( isShort, n, name );
					createSuccessNotice( message, {
						type: 'snackbar',
						actions: before.size
							? [
									{
										label: __( 'Undo', 'wpfair-redirect' ),
										onClick: () =>
											regroup( [ ...before ] ).catch(
												( e ) =>
													createErrorNotice(
														errorMessage( e ),
														{ type: 'snackbar' }
													)
											),
									},
								]
							: [],
					} );
				} }
			>
				<GroupInput
					short={ isShort }
					value={ group }
					onChange={ setGroup }
					groups={ groups.map( ( g ) => g.value ) }
				/>
			</ConfirmDialog>
			<ServerExport
				ids={ exporting }
				onClose={ () => setExporting( [] ) }
			/>
			<QrDialog link={ qr } onClose={ () => setQr( null ) } />
			<Editor
				groups={ groups.map( ( g ) => g.value ) }
				open={ !! editing || creating }
				item={ editing }
				initial={ initial }
				prefix={ prefix }
				defaultCode={ defaultCode }
				onClose={ () => {
					setEditing( null );
					setCreating( false );
				} }
				onSaved={ saved }
			/>
		</Panel>
	);
}
