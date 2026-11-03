import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Button,
	Notice,
	RadioGroupControl,
	Stack,
	Text,
} from '@wordpress/ui';
import {
	DropArea,
	ListView,
	Panel,
	Stat,
	StatGrid,
	Steps,
	WizardFooter,
	checkCsvFile,
	dryRun,
	parseCsv,
} from '../../src/patterns';
import type { Field, RowResult, View } from '../../src/patterns';

// A sample with every case the dry run knows: new rows, a duplicate of an existing item and of an
// earlier row, a missing title, a quoted comma.
const SAMPLE = [
	'title,status,note',
	'Item 1,active,already exists',
	'New item A,active,',
	'"New item B, with comma",draft,',
	',active,no title',
	'New item A,inactive,twice in the file',
	'New item C,active,',
].join( '\n' );

// The demo's items before any import; imports add to them, so a second import skips what the first added.
const EXISTING = [ 'Item 1', 'Item 2' ];

const RESULT = {
	import: { intent: 'stable', label: __( 'Import', 'fair-boilerplate' ) },
	skip: { intent: 'none', label: __( 'Skip', 'fair-boilerplate' ) },
	error: { intent: 'high', label: __( 'Error', 'fair-boilerplate' ) },
} as const;

const REASONS = {
	duplicate: __( 'Already exists', 'fair-boilerplate' ),
	'missing-title': __( 'Title is missing', 'fair-boilerplate' ),
};

const reasonText = ( row: RowResult ) =>
	row.reason ? REASONS[ row.reason ] : '';

const FIELDS: Field< RowResult >[] = [
	{ id: 'line', label: __( 'Row', 'fair-boilerplate' ), type: 'integer' },
	{
		id: 'title',
		label: __( 'Title', 'fair-boilerplate' ),
		type: 'text',
		enableGlobalSearch: true,
		getValue: ( { item } ) => item.title || '—',
	},
	{
		id: 'status',
		label: __( 'Result', 'fair-boilerplate' ),
		type: 'text',
		elements: Object.entries( RESULT ).map( ( [ value, r ] ) => ( {
			value,
			label: r.label,
		} ) ),
		filterBy: { operators: [ 'isAny' ] },
		render: ( { item } ) => (
			<Badge intent={ RESULT[ item.status ].intent }>
				{ RESULT[ item.status ].label }
			</Badge>
		),
	},
	{
		id: 'reason',
		label: __( 'Reason', 'fair-boilerplate' ),
		type: 'text',
		getValue: ( { item } ) => reasonText( item ),
	},
];

const VIEW: View = {
	type: 'table',
	fields: [ 'line', 'title', 'status', 'reason' ],
	sort: { field: 'line', direction: 'asc' },
	page: 1,
	perPage: 10,
	filters: [],
};

const count = ( rows: RowResult[], status: RowResult[ 'status' ] ) =>
	rows.filter( ( r ) => r.status === status ).length;

export function ImportDemo() {
	const [ step, setStep ] = useState( 0 );
	const [ fileName, setFileName ] = useState( '' );
	const [ table, setTable ] = useState< string[][] >( [] );
	const [ error, setError ] = useState( '' );
	const [ titleColumn, setTitleColumn ] = useState( '0' );
	const [ imported, setImported ] = useState< RowResult[] | null >( null );
	const [ existing, setExisting ] = useState( EXISTING );

	const header = table[ 0 ] ?? [];
	const rows = table.slice( 1 );
	const preview = dryRun( rows, { title: Number( titleColumn ) }, existing );

	const load = ( name: string, text: string ) => {
		const result = parseCsv( text );
		if ( ! result.ok ) {
			setError(
				sprintf(
					/* translators: %d: line in the file */
					__(
						'A quote on line %d is never closed. Close it in the file and choose the file again.',
						'fair-boilerplate'
					),
					result.line
				)
			);
			return;
		}
		const parsed = result.rows;
		if ( parsed.length < 2 ) {
			setError(
				__(
					'The file has no rows below its header. Choose a CSV with at least one row.',
					'fair-boilerplate'
				)
			);
			return;
		}
		setError( '' );
		setFileName( name );
		setTable( parsed );
		setTitleColumn(
			String(
				Math.max(
					0,
					parsed[ 0 ].findIndex(
						( h ) => h.trim().toLowerCase() === 'title'
					)
				)
			)
		);
	};

	const onFiles = async ( files: File[] ) => {
		const file = files[ 0 ];
		if ( ! file ) {
			return;
		}
		const check = checkCsvFile( file );
		if ( ! check.ok ) {
			setError(
				{
					type: __(
						'This is not a CSV file. Choose a file that ends in .csv.',
						'fair-boilerplate'
					),
					size: __(
						'The file is larger than 1 MB. Split it into smaller files.',
						'fair-boilerplate'
					),
					empty: __(
						'The file is empty. Choose a CSV with a header and at least one row.',
						'fair-boilerplate'
					),
				}[ check.reason ]
			);
			return;
		}
		let text;
		try {
			text = await file.text();
		} catch {
			setError(
				__(
					'The file could not be read. Check that it is still there and choose it again.',
					'fair-boilerplate'
				)
			);
			return;
		}
		load( file.name, text );
	};

	const reset = () => {
		setStep( 0 );
		setFileName( '' );
		setTable( [] );
		setImported( null );
		setError( '' );
	};

	if ( imported ) {
		return (
			<Panel title={ __( 'Import wizard', 'fair-boilerplate' ) }>
				<Stack direction="column" gap="lg">
					<Notice.Root
						intent={
							count( imported, 'error' ) ? 'warning' : 'success'
						}
					>
						<Notice.Title>
							{ sprintf(
								/* translators: 1: imported, 2: skipped, 3: errors */
								__(
									'%1$d imported, %2$d skipped, %3$d with errors.',
									'fair-boilerplate'
								),
								count( imported, 'import' ),
								count( imported, 'skip' ),
								count( imported, 'error' )
							) }
						</Notice.Title>
						<Notice.Description>
							{ __(
								'Fix the rows with errors in the file and import it again; rows already imported are skipped.',
								'fair-boilerplate'
							) }
						</Notice.Description>
					</Notice.Root>
					<ListView< RowResult >
						items={ imported }
						fields={ FIELDS }
						defaultView={ VIEW }
						getItemId={ ( r ) => String( r.line ) }
						emptyActionLabel={ __(
							'Start a new import',
							'fair-boilerplate'
						) }
						onEmptyAction={ reset }
					/>
					<div>
						<Button variant="outline" onClick={ reset }>
							{ __( 'Start a new import', 'fair-boilerplate' ) }
						</Button>
					</div>
				</Stack>
			</Panel>
		);
	}

	return (
		<Panel
			title={ __( 'Import wizard', 'fair-boilerplate' ) }
			description={ __(
				'Steps, DropArea and WizardFooter: upload a CSV, map its columns, review a dry run, then import. Nothing is written before the last step.',
				'fair-boilerplate'
			) }
		>
			<Stack direction="column" gap="xl">
				<Steps
					steps={ [
						__( 'Upload', 'fair-boilerplate' ),
						__( 'Map columns', 'fair-boilerplate' ),
						__( 'Review', 'fair-boilerplate' ),
					] }
					current={ step }
				/>
				{ step === 0 && (
					<Stack direction="column" gap="md">
						<DropArea
							label={ __(
								'Drop a CSV file here',
								'fair-boilerplate'
							) }
							hint={ __(
								'CSV with a header row, up to 1 MB.',
								'fair-boilerplate'
							) }
							accept=".csv,text/csv"
							onFiles={ onFiles }
						/>
						{ error && (
							<Text
								render={ <p role="alert" /> }
								variant="body-sm"
								className="fair-setting__error"
							>
								{ error }
							</Text>
						) }
						{ fileName ? (
							<Text variant="body-md">
								{ sprintf(
									/* translators: 1: file name, 2: number of rows */
									_n(
										'%1$s: %2$d row',
										'%1$s: %2$d rows',
										rows.length,
										'fair-boilerplate'
									),
									fileName,
									rows.length
								) }
							</Text>
						) : (
							<div>
								<Button
									variant="minimal"
									onClick={ () =>
										load( 'sample.csv', SAMPLE )
									}
								>
									{ __(
										'Use the sample file',
										'fair-boilerplate'
									) }
								</Button>
							</div>
						) }
					</Stack>
				) }
				{ step === 1 && (
					<RadioGroupControl
						label={ __(
							'Which column holds the title?',
							'fair-boilerplate'
						) }
						value={ titleColumn }
						onValueChange={ ( value ) =>
							setTitleColumn( String( value ) )
						}
						items={ header.map( ( name, i ) => ( {
							value: String( i ),
							label:
								name ||
								sprintf(
									/* translators: %d: column number */ __(
										'Column %d',
										'fair-boilerplate'
									),
									i + 1
								),
						} ) ) }
					/>
				) }
				{ step === 2 && (
					<Stack direction="column" gap="lg">
						{ ! count( preview, 'import' ) && (
							<Notice.Root intent="info">
								<Notice.Description>
									{ __(
										'Nothing to import: every row already exists or has an error. Fix the file and start a new import.',
										'fair-boilerplate'
									) }
								</Notice.Description>
							</Notice.Root>
						) }
						<StatGrid>
							<Stat
								label={ __(
									'Will be imported',
									'fair-boilerplate'
								) }
								value={ count( preview, 'import' ) }
							/>
							<Stat
								label={ __(
									'Will be skipped',
									'fair-boilerplate'
								) }
								value={ count( preview, 'skip' ) }
							/>
							<Stat
								label={ __( 'Errors', 'fair-boilerplate' ) }
								value={ count( preview, 'error' ) }
							/>
						</StatGrid>
						<ListView< RowResult >
							items={ preview }
							fields={ FIELDS }
							defaultView={ VIEW }
							getItemId={ ( r ) => String( r.line ) }
							emptyActionLabel={ __(
								'Choose another file',
								'fair-boilerplate'
							) }
							onEmptyAction={ reset }
						/>
					</Stack>
				) }
				<WizardFooter
					step={ step }
					total={ 3 }
					onBack={ () => setStep( step - 1 ) }
					onNext={ () => setStep( step + 1 ) }
					nextDisabled={ step === 0 && ! rows.length }
					summary={ fileName || undefined }
					finalAction={
						<Button
							disabled={ ! count( preview, 'import' ) }
							onClick={ () => {
								setExisting( [
									...existing,
									...preview
										.filter(
											( r ) => r.status === 'import'
										)
										.map( ( r ) => r.title ),
								] );
								setImported( preview );
							} }
						>
							{ sprintf(
								/* translators: %d: number of rows */
								_n(
									'Import %d item',
									'Import %d items',
									count( preview, 'import' ),
									'fair-boilerplate'
								),
								count( preview, 'import' )
							) }
						</Button>
					}
				/>
			</Stack>
		</Panel>
	);
}
