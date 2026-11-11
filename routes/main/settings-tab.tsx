/**
 * The Settings tab (#15): one SettingRow per setting, one save bar, the system information for support,
 * the danger zone last.
 */
import apiFetch from '@wordpress/api-fetch';
import { useDispatch } from '@wordpress/data';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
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
	ViewState,
} from '../../src/patterns';
import { api, NS } from './api';
import { CODES, QUERY_MODES, REDIRECT_CODES } from './labels';
import {
	DEFAULTS,
	assignableRoles,
	countChanges,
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

	const set = ( patch: Partial< Settings > ) =>
		setDraft( ( current ) => ( { ...current, ...patch } ) );
	const errors = formErrors( draft );
	const invalid = Object.keys( errors ).length > 0;

	const save = async () => {
		if ( invalid ) {
			return;
		}
		const sent = draft;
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
							'fair-redirect'
						),
						sent.short_prefix
					)
				);
				return;
			}
			createSuccessNotice( __( 'Settings saved.', 'fair-redirect' ), {
				type: 'snackbar',
			} );
		} catch ( error ) {
			setSaveError( errorMessage( error ) );
		} finally {
			setSaving( false );
		}
	};

	return {
		state,
		saved,
		draft,
		set,
		load,
		save,
		saving,
		saveError,
		errors,
		invalid,
		changes: countChanges( saved, draft ),
		discard: () => {
			setDraft( saved );
			setSaveError( '' );
		},
	};
}

/** Where the country condition may read the country (Conditions::COUNTRY_SOURCES). */
const COUNTRY_SOURCES = [
	{
		value: 'none',
		label: __(
			'None, the country condition never applies',
			'fair-redirect'
		),
	},
	{ value: 'cloudflare', label: 'Cloudflare' },
	{ value: 'cloudfront', label: 'Amazon CloudFront' },
	{ value: 'vercel', label: 'Vercel' },
	{ value: 'appengine', label: 'Google App Engine' },
	{
		value: 'geoip',
		label: __( 'GeoIP module of the web server', 'fair-redirect' ),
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
	const { state, saved, draft, set, load, saveError, errors } = form;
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
				'fair-redirect'
			) }
		>
			<Stack direction="column" gap="xl">
				{ saveError && (
					<ErrorNotice
						title={ __(
							'Not everything was saved.',
							'fair-redirect'
						) }
						message={ saveError }
					/>
				) }
				<SettingsGroup
					title={ __( 'New redirects', 'fair-redirect' ) }
					description={ __(
						'Defaults for redirects you create. Each redirect can change them.',
						'fair-redirect'
					) }
				>
					<SettingRow
						label={ __( 'Status code', 'fair-redirect' ) }
						description={ __(
							'301 tells search engines the move is permanent.',
							'fair-redirect'
						) }
						control={
							<Select
								label={ __( 'Status code', 'fair-redirect' ) }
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
						__( 'Ignore upper and lower case', 'fair-redirect' ),
						__(
							'/Old-Page and /old-page find the same redirect.',
							'fair-redirect'
						)
					) }
					{ toggle(
						'ignore_slash',
						__( 'Ignore a trailing slash', 'fair-redirect' ),
						__(
							'/old-page and /old-page/ find the same redirect.',
							'fair-redirect'
						)
					) }
					<SettingRow
						label={ __( 'Query string', 'fair-redirect' ) }
						description={
							QUERY_MODES.find(
								( q ) => q.value === draft.query_mode
							)?.description
						}
						control={
							<Select
								label={ __( 'Query string', 'fair-redirect' ) }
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
					title={ __( 'Weekly checks', 'fair-redirect' ) }
					description={ __(
						'Whether the URLs your redirects, short links and content lead to still answer.',
						'fair-redirect'
					) }
				>
					{ toggle(
						'check_targets',
						__(
							'Check external targets every week',
							'fair-redirect'
						),
						__(
							'Your server sends one request to each external target URL, without any visitor data. Targets that answer with an error show up in Tools, Health check. Off sends nothing; you can still check by hand there.',
							'fair-redirect'
						)
					) }
					{ toggle(
						'check_links',
						__( 'Scan links every week', 'fair-redirect' ),
						__(
							'Reads posts, pages and menus for links and images and checks where they lead. Broken links show up on the Broken links tab. Off, you can still scan by hand there.',
							'fair-redirect'
						)
					) }
					{ toggle(
						'check_external',
						__(
							'Also check links to other sites',
							'fair-redirect'
						),
						__(
							'Slower: on every scan, weekly or by hand, your server sends one request to each linked site, without any visitor data.',
							'fair-redirect'
						)
					) }
				</SettingsGroup>

				<SettingsGroup
					title={ __( 'Conditions', 'fair-redirect' ) }
					description={ __(
						'What the conditions of redirects may read.',
						'fair-redirect'
					) }
				>
					<SettingRow
						label={ __( 'Country source', 'fair-redirect' ) }
						description={
							<>
								{ __(
									'Where the country condition reads the visitor’s country. Choose only what your host or CDN sets on every request: a visitor can send any other header.',
									'fair-redirect'
								) }{ ' ' }
								{ detected.length > 0
									? sprintf(
											/* translators: %s: names of hosts or CDNs, separated by commas */
											__(
												'Found on this request: %s.',
												'fair-redirect'
											),
											detected
												.map( sourceLabel )
												.join( ', ' )
										)
									: __(
											'This request carries no country from a host or CDN.',
											'fair-redirect'
										) }
							</>
						}
						control={
							<Select
								label={ __(
									'Country source',
									'fair-redirect'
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
					title={ __( 'Automatic redirects', 'fair-redirect' ) }
					description={ __(
						'When the URL of published content changes, the old URL keeps working.',
						'fair-redirect'
					) }
				>
					{ toggle(
						'auto_posts',
						__( 'Posts and pages', 'fair-redirect' ),
						__(
							'Creates a redirect when the URL of a post, page or child page changes.',
							'fair-redirect'
						)
					) }
					{ toggle(
						'auto_terms',
						__( 'Categories and tags', 'fair-redirect' ),
						__(
							'Creates a redirect when the URL of a category, tag or other term changes.',
							'fair-redirect'
						)
					) }
					{ toggle(
						'trash_notice',
						__( 'Notice when content is removed', 'fair-redirect' ),
						__(
							'Offers to redirect the URL of published content that goes to the trash.',
							'fair-redirect'
						)
					) }
				</SettingsGroup>

				<SettingsGroup
					title={ __( '404 log', 'fair-redirect' ) }
					description={ __(
						'One entry per URL with a counter. IP addresses are never stored.',
						'fair-redirect'
					) }
				>
					{ toggle(
						'log_404',
						__( 'Log 404 errors', 'fair-redirect' ),
						__(
							'Records URLs of this site that visitors did not find.',
							'fair-redirect'
						)
					) }
					{ toggle(
						'log_referrer',
						__( 'Keep the referring page', 'fair-redirect' ),
						__(
							'Shows which page links to the missing URL.',
							'fair-redirect'
						)
					) }
					{ toggle(
						'log_agent',
						__( 'Keep the browser name', 'fair-redirect' ),
						__(
							'Stores the user agent of the last visit. Off keeps less data.',
							'fair-redirect'
						)
					) }
					{ toggle(
						'log_bots',
						__( 'Log bots too', 'fair-redirect' ),
						__(
							'Search engines and scripts also cause 404s; most sites leave them out.',
							'fair-redirect'
						)
					) }
					{ number(
						'log_days',
						__( 'Keep entries for (days)', 'fair-redirect' ),
						__(
							'Entries not seen for this long are removed every day.',
							'fair-redirect'
						)
					) }
					{ number(
						'log_max',
						__( 'Entries at most', 'fair-redirect' ),
						__(
							'The oldest entries above this number are removed every day.',
							'fair-redirect'
						)
					) }
					<SettingRow
						stacked
						label={ __( 'Paths to leave out', 'fair-redirect' ) }
						description={ __(
							'One path per line. A path also covers everything below it; * stands for any text.',
							'fair-redirect'
						) }
						control={
							<TextareaControl
								label={ __(
									'Paths to leave out',
									'fair-redirect'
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
					title={ __( 'Short links', 'fair-redirect' ) }
					description={ __(
						'Links like example.com/go/partner that count every click.',
						'fair-redirect'
					) }
				>
					<SettingRow
						label={ __( 'Prefix', 'fair-redirect' ) }
						description={ sprintf(
							/* translators: %s: example URL */
							__(
								'Short links start with %s. Changing it moves every short link.',
								'fair-redirect'
							),
							`${ window.location.host }/${ draft.short_prefix || '…' }/`
						) }
						error={ errors.short_prefix }
						control={
							<InputControl
								label={ __( 'Prefix', 'fair-redirect' ) }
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
						label={ __( 'Status code', 'fair-redirect' ) }
						description={ __(
							'307 lets you change the target later without search engines keeping the old one.',
							'fair-redirect'
						) }
						control={
							<Select
								label={ __(
									'Status code of short links',
									'fair-redirect'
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
						__( 'Hide from search engines', 'fair-redirect' ),
						__(
							'Sends noindex, nofollow, as search engines expect for sponsored links.',
							'fair-redirect'
						)
					) }
					{ toggle(
						'short_sponsored',
						__(
							'Mark inserted links as sponsored',
							'fair-redirect'
						),
						__(
							'Short links you insert with the Short link button of the block editor get rel="sponsored", as search engines ask for paid and affiliate links. You can change it per link there.',
							'fair-redirect'
						)
					) }
				</SettingsGroup>

				<SettingsGroup
					title={ __( 'Statistics', 'fair-redirect' ) }
					description={ __(
						'Counted per day without IP addresses or cookies, so no consent banner is needed.',
						'fair-redirect'
					) }
				>
					{ toggle(
						'stats',
						__( 'Count hits', 'fair-redirect' ),
						__(
							'Counts how often each redirect and short link is used.',
							'fair-redirect'
						)
					) }
					{ number(
						'stats_days',
						__( 'Keep statistics for (days)', 'fair-redirect' ),
						__(
							'Older days are removed every day. The total per redirect stays.',
							'fair-redirect'
						)
					) }
				</SettingsGroup>

				<SettingsGroup
					title={ __( 'Access', 'fair-redirect' ) }
					description={ __(
						'Administrators can always manage redirects. The settings stay with administrators.',
						'fair-redirect'
					) }
				>
					<SettingRow
						stacked
						label={ __(
							'Roles that may manage redirects',
							'fair-redirect'
						) }
						control={
							<Stack direction="row" gap="lg" wrap="wrap">
								<CheckboxControl
									label={ __(
										'Administrator',
										'fair-redirect'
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
					title={ __( 'System information', 'fair-redirect' ) }
					description={ __(
						'Copy it into a support request. It holds no passwords and no personal data.',
						'fair-redirect'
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
									'fair-redirect'
								) }
								hideLabelFromVision
								value={ info.data.text }
								rows={ 10 }
							/>
						) }
					</div>
				</SettingsGroup>

				{ /* Data loss: the last block, and turning deletion on asks twice (design.md). */ }
				<DangerZone>
					<ToggleRow
						label={ __(
							'Delete redirects when the plugin is deleted',
							'fair-redirect'
						) }
						description={ __(
							'On removes every redirect, the 404 log and the statistics when you delete Fair Redirect. Off keeps them for a reinstall.',
							'fair-redirect'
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
						title={ __( 'Clear the 404 log', 'fair-redirect' ) }
						description={ __(
							'Deletes every entry of the 404 log. Redirects stay.',
							'fair-redirect'
						) }
						actionLabel={ __( 'Clear log', 'fair-redirect' ) }
						consequence={ __(
							'Every 404 entry is deleted, including ignored and fixed ones.',
							'fair-redirect'
						) }
						confirmWord={
							/* translators: a short word the user types to confirm; in the same case as the English source (lowercase) */
							__( 'clear', 'fair-redirect' )
						}
						onConfirm={ async () => {
							await api.clearErrors();
							onChanged();
						} }
					/>
					<DangerAction
						title={ __( 'Delete all statistics', 'fair-redirect' ) }
						description={ __(
							'Resets the counters of every redirect and short link.',
							'fair-redirect'
						) }
						actionLabel={ __(
							'Delete statistics',
							'fair-redirect'
						) }
						consequence={ __(
							'Clicks per day, referring domains and every counter are deleted.',
							'fair-redirect'
						) }
						confirmWord={
							/* translators: a short word the user types to confirm; in the same case as the English source (lowercase) */
							__( 'delete', 'fair-redirect' )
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
				<ConfirmDialog
					open={ confirmDelete }
					onOpenChange={ setConfirmDelete }
					irreversible
					title={ __(
						'Delete all data with the plugin?',
						'fair-redirect'
					) }
					description={ __(
						'When you delete Fair Redirect on the Plugins screen, its redirects, short links, 404 log, statistics and settings are removed for good.',
						'fair-redirect'
					) }
					confirmLabel={ __( 'Turn on deletion', 'fair-redirect' ) }
					confirmWord={
						/* translators: a short word the user types to confirm; in the same case as the English source (lowercase) */
						__( 'delete', 'fair-redirect' )
					}
					onConfirm={ () => set( { delete_data: true } ) }
				/>
			</Stack>
		</ViewState>
	);
}
