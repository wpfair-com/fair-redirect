import { useDispatch } from '@wordpress/data';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';
import { InputControl, Notice, SwitchControl } from '@wordpress/ui';
import {
	ErrorNotice,
	PluginPage,
	SaveBar,
	SettingRow,
	SettingsGroup,
	Stat,
	StatGrid,
	ViewState,
} from '../../src/patterns';
import {
	DEFAULTS,
	countChanges,
	loadSettings,
	perPageError,
	requestError,
	saveSettings,
} from './settings';
import type { ReactElement } from 'react';
import type { Settings } from './settings';

function Main() {
	const [ state, setState ] = useState< 'loading' | 'ready' | 'error' >(
		'loading'
	);
	const [ saved, setSaved ] = useState( DEFAULTS );
	const [ draft, setDraft ] = useState( DEFAULTS );
	const [ saving, setSaving ] = useState( false );
	const [ saveError, setSaveError ] = useState( '' );
	const { createSuccessNotice } = useDispatch( noticesStore );
	const changes = countChanges( saved, draft );
	const perPageInvalid = perPageError( draft.perPage );
	const set = ( patch: Partial< Settings > ) =>
		setDraft( ( current ) => ( { ...current, ...patch } ) );

	const load = useCallback( () => {
		setState( 'loading' );
		loadSettings().then(
			( settings ) => {
				setSaved( settings );
				setDraft( settings );
				setState( 'ready' );
			},
			() => setState( 'error' )
		);
	}, [] );
	useEffect( load, [ load ] );

	const save = async () => {
		// Save and "Try again" follow the same rule: nothing invalid leaves the form.
		if ( perPageError( draft.perPage ) ) {
			return;
		}
		const sent = draft;
		setSaving( true );
		setSaveError( '' );
		try {
			const stored = await saveSettings( sent );
			setSaved( stored );
			// Keep what the user typed while the request ran.
			setDraft( ( current ) => ( current === sent ? stored : current ) );
			createSuccessNotice( __( 'Settings saved.', 'fair-redirects' ), {
				type: 'snackbar',
			} );
		} catch ( error ) {
			setSaveError( requestError( error ) );
		} finally {
			setSaving( false );
		}
	};

	const view = ( content: ReactElement ) => (
		<ViewState
			state={ state }
			onRecover={ load }
			errorMessage={ __(
				'The settings could not be loaded. Check your connection and try again.',
				'fair-redirects'
			) }
		>
			{ content }
		</ViewState>
	);

	const overview = (
		<>
			<Notice.Root intent="info">
				<Notice.Title>
					{ __( 'This is the plugin skeleton.', 'fair-redirects' ) }
				</Notice.Title>
				<Notice.Description>
					{ __(
						'Replace this tab with the plugin overview.',
						'fair-redirects'
					) }
				</Notice.Description>
			</Notice.Root>
			{ saved.showStats && (
				<StatGrid>
					<Stat
						label={ __( 'Items', 'fair-redirects' ) }
						value={ 0 }
					/>
					<Stat
						label={ __( 'Errors', 'fair-redirects' ) }
						value={ 0 }
					/>
				</StatGrid>
			) }
		</>
	);

	const settings = (
		<>
			{ saveError && (
				<ErrorNotice
					title={ __(
						'The settings were not saved.',
						'fair-redirects'
					) }
					message={ saveError }
					onRetry={ save }
				/>
			) }
			<SettingsGroup title={ __( 'General', 'fair-redirects' ) }>
				<SettingRow
					label={ __( 'Show stats', 'fair-redirects' ) }
					description={ __(
						'Shows the numbers at the top of the Overview tab.',
						'fair-redirects'
					) }
					control={
						<SwitchControl
							label={ __( 'Show stats', 'fair-redirects' ) }
							hideLabelFromVision
							checked={ draft.showStats }
							onCheckedChange={ ( showStats: boolean ) =>
								set( { showStats } )
							}
						/>
					}
				/>
				<SettingRow
					label={ __( 'Items per page', 'fair-redirects' ) }
					description={ __(
						'How many items a list shows before it starts a new page.',
						'fair-redirects'
					) }
					error={ perPageInvalid }
					control={
						<InputControl
							label={ __( 'Items per page', 'fair-redirects' ) }
							hideLabelFromVision
							type="number"
							min={ 1 }
							max={ 100 }
							aria-invalid={ !! perPageInvalid }
							value={ draft.perPage }
							onValueChange={ ( perPage: string ) =>
								set( { perPage } )
							}
						/>
					}
				/>
			</SettingsGroup>
		</>
	);

	return (
		<PluginPage
			title={ __( 'Fair Redirects', 'fair-redirects' ) }
			subTitle={ __(
				'The starting point for every wpfair plugin.',
				'fair-redirects'
			) }
			// shortcut: placeholder URLs; set the real ones once wpfair.com docs and the WordPress.org listing exist.
			links={ [
				{
					label: __( 'Documentation', 'fair-redirects' ),
					href: 'https://wpfair.com/docs/fair-redirects/',
				},
				{
					label: __( 'Support', 'fair-redirects' ),
					href: 'https://wordpress.org/support/plugin/fair-redirects/',
				},
			] }
			tabs={ [
				{
					id: 'overview',
					label: __( 'Overview', 'fair-redirects' ),
					content: view( overview ),
				},
				{
					id: 'settings',
					label: __( 'Settings', 'fair-redirects' ),
					content: view( settings ),
					width: 'narrow',
					footer: (
						<SaveBar
							changes={ changes }
							saveDisabled={ !! perPageInvalid }
							saving={ saving }
							onSave={ save }
							onDiscard={ () => {
								setDraft( saved );
								setSaveError( '' );
							} }
						/>
					),
				},
			] }
		/>
	);
}

export const stage = Main;
