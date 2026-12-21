import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Button,
	CheckboxControl,
	InputControl,
	RadioGroupControl,
	Stack,
	Text,
	TextareaControl,
} from '@wordpress/ui';
import {
	CopyField,
	DangerAction,
	DangerZone,
	FactList,
	ModeBadge,
	ModeBanner,
	Panel,
	PickList,
	SaveBar,
	SettingRow,
	SettingsGroup,
	Stat,
	SkeletonBlock,
	StatGrid,
	EditDrawer,
	Select,
	ToggleRow,
	Tour,
	ViewState,
	useGoToTab,
	useTour,
} from '../../src/patterns';
import type { PickItem, ViewStateKind } from '../../src/patterns';
import { HierarchyDemo } from './hierarchy-demo';
import { ImportDemo } from './import-demo';
import { ListDemo } from './list-demo';

const FACTS: [ string, string ][] = [
	[ __( 'Created', 'wpfair-redirect' ), '02.11.2026' ],
	[ __( 'Items', 'wpfair-redirect' ), '128' ],
	[
		__( 'Last change', 'wpfair-redirect' ),
		__( '5 minutes ago', 'wpfair-redirect' ),
	],
	[ __( 'Version', 'wpfair-redirect' ), '0.1.0' ],
];

/**
 * A suggestion as a drawer would offer it for one URL; the badge says how well it fits.
 *
 * @param id    Post ID.
 * @param title Post title.
 * @param path  Path of the post.
 * @param score Similarity in percent.
 */
const suggestion = (
	id: number,
	title: string,
	path: string,
	score: number
): PickItem => ( {
	id,
	title,
	url: window.location.origin + path,
	badge: (
		<Badge
			className="fair-nowrap"
			intent={ score >= 80 ? 'stable' : 'informational' }
		>
			{ sprintf(
				/* translators: %d: how closely the URLs match, in percent */
				__( '%d %% similar', 'wpfair-redirect' ),
				score
			) }
		</Badge>
	),
} );

const SUGGESTIONS = [
	suggestion(
		1,
		__( 'Sample Page', 'wpfair-redirect' ),
		'/sample-page/',
		92
	),
	suggestion(
		2,
		__( 'Hello world!', 'wpfair-redirect' ),
		'/hello-world/',
		61
	),
];

export function Patterns() {
	const goTo = useGoToTab();
	const [ changes, setChanges ] = useState( 2 );
	const [ log, setLog ] = useState( true );
	const [ state, setState ] = useState< ViewStateKind >( 'ready' );
	const [ testMode, setTestMode ] = useState( true );
	const tour = useTour( 'dev' );
	const [ touring, setTouring ] = useState( false );
	const [ editing, setEditing ] = useState( false );
	const [ item, setItem ] = useState( {
		title: '',
		status: 'draft',
		notes: '',
	} );
	const [ draft, setDraft ] = useState( item );
	const [ picked, setPicked ] = useState< PickItem | null >( null );
	return (
		<>
			<Panel
				title="EditDrawer, Select"
				description={ __(
					'Create or edit one item next to a list. A failed save stays in the drawer with its message, which scrolls into view and goes away with the next change: save without a title to see it.',
					'wpfair-redirect'
				) }
				actions={
					<Button
						variant="outline"
						onClick={ () => {
							setDraft( item );
							setEditing( true );
						} }
					>
						{ __( 'Edit item', 'wpfair-redirect' ) }
					</Button>
				}
			>
				<Text variant="body-md">
					src/patterns/edit-drawer.tsx, src/patterns/select.tsx
				</Text>
			</Panel>
			<EditDrawer
				open={ editing }
				title={ __( 'Edit item', 'wpfair-redirect' ) }
				saveLabel={ __( 'Save item', 'wpfair-redirect' ) }
				// Something typed or chosen: Escape, the X, a click outside or Cancel ask first (#136).
				dirty={
					draft.title !== item.title ||
					draft.status !== item.status ||
					draft.notes !== item.notes
				}
				values={ draft }
				onClose={ () => setEditing( false ) }
				onSave={ async () => {
					// Fails like a REST answer would, to show a failed save (#193).
					if ( ! draft.title.trim() ) {
						throw {
							code: 'rest_invalid_param',
							message: __(
								'Enter a title, then save again.',
								'wpfair-redirect'
							),
						};
					}
					setItem( draft );
				} }
			>
				<InputControl
					label={ __( 'Title', 'wpfair-redirect' ) }
					value={ draft.title }
					onValueChange={ ( title ) =>
						setDraft( { ...draft, title } )
					}
				/>
				<Select
					label={ __( 'Status', 'wpfair-redirect' ) }
					value={ draft.status }
					onChange={ ( status ) => setDraft( { ...draft, status } ) }
					items={ [
						{
							value: 'active',
							label: __( 'Active', 'wpfair-redirect' ),
						},
						{
							value: 'draft',
							label: __( 'Draft', 'wpfair-redirect' ),
						},
					] }
				/>
				{ /* Long, so a failed save's message starts out of view below the fold. */ }
				<TextareaControl
					label={ __( 'Notes', 'wpfair-redirect' ) }
					value={ draft.notes }
					rows={ 24 }
					onChange={ ( event ) =>
						setDraft( { ...draft, notes: event.target.value } )
					}
				/>
			</EditDrawer>
			<Panel
				title="Tour, useTour"
				description={ __(
					'A short guided tour, shown once per user. A help link can start it again.',
					'wpfair-redirect'
				) }
				actions={
					<Button
						id="fair-tour-demo"
						variant="outline"
						onClick={ () => {
							tour.restart();
							setTouring( true );
						} }
					>
						{ __( 'Start tour', 'wpfair-redirect' ) }
					</Button>
				}
			>
				<Text variant="body-md">src/patterns/tour.tsx</Text>
			</Panel>
			{ touring && (
				<Tour
					id="dev"
					steps={ [
						{
							target: '.fair-plugin__tabs',
							title: __( 'Tabs', 'wpfair-redirect' ),
							description: __(
								'Each main function has its own tab. Settings are always the last one.',
								'wpfair-redirect'
							),
						},
						{
							target: '.fair-panel',
							title: __( 'Cards', 'wpfair-redirect' ),
							description: __(
								'Each block of content is a card with a title and one sentence on what it is for.',
								'wpfair-redirect'
							),
						},
						{
							target: '#fair-tour-demo',
							title: __( 'Show it again', 'wpfair-redirect' ),
							description: __(
								'The tour shows once per user. A help link can start it again.',
								'wpfair-redirect'
							),
						},
					] }
				/>
			) }
			<Panel
				title="PluginPage, useGoToTab"
				description={ __(
					'This page: dark header, tab band with help links, grey canvas, optional footer per tab. Content can switch the tab.',
					'wpfair-redirect'
				) }
				actions={
					<Button
						variant="outline"
						// Jumps to the Focus group and highlights it.
						onClick={ () => goTo( 'foundation', 'focus' ) }
					>
						{ __( 'Go to Foundation', 'wpfair-redirect' ) }
					</Button>
				}
			>
				<Text variant="body-md">src/patterns/core.tsx</Text>
			</Panel>
			<Panel
				title="PickList, usePostSearch"
				description={ __(
					'One field with one compact list for choosing a post or page: suggestions without a search, posts and pages while typing.',
					'wpfair-redirect'
				) }
			>
				<PickList
					picked={ picked?.id ?? 0 }
					onPick={ setPicked }
					description={ __(
						'Without a search, posts with a similar URL are listed.',
						'wpfair-redirect'
					) }
					suggestions={ SUGGESTIONS }
				/>
				<Text variant="body-sm" className="fair-muted">
					{ picked?.url ?? 'src/patterns/pick-list.tsx' }
				</Text>
			</Panel>
			<Panel
				title="Panel"
				description={ __(
					'Card with a head: title, one sentence and at most one action, any content below. SettingsGroup is a Panel with rows.',
					'wpfair-redirect'
				) }
				actions={
					<Button variant="outline">
						{ __( 'Export log', 'wpfair-redirect' ) }
					</Button>
				}
			>
				<Text variant="body-md">
					{ __(
						'The last import added 12 items and skipped 2 that already existed.',
						'wpfair-redirect'
					) }
				</Text>
			</Panel>
			<Panel
				title="ModeBadge, ModeBanner"
				description={ __(
					'A mode that changes behaviour stays visible: badge in the header, banner on the overview with one action to leave it.',
					'wpfair-redirect'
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
								'wpfair-redirect'
							) }
							actionLabel={ __(
								'Turn off test mode',
								'wpfair-redirect'
							) }
							onAction={ () => setTestMode( false ) }
						/>
					) : (
						<Button
							variant="outline"
							onClick={ () => setTestMode( true ) }
						>
							{ __( 'Turn on test mode', 'wpfair-redirect' ) }
						</Button>
					) }
				</Stack>
			</Panel>
			<Panel
				title="ViewState, SkeletonBlock, ErrorNotice"
				description={ __(
					'Loading as a skeleton in the shape of the content, empty with one action, error with a retry. Input survives.',
					'wpfair-redirect'
				) }
			>
				<Stack direction="column" gap="lg">
					<RadioGroupControl
						label={ __( 'State', 'wpfair-redirect' ) }
						value={ state }
						onValueChange={ ( value ) =>
							setState( value as ViewStateKind )
						}
						items={ [
							{
								value: 'ready',
								label: __( 'Content', 'wpfair-redirect' ),
							},
							{
								value: 'loading',
								label: __( 'Loading', 'wpfair-redirect' ),
							},
							{
								value: 'empty',
								label: __( 'Empty', 'wpfair-redirect' ),
							},
							{
								value: 'error',
								label: __( 'Error', 'wpfair-redirect' ),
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
					'wpfair-redirect'
				) }
			>
				<Stack direction="column" gap="lg">
					{ /* Items opens the Data tab, Errors a group on Foundation (#157); Views today has no tab. */ }
					<StatGrid>
						<Stat
							label={ __( 'Items', 'wpfair-redirect' ) }
							value={ 128 }
							hint={ __(
								'12 added this week',
								'wpfair-redirect'
							) }
							tab="data"
						/>
						<Stat
							label={ __( 'Views today', 'wpfair-redirect' ) }
							value={ 341 }
						/>
						<Stat
							label={ __( 'Errors', 'wpfair-redirect' ) }
							value={ 0 }
							tab="foundation"
							group="focus"
						/>
					</StatGrid>
					{ /* The same three tiles while loading (#139). */ }
					<SkeletonBlock variant="tiles" rows={ 3 } />
				</Stack>
			</Panel>
			<Panel
				title="FactList"
				description={ __(
					'Key and value pairs for details: dates, counts, versions.',
					'wpfair-redirect'
				) }
			>
				<FactList items={ FACTS } />
			</Panel>
			<ListDemo />
			<HierarchyDemo />
			<ImportDemo />
			<SettingsGroup
				id="settings-group"
				title="SettingsGroup, SettingRow, ToggleRow, CopyField"
				actions={
					// A link into another page: the Settings tab opens at the danger zone and highlights it.
					<Button
						variant="outline"
						onClick={ () =>
							window.location.assign(
								'admin.php?page=wpfair-redirect-wp-admin&tab=settings#danger-zone'
							)
						}
					>
						{ __( 'Open settings', 'wpfair-redirect' ) }
					</Button>
				}
				description={ __(
					'One row per setting: label, one sentence, control. A locked option says why it is locked.',
					'wpfair-redirect'
				) }
			>
				<ToggleRow
					label={ __( 'Keep a log', 'wpfair-redirect' ) }
					description={ __(
						'Keeps a record of every change for 30 days.',
						'wpfair-redirect'
					) }
					checked={ log }
					onChange={ setLog }
				/>
				<ToggleRow
					label={ __(
						'Delete data on uninstall',
						'wpfair-redirect'
					) }
					description={ __(
						'Removes all settings when the plugin is deleted.',
						'wpfair-redirect'
					) }
					locked={ __(
						'Turned on by your host for all sites.',
						'wpfair-redirect'
					) }
					checked
					onChange={ () => {} }
				/>
				<SettingRow
					label={ __( 'Webhook URL', 'wpfair-redirect' ) }
					description={ __(
						'Send this address to the service that calls the plugin.',
						'wpfair-redirect'
					) }
					stacked
					control={
						<CopyField
							label={ __( 'Webhook URL', 'wpfair-redirect' ) }
							value="https://example.com/wp-json/wpfair-redirect/v1/hook"
						/>
					}
				/>
				<SettingRow
					label={ __( 'Status', 'wpfair-redirect' ) }
					control={
						<Badge intent="stable">
							{ __( 'Active', 'wpfair-redirect' ) }
						</Badge>
					}
				/>
			</SettingsGroup>
			<DangerZone
				description={ __(
					'These actions delete data for good, so export what you may need again first.',
					'wpfair-redirect'
				) }
			>
				<DangerAction
					title={ __( 'Clear log', 'wpfair-redirect' ) }
					description={ __(
						'Deletes all log entries. Settings stay.',
						'wpfair-redirect'
					) }
					actionLabel={ __( 'Clear log', 'wpfair-redirect' ) }
					consequence={ __(
						'Deletes 1,284 log entries. This cannot be undone.',
						'wpfair-redirect'
					) }
					confirmWord="CLEAR"
					onConfirm={ () => {} }
				/>
				<DangerAction
					title={ __( 'Reset settings', 'wpfair-redirect' ) }
					description={ __(
						'Sets every setting back to its default.',
						'wpfair-redirect'
					) }
					actionLabel={ __( 'Reset settings', 'wpfair-redirect' ) }
					consequence={ __(
						'Your settings are lost. Export them first if you may need them again.',
						'wpfair-redirect'
					) }
					confirmWord="RESET"
					onConfirm={ () => {} }
				>
					{ /* Extra content of the dialog, set apart like the typed word (#146). */ }
					<CheckboxControl
						label={ __(
							'Export settings first',
							'wpfair-redirect'
						) }
						defaultChecked
					/>
				</DangerAction>
			</DangerZone>
			<Panel
				title="SaveBar"
				description={ __(
					'Footer of a settings tab; counts unsaved changes.',
					'wpfair-redirect'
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
