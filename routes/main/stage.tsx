/**
 * The Fair Redirect admin page (#3): Overview, Redirects, Short links, 404 errors, Import & export,
 * Settings. The Settings tab is shown to users who may change the settings (manage_options).
 */
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { PluginPage, SaveBar } from '../../src/patterns';
import type { PluginTab } from '../../src/patterns';
import { ErrorList } from './errors';
import { ImportExport } from './import';
import { Overview } from './overview';
import { RedirectList } from './redirects';
import { SettingsTab, useSettingsForm } from './settings-tab';
import './style.scss';

function Main() {
	// Bumped after every change that the Overview numbers depend on.
	const [ refresh, setRefresh ] = useState( 0 );
	const changed = () => setRefresh( ( n ) => n + 1 );
	const form = useSettingsForm( changed );
	// /wp/v2/settings answers 403 without manage_options; then the tab is left out.
	const canSettings = form.state !== 'error';

	const tabs: PluginTab[] = [
		{
			id: 'overview',
			label: __( 'Overview', 'fair-redirect' ),
			content: <Overview refresh={ refresh } onChanged={ changed } />,
		},
		{
			id: 'redirects',
			label: __( 'Redirects', 'fair-redirect' ),
			content: (
				<RedirectList
					kind="redirect"
					prefix={ form.saved.short_prefix }
					onChanged={ changed }
				/>
			),
		},
		{
			id: 'links',
			label: __( 'Short links', 'fair-redirect' ),
			content: (
				<RedirectList
					kind="short"
					prefix={ form.saved.short_prefix }
					onChanged={ changed }
				/>
			),
		},
		{
			id: 'errors',
			label: __( '404 errors', 'fair-redirect' ),
			content: (
				<ErrorList
					logging={ form.saved.log_404 }
					onChanged={ changed }
				/>
			),
		},
		{
			id: 'import',
			label: __( 'Import & export', 'fair-redirect' ),
			content: <ImportExport onChanged={ changed } />,
		},
	];
	if ( canSettings ) {
		tabs.push( {
			id: 'settings',
			label: __( 'Settings', 'fair-redirect' ),
			content: <SettingsTab form={ form } onChanged={ changed } />,
			width: 'narrow',
			footer: (
				<SaveBar
					changes={ form.changes }
					saveDisabled={ form.invalid }
					saving={ form.saving }
					onSave={ form.save }
					onDiscard={ form.discard }
				/>
			),
		} );
	}

	return (
		<PluginPage
			title={ __( 'Fair Redirect', 'fair-redirect' ) }
			subTitle={ __(
				'Redirects old URLs to new ones, shortens links and shows which URLs end in a 404 error.',
				'fair-redirect'
			) }
			// shortcut: placeholder URLs; set the real ones once wpfair.com docs and the WordPress.org listing exist.
			links={ [
				{
					label: __( 'Documentation', 'fair-redirect' ),
					href: 'https://wpfair.com/docs/fair-redirect/',
				},
				{
					label: __( 'Support', 'fair-redirect' ),
					href: 'https://wordpress.org/support/plugin/fair-redirect/',
				},
			] }
			tabs={ tabs }
		/>
	);
}

export const stage = Main;
