/**
 * The wpfair Redirect admin page (#3): Overview, Redirects, 404 errors, Broken links, Short links, Tools,
 * Settings. One tab per main function, ordered by how much people search for it (design.md). The Settings
 * tab is shown to users who may change the settings (manage_options).
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Badge } from '@wordpress/ui';
import { PluginPage, SaveBar, useCached } from '../../src/patterns';
import type { PluginTab } from '../../src/patterns';
import { ErrorList } from './errors';
import { BrokenLinks } from './links';
import { api } from './api';
import { minutesLeft, useTracePolling } from './trace';
import { Tools } from './tools';
import { Overview } from './overview';
import { Statistics } from './statistics';
import { RedirectList } from './redirects';
import { SettingsTab, useSettingsForm } from './settings-tab';
import './style.scss';

function Main() {
	// Bumped after every change that the Overview numbers depend on.
	const [ refresh, setRefresh ] = useState( 0 );
	const changed = () => setRefresh( ( n ) => n + 1 );
	const form = useSettingsForm( changed );
	// A visit from the import notice (#38) imports first; the tour waits for the next visit (#139).
	const [ fromImport ] = useState(
		() => window.location.hash === '#import-from-plugins'
	);
	const trace = useCached( 'trace', () => api.trace() );
	const tracing = !! trace.data?.active;
	useTracePolling( tracing, trace.reload );
	const stopTrace = async () => trace.setData( await api.stopTrace() );
	// /wp/v2/settings answers 403 without manage_options; then the tab is left out and the page shows the
	// display settings it was sent with (#97).
	const canSettings = form.state !== 'error' && form.state !== 'denied';
	// The default status codes are known once the settings are read; until then "Default" shows no number.
	const settingsRead = form.state === 'ready' || form.state === 'denied';

	const tabs: PluginTab[] = [
		{
			id: 'overview',
			label: __( 'Overview', 'wpfair-redirect' ),
			content: (
				<Overview
					refresh={ refresh }
					onChanged={ changed }
					trace={ trace.data }
					onStopTrace={ stopTrace }
					tour={ ! fromImport }
				/>
			),
		},
		{
			id: 'redirects',
			label: __( 'Redirects', 'wpfair-redirect' ),
			content: (
				<RedirectList
					kind="redirect"
					prefix={ form.saved.short_prefix }
					defaultCode={ settingsRead ? form.saved.status_code : 0 }
					onChanged={ changed }
				/>
			),
		},
		{
			id: 'errors',
			label: __( '404 errors', 'wpfair-redirect' ),
			content: (
				<ErrorList
					logging={ form.saved.log_404 }
					onChanged={ changed }
					refresh={ refresh }
				/>
			),
		},
		{
			id: 'broken-links',
			label: __( 'Broken links', 'wpfair-redirect' ),
			content: (
				<BrokenLinks
					// Until the settings are known, and for users who may not open them, no "scan is off" notice.
					checking={
						form.state !== 'ready' || form.saved.check_links
					}
					// Unknown settings: no "not checked" line with a link the user may not follow.
					external={
						form.state !== 'ready' || form.saved.check_external
					}
					onChanged={ changed }
				/>
			),
		},
		{
			id: 'links',
			label: __( 'Short links', 'wpfair-redirect' ),
			content: (
				<RedirectList
					kind="short"
					prefix={ form.saved.short_prefix }
					defaultCode={ settingsRead ? form.saved.short_code : 0 }
					onChanged={ changed }
				/>
			),
		},
		// Clicks and hits in a range of days (#141); short links and redirects switch inside the tab.
		{
			id: 'statistics',
			label: __( 'Statistics', 'wpfair-redirect' ),
			content: <Statistics />,
		},
		{
			id: 'tools',
			label: __( 'Tools', 'wpfair-redirect' ),
			content: (
				<Tools
					trace={ trace }
					onTraceChange={ trace.setData }
					onChanged={ changed }
				/>
			),
			width: 'narrow',
		},
	];
	if ( canSettings ) {
		tabs.push( {
			id: 'settings',
			label: __( 'Settings', 'wpfair-redirect' ),
			content: (
				<SettingsTab
					form={ form }
					onChanged={ changed }
					refresh={ refresh }
				/>
			),
			width: 'narrow',
			// Not while saving: the save decides, and a discard then would undo what the server stored.
			dirty: form.changes > 0 && ! form.saving,
			onDiscard: form.discard,
			footer: (
				<SaveBar
					changes={ form.changes }
					invalid={ form.invalidLabel }
					saving={ form.saving }
					onSave={ form.save }
					onDiscard={ form.discard }
				/>
			),
		} );
	}

	return (
		<PluginPage
			title={ __( 'wpfair Redirect', 'wpfair-redirect' ) }
			subTitle={ __(
				'Redirects old URLs to new ones, shows 404 errors and broken links, and shortens links.',
				'wpfair-redirect'
			) }
			// shortcut: placeholder URLs; set the real ones once wpfair.com docs and the WordPress.org listing exist.
			links={ [
				{
					label: __( 'Documentation', 'wpfair-redirect' ),
					href: 'https://wpfair.com/docs/wpfair-redirect/',
				},
				{
					label: __( 'Support', 'wpfair-redirect' ),
					href: 'https://wordpress.org/support/plugin/wpfair-redirect/',
				},
			] }
			// A running trace changes behaviour (every redirect is recorded), so it stays visible (design.md).
			badges={
				tracing && trace.data ? (
					<Badge intent="medium">
						{ sprintf(
							/* translators: %d: minutes left */
							__(
								'Tracing redirects, %d min',
								'wpfair-redirect'
							),
							minutesLeft( trace.data )
						) }
					</Badge>
				) : undefined
			}
			tabs={ tabs }
		/>
	);
}

export const stage = Main;
