/**
 * The Import & export tab (#16, #17): redirects of other plugins with a dry run, import in batches and
 * undo; CSV and JSON files; export as CSV, JSON, .htaccess and Nginx.
 */
import { useDispatch } from '@wordpress/data';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';
import {
	Badge,
	Button,
	Card,
	Notice,
	Progress,
	Stack,
	Text,
} from '@wordpress/ui';
import {
	ConfirmDialog,
	DropArea,
	ErrorNotice,
	FactList,
	Panel,
	SkeletonBlock,
	parseCsv,
} from '../../src/patterns';
import { api, download, message, runBatches } from './api';
import type { BatchResult, ImportSource } from './api';
import { formatNumber } from './labels';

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
	return {
		ok: true,
		rows: body.map( ( cells ) =>
			Object.fromEntries(
				columns.map( ( column, i ) => [
					column,
					// The export protects formula cells with a leading apostrophe.
					( cells[ i ] ?? '' ).replace( /^'(?=[=+\-@])/, '' ),
				] )
			)
		),
	};
}

function Result( {
	result,
	dryRun,
}: {
	result: BatchResult;
	dryRun: boolean;
} ) {
	return (
		<Stack direction="column" gap="sm">
			<FactList
				columns={ 3 }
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
				] }
			/>
			{ Object.entries( result.reasons ).map( ( [ reason, count ] ) => (
				<Text key={ reason } variant="body-sm" className="fair-muted">
					{ `${ formatNumber( count ) } × ${ reason }` }
				</Text>
			) ) }
		</Stack>
	);
}

function SourceCard( {
	source,
	onDone,
}: {
	source: ImportSource;
	onDone: () => void;
} ) {
	const { createSuccessNotice } = useDispatch( noticesStore );
	const [ busy, setBusy ] = useState< '' | 'dry' | 'import' >( '' );
	const [ progress, setProgress ] = useState< BatchResult | null >( null );
	const [ result, setResult ] = useState< BatchResult | null >( null );
	const [ dry, setDry ] = useState( true );
	const [ error, setError ] = useState( '' );
	const [ undo, setUndo ] = useState( false );

	const run = async ( dryRun: boolean ) => {
		setBusy( dryRun ? 'dry' : 'import' );
		setError( '' );
		setResult( null );
		try {
			const totals = await runBatches(
				( offset ) =>
					api.importBatch( source.id, 'redirects', offset, dryRun ),
				setProgress
			);
			if ( ! dryRun && source.errors ) {
				await runBatches(
					( offset ) =>
						api.importBatch( source.id, '404s', offset, false ),
					() => {}
				);
			}
			setDry( dryRun );
			setResult( totals );
			if ( ! dryRun ) {
				createSuccessNotice(
					sprintf(
						/* translators: 1: number of redirects, 2: plugin name */
						_n(
							'%1$s redirect imported from %2$s.',
							'%1$s redirects imported from %2$s.',
							totals.created,
							'fair-redirect'
						),
						formatNumber( totals.created ),
						source.label
					),
					{ type: 'snackbar' }
				);
				onDone();
			}
		} catch ( e ) {
			setError( message( e ) );
		} finally {
			setBusy( '' );
			setProgress( null );
		}
	};

	return (
		<Card.Root>
			<Card.Header>
				<Stack direction="row" justify="space-between" align="center">
					<Card.Title>{ source.label }</Card.Title>
					{ source.imported > 0 && (
						<Badge intent="stable">
							{ __( 'Imported', 'fair-redirect' ) }
						</Badge>
					) }
				</Stack>
			</Card.Header>
			<Card.Content>
				<Stack direction="column" gap="md">
					<Text variant="body-md">
						{ [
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
						]
							.filter( Boolean )
							.join( ', ' ) }
					</Text>
					{ source.drops_data && (
						<Text variant="body-sm" className="fair-muted">
							{ sprintf(
								/* translators: %s: plugin name */
								__(
									'%s deletes its data when it is deleted. Import before you delete it.',
									'fair-redirect'
								),
								source.label
							) }
						</Text>
					) }
					{ source.notes && (
						<Text variant="body-sm" className="fair-muted">
							{ source.notes }
						</Text>
					) }
					{ progress && (
						<Progress.Root
							value={
								progress.total
									? Math.min(
											100,
											Math.round(
												( progress.processed /
													progress.total ) *
													100
											)
										)
									: null
							}
						>
							<Progress.Label>
								{ sprintf(
									/* translators: 1: processed, 2: total */
									__( '%1$s of %2$s', 'fair-redirect' ),
									formatNumber( progress.processed ),
									formatNumber( progress.total )
								) }
							</Progress.Label>
						</Progress.Root>
					) }
					{ error && <Text className="fair-muted">{ error }</Text> }
					{ result && <Result result={ result } dryRun={ dry } /> }
					<Stack direction="row" gap="sm" wrap="wrap">
						<Button
							onClick={ () => run( false ) }
							loading={ busy === 'import' }
							disabled={
								!! busy ||
								( ! source.redirects && ! source.errors )
							}
						>
							{ __( 'Import redirects', 'fair-redirect' ) }
						</Button>
						<Button
							variant="outline"
							onClick={ () => run( true ) }
							loading={ busy === 'dry' }
							disabled={ !! busy || ! source.redirects }
						>
							{ __( 'Check first', 'fair-redirect' ) }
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
					setResult( null );
					onDone();
				} }
			/>
		</Card.Root>
	);
}

function FileImport( { onDone }: { onDone: () => void } ) {
	const { createSuccessNotice } = useDispatch( noticesStore );
	const [ rows, setRows ] = useState< Record< string, unknown >[] >( [] );
	const [ name, setName ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ check, setCheck ] = useState< BatchResult | null >( null );
	const [ busy, setBusy ] = useState( false );

	const read = async ( files: File[] ) => {
		const file = files[ 0 ];
		setError( '' );
		setCheck( null );
		setRows( [] );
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
			setError( message( e ) );
		} finally {
			setBusy( false );
		}
	};

	// Takes the rows as an argument: right after reading, the state still holds the previous file.
	const batchesFor = ( parsed: Record< string, unknown >[], dryRun = true ) =>
		runBatches(
			async ( offset ) => {
				const chunk = parsed.slice( offset, offset + 500 );
				const result = await api.importFile( chunk, offset, dryRun );
				return {
					...result,
					next: offset + chunk.length,
					done: offset + chunk.length >= parsed.length,
					total: parsed.length,
				};
			},
			() => {}
		);

	const run = async () => {
		setBusy( true );
		try {
			const result = await batchesFor( rows, false );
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
			onDone();
		} catch ( e ) {
			setError( message( e ) );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Panel
			title={ __( 'From a file', 'fair-redirect' ) }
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
				{ check && (
					<Stack direction="column" gap="md">
						<Text variant="heading-sm">{ name }</Text>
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
			</Stack>
		</Panel>
	);
}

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
								'%1$s redirects exported. %2$s were left out because a web server cannot check their conditions, schedule or query string.',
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
			createErrorNotice( message( e ), { type: 'snackbar' } );
		} finally {
			setBusy( '' );
		}
	};
	return (
		<Panel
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
		</Panel>
	);
}

export function ImportExport( { onChanged }: { onChanged: () => void } ) {
	const [ sources, setSources ] = useState< ImportSource[] | null >( null );
	const [ all, setAll ] = useState< ImportSource[] | null >( null );
	const [ error, setError ] = useState( '' );
	const load = () => {
		setError( '' );
		api.sources().then( setSources, ( e ) => setError( message( e ) ) );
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
		<Stack direction="column" gap="xl">
			<Panel
				title={ __( 'From other plugins', 'fair-redirect' ) }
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
			</Panel>
			<FileImport onDone={ changed } />
			<Export />
		</Stack>
	);
}
