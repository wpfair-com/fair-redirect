/**
 * The 404 errors tab (#12, #13): one row per URL with hits; redirect one entry with a suggested target,
 * redirect many to one target, ignore, delete.
 */
import { useDispatch } from '@wordpress/data';
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { arrowRight, trash, unseen } from '@wordpress/icons';
import { store as noticesStore } from '@wordpress/notices';
import {
	Badge,
	Button,
	Drawer,
	InputControl,
	Notice,
	Stack,
	Text,
} from '@wordpress/ui';
import {
	ErrorNotice,
	ListView,
	Panel,
	SkeletonBlock,
	useConfirmAction,
	useGoToTab,
} from '../../src/patterns';
import type { Action, Field, View } from '../../src/patterns';
import { api, message } from './api';
import { useCached } from './cache';
import type { ErrorEntry, Suggestion } from './api';
import { formatNumber } from './labels';

const STATUS = [
	{ value: 'open', label: __( 'Open', 'fair-redirect' ) },
	{ value: 'ignored', label: __( 'Ignored', 'fair-redirect' ) },
	{ value: 'fixed', label: __( 'Fixed', 'fair-redirect' ) },
];

/** Path of a URL of this site, shorter to read than the full URL. */
const pathOf = ( url: string ): string => {
	try {
		const parsed = new URL( url );
		return parsed.pathname + parsed.search;
	} catch {
		return url;
	}
};

const VIEW: View = {
	type: 'table',
	titleField: 'url',
	fields: [ 'hits', 'last_seen', 'referrer', 'status' ],
	sort: { field: 'hits', direction: 'desc' },
	page: 1,
	perPage: 20,
	filters: [ { field: 'status', operator: 'isAny', value: [ 'open' ] } ],
	layout: { density: 'balanced' },
};

export function ErrorList( {
	logging,
	onChanged,
}: {
	logging: boolean;
	onChanged?: () => void;
} ) {
	const goTo = useGoToTab();
	const { createSuccessNotice, createErrorNotice } =
		useDispatch( noticesStore );
	const cached = useCached( 'errors', () => api.errors() );
	const items = cached.data ?? [];
	const setItems = ( update: ( rows: ErrorEntry[] ) => ErrorEntry[] ) =>
		cached.setData( ( rows ) => update( rows ?? [] ) );
	const [ fixing, setFixing ] = useState< ErrorEntry[] >( [] );
	const [ target, setTarget ] = useState( '' );
	const [ suggestions, setSuggestions ] = useState< Suggestion[] | null >(
		null
	);
	const [ saving, setSaving ] = useState( false );
	const [ fixError, setFixError ] = useState( '' );

	const open = ( entries: ErrorEntry[] ) => {
		setFixing( entries );
		setTarget( '' );
		setFixError( '' );
		setSuggestions( null );
		if ( entries.length === 1 ) {
			api.suggestions( entries[ 0 ].id ).then( setSuggestions, () =>
				setSuggestions( [] )
			);
		} else {
			setSuggestions( [] );
		}
	};

	const setStatus = ( ids: number[], status: ErrorEntry[ 'status' ] ) =>
		setItems( ( list ) =>
			list.map( ( e ) => ( ids.includes( e.id ) ? { ...e, status } : e ) )
		);

	const redirect = async ( url: string, postId = 0 ) => {
		setSaving( true );
		setFixError( '' );
		try {
			const result = await api.errorBatch(
				'redirect',
				fixing.map( ( e ) => e.id ),
				{
					target: url,
					target_id: postId,
				}
			);
			// Only the entries the server fixed; the others keep their status and show why.
			const fixed = result.fixed ?? [];
			const created = result.created ?? [];
			setStatus( fixed, 'fixed' );
			setFixing( [] );
			onChanged?.();
			createSuccessNotice(
				sprintf(
					/* translators: %d: number of redirects */
					_n(
						'%d redirect created.',
						'%d redirects created.',
						result.changed,
						'fair-redirect'
					),
					result.changed
				),
				{
					type: 'snackbar',
					actions: created.length
						? [
								{
									label: __( 'Undo', 'fair-redirect' ),
									onClick: async () => {
										try {
											await api.batch(
												'delete',
												created
											);
											await api.errorBatch(
												'open',
												fixed
											);
											setStatus( fixed, 'open' );
											onChanged?.();
										} catch ( e ) {
											createErrorNotice( message( e ), {
												type: 'snackbar',
											} );
										}
									},
								},
							]
						: [],
				}
			);
			if ( result.errors?.length ) {
				createErrorNotice( result.errors[ 0 ].message, {
					type: 'snackbar',
				} );
			}
		} catch ( error ) {
			setFixError( message( error ) );
		} finally {
			setSaving( false );
		}
	};

	const del = useConfirmAction< ErrorEntry >(
		{
			id: 'delete',
			label: __( 'Delete', 'fair-redirect' ),
			icon: trash,
			isDestructive: true,
			supportsBulk: true,
		},
		( selected ) => ( {
			title: sprintf(
				/* translators: %d: number of entries */
				_n(
					'Delete %d entry?',
					'Delete %d entries?',
					selected.length,
					'fair-redirect'
				),
				selected.length
			),
			description: __(
				'The entries leave the log. If the URLs fail again, they come back.',
				'fair-redirect'
			),
			confirmLabel: __( 'Delete', 'fair-redirect' ),
			irreversible: true,
			onConfirm: async () => {
				const ids = selected.map( ( e ) => e.id );
				await api.errorBatch( 'delete', ids );
				setItems( ( list ) =>
					list.filter( ( e ) => ! ids.includes( e.id ) )
				);
				onChanged?.();
			},
		} )
	);

	const fields: Field< ErrorEntry >[] = [
		{
			id: 'url',
			label: __( 'URL', 'fair-redirect' ),
			type: 'text',
			enableHiding: false,
			enableGlobalSearch: true,
			render: ( { item } ) => (
				<span className="fair-code">{ item.url }</span>
			),
		},
		{
			id: 'hits',
			label: __( 'Hits', 'fair-redirect' ),
			type: 'integer',
			render: ( { item } ) => <>{ formatNumber( item.hits ) }</>,
		},
		{
			id: 'last_seen',
			label: __( 'Last seen', 'fair-redirect' ),
			type: 'datetime',
			getValue: ( { item } ) => new Date( item.last_seen ),
		},
		{
			id: 'first_seen',
			label: __( 'First seen', 'fair-redirect' ),
			type: 'datetime',
			getValue: ( { item } ) => new Date( item.first_seen ),
		},
		{
			id: 'referrer',
			label: __( 'Last referrer', 'fair-redirect' ),
			type: 'text',
			enableGlobalSearch: true,
			render: ( { item } ) =>
				item.referrer ? (
					<span className="fair-code">{ item.referrer }</span>
				) : (
					<span className="fair-muted">–</span>
				),
		},
		{
			id: 'status',
			label: __( 'Status', 'fair-redirect' ),
			type: 'text',
			elements: STATUS,
			filterBy: { operators: [ 'isAny' ] },
			render: ( { item } ) => {
				const intents = {
					open: 'high',
					ignored: 'draft',
					fixed: 'stable',
				} as const;
				return (
					<Badge intent={ intents[ item.status ] }>
						{ STATUS.find( ( s ) => s.value === item.status )
							?.label ?? item.status }
					</Badge>
				);
			},
		},
	];

	const actions: Action< ErrorEntry >[] = [
		{
			id: 'redirect',
			label: __( 'Redirect', 'fair-redirect' ),
			icon: arrowRight,
			isPrimary: true,
			supportsBulk: true,
			isEligible: ( item ) => item.status !== 'fixed',
			callback: open,
		},
		{
			id: 'ignore',
			label: __( 'Ignore', 'fair-redirect' ),
			icon: unseen,
			supportsBulk: true,
			isEligible: ( item ) => item.status === 'open',
			callback: async ( selected ) => {
				const ids = selected.map( ( e ) => e.id );
				await api.errorBatch( 'ignore', ids );
				setStatus( ids, 'ignored' );
				onChanged?.();
			},
		},
		{
			id: 'reopen',
			label: __( 'Mark as open', 'fair-redirect' ),
			supportsBulk: true,
			isEligible: ( item ) => item.status !== 'open',
			callback: async ( selected ) => {
				const ids = selected.map( ( e ) => e.id );
				await api.errorBatch( 'open', ids );
				setStatus( ids, 'open' );
				onChanged?.();
			},
		},
		del.action as Action< ErrorEntry >,
	];

	return (
		<Panel
			title={ __( '404 errors', 'fair-redirect' ) }
			description={ __(
				'URLs of this site that visitors asked for and did not find. One row per URL; bots and scans are left out.',
				'fair-redirect'
			) }
		>
			<Stack direction="column" gap="lg">
				{ ! logging && (
					<Notice.Root intent="warning">
						<Notice.Title>
							{ __( 'The 404 log is off.', 'fair-redirect' ) }
						</Notice.Title>
						<Notice.Description>
							{ __(
								'New 404 errors are not recorded. Turn the log on in the settings.',
								'fair-redirect'
							) }
						</Notice.Description>
						<Notice.Actions>
							<Button
								variant="outline"
								onClick={ () => goTo( 'settings' ) }
							>
								{ __( 'Open settings', 'fair-redirect' ) }
							</Button>
						</Notice.Actions>
					</Notice.Root>
				) }
				{ cached.error && ! cached.data ? (
					<ErrorNotice
						message={ cached.error }
						onRetry={ cached.reload }
					/>
				) : (
					<ListView< ErrorEntry >
						items={ items }
						isLoading={ cached.loading }
						fields={ fields }
						actions={ actions }
						defaultView={ VIEW }
						getItemId={ ( item ) => String( item.id ) }
						emptyTitle={ __( 'No 404 errors', 'fair-redirect' ) }
						emptyDescription={ __(
							'Every URL visitors asked for was found, or the log has just started. Check again in a few days.',
							'fair-redirect'
						) }
						emptyActionLabel={ __( 'Reload', 'fair-redirect' ) }
						onEmptyAction={ cached.reload }
					/>
				) }
			</Stack>
			{ del.element }

			<Drawer.Root
				swipeDirection="right"
				open={ fixing.length > 0 }
				onOpenChange={ ( next ) => ! next && setFixing( [] ) }
			>
				<Drawer.Popup size="medium">
					<Drawer.Header>
						<Drawer.Title>
							{ fixing.length === 1
								? __( 'Redirect this URL', 'fair-redirect' )
								: sprintf(
										/* translators: %d: number of URLs */
										__(
											'Redirect %d URLs',
											'fair-redirect'
										),
										fixing.length
									) }
						</Drawer.Title>
						<Drawer.CloseIconButton />
					</Drawer.Header>
					<Drawer.Content>
						<Stack direction="column" gap="lg">
							{ fixError && (
								<Notice.Root intent="error">
									<Notice.Description>
										{ fixError }
									</Notice.Description>
								</Notice.Root>
							) }
							<Stack direction="column" gap="xs">
								{ fixing.slice( 0, 5 ).map( ( e ) => (
									<span key={ e.id } className="fair-code">
										{ e.url }
									</span>
								) ) }
								{ fixing.length > 5 && (
									<Text
										variant="body-sm"
										className="fair-muted"
									>
										{ sprintf(
											/* translators: %d: number of further URLs */
											__(
												'and %d more',
												'fair-redirect'
											),
											fixing.length - 5
										) }
									</Text>
								) }
							</Stack>
							{ fixing.length === 1 && (
								<Stack direction="column" gap="sm">
									<Text variant="heading-sm">
										{ __(
											'Suggested targets',
											'fair-redirect'
										) }
									</Text>
									{ suggestions === null && (
										<SkeletonBlock rows={ 3 } />
									) }
									{ suggestions?.length === 0 && (
										<Text
											variant="body-sm"
											className="fair-muted"
										>
											{ __(
												'No published post has a similar URL. Enter a target below.',
												'fair-redirect'
											) }
										</Text>
									) }
									{ suggestions?.map( ( s ) => (
										<Stack
											key={ s.id }
											direction="row"
											justify="space-between"
											align="center"
											gap="md"
										>
											<Stack direction="column" gap="xs">
												<Text variant="body-md">
													{ s.title ||
														__(
															'(no title)',
															'fair-redirect'
														) }
												</Text>
												<Stack
													direction="row"
													gap="sm"
													align="center"
													wrap="wrap"
												>
													<Text
														variant="body-sm"
														className="fair-muted fair-code"
													>
														{ pathOf( s.url ) }
													</Text>
													<Badge
														className="fair-nowrap"
														intent={
															s.score >= 80
																? 'stable'
																: 'informational'
														}
													>
														{ sprintf(
															/* translators: %d: how closely the URLs match, in percent */
															__(
																'%d %% similar',
																'fair-redirect'
															),
															s.score
														) }
													</Badge>
												</Stack>
											</Stack>
											<Button
												variant="outline"
												className="fair-nowrap"
												disabled={ saving }
												onClick={ () =>
													redirect( '', s.id )
												}
											>
												{ __(
													'Redirect here',
													'fair-redirect'
												) }
											</Button>
										</Stack>
									) ) }
								</Stack>
							) }
							<form
								onSubmit={ ( event ) => {
									event.preventDefault();
									redirect( target );
								} }
							>
								<Stack direction="row" gap="sm" align="end">
									<InputControl
										label={ __(
											'Target URL',
											'fair-redirect'
										) }
										placeholder="/new-page"
										value={ target }
										onValueChange={ setTarget }
									/>
									<Button
										type="submit"
										loading={ saving }
										disabled={ saving || ! target.trim() }
									>
										{ __(
											'Create redirect',
											'fair-redirect'
										) }
									</Button>
								</Stack>
							</form>
						</Stack>
					</Drawer.Content>
				</Drawer.Popup>
			</Drawer.Root>
		</Panel>
	);
}
