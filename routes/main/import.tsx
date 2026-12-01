/**
 * Import and export on the Tools tab (#16, #17): redirects of other plugins with a dry run, import in batches and
 * undo; CSV and JSON files; export as CSV, JSON, .htaccess and Nginx.
 */
import { useDispatch } from '@wordpress/data';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';
import {
	Badge,
	Button,
	Card,
	Dialog,
	Notice,
	Progress,
	Stack,
	Text,
} from '@wordpress/ui';
import {
	ConfirmDialog,
	download,
	DropArea,
	errorMessage,
	ErrorNotice,
	FactList,
	formatNumber,
	ListView,
	parseCsv,
	SettingsGroup,
	SkeletonBlock,
	useGoToTab,
} from '../../src/patterns';
import type { Field } from '../../src/patterns';
import { api, runBatches } from './api';
import type { BatchResult, FileRun, ImportSource, PreviewItem } from './api';
import { MATCH_TYPES, runDate } from './labels';
import { filterNextList } from './redirects';
import { StillActiveNotice } from './still-active';

/**
 * The spreadsheet row of every record `parseCsv()` keeps (#183): records counted from 1 like the rows of Excel or
 * Numbers, blank lines included, which `parseCsv()` drops; a quoted cell with line breaks is one record, one row.
 * Follows the rules of `parseCsv()` (byte order mark, CRLF, LF or CR, doubled quotes), which has no positions.
 *
 * @param input CSV text.
 */
export function recordRows( input: string ): number[] {
	const text = input.replace( /^\uFEFF/, '' );
	const kept: number[] = [];
	let record = 1;
	let cells = 0;
	let cell = '';
	let quoted = false;
	let hadQuote = false;
	const end = () => {
		if ( cells > 0 || hadQuote || cell.trim() !== '' ) {
			kept.push( record );
		}
		record++;
		cells = 0;
		cell = '';
		hadQuote = false;
	};
	for ( let i = 0; i < text.length; i++ ) {
		const char = text[ i ];
		if ( quoted ) {
			if ( char === '"' && text[ i + 1 ] === '"' ) {
				i++;
			} else if ( char === '"' ) {
				quoted = false;
			}
		} else if ( char === '"' ) {
			quoted = true;
			hadQuote = true;
		} else if ( char === ',' ) {
			cells++;
			cell = '';
		} else if ( char === '\n' || char === '\r' ) {
			if ( char === '\r' && text[ i + 1 ] === '\n' ) {
				i++;
			}
			end();
		} else {
			cell += char;
		}
	}
	if ( cell !== '' || cells > 0 || hadQuote ) {
		end();
	}
	return kept;
}

/** CSV text to rows keyed by the column names of our export; a file without them maps source, target, code. */
export function csvRows(
	text: string
):
	| { ok: true; rows: Record< string, string >[] }
	| { ok: false; error: string } {
	const parsed = parseCsv( text );
	if ( ! parsed.ok ) {
		return {
			ok: false,
			error: sprintf(
				/* translators: %d: line number */
				__(
					'A quote on line %d is never closed. Fix the file and try again.',
					'fair-redirect'
				),
				parsed.line
			),
		};
	}
	if ( ! parsed.rows.length ) {
		return {
			ok: false,
			error: __( 'The file is empty.', 'fair-redirect' ),
		};
	}
	const header = parsed.rows[ 0 ].map( ( h ) => h.trim().toLowerCase() );
	const named = header.includes( 'source' );
	const columns = named ? header : [ 'source', 'target', 'status_code' ];
	const body = named ? parsed.rows.slice( 1 ) : parsed.rows;
	const rows = recordRows( text ).slice( named ? 1 : 0 );
	return {
		ok: true,
		rows: body.map( ( cells, index ) => ( {
			...Object.fromEntries(
				columns.map( ( column, i ) => [
					column,
					// The export protects formula cells with a leading apostrophe.
					( cells[ i ] ?? '' ).replace( /^'(?=[=+\-@])/, '' ),
				] )
			),
			// The row in a spreadsheet (the header is row 1), so a skipped row can be found (#183).
			_row: String( rows[ index ] ?? index + ( named ? 2 : 1 ) ),
		} ) ),
	};
}

/** A skipped item as the result lists it: with its row when it came from a CSV file (#183). */
export const exampleLabel = ( e: BatchResult[ 'examples' ][ number ] ) => {
	if ( ! e.row ) {
		return e.source;
	}
	return e.source
		? sprintf(
				/* translators: 1: row of the CSV file, 2: source of the skipped redirect */
				__( 'Row %1$d: %2$s', 'fair-redirect' ),
				e.row,
				e.source
			)
		: sprintf(
				/* translators: %d: row of the CSV file */
				__( 'Row %d', 'fair-redirect' ),
				e.row
			);
};

function Result( {
	result,
	dryRun,
	leftOut = 0,
}: {
	result: BatchResult;
	dryRun: boolean;
	/** New redirects the user did not choose. */
	leftOut?: number;
} ) {
	return (
		<Stack direction="column" gap="sm">
			<FactList
				columns={ leftOut ? 4 : 3 }
				items={ [
					[
						dryRun
							? __( 'Will be imported', 'fair-redirect' )
							: __( 'Imported', 'fair-redirect' ),
						formatNumber( result.created ),
					],
					[
						__( 'Already present', 'fair-redirect' ),
						formatNumber( result.exists ),
					],
					[
						__( 'Skipped', 'fair-redirect' ),
						formatNumber( result.skipped ),
					],
					...( leftOut
						? [
								[
									__( 'Left out by you', 'fair-redirect' ),
									formatNumber( leftOut ),
								] as [ string, string ],
							]
						: [] ),
				] }
			/>
			{ Object.entries( result.reasons ).map( ( [ reason, count ] ) => {
				const sources = result.examples
					.filter(
						( e ) => e.reason === reason && ( e.source || e.row )
					)
					.slice( 0, 3 )
					.map( ( e ) => exampleLabel( e ) );
				return (
					<Stack key={ reason } direction="column" gap="xs">
						<Text variant="body-sm">
							{ `${ formatNumber( count ) } × ${ reason }` }
						</Text>
						{ sources.length > 0 && (
							<Text
								variant="body-sm"
								className="fair-muted fair-code"
							>
								{ sources.join( ', ' ) }
								{ count > sources.length ? ', …' : '' }
							</Text>
						) }
					</Stack>
				);
			} ) }
		</Stack>
	);
}

/**
 * The label of the import button: the chosen redirects, else the 404 log, else the statistics an earlier
 * import left incomplete (#207).
 *
 * @param chosen  Chosen redirects.
 * @param errors  Logged 404 URLs of the source.
 * @param pending Imported links whose statistics are not complete.
 */
function importLabel( chosen: number, errors: number, pending: number ) {
	if ( chosen || ( ! errors && ! pending ) ) {
		return sprintf(
			/* translators: %s: number of chosen redirects */
			_n(
				'Import %s redirect',
				'Import %s redirects',
				chosen,
				'fair-redirect'
			),
			formatNumber( chosen )
		);
	}
	return errors
		? __( 'Import the 404 log', 'fair-redirect' )
		: __( 'Complete the statistics', 'fair-redirect' );
}

type Step = 'checking' | 'checked' | 'importing' | 'done' | 'error';

/**
 * Import of one source in a dialog: a dry run first, then the import with progress, then the result.
 * The dialog cannot be closed while the import runs.
 */
const EMPTY_BATCH: BatchResult = {
	processed: 0,
	created: 0,
	exists: 0,
	skipped: 0,
	reasons: {},
	examples: [],
	next: 0,
	done: true,
	total: 0,
};

const STATUS = {
	new: { label: __( 'New', 'fair-redirect' ), intent: 'stable' },
	exists: {
		label: __( 'Already present', 'fair-redirect' ),
		intent: 'draft',
	},
	skipped: { label: __( 'Skipped', 'fair-redirect' ), intent: 'high' },
} as const;

/** The redirects of a dry run with their status; new ones can be chosen. Pages through thousands. */
function PreviewList( {
	items,
	selection,
	onChangeSelection,
	onImport,
}: {
	items: PreviewItem[];
	selection: string[];
	onChangeSelection: ( selection: string[] ) => void;
	/** Imports these redirects (keys); the bulk action passes the selection, a row menu its row. */
	onImport: ( keys: string[] ) => void;
} ) {
	const fields: Field< PreviewItem >[] = [
		{
			id: 'source',
			label: __( 'Source', 'fair-redirect' ),
			type: 'text',
			enableHiding: false,
			enableGlobalSearch: true,
			render: ( { item } ) => (
				<span className="fair-code" title={ item.source }>
					{ item.source }
				</span>
			),
		},
		{
			id: 'target',
			label: __( 'Target', 'fair-redirect' ),
			type: 'text',
			enableGlobalSearch: true,
			render: ( { item } ) => (
				<span className="fair-code" title={ item.target }>
					{ item.target || '–' }
				</span>
			),
		},
		{
			id: 'code',
			label: __( 'Status code', 'fair-redirect' ),
			type: 'integer',
			render: ( { item } ) => <>{ item.code || '–' }</>,
		},
		{
			id: 'match_type',
			label: __( 'Match', 'fair-redirect' ),
			type: 'text',
			elements: MATCH_TYPES.map( ( m ) => ( {
				value: m.value,
				label: m.label,
			} ) ),
			filterBy: { operators: [ 'isAny' ] },
		},
		{
			id: 'status',
			label: __( 'Status', 'fair-redirect' ),
			type: 'text',
			elements: Object.entries( STATUS ).map( ( [ value, s ] ) => ( {
				value,
				label: s.label,
			} ) ),
			filterBy: { operators: [ 'isAny' ] },
			render: ( { item } ) => (
				<Stack direction="column" gap="xs">
					<Badge intent={ STATUS[ item.status ].intent }>
						{ STATUS[ item.status ].label }
					</Badge>
					{ item.reason && (
						<Text variant="body-sm" className="fair-muted">
							{ item.reason }
						</Text>
					) }
				</Stack>
			),
		},
	];
	const fresh = items.filter( ( p ) => p.status === 'new' );
	return (
		<Stack direction="column" gap="sm">
			<Stack direction="row" gap="sm" align="center" wrap="wrap">
				<Button
					variant="outline"
					size="compact"
					disabled={ selection.length === fresh.length }
					onClick={ () =>
						onChangeSelection( fresh.map( ( p ) => p.key ) )
					}
				>
					{ sprintf(
						/* translators: %s: number of new redirects */
						__( 'Choose all %s new', 'fair-redirect' ),
						formatNumber( fresh.length )
					) }
				</Button>
				<Button
					variant="minimal"
					size="compact"
					tone="neutral"
					disabled={ ! selection.length }
					onClick={ () => onChangeSelection( [] ) }
				>
					{ __( 'Choose none', 'fair-redirect' ) }
				</Button>
			</Stack>
			<ListView< PreviewItem >
				items={ items }
				fields={ fields }
				defaultView={ {
					type: 'table',
					titleField: 'source',
					fields: [ 'target', 'code', 'status' ],
					page: 1,
					perPage: 20,
					filters: [],
					layout: { density: 'compact' },
				} }
				// Source, target and status always stay.
				hideWhenNarrow={ [ 'code' ] }
				getItemId={ ( item ) => item.key }
				selection={ selection }
				onChangeSelection={ onChangeSelection }
				actions={ [
					{
						// The checked rows are the ones to import, so the action for them is the import. DataViews
						// also offers it in each row's menu; there it imports that row only.
						id: 'import',
						label: __( 'Import', 'fair-redirect' ),
						supportsBulk: true,
						isEligible: ( item ) => item.status === 'new',
						callback: ( chosen ) =>
							onImport( chosen.map( ( c ) => c.key ) ),
					},
				] }
				emptyTitle={ __(
					'No redirects in this source',
					'fair-redirect'
				) }
				emptyDescription={ __(
					'The other plugin has no redirects to import, only its 404 log.',
					'fair-redirect'
				) }
				emptyActionLabel={ __(
					'Clear search and filters',
					'fair-redirect'
				) }
				onEmptyAction={ () => {} }
			/>
		</Stack>
	);
}

function ImportDialog( {
	source,
	open,
	onClose,
	onDone,
	onRefresh,
}: {
	source: ImportSource;
	open: boolean;
	onClose: () => void;
	onDone: () => void;
	onRefresh: () => void;
} ) {
	const goTo = useGoToTab();
	const [ step, setStep ] = useState< Step >( 'checking' );
	const [ progress, setProgress ] = useState< BatchResult | null >( null );
	const [ check, setCheck ] = useState< BatchResult | null >( null );
	const [ result, setResult ] = useState< BatchResult | null >( null );
	const [ errors, setErrors ] = useState( 0 );
	const [ clicks, setClicks ] = useState( 0 );
	const [ leftOut, setLeftOut ] = useState( 0 );
	const [ error, setError ] = useState( '' );

	const [ preview, setPreview ] = useState< PreviewItem[] >( [] );
	const [ selection, setSelection ] = useState< string[] >( [] );

	const runCheck = async () => {
		setStep( 'checking' );
		setError( '' );
		setProgress( null );
		try {
			const checked = await runBatches(
				( offset ) =>
					api.importBatch( source.id, 'redirects', offset, true ),
				setProgress
			);
			setCheck( checked );
			setPreview( checked.preview );
			// Every new redirect is chosen; users take out what they do not want.
			setSelection(
				checked.preview
					.filter( ( p ) => p.status === 'new' )
					.map( ( p ) => p.key )
			);
			setStep( 'checked' );
			// The counts on the card may be from before another import or an undo.
			onRefresh();
		} catch ( e ) {
			setError( errorMessage( e ) );
			setStep( 'error' );
		}
	};

	useEffect( () => {
		if ( open ) {
			setCheck( null );
			setResult( null );
			setErrors( 0 );
			setClicks( 0 );
			runCheck();
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- runs when the dialog opens.
	}, [ open ] );

	const runImport = async ( keys: string[] = selection ) => {
		setStep( 'importing' );
		setProgress( null );
		try {
			const chosen = preview.filter(
				( p ) => p.item && keys.includes( p.key )
			);
			const totals = await runBatches( async ( offset ) => {
				const chunk = chosen.slice( offset, offset + 500 );
				const batch = chunk.length
					? await api.importItems(
							source.id,
							chunk.map(
								( p ) => p.item as Record< string, unknown >
							)
						)
					: { ...EMPTY_BATCH };
				return {
					...batch,
					next: offset + chunk.length,
					done: offset + chunk.length >= chosen.length,
					total: chosen.length,
				};
			}, setProgress );
			// The click history of the imported links (#207), in steps until it is complete; also finishes
			// one an earlier import left.
			const history = await runBatches(
				( offset ) =>
					api.importBatch( source.id, 'stats', offset, false ),
				setProgress
			);
			setClicks( history.hits ?? 0 );
			let logged = 0;
			if ( source.errors ) {
				const log = await runBatches(
					( offset ) =>
						api.importBatch( source.id, '404s', offset, false ),
					() => {}
				);
				logged = log.created;
			}
			// What the check found present or skipped was not sent again; the result still counts it.
			const reasons = { ...totals.reasons };
			Object.entries( check?.reasons ?? {} ).forEach(
				( [ reason, count ] ) => {
					reasons[ reason ] = ( reasons[ reason ] ?? 0 ) + count;
				}
			);
			setResult( {
				...totals,
				exists: totals.exists + ( check?.exists ?? 0 ),
				skipped: totals.skipped + ( check?.skipped ?? 0 ),
				reasons,
				examples: [ ...( check?.examples ?? [] ), ...totals.examples ],
			} );
			setLeftOut(
				Math.max( 0, ( check?.created ?? 0 ) - chosen.length )
			);
			setErrors( logged );
			setStep( 'done' );
			onDone();
		} catch ( e ) {
			setError( errorMessage( e ) );
			setStep( 'error' );
		}
	};

	// Clicks of the other plugin's statistics that the chosen items bring along (#207).
	const chosenKeys = new Set( selection );
	const chosenHits = preview.reduce(
		( sum, p ) => sum + ( chosenKeys.has( p.key ) ? ( p.hits ?? 0 ) : 0 ),
		0
	);

	const busy = step === 'checking' || step === 'importing';
	const percent =
		progress && progress.total
			? Math.min(
					100,
					Math.round( ( progress.processed / progress.total ) * 100 )
				)
			: null;

	return (
		<Dialog.Root
			open={ open }
			onOpenChange={ ( next ) => ! next && ! busy && onClose() }
			disablePointerDismissal={ busy }
		>
			<Dialog.Popup size="large">
				<Dialog.Header>
					<Dialog.Title>
						{ sprintf(
							/* translators: %s: plugin name */
							__( 'Import from %s', 'fair-redirect' ),
							source.label
						) }
					</Dialog.Title>
					{ ! busy && <Dialog.CloseIconButton /> }
				</Dialog.Header>
				<Dialog.Content>
					<Stack direction="column" gap="lg">
						{ busy && (
							<Stack direction="column" gap="sm">
								<Text variant="body-md">
									{ step === 'checking'
										? __(
												'Checking what can be imported. Nothing is changed yet.',
												'fair-redirect'
											)
										: __(
												'Importing. Keep this window open until it is done.',
												'fair-redirect'
											) }
								</Text>
								<Progress.Root value={ percent }>
									<Progress.Label>
										{ progress
											? sprintf(
													/* translators: 1: processed, 2: total */
													__(
														'%1$s of %2$s',
														'fair-redirect'
													),
													formatNumber(
														progress.processed
													),
													formatNumber(
														progress.total
													)
												)
											: __(
													'Starting…',
													'fair-redirect'
												) }
									</Progress.Label>
								</Progress.Root>
							</Stack>
						) }
						{ step === 'checked' && check && (
							<>
								<Text variant="body-md">
									{ check.created || source.errors
										? __(
												'This is what the import will do. The data of the other plugin stays as it is.',
												'fair-redirect'
											)
										: __(
												'Nothing new to import: every redirect is already present or cannot be imported.',
												'fair-redirect'
											) }
								</Text>
								{ source.pending > 0 && (
									<Text variant="body-md">
										{ sprintf(
											/* translators: %s: number of imported links */
											_n(
												'The statistics of %s imported link are not complete yet. The import completes them.',
												'The statistics of %s imported links are not complete yet. The import completes them.',
												source.pending,
												'fair-redirect'
											),
											formatNumber( source.pending )
										) }
									</Text>
								) }
								{ chosenHits > 0 && (
									<Text variant="body-md">
										{ sprintf(
											/* translators: %s: number of clicks */
											_n(
												'%s logged click comes along as statistics.',
												'%s logged clicks come along as statistics.',
												chosenHits,
												'fair-redirect'
											),
											formatNumber( chosenHits )
										) }
									</Text>
								) }
								{ source.errors > 0 && (
									<Text variant="body-md">
										{ sprintf(
											/* translators: %s: number of 404 URLs */
											_n(
												'%s logged 404 URL comes along. Importing it again does not count its hits twice.',
												'%s logged 404 URLs come along. Importing them again does not count their hits twice.',
												source.errors,
												'fair-redirect'
											),
											formatNumber( source.errors )
										) }
									</Text>
								) }
								<FactList
									columns={ 4 }
									items={ [
										[
											__( 'New', 'fair-redirect' ),
											formatNumber( check.created ),
										],
										[
											__( 'Chosen', 'fair-redirect' ),
											formatNumber( selection.length ),
										],
										[
											__(
												'Already present',
												'fair-redirect'
											),
											formatNumber( check.exists ),
										],
										[
											__( 'Skipped', 'fair-redirect' ),
											formatNumber( check.skipped ),
										],
									] }
								/>
								{ preview.length > 0 && (
									<PreviewList
										items={ preview }
										selection={ selection }
										onChangeSelection={ setSelection }
										onImport={ runImport }
									/>
								) }
								{ source.drops_data && (
									<Notice.Root intent="warning">
										<Notice.Description>
											{ sprintf(
												/* translators: %s: plugin name */
												__(
													'%s deletes its data when it is deleted. Import before you delete it.',
													'fair-redirect'
												),
												source.label
											) }
										</Notice.Description>
									</Notice.Root>
								) }
							</>
						) }
						{ step === 'done' && result && (
							<>
								<Notice.Root intent="success">
									<Notice.Description>
										{ ( result.created > 0 || ! clicks ) &&
											sprintf(
												/* translators: %s: number of redirects */
												_n(
													'%s redirect imported.',
													'%s redirects imported.',
													result.created,
													'fair-redirect'
												),
												formatNumber( result.created )
											) }
										{ clicks > 0 &&
											' ' +
												sprintf(
													/* translators: %s: number of clicks */
													_n(
														'%s logged click added to the statistics.',
														'%s logged clicks added to the statistics.',
														clicks,
														'fair-redirect'
													),
													formatNumber( clicks )
												) }
										{ errors > 0 &&
											' ' +
												sprintf(
													/* translators: %s: number of 404 URLs */
													_n(
														'%s URL added to the 404 log.',
														'%s URLs added to the 404 log.',
														errors,
														'fair-redirect'
													),
													formatNumber( errors )
												) }
									</Notice.Description>
								</Notice.Root>
								<Result
									result={ result }
									dryRun={ false }
									leftOut={ leftOut }
								/>
								{ source.active && source.redirects > 0 && (
									<StillActiveNotice source={ source } />
								) }
							</>
						) }
						{ step === 'error' && (
							<ErrorNotice
								title={ __(
									'The import stopped.',
									'fair-redirect'
								) }
								message={ error }
								onRetry={ runCheck }
							/>
						) }
					</Stack>
				</Dialog.Content>
				<Dialog.Footer>
					{ step === 'checked' && (
						<>
							<Button
								variant="minimal"
								tone="neutral"
								onClick={ onClose }
							>
								{ __( 'Cancel', 'fair-redirect' ) }
							</Button>
							<Button
								onClick={ () => runImport() }
								disabled={
									! selection.length &&
									! source.errors &&
									! source.pending
								}
							>
								{ importLabel(
									selection.length,
									source.errors,
									source.pending
								) }
							</Button>
						</>
					) }
					{ step === 'done' && (
						<>
							<Button
								variant="minimal"
								tone="neutral"
								onClick={ onClose }
							>
								{ __( 'Close', 'fair-redirect' ) }
							</Button>
							<Button
								onClick={ () => {
									onClose();
									goTo( 'redirects' );
								} }
							>
								{ __( 'Show redirects', 'fair-redirect' ) }
							</Button>
						</>
					) }
				</Dialog.Footer>
			</Dialog.Popup>
		</Dialog.Root>
	);
}

function SourceCard( {
	source,
	onDone,
}: {
	source: ImportSource;
	onDone: () => void;
} ) {
	const [ importing, setImporting ] = useState( false );
	const [ undo, setUndo ] = useState( false );
	const counts = [
		source.redirects
			? sprintf(
					/* translators: %s: number of redirects */
					_n(
						'%s redirect',
						'%s redirects',
						source.redirects,
						'fair-redirect'
					),
					formatNumber( source.redirects )
				)
			: '',
		source.errors
			? sprintf(
					/* translators: %s: number of logged 404 URLs */
					_n(
						'%s logged 404 URL',
						'%s logged 404 URLs',
						source.errors,
						'fair-redirect'
					),
					formatNumber( source.errors )
				)
			: '',
	].filter( Boolean );

	return (
		<Card.Root className="fair-source">
			<Card.Header>
				<Stack
					direction="row"
					justify="space-between"
					align="center"
					gap="sm"
				>
					<Card.Title>{ source.label }</Card.Title>
					{ source.imported > 0 && (
						<Badge intent="stable">
							{ sprintf(
								/* translators: %s: number of imported redirects */
								__( '%s imported', 'fair-redirect' ),
								formatNumber( source.imported )
							) }
						</Badge>
					) }
				</Stack>
			</Card.Header>
			<Card.Content>
				<Stack direction="column" gap="md">
					<Text variant="body-md">{ counts.join( ', ' ) }</Text>
					{ source.drops_data && (
						<Text variant="body-sm" className="fair-muted">
							{ __(
								'Deletes its data when it is deleted. Import first.',
								'fair-redirect'
							) }
						</Text>
					) }
					{ source.notes && (
						<Text variant="body-sm" className="fair-muted">
							{ source.notes }
						</Text>
					) }
					<Stack direction="row" gap="sm" wrap="wrap">
						<Button
							onClick={ () => setImporting( true ) }
							disabled={ ! source.redirects && ! source.errors }
						>
							{ source.imported > 0
								? __( 'Import again', 'fair-redirect' )
								: __( 'Import redirects', 'fair-redirect' ) }
						</Button>
						{ source.imported > 0 && (
							<Button
								variant="minimal"
								tone="neutral"
								onClick={ () => setUndo( true ) }
							>
								{ __( 'Undo import', 'fair-redirect' ) }
							</Button>
						) }
					</Stack>
				</Stack>
			</Card.Content>
			<ImportDialog
				source={ source }
				open={ importing }
				onClose={ () => setImporting( false ) }
				onDone={ onDone }
				onRefresh={ onDone }
			/>
			<ConfirmDialog
				open={ undo }
				onOpenChange={ setUndo }
				title={ sprintf(
					/* translators: %s: plugin name */
					__( 'Undo the import from %s?', 'fair-redirect' ),
					source.label
				) }
				description={ sprintf(
					/* translators: %s: number of redirects */
					__(
						'Deletes the %s redirects this import created, with their statistics. The data of the other plugin stays as it is.',
						'fair-redirect'
					),
					formatNumber( source.imported )
				) }
				confirmLabel={ __( 'Undo import', 'fair-redirect' ) }
				irreversible
				onConfirm={ async () => {
					await api.undoImport( source.id );
					onDone();
				} }
			/>
		</Card.Root>
	);
}

type FileImportDone = {
	result: BatchResult;
	run: string;
	name: string;
	/** Whether the file held redirects, short links or both, for the list to show. */
	kinds: ( 'redirect' | 'short' )[];
};

/**
 * The last file import of this page view, so its result with Undo import is still there after "Show
 * redirects" and back on the Tools tab (#112). Gone on reload; the rows stay filterable by their origin.
 */
let lastFileImport: FileImportDone | null = null;

function FileImport( { onDone }: { onDone: () => void } ) {
	const { createSuccessNotice } = useDispatch( noticesStore );
	const goTo = useGoToTab();
	const [ rows, setRows ] = useState< Record< string, unknown >[] >( [] );
	const [ name, setName ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ check, setCheck ] = useState< BatchResult | null >( null );
	const [ busy, setBusy ] = useState( false );
	// The finished import of this file: its result and its run, for Show redirects and Undo import (#112).
	const [ done, setDoneState ] = useState< FileImportDone | null >(
		() => lastFileImport
	);
	const setDone = ( value: FileImportDone | null ) => {
		lastFileImport = value;
		setDoneState( value );
	};
	const [ undo, setUndo ] = useState( false );
	// Earlier file imports that still have rows, so Undo import is there after a reload too (#183).
	const [ runs, setRuns ] = useState< FileRun[] >( [] );
	// A failed request is not an empty history: it says so, with Retry, instead of hiding Undo.
	const [ runsError, setRunsError ] = useState( '' );
	const [ undoRun, setUndoRun ] = useState< FileRun | null >( null );
	const loadRuns = () => {
		setRunsError( '' );
		api.fileRuns().then( setRuns, ( e ) =>
			setRunsError( errorMessage( e ) )
		);
	};
	useEffect( loadRuns, [] );
	const earlier = runs.filter( ( r ) => r.run !== done?.run );
	// The run of this file and the redirects it created so far: an import that fails halfway keeps them,
	// so Undo removes what came in and Import again continues the same run (#112).
	const pending = useRef( { id: '', created: 0 } );

	const read = async ( files: File[] ) => {
		const file = files[ 0 ];
		setError( '' );
		setCheck( null );
		setDone( null );
		setRows( [] );
		pending.current = { id: '', created: 0 };
		if ( ! file ) {
			return;
		}
		if ( file.size > 20 * 1024 * 1024 ) {
			setError(
				__(
					'The file is larger than 20 MB. Split it into smaller files.',
					'fair-redirect'
				)
			);
			return;
		}
		const text = await file.text();
		let parsed: Record< string, unknown >[] = [];
		if ( file.name.toLowerCase().endsWith( '.json' ) ) {
			try {
				const data = JSON.parse( text );
				parsed = Array.isArray( data )
					? data
					: ( data.redirects ?? [] );
			} catch {
				setError(
					__(
						'The file is not valid JSON. Use a file exported by Fair Redirect.',
						'fair-redirect'
					)
				);
				return;
			}
		} else {
			const csv = csvRows( text );
			if ( ! csv.ok ) {
				setError( csv.error );
				return;
			}
			parsed = csv.rows;
		}
		setName( file.name );
		setRows( parsed );
		setBusy( true );
		try {
			setCheck( await batchesFor( parsed ) );
		} catch ( e ) {
			setError( errorMessage( e ) );
		} finally {
			setBusy( false );
		}
	};

	// Takes the rows as an argument: right after reading, the state still holds the previous file. The run
	// of the first batch that imports goes along with the next ones, so all rows of the file share it.
	const batchesFor = (
		parsed: Record< string, unknown >[],
		dryRun = true,
		run = { id: '', created: 0 }
	) =>
		runBatches(
			async ( offset ) => {
				const chunk = parsed.slice( offset, offset + 500 );
				const result = await api.importFile(
					chunk,
					offset,
					dryRun,
					run.id
				);
				run.id = result.run ?? run.id;
				if ( ! dryRun ) {
					run.created += result.created;
				}
				return {
					...result,
					next: offset + chunk.length,
					done: offset + chunk.length >= parsed.length,
					total: parsed.length,
				};
			},
			() => {}
		);

	const kinds = (): FileImportDone[ 'kinds' ] => {
		const found = new Set(
			rows.map( ( r ) => ( r.kind === 'short' ? 'short' : 'redirect' ) )
		);
		return [ ...found ] as FileImportDone[ 'kinds' ];
	};

	const run = async () => {
		setBusy( true );
		setError( '' );
		const id = pending.current;
		try {
			const result = await batchesFor( rows, false, id );
			createSuccessNotice(
				sprintf(
					/* translators: %s: number of redirects */
					_n(
						'%s redirect imported.',
						'%s redirects imported.',
						result.created,
						'fair-redirect'
					),
					formatNumber( result.created )
				),
				{ type: 'snackbar' }
			);
			setRows( [] );
			setCheck( null );
			// Created over every attempt of this file, so Undo names them all.
			setDone( {
				result: { ...result, created: id.created },
				run: id.id,
				name,
				kinds: kinds(),
			} );
			loadRuns();
			onDone();
		} catch ( e ) {
			setError( errorMessage( e ) );
			// Some batches came in: they can be undone, and Import again continues with the same run.
			if ( id.id && id.created > 0 ) {
				setDone( {
					result: {
						processed: id.created,
						created: id.created,
						exists: 0,
						skipped: 0,
						reasons: {},
						examples: [],
						next: 0,
						done: false,
						total: rows.length,
					},
					run: id.id,
					name,
					kinds: kinds(),
				} );
				loadRuns();
				onDone();
			}
		} finally {
			setBusy( false );
		}
	};

	return (
		<SettingsGroup
			id="import-from-file"
			title={ __( 'Import from file', 'fair-redirect' ) }
			description={ __(
				'CSV with a header row (source, target, status_code and the other columns of the export) or a JSON export of Fair Redirect.',
				'fair-redirect'
			) }
		>
			<Stack direction="column" gap="md">
				<DropArea
					label={ __(
						'Drop a CSV or JSON file here',
						'fair-redirect'
					) }
					hint={ __(
						'Nothing is imported before you confirm.',
						'fair-redirect'
					) }
					accept=".csv,.json,text/csv,application/json"
					onFiles={ read }
				/>
				{ error && (
					<Notice.Root intent="error">
						<Notice.Description>{ error }</Notice.Description>
					</Notice.Root>
				) }
				{ busy && ! check && <SkeletonBlock rows={ 2 } /> }
				{ done && (
					<Stack direction="column" gap="md">
						{ /* The name as uploaded: heading-sm sets its text in capitals (#183). */ }
						<Text variant="heading-md">{ done.name }</Text>
						<Result result={ done.result } dryRun={ false } />
						{ done.run && done.result.created > 0 && (
							<Stack direction="row" gap="sm">
								{ /* The list opens filtered to the rows of this file; short links have their own tab. */ }
								{ done.kinds.includes( 'redirect' ) && (
									<Button
										variant="outline"
										onClick={ () => {
											filterNextList(
												`import-file:${ done.run }`
											);
											goTo( 'redirects' );
										} }
									>
										{ __(
											'Show redirects',
											'fair-redirect'
										) }
									</Button>
								) }
								{ done.kinds.includes( 'short' ) && (
									<Button
										variant="outline"
										onClick={ () => {
											filterNextList(
												`import-file:${ done.run }`
											);
											goTo( 'links' );
										} }
									>
										{ __(
											'Show short links',
											'fair-redirect'
										) }
									</Button>
								) }
								<Button
									variant="minimal"
									tone="neutral"
									// Not while Import again runs: its next batch would come in after the undo.
									disabled={ busy }
									onClick={ () => setUndo( true ) }
								>
									{ __( 'Undo import', 'fair-redirect' ) }
								</Button>
							</Stack>
						) }
						<ConfirmDialog
							open={ undo }
							onOpenChange={ setUndo }
							title={ sprintf(
								/* translators: %s: file name */
								__( 'Undo the import of %s?', 'fair-redirect' ),
								done.name
							) }
							description={ sprintf(
								/* translators: %s: number of redirects */
								_n(
									'Deletes the %s redirect this import created, with its statistics. Earlier imports stay.',
									'Deletes the %s redirects this import created, with their statistics. Earlier imports stay.',
									done.result.created,
									'fair-redirect'
								),
								formatNumber( done.result.created )
							) }
							confirmLabel={ __(
								'Undo import',
								'fair-redirect'
							) }
							irreversible
							onConfirm={ async () => {
								const { deleted } = await api.undoFileImport(
									done.run
								);
								setDone( null );
								// Undone: Import again starts a new run and counts from zero.
								pending.current = { id: '', created: 0 };
								setError( '' );
								loadRuns();
								onDone();
								createSuccessNotice(
									sprintf(
										/* translators: %s: number of redirects */
										_n(
											'%s imported redirect deleted.',
											'%s imported redirects deleted.',
											deleted,
											'fair-redirect'
										),
										formatNumber( deleted )
									),
									{ type: 'snackbar' }
								);
							} }
						/>
					</Stack>
				) }
				{ check && (
					<Stack direction="column" gap="md">
						<Text variant="heading-md">{ name }</Text>
						<Result result={ check } dryRun />
						<Stack direction="row" gap="sm">
							<Button
								onClick={ run }
								loading={ busy }
								disabled={ busy || ! check.created }
							>
								{ sprintf(
									/* translators: %s: number of redirects */
									__(
										'Import %s redirects',
										'fair-redirect'
									),
									formatNumber( check.created )
								) }
							</Button>
							<Button
								variant="minimal"
								tone="neutral"
								onClick={ () => {
									setRows( [] );
									setCheck( null );
								} }
							>
								{ __( 'Cancel', 'fair-redirect' ) }
							</Button>
						</Stack>
					</Stack>
				) }
				{ runsError && ! check && (
					<ErrorNotice
						title={ __(
							'The earlier file imports could not be loaded.',
							'fair-redirect'
						) }
						message={ runsError }
						onRetry={ loadRuns }
					/>
				) }
				{ earlier.length > 0 && ! check && (
					// lg between the runs, so the buttons of one do not run into the date of the next on phones.
					<Stack direction="column" gap="lg">
						<Text variant="heading-sm">
							{ __( 'Earlier file imports', 'fair-redirect' ) }
						</Text>
						{ earlier.map( ( r ) => (
							<Stack
								key={ r.run }
								direction="row"
								gap="sm"
								align="center"
								justify="space-between"
								wrap="wrap"
							>
								<Stack direction="column" gap="xs">
									<Text variant="body-md">
										{ runDate( r.run ) }
									</Text>
									<Text
										variant="body-sm"
										className="fair-muted"
									>
										{ runCounts( r ) }
									</Text>
								</Stack>
								<Stack direction="row" gap="sm" wrap="wrap">
									{ r.redirect > 0 && (
										<Button
											variant="outline"
											size="compact"
											onClick={ () => {
												filterNextList(
													`import-file:${ r.run }`
												);
												goTo( 'redirects' );
											} }
										>
											{ __(
												'Show redirects',
												'fair-redirect'
											) }
										</Button>
									) }
									{ r.short > 0 && (
										<Button
											variant="outline"
											size="compact"
											onClick={ () => {
												filterNextList(
													`import-file:${ r.run }`
												);
												goTo( 'links' );
											} }
										>
											{ __(
												'Show short links',
												'fair-redirect'
											) }
										</Button>
									) }
									<Button
										variant="minimal"
										tone="neutral"
										size="compact"
										disabled={ busy }
										onClick={ () => setUndoRun( r ) }
									>
										{ __( 'Undo import', 'fair-redirect' ) }
									</Button>
								</Stack>
							</Stack>
						) ) }
					</Stack>
				) }
				<ConfirmDialog
					open={ !! undoRun }
					onOpenChange={ ( open ) => ! open && setUndoRun( null ) }
					title={ sprintf(
						/* translators: %s: date and time of the import */
						__( 'Undo the file import from %s?', 'fair-redirect' ),
						undoRun ? runDate( undoRun.run ) : ''
					) }
					description={ sprintf(
						/* translators: %s: number of redirects */
						_n(
							'Deletes the %s redirect this import created, with its statistics. Earlier imports stay.',
							'Deletes the %s redirects this import created, with their statistics. Earlier imports stay.',
							undoRun ? undoRun.redirect + undoRun.short : 0,
							'fair-redirect'
						),
						formatNumber(
							undoRun ? undoRun.redirect + undoRun.short : 0
						)
					) }
					confirmLabel={ __( 'Undo import', 'fair-redirect' ) }
					irreversible
					onConfirm={ async () => {
						if ( ! undoRun ) {
							return;
						}
						const { deleted } = await api.undoFileImport(
							undoRun.run
						);
						setUndoRun( null );
						loadRuns();
						onDone();
						createSuccessNotice(
							sprintf(
								/* translators: %s: number of redirects */
								_n(
									'%s imported redirect deleted.',
									'%s imported redirects deleted.',
									deleted,
									'fair-redirect'
								),
								formatNumber( deleted )
							),
							{ type: 'snackbar' }
						);
					} }
				/>
			</Stack>
		</SettingsGroup>
	);
}

/** What an earlier file import brought and still has: redirects and short links. */
const runCounts = ( r: FileRun ) =>
	[
		r.redirect
			? sprintf(
					/* translators: %s: number of redirects */
					_n(
						'%s redirect',
						'%s redirects',
						r.redirect,
						'fair-redirect'
					),
					formatNumber( r.redirect )
				)
			: '',
		r.short
			? sprintf(
					/* translators: %s: number of short links */
					_n(
						'%s short link',
						'%s short links',
						r.short,
						'fair-redirect'
					),
					formatNumber( r.short )
				)
			: '',
	]
		.filter( Boolean )
		.join( ', ' );

function Export() {
	const { createSuccessNotice, createErrorNotice } =
		useDispatch( noticesStore );
	const [ busy, setBusy ] = useState( '' );
	const formats = [
		{ id: 'csv', label: __( 'CSV', 'fair-redirect' ) },
		{ id: 'json', label: __( 'JSON', 'fair-redirect' ) },
		{ id: 'htaccess', label: __( 'Apache (.htaccess)', 'fair-redirect' ) },
		{ id: 'nginx', label: __( 'Nginx', 'fair-redirect' ) },
	];
	const run = async ( format: string ) => {
		setBusy( format );
		try {
			const file = await api.export( format );
			download( file.filename, file.type, file.content );
			createSuccessNotice(
				file.skipped
					? sprintf(
							/* translators: 1: exported, 2: left out */
							__(
								'%1$s redirects exported. %2$s were left out; the top of the file says which and why.',
								'fair-redirect'
							),
							formatNumber( file.count ),
							formatNumber( file.skipped )
						)
					: sprintf(
							/* translators: %s: number of redirects */
							__( '%s redirects exported.', 'fair-redirect' ),
							formatNumber( file.count )
						),
				{ type: 'snackbar' }
			);
		} catch ( e ) {
			createErrorNotice( errorMessage( e ), { type: 'snackbar' } );
		} finally {
			setBusy( '' );
		}
	};
	return (
		<SettingsGroup
			id="export"
			title={ __( 'Export', 'fair-redirect' ) }
			description={ __(
				'CSV and JSON keep every field and import again on another site. The server formats run the redirects in the web server, before WordPress.',
				'fair-redirect'
			) }
		>
			<Stack direction="row" gap="sm" wrap="wrap">
				{ formats.map( ( format ) => (
					<Button
						key={ format.id }
						variant="outline"
						loading={ busy === format.id }
						disabled={ !! busy }
						onClick={ () => run( format.id ) }
					>
						{ format.label }
					</Button>
				) ) }
			</Stack>
		</SettingsGroup>
	);
}

export function ImportExport( { onChanged }: { onChanged: () => void } ) {
	const [ sources, setSources ] = useState< ImportSource[] | null >( null );
	const [ all, setAll ] = useState< ImportSource[] | null >( null );
	const [ error, setError ] = useState( '' );
	const load = () => {
		setError( '' );
		api.sources().then( setSources, ( e ) =>
			setError( errorMessage( e ) )
		);
	};
	useEffect( load, [] );
	const changed = () => {
		load();
		onChanged();
	};

	let detected;
	if ( error ) {
		detected = <ErrorNotice message={ error } onRetry={ load } />;
	} else if ( ! sources ) {
		detected = <SkeletonBlock rows={ 2 } variant="tiles" />;
	} else if ( ! sources.length ) {
		detected = (
			<Text variant="body-md" className="fair-muted">
				{ __(
					'No redirects of another plugin were found on this site. If you used one before, its data may already be deleted; import its export file below.',
					'fair-redirect'
				) }
			</Text>
		);
	} else {
		detected = (
			<div className="fair-sources">
				{ sources.map( ( source ) => (
					<SourceCard
						key={ source.id }
						source={ source }
						onDone={ changed }
					/>
				) ) }
			</div>
		);
	}

	return (
		<>
			<SettingsGroup
				id="import-from-plugins"
				title={ __( 'Import from plugins', 'fair-redirect' ) }
				description={ __(
					'Fair Redirect reads the data of the other plugin and never changes it, so you can compare first. The other plugin may stay active until you are done.',
					'fair-redirect'
				) }
				actions={
					<Button
						variant="minimal"
						onClick={ () =>
							all
								? setAll( null )
								: api.sources( true ).then( setAll, () => {} )
						}
					>
						{ all
							? __( 'Hide supported plugins', 'fair-redirect' )
							: __( 'Show supported plugins', 'fair-redirect' ) }
					</Button>
				}
			>
				<Stack direction="column" gap="md">
					{ detected }
					{ all && (
						<Text variant="body-sm" className="fair-muted">
							{ all.map( ( s ) => s.label ).join( ', ' ) }
						</Text>
					) }
				</Stack>
			</SettingsGroup>
			<FileImport onDone={ changed } />
			<Export />
		</>
	);
}
