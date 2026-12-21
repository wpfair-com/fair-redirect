/**
 * The Settings tab (#15): one SettingRow per setting, one save bar, the system information for support,
 * the danger zone last.
 */
import apiFetch from '@wordpress/api-fetch';
import { useDispatch } from '@wordpress/data';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';
import {
	CheckboxControl,
	InputControl,
	Stack,
	TextareaControl,
} from '@wordpress/ui';
import {
	ConfirmDialog,
	CopyField,
	DangerAction,
	DangerZone,
	errorMessage,
	ErrorNotice,
	Select,
	SettingRow,
	SettingsGroup,
	SkeletonBlock,
	ToggleRow,
	useCached,
	useLeaveWarning,
	ViewState,
} from '../../src/patterns';
import { api, NS } from './api';
import { CODES, QUERY_MODES, REDIRECT_CODES, queryHelp } from './labels';
import {
	DEFAULTS,
	assignableRoles,
	checkPrefix,
	countChanges,
	errorLabels,
	formErrors,
	isForbidden,
	loadSettings,
	pageSettings,
	saveSettings,
} from './settings';
import type { Settings } from './settings';

/** State of the settings form; the stage renders the tab and its save bar from it. */
export function useSettingsForm( onChanged: () => void ) {
	const { createSuccessNotice } = useDispatch( noticesStore );
	// "denied": the user may open the page but not the settings; the page's display settings stand in.
	const [ state, setState ] = useState<
		'loading' | 'ready' | 'denied' | 'error'
	>( 'loading' );
	const [ saved, setSaved ] = useState( DEFAULTS );
	const [ draft, setDraft ] = useState( DEFAULTS );
	const [ saving, setSaving ] = useState( false );
	const [ saveError, setSaveError ] = useState( '' );

	const load = useCallback( () => {
		setState( 'loading' );
		loadSettings().then(
			( settings ) => {
				setSaved( settings );
				setDraft( settings );
				setState( 'ready' );
			},
			( error ) => {
				if ( isForbidden( error ) ) {
					const shown = pageSettings();
					setSaved( shown );
					setDraft( shown );
					setState( 'denied' );
					return;
				}
				setState( 'error' );
			}
		);
	}, [] );
	useEffect( load, [ load ] );

	// The server's reason against a prefix (#179), shown until the field changes; the next save asks again.
	const [ refused, setRefused ] = useState( { prefix: '', message: '' } );
	// The prefix check failed, so nothing was saved; the notice offers a retry.
	const [ checkError, setCheckError ] = useState( '' );
	const set = ( patch: Partial< Settings > ) => {
		if ( 'short_prefix' in patch ) {
			setRefused( { prefix: '', message: '' } );
			setCheckError( '' );
		}
		setDraft( ( current ) => ( { ...current, ...patch } ) );
	};
	const errors = formErrors( draft );
	if ( refused.message && refused.prefix === draft.short_prefix ) {
		errors.short_prefix ??= refused.message;
	}
	const invalid = Object.keys( errors ).length > 0;
	// The save bar names the first setting with an error, as the tab shows it.
	const labels = errorLabels();
	const invalidLabel =
		( Object.keys( labels ) as ( keyof typeof labels )[] )
			.filter( ( key ) => errors[ key ] )
			.map( ( key ) => labels[ key ] )[ 0 ] ?? '';

	// A new short link prefix moves every short link (#106): asked first, with the number of links and
	// whether the old URLs keep working through a redirect.
	const [ moving, setMoving ] = useState< {
		from: string;
		to: string;
		count: number;
		// The settings as they were when the user clicked Save: the dialog confirms these, not later edits.
		sent: Settings;
	} | null >( null );

	/**
	 * Saves the draft; the stored settings when the prefix was taken as sent, null otherwise.
	 *
	 * @param notice Snackbar after the save; false when the caller says what happened.
	 */
	const store = async (
		notice: string | false = __( 'Settings saved.', 'wpfair-redirect' ),
		sent: Settings = draft
	) => {
		setSaving( true );
		setSaveError( '' );
		try {
			const stored = await saveSettings( sent );
			setSaved( stored );
			setDraft( ( current ) => ( current === sent ? stored : current ) );
			onChanged();
			if ( stored.short_prefix !== sent.short_prefix ) {
				setSaveError(
					sprintf(
						/* translators: %s: prefix */
						__(
							'The prefix /%s/ is the URL of a page of this site, so short links would hide it. The other settings were saved; choose another prefix.',
							'wpfair-redirect'
						),
						sent.short_prefix
					)
				);
				return null;
			}
			if ( notice ) {
				createSuccessNotice( notice, { type: 'snackbar' } );
			}
			return stored;
		} catch ( error ) {
			setSaveError( errorMessage( error ) );
			return null;
		} finally {
			setSaving( false );
		}
	};

	const save = async () => {
		if ( invalid ) {
			return;
		}
		const sent = draft;
		const from = saved.short_prefix;
		const to = sent.short_prefix;
		if ( from !== to ) {
			setSaving( true );
			setCheckError( '' );
			// Refused before the move is asked (#179). A failed check stops here: the save's own refusal
			// could not say whether a page or WordPress holds the prefix.
			let message;
			try {
				message = await checkPrefix( to );
			} catch ( error ) {
				setCheckError( errorMessage( error ) );
				setSaving( false );
				return;
			}
			if ( message ) {
				setRefused( { prefix: to, message } );
				setSaving( false );
				return;
			}
			let count = 0;
			try {
				count = ( await api.redirects( 'short' ) ).filter( ( r ) =>
					r.source.startsWith( `/${ from }/` )
				).length;
			} catch {
				// Unknown: ask anyway, without a number.
				count = -1;
			}
			setSaving( false );
			if ( count !== 0 ) {
				setMoving( { from, to, count, sent } );
				return;
			}
		}
		await store( undefined, sent );
	};

	/**
	 * Saves the new prefix and, when wanted, sends the old URLs on: one wildcard redirect /from/* to /to/*,
	 * a normal row in the Redirects list. One that led the other way (an earlier change back) would now
	 * loop, so it goes.
	 */
	const move = async ( keep: boolean ) => {
		if ( ! moving ) {
			return;
		}
		const { from, to, sent } = moving;
		const stored = await store( keep ? false : undefined, sent );
		if ( ! stored || ! keep ) {
			setMoving( null );
			return;
		}
		try {
			const reverse = ( await api.redirects( 'redirect' ) ).filter(
				( r ) =>
					r.match_type === 'wildcard' &&
					r.source === `/${ to }/*` &&
					r.target === `/${ from }/*`
			);
			if ( reverse.length ) {
				await api.batch(
					'delete',
					reverse.map( ( r ) => r.id )
				);
			}
			await api.create( {
				kind: 'redirect',
				source: `/${ from }/*`,
				match_type: 'wildcard',
				target: `/${ to }/*`,
				status_code: 301,
				// Whatever the default for new redirects says: /go/partner?ref=qr arrives with its query.
				query_mode: 'pass',
				note: sprintf(
					/* translators: 1: old prefix, 2: new prefix */
					__(
						'Short links moved from /%1$s/ to /%2$s/ in the settings.',
						'wpfair-redirect'
					),
					from,
					to
				),
			} );
			onChanged();
			createSuccessNotice(
				sprintf(
					/* translators: 1: old prefix, 2: new prefix */
					__(
						'Settings saved. Links with /%1$s/ now redirect to /%2$s/.',
						'wpfair-redirect'
					),
					from,
					to
				),
				{ type: 'snackbar' }
			);
		} catch ( error ) {
			setSaveError(
				sprintf(
					/* translators: %s: error message */
					__(
						'The short links moved, but the redirect for the old links was not created: %s',
						'wpfair-redirect'
					),
					errorMessage( error )
				)
			);
		} finally {
			setMoving( null );
		}
	};

	// Leaving the page with unsaved settings asks first (#111); switching tabs keeps the draft.
	useLeaveWarning( countChanges( saved, draft ) > 0 );

	return {
		state,
		saved,
		draft,
		set,
		load,
		save,
		saving,
		saveError,
		checkError,
		errors,
		invalid,
		invalidLabel,
		changes: countChanges( saved, draft ),
		discard: () => {
			setDraft( saved );
			setSaveError( '' );
			setCheckError( '' );
		},
		moving,
		move,
		// Cancel keeps the old prefix: nothing is saved, the field shows the stored one again.
		cancelMove: () => {
			setMoving( null );
			setDraft( ( current ) => ( {
				...current,
				short_prefix: saved.short_prefix,
			} ) );
		},
	};
}

/** Where the country condition may read the country (Conditions::COUNTRY_SOURCES). */
const COUNTRY_SOURCES = [
	{
		value: 'none',
		label: __(
			'None, the country condition never applies',
			'wpfair-redirect'
		),
	},
	{ value: 'cloudflare', label: 'Cloudflare' },
	{ value: 'cloudfront', label: 'Amazon CloudFront' },
	{ value: 'vercel', label: 'Vercel' },
	{ value: 'appengine', label: 'Google App Engine' },
	{
		value: 'geoip',
		label: __( 'GeoIP module of the web server', 'wpfair-redirect' ),
	},
];

export type SettingsForm = ReturnType< typeof useSettingsForm >;

export function SettingsTab( {
	form,
	onChanged,
	refresh,
}: {
	form: SettingsForm;
	onChanged: () => void;
	/** Bumped after every save and every change of the data; reloads the system information. */
	refresh: number;
} ) {
	const { state, saved, draft, set, load, saveError, checkError, errors } =
		form;
	// The old short link URLs keep working unless the user says otherwise (#106).
	const [ keepOld, setKeepOld ] = useState( true );
	useEffect( () => setKeepOld( true ), [ form.moving ] );
	// Closing after "Move short links" is no cancel: the new prefix stays in the draft.
	const confirmed = useRef( false );
	const [ confirmDelete, setConfirmDelete ] = useState( false );
	// Loaded when the tab opens, not with the page: it counts the rows of the plugin's tables. Reloaded
	// after a save or a cleared log, so the copied text is current. Not on `saved`: that also changes when
	// the settings first load, which would ask twice when the page opens on this tab.
	const info = useCached( 'system-info', api.systemInfo, [ refresh ] );
	// Only roles that work in the admin, sent with the page (src/settings.php, #97).
	const roles = assignableRoles();
	// Country sources that carry a country on this request (Conditions::detected_sources()).
	const [ detected, setDetected ] = useState< string[] >( [] );
	useEffect( () => {
		apiFetch< {
			country?: { detected?: string[] };
		} >( {
			path: `${ NS }/conditions`,
		} ).then(
			( types ) => setDetected( types.country?.detected ?? [] ),
			() => {}
		);
	}, [] );
	const sourceLabel = ( value: string ) =>
		COUNTRY_SOURCES.find( ( source ) => source.value === value )?.label ??
		value;

	const toggle = (
		key: keyof Settings,
		label: string,
		description: string
	) => (
		<ToggleRow
			label={ label }
			description={ description }
			checked={ !! draft[ key ] }
			onChange={ ( checked ) => set( { [ key ]: checked } ) }
		/>
	);
	const number = (
		key: 'log_days' | 'log_max' | 'stats_days',
		label: string,
		description: string
	) => (
		<SettingRow
			label={ label }
			description={ description }
			error={ errors[ key ] }
			control={
				<InputControl
					label={ label }
					hideLabelFromVision
					type="number"
					aria-invalid={ !! errors[ key ] }
					value={ draft[ key ] }
					onValueChange={ ( value: string ) =>
						set( { [ key ]: value } )
					}
				/>
			}
		/>
	);

	return (
		<ViewState
			// The tab is not shown while denied (stage.tsx); the type only knows its three states.
			state={ state === 'denied' ? 'error' : state }
			onRecover={ load }
			errorMessage={ __(
				'The settings could not be loaded. Check your connection and try again.',
				'wpfair-redirect'
			) }
		>
			<Stack direction="column" gap="xl">
				{ saveError && (
					<ErrorNotice
						title={ __(
							'Not everything was saved.',
							'wpfair-redirect'
						) }
						message={ saveError }
					/>
				) }
				{ checkError && (
					<ErrorNotice
						title={ __(
							'The new prefix could not be checked, so nothing was saved.',
							'wpfair-redirect'
						) }
						message={ checkError }
						onRetry={ form.save }
					/>
				) }
				<SettingsGroup
					id="new-redirects"
					title={ __( 'New redirects', 'wpfair-redirect' ) }
					description={ __(
						'Defaults for redirects you create. Each redirect can change them.',
						'wpfair-redirect'
					) }
				>
					<SettingRow
						label={ __( 'Status code', 'wpfair-redirect' ) }
						description={
							CODES.find(
								( c ) => c.value === String( draft.status_code )
							)?.description
						}
						control={
							<Select
								label={ __( 'Status code', 'wpfair-redirect' ) }
								hideLabelFromVision
								items={ CODES }
								value={ String( draft.status_code ) }
								onChange={ ( value ) =>
									set( { status_code: Number( value ) } )
								}
							/>
						}
					/>
					{ toggle(
						'ignore_case',
						__( 'Ignore upper and lower case', 'wpfair-redirect' ),
						__(
							'/Old-Page and /old-page find the same redirect.',
							'wpfair-redirect'
						)
					) }
					{ toggle(
						'ignore_slash',
						__( 'Ignore a trailing slash', 'wpfair-redirect' ),
						__(
							'/old-page and /old-page/ find the same redirect.',
							'wpfair-redirect'
						)
					) }
					<SettingRow
						label={ __( 'Query string', 'wpfair-redirect' ) }
						description={ queryHelp( draft.query_mode ) }
						control={
							<Select
								label={ __(
									'Query string',
									'wpfair-redirect'
								) }
								hideLabelFromVision
								items={ QUERY_MODES }
								value={ draft.query_mode }
								onChange={ ( value ) =>
									set( {
										query_mode:
											value as Settings[ 'query_mode' ],
									} )
								}
							/>
						}
					/>
				</SettingsGroup>

				<SettingsGroup
					// The Broken links tab links here when the weekly scan is off.
					id="weekly-checks"
					title={ __( 'Weekly checks', 'wpfair-redirect' ) }
					description={ __(
						'Whether the URLs your redirects, short links and content lead to still answer.',
						'wpfair-redirect'
					) }
				>
					{ toggle(
						'check_targets',
						__(
							'Check external targets every week',
							'wpfair-redirect'
						),
						__(
							'Your server sends one request to each external target URL, without any visitor data. Targets that answer with an error show up in Tools, Health check. Off sends nothing; you can still check by hand there.',
							'wpfair-redirect'
						)
					) }
					{ toggle(
						'check_links',
						__( 'Scan links every week', 'wpfair-redirect' ),
						__(
							'Reads posts, pages and menus for links and images and checks where they lead. Broken links show up on the Broken links tab. Off, you can still scan by hand there.',
							'wpfair-redirect'
						)
					) }
					{ toggle(
						'check_external',
						__(
							'Also check links to other sites',
							'wpfair-redirect'
						),
						__(
							'Slower: on every scan, weekly or by hand, your server sends one request to each linked site, without any visitor data.',
							'wpfair-redirect'
						)
					) }
				</SettingsGroup>

				<SettingsGroup
					id="conditions"
					title={ __( 'Conditions', 'wpfair-redirect' ) }
					description={ __(
						'What the conditions of redirects may read.',
						'wpfair-redirect'
					) }
				>
					<SettingRow
						label={ __( 'Country source', 'wpfair-redirect' ) }
						description={
							<>
								{ __(
									'Where wpfair Redirect learns the visitor’s country, for the country condition and the statistics. Choose only what your host or CDN sets on every request: a visitor can send any other header.',
									'wpfair-redirect'
								) }{ ' ' }
								{ detected.length > 0
									? sprintf(
											/* translators: %s: names of hosts or CDNs, separated by commas */
											__(
												'Found on this request: %s.',
												'wpfair-redirect'
											),
											detected
												.map( sourceLabel )
												.join( ', ' )
										)
									: __(
											'This request carries no country from a host or CDN.',
											'wpfair-redirect'
										) }
							</>
						}
						control={
							<Select
								label={ __(
									'Country source',
									'wpfair-redirect'
								) }
								hideLabelFromVision
								items={ COUNTRY_SOURCES }
								value={ draft.country_source }
								onChange={ ( value ) =>
									set( { country_source: String( value ) } )
								}
							/>
						}
					/>
				</SettingsGroup>

				<SettingsGroup
					id="automatic-redirects"
					title={ __( 'Automatic redirects', 'wpfair-redirect' ) }
					description={ __(
						'When the URL of published content changes, the old URL keeps working.',
						'wpfair-redirect'
					) }
				>
					{ toggle(
						'auto_posts',
						__( 'Posts and pages', 'wpfair-redirect' ),
						__(
							'Creates a redirect when the URL of a post, page or child page changes.',
							'wpfair-redirect'
						)
					) }
					{ toggle(
						'auto_terms',
						__( 'Categories and tags', 'wpfair-redirect' ),
						__(
							'Creates a redirect when the URL of a category, tag or other term changes.',
							'wpfair-redirect'
						)
					) }
					{ toggle(
						'trash_notice',
						__(
							'Notice when content is removed',
							'wpfair-redirect'
						),
						__(
							'Offers to redirect the URL of published content that goes to the trash.',
							'wpfair-redirect'
						)
					) }
				</SettingsGroup>

				<SettingsGroup
					id="404-log"
					title={ __( '404 log', 'wpfair-redirect' ) }
					description={ __(
						'One entry per URL with a counter. IP addresses are never stored.',
						'wpfair-redirect'
					) }
				>
					{ toggle(
						'log_404',
						__( 'Log 404 errors', 'wpfair-redirect' ),
						__(
							'Records URLs of this site that visitors did not find.',
							'wpfair-redirect'
						)
					) }
					{ toggle(
						'log_referrer',
						__( 'Keep the referring page', 'wpfair-redirect' ),
						__(
							'Shows which page links to the missing URL.',
							'wpfair-redirect'
						)
					) }
					{ toggle(
						'log_agent',
						__( 'Keep the browser name', 'wpfair-redirect' ),
						__(
							'Stores the browser name and version the last visitor sent (the user agent). Off keeps less data.',
							'wpfair-redirect'
						)
					) }
					{ toggle(
						'log_bots',
						__( 'Log bots too', 'wpfair-redirect' ),
						__(
							'Search engines and scripts also cause 404s; most sites leave them out.',
							'wpfair-redirect'
						)
					) }
					{ number(
						'log_days',
						errorLabels().log_days,
						__(
							'Entries not seen for this long are removed every day.',
							'wpfair-redirect'
						)
					) }
					{ number(
						'log_max',
						errorLabels().log_max,
						__(
							'The oldest entries above this number are removed every day.',
							'wpfair-redirect'
						)
					) }
					<SettingRow
						stacked
						label={ __( 'Paths to leave out', 'wpfair-redirect' ) }
						description={ __(
							'One path per line. A path also covers everything below it; * stands for any text.',
							'wpfair-redirect'
						) }
						control={
							<TextareaControl
								label={ __(
									'Paths to leave out',
									'wpfair-redirect'
								) }
								hideLabelFromVision
								rows={ 4 }
								placeholder={ '/private\n*.map' }
								value={ draft.log_ignore }
								onValueChange={ ( value: string ) =>
									set( { log_ignore: value } )
								}
							/>
						}
					/>
				</SettingsGroup>

				<SettingsGroup
					id="short-links"
					title={ __( 'Short links', 'wpfair-redirect' ) }
					description={ __(
						'Links like example.com/go/partner that count every click.',
						'wpfair-redirect'
					) }
				>
					<SettingRow
						label={ errorLabels().short_prefix }
						description={ sprintf(
							/* translators: %s: example URL */
							__(
								'Short links start with %s. Changing it moves every short link.',
								'wpfair-redirect'
							),
							`${ window.location.host }/${ draft.short_prefix || '…' }/`
						) }
						error={ errors.short_prefix }
						control={
							<InputControl
								label={ errorLabels().short_prefix }
								hideLabelFromVision
								aria-invalid={ !! errors.short_prefix }
								value={ draft.short_prefix }
								onValueChange={ ( value: string ) =>
									set( { short_prefix: value } )
								}
							/>
						}
					/>
					<SettingRow
						label={ __( 'Status code', 'wpfair-redirect' ) }
						description={ __(
							'307 is a temporary redirect: you can change the target later without search engines keeping the old one.',
							'wpfair-redirect'
						) }
						control={
							<Select
								label={ __(
									'Status code of short links',
									'wpfair-redirect'
								) }
								hideLabelFromVision
								items={ REDIRECT_CODES }
								value={ String( draft.short_code ) }
								onChange={ ( value ) =>
									set( { short_code: Number( value ) } )
								}
							/>
						}
					/>
					{ toggle(
						'short_nofollow',
						__( 'Hide from search engines', 'wpfair-redirect' ),
						__(
							'Asks search engines not to list the short link or follow it (noindex, nofollow), as they expect for sponsored links.',
							'wpfair-redirect'
						)
					) }
					{ toggle(
						'short_sponsored',
						__(
							'Mark inserted links as sponsored',
							'wpfair-redirect'
						),
						__(
							'Short links you insert with the Short link button of the block editor get rel="sponsored", as search engines ask for paid and affiliate links. You can change it per link there.',
							'wpfair-redirect'
						)
					) }
				</SettingsGroup>

				<SettingsGroup
					id="statistics"
					title={ __( 'Statistics', 'wpfair-redirect' ) }
					description={ __(
						'Counted per day without IP addresses or cookies, so no consent banner is needed.',
						'wpfair-redirect'
					) }
				>
					{ toggle(
						'stats',
						__( 'Count hits', 'wpfair-redirect' ),
						__(
							'Counts how often each redirect and short link is used.',
							'wpfair-redirect'
						)
					) }
					{ number(
						'stats_days',
						errorLabels().stats_days,
						__(
							'Older days are removed every day. The total per redirect stays.',
							'wpfair-redirect'
						)
					) }
				</SettingsGroup>

				<SettingsGroup
					id="access"
					title={ __( 'Access', 'wpfair-redirect' ) }
					description={ __(
						'Administrators can always manage redirects. The settings stay with administrators.',
						'wpfair-redirect'
					) }
				>
					<SettingRow
						stacked
						label={ __(
							'Roles that may manage redirects',
							'wpfair-redirect'
						) }
						control={
							<Stack direction="row" gap="lg" wrap="wrap">
								<CheckboxControl
									label={ __(
										'Administrator',
										'wpfair-redirect'
									) }
									checked
									disabled
								/>
								{ roles.map( ( role ) => (
									<CheckboxControl
										key={ role.value }
										label={ role.label }
										checked={ draft.roles.includes(
											role.value
										) }
										onCheckedChange={ (
											checked: boolean
										) =>
											set( {
												// In the order of the list, so unchecking and checking again is no change.
												roles: roles
													.map(
														( { value } ) => value
													)
													.filter( ( value ) =>
														value === role.value
															? checked
															: draft.roles.includes(
																	value
																)
													),
											} )
										}
									/>
								) ) }
							</Stack>
						}
					/>
				</SettingsGroup>

				<SettingsGroup
					id="system-information"
					title={ __( 'System information', 'wpfair-redirect' ) }
					description={ __(
						'Copy it into a support request. It holds no passwords and no personal data.',
						'wpfair-redirect'
					) }
				>
					{ /* Same spacing as a setting row, so the text area does not touch the card head. */ }
					<div className="fair-setting fair-setting--stacked">
						{ info.error && (
							<ErrorNotice
								message={ info.error }
								onRetry={ info.reload }
							/>
						) }
						{ info.loading && <SkeletonBlock rows={ 4 } /> }
						{ info.data && (
							<CopyField
								label={ __(
									'System information',
									'wpfair-redirect'
								) }
								hideLabelFromVision
								value={ info.data.text }
								rows={ 10 }
							/>
						) }
					</div>
				</SettingsGroup>

				{ /* Data loss: the last block, and turning deletion on asks twice (design.md). */ }
				<DangerZone
					description={ __(
						'While wpfair Redirect is deactivated, its redirects and short links do not work. To keep them without the plugin, export them for your web server under Tools, Export.',
						'wpfair-redirect'
					) }
				>
					<ToggleRow
						label={ __(
							'Delete data when the plugin is deleted',
							'wpfair-redirect'
						) }
						description={ __(
							'On, deleting wpfair Redirect removes its redirects, short links, 404 log, statistics and settings; off keeps them for a reinstall.',
							'wpfair-redirect'
						) }
						checked={ draft.delete_data }
						onChange={ ( deleteData: boolean ) =>
							// Asks only when it turns deletion on; back to the saved state needs no question.
							deleteData && ! saved.delete_data
								? setConfirmDelete( true )
								: set( { delete_data: deleteData } )
						}
					/>
					<DangerAction
						title={ __( 'Clear the 404 log', 'wpfair-redirect' ) }
						description={ __(
							'Deletes every entry of the 404 log. Redirects stay.',
							'wpfair-redirect'
						) }
						actionLabel={ __( 'Clear log', 'wpfair-redirect' ) }
						consequence={ __(
							'Every 404 entry is deleted, including ignored and fixed ones.',
							'wpfair-redirect'
						) }
						confirmWord={
							/* translators: a short word the user types to confirm; in the same case as the English source (lowercase) */
							__( 'clear', 'wpfair-redirect' )
						}
						onConfirm={ async () => {
							await api.clearErrors();
							onChanged();
						} }
					/>
					<DangerAction
						title={ __(
							'Delete all statistics',
							'wpfair-redirect'
						) }
						description={ __(
							'Resets the counters of every redirect and short link.',
							'wpfair-redirect'
						) }
						actionLabel={ __(
							'Delete statistics',
							'wpfair-redirect'
						) }
						consequence={ __(
							'Clicks per day, referring domains and every counter are deleted.',
							'wpfair-redirect'
						) }
						confirmWord={
							/* translators: a short word the user types to confirm; in the same case as the English source (lowercase) */
							__( 'delete', 'wpfair-redirect' )
						}
						onConfirm={ async () => {
							await apiFetch( {
								path: `${ NS }/stats?all=true`,
								method: 'DELETE',
							} );
							onChanged();
						} }
					/>
				</DangerZone>
				{ form.moving && (
					<ConfirmDialog
						open
						onOpenChange={ ( next ) => {
							if ( ! next && ! confirmed.current ) {
								form.cancelMove();
							}
							confirmed.current = false;
						} }
						title={ sprintf(
							/* translators: %s: new prefix */
							__(
								'Move short links to /%s/?',
								'wpfair-redirect'
							),
							form.moving.to
						) }
						description={
							form.moving.count > 0
								? sprintf(
										/* translators: 1: number of short links, 2: old prefix, 3: new prefix */
										_n(
											'%1$d short link moves from /%2$s/ to /%3$s/. Printed QR codes, posts and shared links still use /%2$s/.',
											'%1$d short links move from /%2$s/ to /%3$s/. Printed QR codes, posts and shared links still use /%2$s/.',
											form.moving.count,
											'wpfair-redirect'
										),
										form.moving.count,
										form.moving.from,
										form.moving.to
									)
								: sprintf(
										/* translators: 1: old prefix, 2: new prefix */
										__(
											'Every short link moves from /%1$s/ to /%2$s/. Printed QR codes, posts and shared links still use /%1$s/.',
											'wpfair-redirect'
										),
										form.moving.from,
										form.moving.to
									)
						}
						confirmLabel={ __(
							'Move short links',
							'wpfair-redirect'
						) }
						onConfirm={ async () => {
							confirmed.current = true;
							await form.move( keepOld );
						} }
					>
						<CheckboxControl
							label={ sprintf(
								/* translators: 1: old prefix, 2: new prefix */
								__(
									'Redirect links with /%1$s/ to /%2$s/',
									'wpfair-redirect'
								),
								form.moving.from,
								form.moving.to
							) }
							description={
								keepOld
									? __(
											'One redirect in the Redirects list keeps the old links working.',
											'wpfair-redirect'
										)
									: sprintf(
											/* translators: %s: old prefix */
											__(
												'Links with /%s/ stop working and end on a 404 page.',
												'wpfair-redirect'
											),
											form.moving.from
										)
							}
							checked={ keepOld }
							onCheckedChange={ ( checked: boolean ) =>
								setKeepOld( checked )
							}
						/>
					</ConfirmDialog>
				) }
				<ConfirmDialog
					open={ confirmDelete }
					onOpenChange={ setConfirmDelete }
					irreversible
					title={ __(
						'Delete all data with the plugin?',
						'wpfair-redirect'
					) }
					description={ __(
						'When you delete wpfair Redirect on the Plugins screen, its redirects, short links, 404 log, statistics and settings are removed for good. This takes effect when you save the settings.',
						'wpfair-redirect'
					) }
					confirmLabel={ __( 'Turn on deletion', 'wpfair-redirect' ) }
					confirmWord={
						/* translators: a short word the user types to confirm; in the same case as the English source (lowercase) */
						__( 'delete', 'wpfair-redirect' )
					}
					onConfirm={ () => set( { delete_data: true } ) }
				/>
			</Stack>
		</ViewState>
	);
}
