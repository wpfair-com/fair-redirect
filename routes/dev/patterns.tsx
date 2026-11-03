import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Badge, Button, RadioGroupControl, Stack, Text } from '@wordpress/ui';
import {
	CopyField,
	DangerAction,
	DangerZone,
	FactList,
	ModeBadge,
	ModeBanner,
	Panel,
	SaveBar,
	SettingRow,
	SettingsGroup,
	Stat,
	StatGrid,
	ToggleRow,
	ViewState,
	useGoToTab,
} from '../../src/patterns';
import type { ViewStateKind } from '../../src/patterns';
import { HierarchyDemo } from './hierarchy-demo';
import { ImportDemo } from './import-demo';
import { ListDemo } from './list-demo';

const FACTS: [ string, string ][] = [
	[ __( 'Created', 'fair-redirects' ), '02.11.2026' ],
	[ __( 'Items', 'fair-redirects' ), '128' ],
	[
		__( 'Last change', 'fair-redirects' ),
		__( '5 minutes ago', 'fair-redirects' ),
	],
	[ __( 'Version', 'fair-redirects' ), '0.1.0' ],
];

export function Patterns() {
	const goTo = useGoToTab();
	const [ changes, setChanges ] = useState( 2 );
	const [ log, setLog ] = useState( true );
	const [ state, setState ] = useState< ViewStateKind >( 'ready' );
	const [ testMode, setTestMode ] = useState( true );
	return (
		<>
			<Panel
				title="PluginPage, useGoToTab"
				description={ __(
					'This page: dark header, tab band with help links, grey canvas, optional footer per tab. Content can switch the tab.',
					'fair-redirects'
				) }
				actions={
					<Button
						variant="outline"
						onClick={ () => goTo( 'foundation' ) }
					>
						{ __( 'Go to Foundation', 'fair-redirects' ) }
					</Button>
				}
			>
				<Text variant="body-md">src/patterns/core.tsx</Text>
			</Panel>
			<Panel
				title="Panel"
				description={ __(
					'Card with a head: title, one sentence and at most one action, any content below. SettingsGroup is a Panel with rows.',
					'fair-redirects'
				) }
				actions={
					<Button variant="outline">
						{ __( 'Export log', 'fair-redirects' ) }
					</Button>
				}
			>
				<Text variant="body-md">
					{ __(
						'The last import added 12 items and skipped 2 that already existed.',
						'fair-redirects'
					) }
				</Text>
			</Panel>
			<Panel
				title="ModeBadge, ModeBanner"
				description={ __(
					'A mode that changes behaviour stays visible: badge in the header, banner on the overview with one action to leave it.',
					'fair-redirects'
				) }
			>
				<Stack direction="column" gap="md">
					<Stack direction="row" gap="sm">
						<ModeBadge mode="test" />
						<ModeBadge mode="setup" />
						<ModeBadge mode="safe" />
					</Stack>
					{ testMode ? (
						<ModeBanner
							mode="test"
							description={ __(
								'Emails go to the site admin only. Nothing is sent to customers.',
								'fair-redirects'
							) }
							actionLabel={ __(
								'Turn off test mode',
								'fair-redirects'
							) }
							onAction={ () => setTestMode( false ) }
						/>
					) : (
						<Button
							variant="outline"
							onClick={ () => setTestMode( true ) }
						>
							{ __( 'Turn on test mode', 'fair-redirects' ) }
						</Button>
					) }
				</Stack>
			</Panel>
			<Panel
				title="ViewState, SkeletonBlock, ErrorNotice"
				description={ __(
					'Loading as a skeleton in the shape of the content, empty with one action, error with a retry. Input survives.',
					'fair-redirects'
				) }
			>
				<Stack direction="column" gap="lg">
					<RadioGroupControl
						label={ __( 'State', 'fair-redirects' ) }
						value={ state }
						onValueChange={ ( value ) =>
							setState( value as ViewStateKind )
						}
						items={ [
							{
								value: 'ready',
								label: __( 'Content', 'fair-redirects' ),
							},
							{
								value: 'loading',
								label: __( 'Loading', 'fair-redirects' ),
							},
							{
								value: 'empty',
								label: __( 'Empty', 'fair-redirects' ),
							},
							{
								value: 'error',
								label: __( 'Error', 'fair-redirects' ),
							},
						] }
					/>
					<ViewState
						state={ state }
						onRecover={ () => setState( 'ready' ) }
					>
						<FactList items={ FACTS } columns={ 4 } />
					</ViewState>
				</Stack>
			</Panel>
			<Panel
				title="StatGrid, Stat"
				description={ __(
					'Up to 4 numbers at the top of an Overview tab.',
					'fair-redirects'
				) }
			>
				<StatGrid>
					<Stat
						label={ __( 'Items', 'fair-redirects' ) }
						value={ 128 }
						hint={ __( '12 added this week', 'fair-redirects' ) }
					/>
					<Stat
						label={ __( 'Views today', 'fair-redirects' ) }
						value={ 341 }
					/>
					<Stat
						label={ __( 'Errors', 'fair-redirects' ) }
						value={ 0 }
					/>
				</StatGrid>
			</Panel>
			<Panel
				title="FactList"
				description={ __(
					'Key and value pairs for details: dates, counts, versions.',
					'fair-redirects'
				) }
			>
				<FactList items={ FACTS } />
			</Panel>
			<ListDemo />
			<HierarchyDemo />
			<ImportDemo />
			<SettingsGroup
				title="SettingsGroup, SettingRow, ToggleRow, CopyField"
				description={ __(
					'One row per setting: label, one sentence, control. A locked option says why it is locked.',
					'fair-redirects'
				) }
			>
				<ToggleRow
					label={ __( 'Keep a log', 'fair-redirects' ) }
					description={ __(
						'Keeps a record of every change for 30 days.',
						'fair-redirects'
					) }
					checked={ log }
					onChange={ setLog }
				/>
				<ToggleRow
					label={ __( 'Delete data on uninstall', 'fair-redirects' ) }
					description={ __(
						'Removes all settings when the plugin is deleted.',
						'fair-redirects'
					) }
					locked={ __(
						'Turned on by your host for all sites.',
						'fair-redirects'
					) }
					checked
					onChange={ () => {} }
				/>
				<SettingRow
					label={ __( 'Webhook URL', 'fair-redirects' ) }
					description={ __(
						'Send this address to the service that calls the plugin.',
						'fair-redirects'
					) }
					stacked
					control={
						<CopyField
							label={ __( 'Webhook URL', 'fair-redirects' ) }
							value="https://example.com/wp-json/fair-redirects/v1/hook"
						/>
					}
				/>
				<SettingRow
					label={ __( 'Status', 'fair-redirects' ) }
					control={
						<Badge intent="stable">
							{ __( 'Active', 'fair-redirects' ) }
						</Badge>
					}
				/>
			</SettingsGroup>
			<DangerZone>
				<DangerAction
					title={ __( 'Clear log', 'fair-redirects' ) }
					description={ __(
						'Deletes all log entries. Settings stay.',
						'fair-redirects'
					) }
					actionLabel={ __( 'Clear log', 'fair-redirects' ) }
					consequence={ __(
						'Deletes 1,284 log entries. This cannot be undone.',
						'fair-redirects'
					) }
					confirmWord="CLEAR"
					onConfirm={ () => {} }
				/>
				<DangerAction
					title={ __( 'Reset settings', 'fair-redirects' ) }
					description={ __(
						'Sets every setting back to its default.',
						'fair-redirects'
					) }
					actionLabel={ __( 'Reset settings', 'fair-redirects' ) }
					consequence={ __(
						'Your settings are lost. Export them first if you may need them again.',
						'fair-redirects'
					) }
					confirmWord="RESET"
					onConfirm={ () => {} }
				/>
			</DangerZone>
			<Panel
				title="SaveBar"
				description={ __(
					'Footer of a settings tab; counts unsaved changes.',
					'fair-redirects'
				) }
			>
				<SaveBar
					changes={ changes }
					onSave={ () => setChanges( 0 ) }
					onDiscard={ () => setChanges( 0 ) }
				/>
			</Panel>
		</>
	);
}
