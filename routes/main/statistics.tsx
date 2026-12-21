/**
 * The Statistics tab (#141): short links and redirects are two parts of the plugin, so the tab switches
 * between them. Each shows its links in a range of days, all of them or one group or one link. Filters
 * (kind, period, group, one link) live in the URL, so a reload or a shared link shows the same; a click on
 * the total of a row in the lists opens the tab on that link.
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { Button, InputControl, Notice, Stack, Text } from '@wordpress/ui';
import type { ReactNode } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import type { Field } from '@wordpress/dataviews';
import {
	ErrorNotice,
	formatNumber,
	ListView,
	Panel,
	Select,
	SkeletonBlock,
	Stat,
	StatGrid,
	useGoToTab,
	RowTitle,
} from '../../src/patterns';
import { api } from './api';
import type { RangeStats, Redirect } from './api';
import {
	Bars,
	BROWSERS,
	countryName,
	DayChart,
	DEVICES,
	fillRange,
	share,
} from './stats';

type Kind = Redirect[ 'kind' ];

/** Value of "All groups": the select shows an empty value as nothing chosen. Never sent. */
const ALL = '\u0000all';
type Period = '7' | '30' | '90' | 'month' | 'custom';

/** A UTC day, Y-m-d. */
const isoDay = ( date: Date ) => date.toISOString().slice( 0, 10 );

/**
 * First and last day of a period, UTC like the stored days. "month" is the last full calendar month.
 *
 * @param period Period.
 * @param today  Today, for tests.
 */
export function periodRange(
	period: Exclude< Period, 'custom' >,
	today = new Date()
): { from: string; to: string } {
	if ( period === 'month' ) {
		const first = new Date(
			Date.UTC( today.getUTCFullYear(), today.getUTCMonth() - 1, 1 )
		);
		const last = new Date(
			Date.UTC( today.getUTCFullYear(), today.getUTCMonth(), 0 )
		);
		return { from: isoDay( first ), to: isoDay( last ) };
	}
	const from = new Date( today );
	from.setUTCDate( from.getUTCDate() - ( Number( period ) - 1 ) );
	return { from: isoDay( from ), to: isoDay( today ) };
}

/** The filters of the URL; unknown values fall back to the last 30 days of every link. */
function readFilters() {
	const params = new URLSearchParams( window.location.search );
	const period = (
		[ '7', '30', '90', 'month', 'custom' ].includes(
			params.get( 'period' ) ?? ''
		)
			? params.get( 'period' )
			: '30'
	) as Period;
	const day = ( value: string | null ) =>
		value && /^\d{4}-\d{2}-\d{2}$/.test( value ) ? value : '';
	return {
		period,
		from: day( params.get( 'from' ) ),
		to: day( params.get( 'to' ) ),
		group: params.get( 'group' ) ?? '',
		link: Number( params.get( 'link' ) ) || 0,
	};
}

type Filters = ReturnType< typeof readFilters >;

/** Writes the filters to the URL without a new history entry; the tab stays. */
function writeFilters( filters: Filters ) {
	const url = new URL( window.location.href );
	url.searchParams.set( 'period', filters.period );
	for ( const key of [ 'from', 'to', 'group', 'link' ] as const ) {
		const value = filters[ key ];
		if (
			value &&
			( key !== 'from' && key !== 'to'
				? true
				: filters.period === 'custom' )
		) {
			url.searchParams.set( key, String( value ) );
		} else {
			url.searchParams.delete( key );
		}
	}
	window.history.replaceState( null, '', url );
}

/** A day in the user's language, short. */
const dayLabel = ( day: string ) =>
	new Intl.DateTimeFormat( document.documentElement.lang || undefined, {
		day: 'numeric',
		month: 'short',
		year: 'numeric',
		timeZone: 'UTC',
	} ).format( new Date( `${ day }T00:00:00Z` ) );

type Row = Redirect & { range: number; mobileShare: number; botShare: number };

function StatsView( {
	kind,
	kindSwitch,
}: {
	kind: Kind;
	/** Short links or redirects, first in the filter row. */
	kindSwitch: ReactNode;
} ) {
	const isShort = kind === 'short';
	const goTo = useGoToTab();
	const [ filters, setFilters ] = useState< Filters >( readFilters );
	const [ data, setData ] = useState< RangeStats | null >( null );
	const [ error, setError ] = useState( '' );
	const [ items, setItems ] = useState< Redirect[] | null >( null );
	const [ itemsError, setItemsError ] = useState( '' );
	const [ attempt, setAttempt ] = useState( 0 );
	const [ itemsAttempt, setItemsAttempt ] = useState( 0 );

	const range =
		filters.period === 'custom'
			? { from: filters.from, to: filters.to }
			: periodRange( filters.period );
	const rangeValid = !! range.from && !! range.to && range.from <= range.to;

	const update = ( next: Partial< Filters > ) => {
		const merged = { ...filters, ...next };
		// A custom range starts from the period shown before, so the fields are never empty.
		if ( next.period === 'custom' && ! merged.from ) {
			merged.from = range.from;
			merged.to = range.to;
		}
		setFilters( merged );
		writeFilters( merged );
	};

	useEffect( () => {
		let current = true;
		setItemsError( '' );
		api.redirects( kind ).then(
			( rows ) => {
				if ( ! current ) {
					return;
				}
				setItems( rows );
				// A link or group of the other tab (the URL keeps them when the tab changes) is not one of
				// this tab's: back to all of them. Checked against the filters as they are now, so a period
				// chosen while the list loaded stays.
				setFilters( ( now ) => {
					const link =
						!! now.link &&
						! rows.some( ( r ) => r.id === now.link );
					const group =
						!! now.group &&
						! rows.some( ( r ) => r.group_name === now.group );
					if ( ! link && ! group ) {
						return now;
					}
					const next = {
						...now,
						link: link ? 0 : now.link,
						group: group ? '' : now.group,
					};
					writeFilters( next );
					return next;
				} );
			},
			( e ) =>
				current &&
				setItemsError(
					( e as { message?: string } )?.message ??
						__(
							'The statistics could not be loaded.',
							'wpfair-redirect'
						)
				)
		);
		return () => {
			current = false;
		};
	}, [ kind, itemsAttempt ] );

	// Statistics wait for the list while a link or group is chosen: it may belong to the other tab.
	const filtersKnown =
		( ! filters.link && ! filters.group ) || items !== null;

	useEffect( () => {
		if ( ! rangeValid || ! filtersKnown ) {
			return;
		}
		let current = true;
		setError( '' );
		setData( null );
		api.rangeStats( {
			kind,
			from: range.from,
			to: range.to,
			ids: filters.link ? [ filters.link ] : [],
			group: filters.group,
		} ).then(
			( result ) => current && setData( result ),
			( e ) =>
				current &&
				setError(
					( e as { message?: string } )?.message ??
						__(
							'The statistics could not be loaded.',
							'wpfair-redirect'
						)
				)
		);
		return () => {
			current = false;
		};
		// The range is derived from the filters.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [
		kind,
		range.from,
		range.to,
		filters.link,
		filters.group,
		attempt,
		filtersKnown,
	] );

	const groups = useMemo(
		() =>
			[ ...new Set( ( items ?? [] ).map( ( r ) => r.group_name ) ) ]
				.filter( Boolean )
				.sort(),
		[ items ]
	);
	const link = filters.link
		? ( items ?? [] ).find( ( r ) => r.id === filters.link )
		: undefined;

	const rows: Row[] = useMemo( () => {
		const byId = new Map(
			( data?.links ?? [] ).map( ( l ) => [ l.id, l ] )
		);
		return ( items ?? [] )
			.filter(
				( r ) => ! filters.group || r.group_name === filters.group
			)
			.map( ( r ) => {
				const counted = byId.get( r.id );
				return {
					...r,
					range: counted?.hits ?? 0,
					mobileShare: share(
						counted?.mobile ?? 0,
						counted?.hits ?? 0
					),
					botShare: share( counted?.bots ?? 0, counted?.hits ?? 0 ),
				};
			} );
	}, [ items, data, filters.group ] );

	const noun = isShort ? 'clicks' : 'hits';
	const periods = [
		{ value: '7', label: __( 'Last 7 days', 'wpfair-redirect' ) },
		{ value: '30', label: __( 'Last 30 days', 'wpfair-redirect' ) },
		{ value: '90', label: __( 'Last 90 days', 'wpfair-redirect' ) },
		{ value: 'month', label: __( 'Last month', 'wpfair-redirect' ) },
		{ value: 'custom', label: __( 'Custom range', 'wpfair-redirect' ) },
	];

	const fields: Field< Row >[] = [
		{
			id: 'source',
			label: isShort
				? __( 'Short link', 'wpfair-redirect' )
				: __( 'Source', 'wpfair-redirect' ),
			type: 'text',
			enableHiding: false,
			enableGlobalSearch: true,
			render: ( { item } ) => (
				<RowTitle onOpen={ () => update( { link: item.id } ) }>
					<span className="fair-code" title={ item.source }>
						{ item.source }
					</span>
				</RowTitle>
			),
		},
		{
			id: 'group_name',
			label: __( 'Group', 'wpfair-redirect' ),
			type: 'text',
			render: ( { item } ) => <>{ item.group_name || '–' }</>,
		},
		{
			id: 'range',
			label: isShort
				? __( 'Clicks', 'wpfair-redirect' )
				: __( 'Hits', 'wpfair-redirect' ),
			type: 'integer',
			render: ( { item } ) => <>{ formatNumber( item.range ) }</>,
		},
		{
			id: 'mobileShare',
			label: __( 'Mobile', 'wpfair-redirect' ),
			type: 'integer',
			render: ( { item } ) => (
				<>{ item.range ? `${ item.mobileShare } %` : '–' }</>
			),
		},
		{
			id: 'botShare',
			label: __( 'Bots', 'wpfair-redirect' ),
			type: 'integer',
			render: ( { item } ) => (
				<>{ item.range ? `${ item.botShare } %` : '–' }</>
			),
		},
	];

	const totals = data?.totals;
	const days = data ? fillRange( data.days, data.from, data.to ) : [];
	const sources = data
		? [
				...data.sites,
				...( data.direct ? [ { host: '', hits: data.direct } ] : [] ),
			].sort( ( a, b ) => b.hits - a.hits )
		: [];

	return (
		<Stack direction="column" gap="lg" className="fair-stats-page">
			<Stack
				direction="row"
				gap="md"
				align="end"
				className="fair-stats-filters"
			>
				<div className="fair-stats-filters__kind">{ kindSwitch }</div>
				<div className="fair-stats-filters__period">
					<Select
						label={ __( 'Period', 'wpfair-redirect' ) }
						items={ periods }
						value={ filters.period }
						onChange={ ( period ) =>
							update( { period: period as Period } )
						}
					/>
				</div>
				{ filters.period === 'custom' && (
					<>
						<InputControl
							type="date"
							label={ __( 'From', 'wpfair-redirect' ) }
							value={ filters.from }
							max={ filters.to || undefined }
							onValueChange={ ( from ) => update( { from } ) }
						/>
						<InputControl
							type="date"
							label={ __( 'To', 'wpfair-redirect' ) }
							value={ filters.to }
							min={ filters.from || undefined }
							onValueChange={ ( to ) => update( { to } ) }
						/>
					</>
				) }
				{ groups.length > 0 && ! filters.link && (
					<div className="fair-stats-filters__group">
						<Select
							label={ __( 'Group', 'wpfair-redirect' ) }
							items={ [
								{
									value: ALL,
									label: __(
										'All groups',
										'wpfair-redirect'
									),
								},
								...groups.map( ( g ) => ( {
									value: g,
									label: g,
								} ) ),
							] }
							value={ filters.group || ALL }
							onChange={ ( group ) =>
								update( { group: group === ALL ? '' : group } )
							}
						/>
					</div>
				) }
			</Stack>

			{ filters.link > 0 && (
				<Notice.Root intent="info">
					<Notice.Description>
						{ sprintf(
							/* translators: %s: short link or redirect source */
							__( 'Showing only %s.', 'wpfair-redirect' ),
							link?.source ?? `#${ filters.link }`
						) }
					</Notice.Description>
					<Notice.Actions>
						<Button
							variant="outline"
							size="compact"
							onClick={ () => update( { link: 0 } ) }
						>
							{ isShort
								? __(
										'Show all short links',
										'wpfair-redirect'
									)
								: __(
										'Show all redirects',
										'wpfair-redirect'
									) }
						</Button>
					</Notice.Actions>
				</Notice.Root>
			) }

			{ ! rangeValid && (
				<Notice.Root intent="warning">
					<Notice.Description>
						{ __(
							'The date range is not valid. Choose a start day before the end day.',
							'wpfair-redirect'
						) }
					</Notice.Description>
				</Notice.Root>
			) }

			{ data && ! data.enabled && (
				<Notice.Root intent="warning">
					<Notice.Description>
						{ __(
							'Statistics are turned off, so nothing new is counted. Turn them on under Settings, Statistics.',
							'wpfair-redirect'
						) }
					</Notice.Description>
				</Notice.Root>
			) }

			{ itemsError && (
				<ErrorNotice
					message={ itemsError }
					onRetry={ () => setItemsAttempt( ( n ) => n + 1 ) }
				/>
			) }

			{ error && (
				<ErrorNotice
					message={ error }
					onRetry={ () => setAttempt( ( n ) => n + 1 ) }
				/>
			) }

			{ rangeValid && ! data && ! error && ! itemsError && (
				<SkeletonBlock rows={ 6 } />
			) }

			{ data && totals && (
				<>
					<StatGrid>
						<Stat
							label={
								isShort
									? __( 'Clicks', 'wpfair-redirect' )
									: __( 'Hits', 'wpfair-redirect' )
							}
							value={ totals.hits }
							hint={ `${ dayLabel( data.from ) } – ${ dayLabel( data.to ) }` }
						/>
						{ ! filters.link && (
							<Stat
								label={
									isShort
										? __(
												'Short links used',
												'wpfair-redirect'
											)
										: __(
												'Redirects used',
												'wpfair-redirect'
											)
								}
								value={ totals.links }
								hint={ sprintf(
									/* translators: %s: number of links */
									__( 'of %s', 'wpfair-redirect' ),
									formatNumber( rows.length )
								) }
							/>
						) }
						<Stat
							label={ __( 'Mobile', 'wpfair-redirect' ) }
							value={ `${ share( totals.mobile, totals.hits ) } %` }
						/>
						<Stat
							label={ __( 'Bots', 'wpfair-redirect' ) }
							value={ `${ share( totals.bots, totals.hits ) } %` }
						/>
					</StatGrid>

					<Panel
						title={
							isShort
								? __( 'Clicks per day', 'wpfair-redirect' )
								: __( 'Hits per day', 'wpfair-redirect' )
						}
						description={
							data.retention &&
							periodStartsBeforeRetention(
								data.from,
								data.retention
							)
								? sprintf(
										/* translators: %d: days the statistics are kept */
										_n(
											'Statistics are kept for %d day; earlier days show no numbers.',
											'Statistics are kept for %d days; earlier days show no numbers.',
											data.retention,
											'wpfair-redirect'
										),
										data.retention
									)
								: undefined
						}
					>
						<DayChart days={ days } noun={ noun } range />
					</Panel>

					{ ! filters.link && (
						<ListView< Row >
							items={ rows }
							fields={ fields }
							isLoading={ items === null }
							getItemId={ ( item ) => String( item.id ) }
							defaultView={ {
								type: 'table',
								perPage: 20,
								page: 1,
								search: '',
								filters: [],
								sort: { field: 'range', direction: 'desc' },
								fields: [
									'group_name',
									'range',
									'mobileShare',
									'botShare',
								],
								titleField: 'source',
								layout: { density: 'balanced' },
							} }
							// The link and its hits in the period always stay.
							hideWhenNarrow={ [
								'botShare',
								'mobileShare',
								'group_name',
							] }
							emptyTitle={
								isShort
									? __(
											'No short links yet',
											'wpfair-redirect'
										)
									: __(
											'No redirects yet',
											'wpfair-redirect'
										)
							}
							emptyDescription={
								isShort
									? __(
											'Their clicks show here once you create one.',
											'wpfair-redirect'
										)
									: __(
											'Their hits show here once you create one.',
											'wpfair-redirect'
										)
							}
							emptyActionLabel={
								isShort
									? __(
											'Create short link',
											'wpfair-redirect'
										)
									: __( 'Create redirect', 'wpfair-redirect' )
							}
							onEmptyAction={ () =>
								goTo( isShort ? 'links' : 'redirects' )
							}
						/>
					) }

					{ data.targets.length > 0 && (
						<Panel
							title={ __(
								'Clicks per target',
								'wpfair-redirect'
							) }
							description={ __(
								'Counted since the short link rotates, not per day.',
								'wpfair-redirect'
							) }
						>
							<Bars
								rows={ data.targets.map( ( target ) => ( {
									label: target.url,
									hits: target.hits,
								} ) ) }
							/>
						</Panel>
					) }

					<div className="fair-stats-grid">
						<Panel title={ __( 'Devices', 'wpfair-redirect' ) }>
							<Breakdown
								rows={ data.breakdown.device.map( ( row ) => ( {
									label: DEVICES[ row.value ] ?? row.value,
									hits: row.hits,
								} ) ) }
							/>
						</Panel>
						<Panel title={ __( 'Browsers', 'wpfair-redirect' ) }>
							<Breakdown
								rows={ data.breakdown.browser.map(
									( row ) => ( {
										label:
											BROWSERS[ row.value ] ?? row.value,
										hits: row.hits,
									} )
								) }
							/>
						</Panel>
						<Panel title={ __( 'Countries', 'wpfair-redirect' ) }>
							{ data.breakdown.country.some(
								( row ) => row.value !== 'unknown'
							) ? (
								<Bars
									rows={ data.breakdown.country.map(
										( row ) => ( {
											label: countryName( row.value ),
											hits: row.hits,
										} )
									) }
								/>
							) : (
								<Text variant="body-sm" className="fair-muted">
									{ __(
										'Countries show once you choose where the country comes from under Settings, Conditions.',
										'wpfair-redirect'
									) }
								</Text>
							) }
						</Panel>
						<Panel
							title={ __(
								'Where visitors came from',
								'wpfair-redirect'
							) }
						>
							{ sources.length ? (
								<Bars
									rows={ sources.map( ( ref ) => ( {
										label:
											ref.host === 'other'
												? __(
														'Other pages',
														'wpfair-redirect'
													)
												: ref.host ||
													__(
														'Direct or unknown',
														'wpfair-redirect'
													),
										hits: ref.hits,
									} ) ) }
								/>
							) : (
								<Text variant="body-sm" className="fair-muted">
									{ __(
										'No other site has linked here yet, or visitors came directly.',
										'wpfair-redirect'
									) }
								</Text>
							) }
						</Panel>
					</div>
					<Panel
						title={ __( 'Referring pages', 'wpfair-redirect' ) }
						description={ __(
							'The pages visitors came from, without their query string. For other sites browsers often send only the domain. At most 200 pages per link are kept; more count as other pages.',
							'wpfair-redirect'
						) }
					>
						<ReferringPages
							pages={ data.pages }
							isShort={ isShort }
						/>
					</Panel>
				</>
			) }
		</Stack>
	);
}

type PageRow = { id: string; host: string; path: string; hits: number };

/** The referring pages of the period as a list with search (#155). */
function ReferringPages( {
	pages,
	isShort,
}: {
	pages: RangeStats[ 'pages' ];
	isShort: boolean;
} ) {
	if ( ! pages.length ) {
		return (
			<Text variant="body-sm" className="fair-muted">
				{ __(
					'No page has linked here in this period, or visitors came directly.',
					'wpfair-redirect'
				) }
			</Text>
		);
	}
	const rows: PageRow[] = pages.map( ( page ) => ( {
		...page,
		id: `${ page.host }${ page.path }`,
	} ) );
	const fields: Field< PageRow >[] = [
		{
			id: 'page',
			label: __( 'Page', 'wpfair-redirect' ),
			type: 'text',
			enableHiding: false,
			enableGlobalSearch: true,
			getValue: ( { item } ) => `${ item.host }${ item.path }`,
			render: ( { item } ) => {
				if ( item.host === 'other' ) {
					return <>{ __( 'Other pages', 'wpfair-redirect' ) }</>;
				}
				// No scheme is stored; most sites answer on https.
				return (
					<a
						className="fair-code fair-truncate fair-page-link"
						href={ `https://${ item.host }${ item.path || '/' }` }
						target="_blank"
						rel="noopener noreferrer"
						title={ `${ item.host }${ item.path }` }
					>
						{ item.host }
						{ item.path }
					</a>
				);
			},
		},
		{
			id: 'host',
			label: __( 'Site', 'wpfair-redirect' ),
			type: 'text',
			enableGlobalSearch: true,
			render: ( { item } ) => (
				<>
					{ item.host === 'other'
						? __( 'Other pages', 'wpfair-redirect' )
						: item.host }
				</>
			),
		},
		{
			id: 'hits',
			label: isShort
				? __( 'Clicks', 'wpfair-redirect' )
				: __( 'Hits', 'wpfair-redirect' ),
			type: 'integer',
			render: ( { item } ) => <>{ formatNumber( item.hits ) }</>,
		},
	];
	return (
		<ListView< PageRow >
			items={ rows }
			fields={ fields }
			getItemId={ ( item ) => item.id }
			defaultView={ {
				type: 'table',
				perPage: 20,
				page: 1,
				search: '',
				filters: [],
				sort: { field: 'hits', direction: 'desc' },
				fields: [ 'host', 'hits' ],
				titleField: 'page',
				layout: { density: 'compact' },
			} }
			emptyActionLabel=""
			onEmptyAction={ () => {} }
		/>
	);
}

/** Whether the period starts before the oldest day the statistics keep. */
function periodStartsBeforeRetention( from: string, retention: number ) {
	const oldest = new Date();
	oldest.setUTCDate( oldest.getUTCDate() - retention );
	return from < isoDay( oldest );
}

/** Bars, or one sentence when the period has nothing. */
function Breakdown( { rows }: { rows: { label: string; hits: number }[] } ) {
	return rows.length ? (
		<Bars rows={ rows } />
	) : (
		<Text variant="body-sm" className="fair-muted">
			{ __( 'Nothing counted in this period.', 'wpfair-redirect' ) }
		</Text>
	);
}

/** The kind in the URL (`kind=links|redirects`); short links unless it says redirects. */
const readKind = (): Kind =>
	new URLSearchParams( window.location.search ).get( 'kind' ) === 'redirects'
		? 'redirect'
		: 'short';

/**
 * The Statistics tab: short links or redirects, chosen first in the filter row, so the plugin's tab bar
 * stays and no second row of tabs sits under it.
 */
export function Statistics() {
	const [ kind, setKind ] = useState< Kind >( readKind );
	const choose = ( next: Kind ) => {
		const url = new URL( window.location.href );
		url.searchParams.set(
			'kind',
			next === 'short' ? 'links' : 'redirects'
		);
		window.history.replaceState( null, '', url );
		setKind( next );
	};
	return (
		// A new view per kind: its filters start from the URL, and a link of the other kind is dropped there.
		<StatsView
			key={ kind }
			kind={ kind }
			kindSwitch={
				<Select
					label={ __( 'Show', 'wpfair-redirect' ) }
					items={ [
						{
							value: 'short',
							label: __( 'Short links', 'wpfair-redirect' ),
						},
						{
							value: 'redirect',
							label: __( 'Redirects', 'wpfair-redirect' ),
						},
					] }
					value={ kind }
					onChange={ ( value ) => choose( value as Kind ) }
				/>
			}
		/>
	);
}
