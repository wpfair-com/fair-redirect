import { useState } from '@wordpress/element';
import { useDispatch } from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import * as wpIcons from '@wordpress/icons';
import { store as noticesStore } from '@wordpress/notices';
import {
	AlertDialog,
	Badge,
	Button,
	CheckboxControl,
	Dialog,
	Drawer,
	EmptyState,
	IconButton,
	InputControl,
	Link,
	Menu,
	Notice,
	RadioGroupControl,
	SearchableChipSelectControl,
	Skeleton,
	Stack,
	SwitchControl,
	Tooltip,
} from '@wordpress/ui';
import { Panel, SettingRow, SettingsGroup } from '../../src/patterns';

const CONTENT_TYPES = [
	{ value: 'post', label: __( 'Posts', 'fair-redirects' ) },
	{ value: 'page', label: __( 'Pages', 'fair-redirects' ) },
	{ value: 'attachment', label: __( 'Media', 'fair-redirects' ) },
	{ value: 'product', label: __( 'Products', 'fair-redirects' ) },
];

export function Components() {
	const [ on, setOn ] = useState( true );
	return (
		<>
			<SettingsGroup
				title={ __( 'Buttons', 'fair-redirects' ) }
				description={ __(
					'At most one primary action per area; buttons say verb plus object.',
					'fair-redirects'
				) }
			>
				<SettingRow
					label={ __( 'Solid', 'fair-redirects' ) }
					description={ __( 'Primary action.', 'fair-redirects' ) }
					control={
						<Button>
							{ __( 'Save changes', 'fair-redirects' ) }
						</Button>
					}
				/>
				<SettingRow
					label={ __( 'Outline', 'fair-redirects' ) }
					description={ __( 'Secondary action.', 'fair-redirects' ) }
					control={
						<Button variant="outline">
							{ __( 'Export log', 'fair-redirects' ) }
						</Button>
					}
				/>
				<SettingRow
					label={ __( 'Minimal', 'fair-redirects' ) }
					description={ __(
						'Quiet action next to a primary one.',
						'fair-redirects'
					) }
					control={
						<Button variant="minimal" tone="neutral">
							{ __( 'Discard changes', 'fair-redirects' ) }
						</Button>
					}
				/>
				<SettingRow
					label={ __( 'Disabled', 'fair-redirects' ) }
					description={ __(
						'Say why it is disabled next to it.',
						'fair-redirects'
					) }
					control={
						<Button disabled>
							{ __( 'Save changes', 'fair-redirects' ) }
						</Button>
					}
				/>
				<SettingRow
					label={ __( 'Destructive', 'fair-redirects' ) }
					description={ __(
						'Deletes or resets data; always behind a confirmation.',
						'fair-redirects'
					) }
					control={
						<Button className="fair-button-destructive">
							{ __( 'Delete log', 'fair-redirects' ) }
						</Button>
					}
				/>
			</SettingsGroup>
			<SettingsGroup
				title={ __( 'Badges', 'fair-redirects' ) }
				description={ __(
					'States, at most 2 in the header.',
					'fair-redirects'
				) }
			>
				<SettingRow
					label={ __( 'Intents', 'fair-redirects' ) }
					stacked
					control={
						<Stack direction="row" gap="sm" wrap="wrap">
							<Badge intent="stable">stable</Badge>
							<Badge intent="informational">informational</Badge>
							<Badge intent="medium">medium</Badge>
							<Badge intent="high">high</Badge>
							<Badge intent="draft">draft</Badge>
							<Badge>none</Badge>
						</Stack>
					}
				/>
			</SettingsGroup>
			<Panel
				title={ __( 'Notices', 'fair-redirects' ) }
				description={ __(
					'Lasting states; one action per notice.',
					'fair-redirects'
				) }
			>
				<Stack direction="column" gap="md">
					<Notice.Root intent="info">
						<Notice.Title>
							{ __( 'Test mode is on.', 'fair-redirects' ) }
						</Notice.Title>
					</Notice.Root>
					<Notice.Root intent="success">
						<Notice.Title>
							{ __( 'Import finished.', 'fair-redirects' ) }
						</Notice.Title>
					</Notice.Root>
					<Notice.Root intent="warning">
						<Notice.Title>
							{ __(
								'3 items need your attention.',
								'fair-redirects'
							) }
						</Notice.Title>
					</Notice.Root>
					<Notice.Root intent="error">
						<Notice.Title>
							{ __(
								'The log could not be saved.',
								'fair-redirects'
							) }
						</Notice.Title>
					</Notice.Root>
				</Stack>
			</Panel>
			<SettingsGroup title={ __( 'Form controls', 'fair-redirects' ) }>
				<SettingRow
					label={ __( 'Switch', 'fair-redirects' ) }
					description={ __(
						'On or off, takes effect after saving.',
						'fair-redirects'
					) }
					control={
						<SwitchControl
							label={ __( 'Switch', 'fair-redirects' ) }
							hideLabelFromVision
							checked={ on }
							onCheckedChange={ setOn }
						/>
					}
				/>
				<SettingRow
					label={ __( 'Input', 'fair-redirects' ) }
					description={ __(
						'Short text or a number.',
						'fair-redirects'
					) }
					control={
						<InputControl
							label={ __( 'Input', 'fair-redirects' ) }
							hideLabelFromVision
							defaultValue="https://"
						/>
					}
				/>
				<SettingRow
					label={ __( 'Input with error', 'fair-redirects' ) }
					description={ __(
						'The row says what is wrong and what to enter.',
						'fair-redirects'
					) }
					error={ __(
						'Enter a URL that starts with https://.',
						'fair-redirects'
					) }
					control={
						<InputControl
							label={ __( 'Input with error', 'fair-redirects' ) }
							hideLabelFromVision
							aria-invalid
							defaultValue="example.com"
						/>
					}
				/>
			</SettingsGroup>
			<SettingsGroup title={ __( 'Links', 'fair-redirects' ) }>
				<SettingRow
					label={ __( 'Brand', 'fair-redirects' ) }
					description={ __( 'Links in text.', 'fair-redirects' ) }
					control={
						<Link href="https://wordpress.org/">WordPress.org</Link>
					}
				/>
				<SettingRow
					label={ __( 'New tab', 'fair-redirects' ) }
					description={ __(
						'Shows an arrow and tells screen readers.',
						'fair-redirects'
					) }
					control={
						<Link href="https://wordpress.org/" openInNewTab>
							WordPress.org
						</Link>
					}
				/>
			</SettingsGroup>
			<SettingsGroup
				title={ __( 'Menu', 'fair-redirects' ) }
				description={ __(
					'Three or more secondary actions of a row or card; one action stays a button.',
					'fair-redirects'
				) }
			>
				<SettingRow
					label={ __( 'More actions', 'fair-redirects' ) }
					control={
						<Menu.Root>
							<Menu.Trigger
								render={
									<IconButton
										icon={ wpIcons.moreVertical }
										label={ __(
											'More actions',
											'fair-redirects'
										) }
										variant="minimal"
										tone="neutral"
									/>
								}
							/>
							<Menu.Popup>
								<Menu.Item
									prefix={
										<Menu.PrefixIcon
											icon={ wpIcons.pencil }
										/>
									}
								>
									<Menu.ItemLabel>
										{ __( 'Edit', 'fair-redirects' ) }
									</Menu.ItemLabel>
								</Menu.Item>
								<Menu.Item
									prefix={
										<Menu.PrefixIcon
											icon={ wpIcons.copy }
										/>
									}
								>
									<Menu.ItemLabel>
										{ __( 'Duplicate', 'fair-redirects' ) }
									</Menu.ItemLabel>
								</Menu.Item>
								<Menu.Separator />
								<Menu.Item
									prefix={
										<Menu.PrefixIcon
											icon={ wpIcons.trash }
										/>
									}
								>
									<Menu.ItemLabel>
										{ __( 'Delete', 'fair-redirects' ) }
									</Menu.ItemLabel>
								</Menu.Item>
							</Menu.Popup>
						</Menu.Root>
					}
				/>
			</SettingsGroup>
			<SettingsGroup
				title={ __( 'Choices', 'fair-redirects' ) }
				description={ __(
					'Checkbox for independent yes or no, radio for 2 to 5 exclusive options, chips for several items from a list.',
					'fair-redirects'
				) }
			>
				<SettingRow
					label={ __( 'Checkbox', 'fair-redirects' ) }
					control={
						<Stack direction="column" gap="sm">
							<CheckboxControl
								label={ __(
									'Send email notifications',
									'fair-redirects'
								) }
								defaultChecked
							/>
							<CheckboxControl
								label={ __( 'Keep a log', 'fair-redirects' ) }
							/>
						</Stack>
					}
				/>
				<SettingRow
					label={ __( 'Radio group', 'fair-redirects' ) }

					control={
						<RadioGroupControl
							label={ __( 'Frequency', 'fair-redirects' ) }
							hideLabelFromVision
							defaultValue="daily"
							items={ [
								{
									value: 'daily',
									label: __( 'Daily', 'fair-redirects' ),
								},
								{
									value: 'weekly',
									label: __( 'Weekly', 'fair-redirects' ),
									description: __(
										'Every Monday at 8:00.',
										'fair-redirects'
									),
								},
								{
									value: 'monthly',
									label: __( 'Monthly', 'fair-redirects' ),
								},
							] }
						/>
					}
				/>
				<SettingRow
					label={ __( 'Chip select', 'fair-redirects' ) }
					stacked
					control={
						<SearchableChipSelectControl
							label={ __( 'Content types', 'fair-redirects' ) }
							items={ CONTENT_TYPES }
							defaultValue={ CONTENT_TYPES.slice( 0, 2 ) }
							searchPlaceholder={ __(
								'Search content types',
								'fair-redirects'
							) }
						/>
					}
				/>
			</SettingsGroup>
			<SettingsGroup
				title={ __( 'Overlays', 'fair-redirects' ) }
				description={ __(
					'Dialog for short tasks, alert dialog before irreversible actions, drawer for details next to a list, tooltip for optional hints.',
					'fair-redirects'
				) }
			>
				<SettingRow
					label={ __( 'Dialog', 'fair-redirects' ) }
					control={
						<Dialog.Root>
							<Dialog.Trigger
								render={
									<Button variant="outline">
										{ __(
											'Create item',
											'fair-redirects'
										) }
									</Button>
								}
							/>
							<Dialog.Popup size="small">
								<Dialog.Header>
									<Dialog.Title>
										{ __(
											'Create item',
											'fair-redirects'
										) }
									</Dialog.Title>
									<Dialog.CloseIconButton />
								</Dialog.Header>
								<Dialog.Content>
									<Stack direction="column" gap="md">
										<Dialog.Description>
											{ __(
												'Adds an item to the list.',
												'fair-redirects'
											) }
										</Dialog.Description>
										<InputControl
											label={ __(
												'Name',
												'fair-redirects'
											) }
											placeholder=""
										/>
										<InputControl
											label={ __(
												'Description',
												'fair-redirects'
											) }
											placeholder=""
										/>
									</Stack>
								</Dialog.Content>
								<Dialog.Footer>
									<Dialog.Action variant="minimal">
										{ __( 'Cancel', 'fair-redirects' ) }
									</Dialog.Action>
									<Dialog.Action>
										{ __(
											'Create item',
											'fair-redirects'
										) }
									</Dialog.Action>
								</Dialog.Footer>
							</Dialog.Popup>
						</Dialog.Root>
					}
				/>
				<SettingRow
					label={ __( 'Alert dialog', 'fair-redirects' ) }
					description={ __(
						'Irreversible: focus starts on Cancel.',
						'fair-redirects'
					) }
					control={
						<AlertDialog.Root onConfirm={ () => {} }>
							<AlertDialog.Trigger
								render={
									<Button variant="outline" tone="neutral">
										{ __(
											'Delete 3 items',
											'fair-redirects'
										) }
									</Button>
								}
							/>
							<AlertDialog.Popup
								intent="irreversible"
								title={ __(
									'Delete 3 items?',
									'fair-redirects'
								) }
								description={ __(
									'This cannot be undone.',
									'fair-redirects'
								) }
								confirmButtonText={ __(
									'Delete items',
									'fair-redirects'
								) }
							/>
						</AlertDialog.Root>
					}
				/>
				<SettingRow
					label={ __( 'Drawer', 'fair-redirects' ) }
					description={ __(
						'Opens from the right, for example to edit a row.',
						'fair-redirects'
					) }
					control={
						<Drawer.Root swipeDirection="right">
							<Drawer.Trigger
								render={
									<Button variant="outline">
										{ __( 'Edit item', 'fair-redirects' ) }
									</Button>
								}
							/>
							<Drawer.Popup size="small">
								<Drawer.Header>
									<Drawer.Title>
										{ __( 'Edit item', 'fair-redirects' ) }
									</Drawer.Title>
									<Drawer.CloseIconButton />
								</Drawer.Header>
								<Drawer.Content>
									<Stack direction="column" gap="md">
										<InputControl
											label={ __(
												'Name',
												'fair-redirects'
											) }
											defaultValue={ __(
												'First item',
												'fair-redirects'
											) }
										/>
										<InputControl
											label={ __(
												'Description',
												'fair-redirects'
											) }
											defaultValue={ __(
												'A short description.',
												'fair-redirects'
											) }
										/>
									</Stack>
								</Drawer.Content>
								<Drawer.Footer>
									<Drawer.Action>
										{ __(
											'Save changes',
											'fair-redirects'
										) }
									</Drawer.Action>
								</Drawer.Footer>
							</Drawer.Popup>
						</Drawer.Root>
					}
				/>
				<SettingRow
					label={ __( 'Tooltip', 'fair-redirects' ) }
					control={
						<Tooltip.Root>
							<Tooltip.Trigger
								render={
									<IconButton
										icon={ wpIcons.help }
										label={ __(
											'What does this mean?',
											'fair-redirects'
										) }
										variant="minimal"
										tone="neutral"
									/>
								}
							/>
							<Tooltip.Popup>
								{ __(
									'Explains a setting in one sentence.',
									'fair-redirects'
								) }
							</Tooltip.Popup>
						</Tooltip.Root>
					}
				/>
			</SettingsGroup>
			<Feedback />
		</>
	);
}

/** Snackbar, skeleton and empty state; the snackbar goes through the WordPress notices store. */
function Feedback() {
	const { createSuccessNotice } = useDispatch( noticesStore );
	return (
		<SettingsGroup
			title={ __( 'Feedback', 'fair-redirects' ) }
			description={ __(
				'Snackbar for the result of an action, skeleton while content loads, empty state with one action.',
				'fair-redirects'
			) }
		>
			<SettingRow
				label={ __( 'Snackbar', 'fair-redirects' ) }
				control={
					<Button
						variant="outline"
						onClick={ () =>
							createSuccessNotice(
								__( 'Settings saved.', 'fair-redirects' ),
								{ type: 'snackbar' }
							)
						}
					>
						{ __( 'Show snackbar', 'fair-redirects' ) }
					</Button>
				}
			/>
			<SettingRow
				label={ __( 'Skeleton', 'fair-redirects' ) }
				stacked
				control={
					<Stack direction="column" gap="xs">
						<Skeleton className="fair-dev__skeleton" />
						<Skeleton className="fair-dev__skeleton fair-dev__skeleton--short" />
					</Stack>
				}
			/>
			<SettingRow
				label={ __( 'Empty state', 'fair-redirects' ) }
				stacked
				control={
					<div className="fair-dev__center">
						<EmptyState.Root>
							<EmptyState.Icon icon={ wpIcons.arrowRight } />
							<EmptyState.Title>
								{ __( 'No items yet', 'fair-redirects' ) }
							</EmptyState.Title>
							<EmptyState.Description>
								{ __(
									'Items you create appear here.',
									'fair-redirects'
								) }
							</EmptyState.Description>
							<EmptyState.Actions>
								<Button>
									{ __( 'Create item', 'fair-redirects' ) }
								</Button>
							</EmptyState.Actions>
						</EmptyState.Root>
					</div>
				}
			/>
		</SettingsGroup>
	);
}
