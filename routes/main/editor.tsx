/**
 * Drawer to create or edit a redirect or a short link. Validation lives on the server
 * (src/class-redirect-store.php); its message is shown at the top of the drawer.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { chevronDown, chevronUp, closeSmall, plus } from '@wordpress/icons';
import {
	Button,
	Drawer,
	IconButton,
	InputControl,
	Link,
	Notice,
	RadioGroupControl,
	Stack,
	SwitchControl,
	Text,
	TextareaControl,
} from '@wordpress/ui';
import apiFetch from '@wordpress/api-fetch';
import {
	CopyField,
	errorMessage,
	Select,
	useDiscardGuard,
	PickList,
	useLeaveWarning,
} from '../../src/patterns';
import { api, NS, targetFix } from './api';
import type { Condition, Redirect, RedirectInput, Rotation } from './api';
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
	QUERY_MODES,
	REDIRECT_CODES,
	queryHelp,
	withDefault,
} from './labels';
import { statsUrl } from './stats';
import { DEFAULTS, loadDisplaySettings } from './settings';

type ConditionTypes = Record<
	string,
	{
		label: string;
		operators: string[];
		values?: Record< string, string >;
		/** Format of a free-text value. */
		help?: string;
		/** Why the condition cannot apply on this site. */
		warning?: string;
	}
>;

const OPERATORS: Record< string, string > = {
	is: __( 'is', 'wpfair-redirect' ),
	not: __( 'is not', 'wpfair-redirect' ),
	contains: __( 'contains', 'wpfair-redirect' ),
	not_contains: __( 'does not contain', 'wpfair-redirect' ),
	exists: __( 'exists', 'wpfair-redirect' ),
	not_exists: __( 'does not exist', 'wpfair-redirect' ),
};

/**
 * The Select pattern with the list as wide as its field: the descriptions of the options made the list
 * wider than the drawer, so it stuck out on the left (#224). The pattern passes further props on to
 * `SelectControl`; it does not type `popupWidth` yet (boilerplate issue in the pull request).
 */
const FieldSelect = Select as (
	props: Parameters< typeof Select >[ 0 ] & { popupWidth: 'anchor' }
) => ReturnType< typeof Select >;

/** Local input value (YYYY-MM-DDTHH:mm) of an ISO date. */
const toLocal = ( iso: string | null ) => {
	if ( ! iso ) {
		return '';
	}
	const date = new Date( iso );
	const pad = ( n: number ) => String( n ).padStart( 2, '0' );
	return `${ date.getFullYear() }-${ pad( date.getMonth() + 1 ) }-${ pad(
		date.getDate()
	) }T${ pad( date.getHours() ) }:${ pad( date.getMinutes() ) }`;
};
const fromLocal = ( value: string ) =>
	value ? new Date( value ).toISOString() : null;

/** A new redirect or short link as the form starts it. */
export const blank = (
	kind: 'redirect' | 'short',
	source = ''
): RedirectInput => ( {
	kind,
	source,
	target: '',
	target_type: 'url',
	target_id: 0,
	match_type: 'exact',
	group_name: '',
	note: '',
	enabled: true,
	conditions: [],
	starts_at: null,
	ends_at: null,
	max_hits: 0,
	fallback: '',
	rotation: null,
} );

/** Further targets of a short link (#64): mode, own weight and up to 9 more URLs with weights. */
function RotationFields( {
	draft,
	set,
}: {
	draft: RedirectInput;
	set: ( patch: RedirectInput ) => void;
} ) {
	const rotation: Rotation = draft.rotation ?? {
		mode: 'random',
		weight: 100,
		targets: [],
	};
	const update = ( patch: Partial< Rotation > ) =>
		set( { rotation: { ...rotation, ...patch } } );
	const setTarget = (
		index: number,
		patch: Partial< Rotation[ 'targets' ][ number ] >
	) =>
		update( {
			targets: rotation.targets.map( ( t, i ) =>
				i === index ? { ...t, ...patch } : t
			),
		} );
	const weight = ( value: string ) =>
		Math.min( 1000, Math.max( 1, Math.floor( Number( value ) || 1 ) ) );
	const random = rotation.mode === 'random';
	return (
		<Stack direction="column" gap="md">
			<Select
				label={ __( 'Choose the target', 'wpfair-redirect' ) }
				items={ [
					{
						value: 'random',
						label: __( 'At random, by weight', 'wpfair-redirect' ),
					},
					{
						value: 'turn',
						label: __( 'In turn', 'wpfair-redirect' ),
					},
				] }
				value={ rotation.mode }
				onChange={ ( mode ) =>
					update( { mode: mode as Rotation[ 'mode' ] } )
				}
			/>
			<Text variant="body-sm" className="fair-muted">
				{ random
					? __(
							'Each click goes to one of the targets; a target with weight 200 gets twice the clicks of one with 100. No cookie: a visitor who clicks again may land elsewhere.',
							'wpfair-redirect'
						)
					: __(
							'Each click goes to the next target in the list, then it starts again.',
							'wpfair-redirect'
						) }
			</Text>
			{ random && (
				<InputControl
					type="number"
					min={ 1 }
					max={ 1000 }
					label={ __(
						'Weight of the target URL above',
						'wpfair-redirect'
					) }
					value={ String( rotation.weight ) }
					onValueChange={ ( value ) =>
						update( { weight: weight( value ) } )
					}
				/>
			) }
			{ rotation.targets.map( ( target, index ) => (
				<Stack key={ index } direction="row" gap="sm" align="end">
					<InputControl
						label={ sprintf(
							/* translators: %d: number of the further target, from 2 */
							__( 'Target %d', 'wpfair-redirect' ),
							index + 2
						) }
						placeholder="https://"
						value={ target.url }
						onValueChange={ ( url ) => setTarget( index, { url } ) }
					/>
					{ random && (
						<InputControl
							type="number"
							min={ 1 }
							max={ 1000 }
							label={ __( 'Weight', 'wpfair-redirect' ) }
							value={ String( target.weight ) }
							onValueChange={ ( value ) =>
								setTarget( index, { weight: weight( value ) } )
							}
						/>
					) }
					<IconButton
						icon={ closeSmall }
						label={ __( 'Remove target', 'wpfair-redirect' ) }
						variant="minimal"
						tone="neutral"
						onClick={ () =>
							update( {
								targets: rotation.targets.filter(
									( _, i ) => i !== index
								),
							} )
						}
					/>
				</Stack>
			) ) }
			{ rotation.targets.length < 9 && (
				<Button
					variant="outline"
					onClick={ () =>
						update( {
							targets: [
								...rotation.targets,
								{ url: '', weight: 100 },
							],
						} )
					}
				>
					<Button.Icon icon={ plus } />
					{ __( 'Add target', 'wpfair-redirect' ) }
				</Button>
			) }
		</Stack>
	);
}

/** Hit limit and the URL for after the end; with `until`, the end date as well (short links). */
function EndFields( {
	draft,
	set,
	until,
	short,
}: {
	draft: RedirectInput;
	set: ( patch: RedirectInput ) => void;
	until: boolean;
	short: boolean;
} ) {
	return (
		<Stack direction="column" gap="md">
			<Stack direction="row" gap="md" className="fair-dates">
				{ until && (
					<InputControl
						type="datetime-local"
						label={ __( 'Active until', 'wpfair-redirect' ) }
						value={ toLocal( draft.ends_at ?? null ) }
						onValueChange={ ( value ) =>
							set( { ends_at: fromLocal( value ) } )
						}
					/>
				) }
				<InputControl
					type="number"
					min={ 0 }
					label={
						short
							? __( 'End after clicks', 'wpfair-redirect' )
							: __( 'End after hits', 'wpfair-redirect' )
					}
					description={ __(
						'Empty for no limit.',
						'wpfair-redirect'
					) }
					value={ draft.max_hits ? String( draft.max_hits ) : '' }
					onValueChange={ ( value ) =>
						set( {
							max_hits: Math.max(
								0,
								Math.floor( Number( value ) || 0 )
							),
						} )
					}
				/>
			</Stack>
			<InputControl
				label={ __(
					'After the end, send visitors to',
					'wpfair-redirect'
				) }
				placeholder={
					/* translators: example path in an empty field; translate the words, keep the slash and the hyphens */
					__( '/offer-ended', 'wpfair-redirect' )
				}
				description={ __(
					'Optional. Without it, the URL shows the 404 page of the site after the end.',
					'wpfair-redirect'
				) }
				value={ draft.fallback ?? '' }
				onValueChange={ ( fallback ) => set( { fallback } ) }
			/>
		</Stack>
	);
}

/** Group name with the existing groups as suggestions; a new name creates the group. */
export function GroupInput( {
	value,
	onChange,
	groups,
	short = false,
}: {
	value: string;
	onChange: ( value: string ) => void;
	groups: string[];
	short?: boolean;
} ) {
	const others = groups.filter( ( g ) => g !== value );
	return (
		<Stack direction="column" gap="sm">
			<InputControl
				label={ __( 'Group', 'wpfair-redirect' ) }
				description={
					short
						? __(
								'Optional. Groups sort short links, for example by campaign or channel.',
								'wpfair-redirect'
							)
						: __(
								'Optional. Groups sort redirects, for example by campaign or old site section.',
								'wpfair-redirect'
							)
				}
				value={ value }
				onValueChange={ onChange }
			/>
			{ others.length > 0 && (
				<Stack direction="row" gap="xs" wrap="wrap">
					{ others.slice( 0, 12 ).map( ( g ) => (
						<Button
							key={ g }
							size="compact"
							variant="outline"
							tone="neutral"
							onClick={ () => onChange( g ) }
						>
							{ g }
						</Button>
					) ) }
				</Stack>
			) }
		</Stack>
	);
}

export function Editor( {
	open,
	item,
	initial,
	prefix,
	defaultCode = 0,
	groups = [],
	onClose,
	onSaved,
}: {
	/** Status code from the settings for "Default"; 0 while it is not known. */
	defaultCode?: number;
	/** Existing groups, offered as suggestions. */
	groups?: string[];
	open: boolean;
	/** The row being edited, or null for a new one. */
	item: Redirect | null;
	/** Values of a new row. */
	initial: RedirectInput;
	/** Short link prefix, e.g. "go". */
	prefix: string;
	onClose: () => void;
	onSaved: ( row: Redirect, created: boolean ) => void;
} ) {
	const [ draft, setDraft ] = useState< RedirectInput >( initial );
	const [ error, setError ] = useState( '' );
	// The corrected target the server offers with the error, applied with one click (#104).
	const [ fix, setFix ] = useState< ReturnType< typeof targetFix > >( null );
	const [ saving, setSaving ] = useState( false );
	const [ types, setTypes ] = useState< ConditionTypes >( {} );
	// An existing redirect opens for reading its statistics as often as for editing: focus stays on the
	// drawer, so a stray key press does not change a field. A new one starts in its first field.
	const popupRef = useRef< HTMLDivElement >( null );
	// The domain taken from a pasted URL, so the drawer can say that only the path is used.
	const [ stripped, setStripped ] = useState( '' );
	// What the server stores when the switch is not touched: the default of the settings.
	const [ nofollowDefault, setNofollowDefault ] = useState(
		DEFAULTS.short_nofollow
	);
	// Title of the post picked in this visit of the drawer; a stored one comes with the row.
	const [ pickedTitle, setPickedTitle ] = useState( '' );
	const [ advanced, setAdvanced ] = useState( false );
	// Short links: the end fields show once an end is set or asked for.
	const [ ending, setEnding ] = useState( false );
	// Short links: the further targets show once there are some or they are asked for (#64).
	const [ rotating, setRotating ] = useState( false );
	const [ matchTouched, setMatchTouched ] = useState( false );

	// What the drawer opened with: closing asks before it drops changes, and leaving the page warns (#111).
	const [ start, setStart ] = useState< RedirectInput | null >( null );
	const isShort = ( item?.kind ?? initial.kind ) === 'short';
	// Compared as the form shows it: the name field of a short link holds the name without the prefix.
	// Only the prefix goes; "/partner" stays apart from "partner", the server stores them differently.
	const snapshot = ( value: RedirectInput ) =>
		JSON.stringify(
			isShort
				? {
						...value,
						source: ( value.source ?? '' ).replace(
							new RegExp( `^/?${ prefix }/` ),
							''
						),
					}
				: value
		);
	const dirty =
		open && null !== start && snapshot( draft ) !== snapshot( start );
	const guard = useDiscardGuard( dirty, onClose );
	useLeaveWarning( dirty );

	// A failed save as in the pattern EditDrawer (#184): the message scrolls into view and takes focus, since
	// the advanced options push it out of sight, and the next change of the form clears it.
	const notice = useRef< HTMLDivElement >( null );
	useEffect( () => notice.current?.focus(), [ error ] );
	const signature = JSON.stringify( draft );
	useEffect( () => {
		setError( '' );
		setFix( null );
	}, [ signature ] );

	const set = ( patch: RedirectInput ) =>
		setDraft( ( current ) => ( { ...current, ...patch } ) );

	// More options open below the visible part of the drawer: opening them scrolls them into view (#224).
	const advancedRef = useRef< HTMLDivElement >( null );
	const datesRef = useRef< HTMLDivElement >( null );
	const reveal = ( el: HTMLElement | null | undefined ) =>
		el?.scrollIntoView?.( {
			block: 'nearest',
			behavior: window.matchMedia?.( '(prefers-reduced-motion: reduce)' )
				.matches
				? 'auto'
				: 'smooth',
		} );
	const openAdvanced = () => {
		setAdvanced( true );
		window.requestAnimationFrame( () => reveal( advancedRef.current ) );
	};
	// An end before the start is marked at both date fields, and saving goes there instead of to the
	// server, whose message at the top of the drawer named no field (#224).
	const datesWrong =
		! isShort &&
		!! draft.starts_at &&
		!! draft.ends_at &&
		new Date( draft.ends_at ) <= new Date( draft.starts_at );
	const showDates = () => {
		setAdvanced( true );
		window.requestAnimationFrame( () => {
			const until = datesRef.current?.querySelectorAll( 'input' )[ 1 ];
			reveal( until );
			until?.focus( { preventScroll: true } );
		} );
	};

	useEffect( () => {
		if ( ! open ) {
			return;
		}
		setDraft( item ? { ...item } : initial );
		setStart( item ? { ...item } : initial );
		setError( '' );
		setPickedTitle( '' );
		setMatchTouched( !! item );
		setStripped( '' );
		// A duplicate starts with the values of the row it copies, so its sections open like the row's (#224).
		const from = item ?? initial;
		setEnding(
			!! from.ends_at || ( from.max_hits ?? 0 ) > 0 || !! from.fallback
		);
		setRotating( !! from.rotation );
		setAdvanced(
			( from.conditions ?? [] ).length > 0 ||
				!! from.starts_at ||
				!! from.ends_at ||
				( from.max_hits ?? 0 ) > 0 ||
				!! from.fallback ||
				( from.match_type ?? 'exact' ) !== 'exact'
		);
		// eslint-disable-next-line react-hooks/exhaustive-deps -- reset when the drawer opens.
	}, [ open, item ] );

	useEffect( () => {
		if ( open && ! isShort && ! Object.keys( types ).length ) {
			apiFetch< ConditionTypes >( { path: `${ NS }/conditions` } ).then(
				setTypes,
				() => {}
			);
		}
	}, [ open, isShort, types ] );

	useEffect( () => {
		// Administrators read the settings, other roles the display settings of the page (#97).
		if ( open && isShort && ! item ) {
			loadDisplaySettings().then(
				( settings ) => setNofollowDefault( settings.short_nofollow ),
				() => {}
			);
		}
	}, [ open, isShort, item ] );

	// Puts the corrected target where the server found the problem: target, fallback or a further target.
	// Only while that field still holds what was refused; after an edit (a target removed, the list moved
	// up) the position may point at another entry.
	const applyFix = () => {
		if ( fix ) {
			const refused = fix.value.replace( /^https:\/\//, '' );
			const current =
				fix.field === 'rotation'
					? draft.rotation?.targets[ fix.index ]?.url
					: draft[ fix.field ];
			if ( ( current ?? '' ).trim() === refused ) {
				set(
					fix.field === 'rotation' && draft.rotation
						? {
								rotation: {
									...draft.rotation,
									targets: draft.rotation.targets.map(
										( t, i ) =>
											i === fix.index
												? { ...t, url: fix.value }
												: t
									),
								},
							}
						: { [ fix.field ]: fix.value }
				);
			}
		}
		setError( '' );
		setFix( null );
	};

	const save = async () => {
		if ( datesWrong ) {
			showDates();
			return;
		}
		setSaving( true );
		setError( '' );
		setFix( null );
		try {
			const data = { ...draft };
			if ( ! isShort && data.source ) {
				// Saved with Enter, before the field was left.
				data.source = cleanSource(
					data.source,
					data.match_type ?? 'exact'
				);
			}
			if ( isShort ) {
				// The name without the prefix; the server puts it below the prefix.
				data.source = ( data.source ?? '' ).replace(
					new RegExp( `^/?${ prefix }/` ),
					''
				);
			}
			const row = item
				? await api.update( item.id, data )
				: await api.create( data );
			onSaved( row, ! item );
		} catch ( e ) {
			setError( errorMessage( e ) );
			setFix( targetFix( e ) );
		} finally {
			setSaving( false );
		}
	};

	// A duplicate carries the title of the row it copies, like a saved row (#224).
	const targetTitle =
		pickedTitle || ( draft as Partial< Redirect > ).target_title;
	const code = String( draft.status_code ?? '' );
	// A new row without a code takes the default of the settings, which can be 410 or 451 too.
	const effectiveCode = code || String( defaultCode );
	const gone = [ '410', '451' ].includes( effectiveCode );
	// A redirect that changes with the visitor or the time is temporary by nature (#103); "only when the
	// page does not exist" does not count, automatic redirects carry it on a lasting 301.
	const changes =
		( draft.conditions ?? [] ).some( ( c ) => c.type !== 'not_found' ) ||
		!! draft.starts_at ||
		!! draft.ends_at ||
		!! draft.max_hits;
	const codeHelp = [
		CODES.find( ( c ) => c.value === effectiveCode )?.description,
		changes && [ '301', '308' ].includes( effectiveCode )
			? __(
					'This redirect changes with conditions, dates or a hit limit, so 302 or 307 fit better: they tell search engines it is temporary.',
					'wpfair-redirect'
				)
			: undefined,
	]
		.filter( Boolean )
		.join( ' ' );
	// "Default" only for a new row: a saved one has its own code, the default may change later.
	const codeItems = isShort ? REDIRECT_CODES : CODES;
	const conditions = draft.conditions ?? [];
	const setCondition = ( index: number, patch: Partial< Condition > ) =>
		set( {
			conditions: conditions.map( ( c, i ) =>
				i === index ? { ...c, ...patch } : c
			),
		} );

	const shortSlug = ( draft.source ?? '' ).replace(
		new RegExp( `^/?${ prefix }/` ),
		''
	);
	// The name as the server saves it (Redirect_Store::prepare()): spaces become hyphens, no outer slashes.
	const savedSlug = shortSlug
		.trim()
		.replace( /\s+/g, '-' )
		.replace( /^\/+|\/+$/g, '' );

	let title: string = item
		? __( 'Edit redirect', 'wpfair-redirect' )
		: __( 'Create redirect', 'wpfair-redirect' );
	if ( isShort ) {
		title = item
			? __( 'Edit short link', 'wpfair-redirect' )
			: __( 'Create short link', 'wpfair-redirect' );
	}

	return (
		<Drawer.Root
			swipeDirection="right"
			open={ open }
			onOpenChange={ ( next ) => ! next && ! saving && guard.request() }
		>
			<Drawer.Popup
				ref={ popupRef }
				initialFocus={ item ? popupRef : true }
				size="medium"
			>
				<Drawer.Header>
					<Drawer.Title>{ title }</Drawer.Title>
					<Drawer.CloseIconButton />
				</Drawer.Header>
				<Drawer.Content>
					<Stack direction="column" gap="lg">
						{ error && (
							<div ref={ notice } tabIndex={ -1 }>
								<Notice.Root intent="error" role="alert">
									<Notice.Description>
										{ error }
									</Notice.Description>
									{ fix && (
										<Notice.Actions>
											<Notice.ActionButton
												onClick={ applyFix }
											>
												{ __(
													'Add https://',
													'wpfair-redirect'
												) }
											</Notice.ActionButton>
										</Notice.Actions>
									) }
								</Notice.Root>
							</div>
						) }

						{ isShort ? (
							<>
								<InputControl
									label={ __( 'Name', 'wpfair-redirect' ) }
									description={ sprintf(
										/* translators: %s: example short link URL */
										__(
											'Letters, digits and hyphens. The link becomes %s.',
											'wpfair-redirect'
										),
										`${ window.location.origin }/${ prefix }/${
											savedSlug || 'name'
										}`
									) }
									value={ shortSlug }
									onValueChange={ ( source ) =>
										set( { source } )
									}
								/>
								{ item && (
									<CopyField
										label={ __(
											'Short link',
											'wpfair-redirect'
										) }
										value={ item.source_url }
									/>
								) }
								{ item && (
									// A new browser tab: the drawer and its unsaved changes stay.
									<Link
										href={ statsUrl( 'short', item.id ) }
										openInNewTab
									>
										{ __(
											'Open statistics',
											'wpfair-redirect'
										) }
									</Link>
								) }
							</>
						) : (
							<InputControl
								label={ __( 'Source', 'wpfair-redirect' ) }
								description={
									unanchored(
										draft.source ?? '',
										draft.match_type ?? 'exact'
									)
										? UNANCHORED_HINT
										: MATCH_TYPES.find(
												( t ) =>
													t.value ===
													( draft.match_type ??
														'exact' )
											)?.description
								}
								placeholder={
									/* translators: example path in an empty field; translate the words, keep the slash and the hyphens */
									__( '/old-page', 'wpfair-redirect' )
								}
								value={ draft.source ?? '' }
								onValueChange={ ( value ) => {
									// A pasted URL becomes its path; * and ^ pick the match type until the user does.
									const matchType =
										draft.match_type ?? 'exact';
									const pasted = isPaste(
										draft.source ?? '',
										value
									);
									const source = pasted
										? cleanSource( value, matchType )
										: value;
									if ( pasted || ! value ) {
										setStripped(
											foreignHost( value, matchType )
										);
									}
									set( {
										source,
										...( matchTouched
											? {}
											: {
													match_type:
														detectMatchType(
															source
														),
												} ),
									} );
								} }
								onBlur={ () => {
									const matchType =
										draft.match_type ?? 'exact';
									const host = foreignHost(
										draft.source ?? '',
										matchType
									);
									if ( host ) {
										setStripped( host );
										set( {
											source: cleanSource(
												draft.source ?? '',
												matchType
											),
										} );
									}
								} }
							/>
						) }
						{ ! isShort && stripped && (
							<Text variant="body-sm" className="fair-muted">
								{ sprintf(
									/* translators: %s: domain of the old site */
									__(
										'Only the path is used. The redirect works once %s points to this site.',
										'wpfair-redirect'
									),
									stripped
								) }
							</Text>
						) }

						{ ! gone && ! isShort && (
							<RadioGroupControl
								label={ __( 'Target', 'wpfair-redirect' ) }
								value={
									draft.target_type === 'post'
										? 'post'
										: 'url'
								}
								onValueChange={ ( value ) =>
									set( {
										target_type: value as 'url' | 'post',
									} )
								}
								items={ [
									{
										value: 'url',
										label: __( 'URL', 'wpfair-redirect' ),
									},
									{
										value: 'post',
										label: __(
											'Post or page',
											'wpfair-redirect'
										),
									},
								] }
							/>
						) }

						{ ! gone &&
							( draft.target_type === 'post' && ! isShort ? (
								<Stack direction="column" gap="sm">
									{ draft.target_id ? (
										<Text variant="body-md">
											{ sprintf(
												/* translators: %s: post title */
												__(
													'Redirects to: %s',
													'wpfair-redirect'
												),
												targetTitle ||
													`#${ draft.target_id }`
											) }
										</Text>
									) : null }
									{ /* One field with one list, the chosen row marked (#181): one outlined button per
									hit did not read as a choice. */ }
									<PickList
										key={ String( open ) }
										picked={ draft.target_id ?? 0 }
										onPick={ ( post ) => {
											setPickedTitle( post.title );
											set( { target_id: post.id } );
										} }
										description={ __(
											'The redirect follows the post when its URL changes later.',
											'wpfair-redirect'
										) }
									/>
								</Stack>
							) : (
								<InputControl
									label={ __(
										'Target URL',
										'wpfair-redirect'
									) }
									description={ __(
										'A path of this site like /new-page, or a full URL.',
										'wpfair-redirect'
									) }
									placeholder={
										/* translators: example path in an empty field; translate the words, keep the slash and the hyphens */
										__( '/new-page', 'wpfair-redirect' )
									}
									value={ draft.target ?? '' }
									onValueChange={ ( value ) =>
										set( {
											target: cleanTarget( value ),
											target_type: 'url',
										} )
									}
								/>
							) ) }

						<FieldSelect
							popupWidth="anchor"
							label={ __( 'Status code', 'wpfair-redirect' ) }
							description={ codeHelp }
							items={
								item
									? codeItems
									: withDefault( codeItems, defaultCode )
							}
							value={ code || DEFAULT_CODE }
							onChange={ ( value ) =>
								set( {
									// "Default" sends no code: the server takes the one from the settings.
									status_code:
										value === DEFAULT_CODE
											? undefined
											: Number( value ),
									// Leaving 410 or 451 needs a target again.
									...( draft.target_type === 'none' &&
									! [ '410', '451' ].includes( value )
										? { target_type: 'url' as const }
										: {} ),
								} )
							}
						/>

						{ isShort && (
							<SwitchControl
								label={ __(
									'Hide from search engines',
									'wpfair-redirect'
								) }
								description={ __(
									'Asks search engines not to list the short link or follow it (noindex, nofollow), as they expect for sponsored links.',
									'wpfair-redirect'
								) }
								checked={ draft.nofollow ?? nofollowDefault }
								onCheckedChange={ ( nofollow: boolean ) =>
									set( { nofollow } )
								}
							/>
						) }

						<GroupInput
							short={ isShort }
							value={ draft.group_name ?? '' }
							onChange={ ( name ) => set( { group_name: name } ) }
							groups={ groups }
						/>
						<TextareaControl
							label={ __( 'Note', 'wpfair-redirect' ) }
							value={ draft.note ?? '' }
							onValueChange={ ( note ) => set( { note } ) }
							rows={ 2 }
						/>
						<SwitchControl
							label={ __( 'Active', 'wpfair-redirect' ) }
							checked={ draft.enabled !== false }
							onCheckedChange={ ( enabled: boolean ) =>
								set( { enabled } )
							}
						/>

						{ isShort && (
							<SwitchControl
								label={ __(
									'End after a date or a number of clicks',
									'wpfair-redirect'
								) }
								checked={ ending }
								onCheckedChange={ ( on: boolean ) => {
									setEnding( on );
									if ( ! on ) {
										set( {
											ends_at: null,
											max_hits: 0,
											fallback: '',
										} );
									}
								} }
							/>
						) }
						{ isShort && ending && (
							<EndFields
								draft={ draft }
								set={ set }
								until
								short
							/>
						) }
						{ isShort && (
							<SwitchControl
								label={ __(
									'Rotate between several targets',
									'wpfair-redirect'
								) }
								description={ __(
									'Each click goes to one of several targets, by share or in turn, for example to compare 2 offers.',
									'wpfair-redirect'
								) }
								checked={ rotating }
								onCheckedChange={ ( on: boolean ) => {
									setRotating( on );
									set( {
										rotation: on
											? {
													mode: 'random',
													weight: 100,
													targets: [
														{
															url: '',
															weight: 100,
														},
													],
												}
											: null,
									} );
								} }
							/>
						) }
						{ isShort && rotating && (
							<RotationFields draft={ draft } set={ set } />
						) }

						{ /* A button that opens a section, not a switch: a switch read like a setting of the redirect (#183).
						It starts open when the redirect has values in it. */ }
						{ ! isShort && (
							<Stack direction="row">
								<Button
									variant="outline"
									tone="neutral"
									aria-expanded={ advanced }
									aria-controls="wpfair-redirect-advanced"
									onClick={ () =>
										advanced
											? setAdvanced( false )
											: openAdvanced()
									}
								>
									<Button.Icon
										icon={
											advanced ? chevronUp : chevronDown
										}
									/>
									{ advanced
										? __(
												'Hide more options',
												'wpfair-redirect'
											)
										: __(
												'Show more options',
												'wpfair-redirect'
											) }
								</Button>
							</Stack>
						) }

						{ advanced && ! isShort && (
							<Stack
								direction="column"
								gap="lg"
								id="wpfair-redirect-advanced"
								ref={ advancedRef }
							>
								{ /* Most sources are exact URLs, and * or ^ in the source pick the match type, so it
								waits here; the description of the source says what it matches (#224). */ }
								<FieldSelect
									popupWidth="anchor"
									label={ __( 'Match', 'wpfair-redirect' ) }
									items={ MATCH_TYPES }
									value={ draft.match_type ?? 'exact' }
									onChange={ ( value ) => {
										setMatchTouched( true );
										set( {
											match_type:
												value as Redirect[ 'match_type' ],
										} );
									} }
								/>
								<FieldSelect
									popupWidth="anchor"
									label={ __(
										'Query string',
										'wpfair-redirect'
									) }
									description={ queryHelp(
										draft.query_mode ?? 'pass'
									) }
									items={ QUERY_MODES }
									value={ draft.query_mode ?? 'pass' }
									onChange={ ( value ) =>
										set( {
											query_mode:
												value as Redirect[ 'query_mode' ],
										} )
									}
								/>
								<SwitchControl
									label={ __(
										'Ignore upper and lower case',
										'wpfair-redirect'
									) }
									checked={ draft.ignore_case !== false }
									onCheckedChange={ ( value: boolean ) =>
										set( { ignore_case: value } )
									}
								/>
								{ /* A regular expression decides the slash itself (^/product/\d+/?$); the switch would do nothing (#117). */ }
								{ draft.match_type !== 'regex' && (
									<SwitchControl
										label={ __(
											'Ignore a trailing slash',
											'wpfair-redirect'
										) }
										checked={ draft.ignore_slash !== false }
										onCheckedChange={ ( value: boolean ) =>
											set( { ignore_slash: value } )
										}
									/>
								) }
								<Stack
									direction="row"
									gap="md"
									className="fair-dates"
									ref={ datesRef }
								>
									<InputControl
										type="datetime-local"
										label={ __(
											'Active from',
											'wpfair-redirect'
										) }
										aria-invalid={ datesWrong }
										value={ toLocal(
											draft.starts_at ?? null
										) }
										onValueChange={ ( value ) =>
											set( {
												starts_at: fromLocal( value ),
											} )
										}
									/>
									<InputControl
										type="datetime-local"
										label={ __(
											'Active until',
											'wpfair-redirect'
										) }
										aria-invalid={ datesWrong }
										description={
											datesWrong
												? __(
														'The end date is before the start date. Change one of them.',
														'wpfair-redirect'
													)
												: undefined
										}
										value={ toLocal(
											draft.ends_at ?? null
										) }
										onValueChange={ ( value ) =>
											set( {
												ends_at: fromLocal( value ),
											} )
										}
									/>
								</Stack>
								<EndFields
									draft={ draft }
									set={ set }
									until={ false }
									short={ false }
								/>

								<Stack direction="column" gap="sm">
									<Text variant="heading-sm">
										{ __(
											'Conditions',
											'wpfair-redirect'
										) }
									</Text>
									<Text
										variant="body-sm"
										className="fair-muted"
									>
										{ __(
											'All conditions must apply. Without conditions the redirect always runs.',
											'wpfair-redirect'
										) }
									</Text>
									{ conditions.map( ( condition, index ) => {
										const type = types[ condition.type ];
										return (
											<Stack
												key={ index }
												direction="column"
												gap="xs"
											>
												<Stack
													direction="row"
													gap="sm"
													align="end"
												>
													<Select
														label={ __(
															'Condition',
															'wpfair-redirect'
														) }
														items={ Object.entries(
															types
														).map(
															( [
																value,
																t,
															] ) => ( {
																value,
																label: t.label,
															} )
														) }
														value={ condition.type }
														onChange={ ( value ) =>
															setCondition(
																index,
																{
																	type: String(
																		value
																	),
																	operator:
																		types[
																			String(
																				value
																			)
																		]
																			?.operators[ 0 ] ??
																		'is',
																	value:
																		Object.keys(
																			types[
																				String(
																					value
																				)
																			]
																				?.values ??
																				{}
																		)[ 0 ] ??
																		'',
																}
															)
														}
													/>
													{ type &&
														type.operators.length >
															1 && (
															<Select
																label={ __(
																	'Operator',
																	'wpfair-redirect'
																) }
																items={ type.operators.map(
																	(
																		op
																	) => ( {
																		value: op,
																		label:
																			OPERATORS[
																				op
																			] ??
																			op,
																	} )
																) }
																value={
																	condition.operator
																}
																onChange={ (
																	value
																) =>
																	setCondition(
																		index,
																		{
																			operator:
																				String(
																					value
																				),
																		}
																	)
																}
															/>
														) }
													{ type?.values ? (
														Object.keys(
															type.values
														).length > 1 && (
															<Select
																label={ __(
																	'Value',
																	'wpfair-redirect'
																) }
																items={ Object.entries(
																	type.values
																).map(
																	( [
																		value,
																		label,
																	] ) => ( {
																		value,
																		label,
																	} )
																) }
																value={
																	condition.value
																}
																onChange={ (
																	value
																) =>
																	setCondition(
																		index,
																		{
																			value: String(
																				value
																			),
																		}
																	)
																}
															/>
														)
													) : (
														<InputControl
															label={ __(
																'Value',
																'wpfair-redirect'
															) }
															value={
																condition.value
															}
															onValueChange={ (
																value
															) =>
																setCondition(
																	index,
																	{
																		value,
																	}
																)
															}
														/>
													) }
													<IconButton
														icon={ closeSmall }
														label={ __(
															'Remove condition',
															'wpfair-redirect'
														) }
														variant="minimal"
														tone="neutral"
														onClick={ () =>
															set( {
																conditions:
																	conditions.filter(
																		(
																			_,
																			i
																		) =>
																			i !==
																			index
																	),
															} )
														}
													/>
												</Stack>
												{ type?.help &&
													! type.values && (
														<Text
															variant="body-sm"
															className="fair-muted"
														>
															{ type.help }
														</Text>
													) }
												{ type?.warning && (
													<Notice.Root intent="warning">
														<Notice.Description>
															{ type.warning }
														</Notice.Description>
													</Notice.Root>
												) }
											</Stack>
										);
									} ) }
									{ conditions.length < 5 && (
										<Button
											variant="outline"
											onClick={ () =>
												set( {
													conditions: [
														...conditions,
														{
															type: 'device',
															operator: 'is',
															value: 'mobile',
														},
													],
												} )
											}
										>
											<Button.Icon icon={ plus } />
											{ __(
												'Add condition',
												'wpfair-redirect'
											) }
										</Button>
									) }
								</Stack>
							</Stack>
						) }

						{ item && ! isShort && (
							// A new browser tab: the drawer and its unsaved changes stay.
							<Link
								href={ statsUrl( 'redirect', item.id ) }
								openInNewTab
							>
								{ __( 'Open statistics', 'wpfair-redirect' ) }
							</Link>
						) }
					</Stack>
				</Drawer.Content>
				<Drawer.Footer>
					<Button
						variant="minimal"
						tone="neutral"
						onClick={ guard.request }
						disabled={ saving }
					>
						{ __( 'Cancel', 'wpfair-redirect' ) }
					</Button>
					{ /* A plain button, not Drawer.Action: the drawer stays open when the server refuses the input. */ }
					<Button
						onClick={ save }
						loading={ saving }
						disabled={ saving }
					>
						{ item
							? __( 'Save changes', 'wpfair-redirect' )
							: title }
					</Button>
				</Drawer.Footer>
			</Drawer.Popup>
			{ guard.dialog }
		</Drawer.Root>
	);
}
