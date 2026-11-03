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
	{ value: 'post', label: __( 'Posts', 'fair-boilerplate' ) },
	{ value: 'page', label: __( 'Pages', 'fair-boilerplate' ) },
	{ value: 'attachment', label: __( 'Media', 'fair-boilerplate' ) },
	{ value: 'product', label: __( 'Products', 'fair-boilerplate' ) },
];

export function Components() {
	const [ on, setOn ] = useState( true );
	return (
		<>
			<SettingsGroup
				title={ __( 'Buttons', 'fair-boilerplate' ) }
				description={ __(
					'At most one primary action per area; buttons say verb plus object.',
					'fair-boilerplate'
				) }
			>
				<SettingRow
					label={ __( 'Solid', 'fair-boilerplate' ) }
					description={ __( 'Primary action.', 'fair-boilerplate' ) }
					control={
						<Button>
							{ __( 'Save changes', 'fair-boilerplate' ) }
						</Button>
					}
				/>
				<SettingRow
					label={ __( 'Outline', 'fair-boilerplate' ) }
					description={ __(
						'Secondary action.',
						'fair-boilerplate'
					) }
					control={
						<Button variant="outline">
							{ __( 'Export log', 'fair-boilerplate' ) }
						</Button>
					}
				/>
				<SettingRow
					label={ __( 'Minimal', 'fair-boilerplate' ) }
					description={ __(
						'Quiet action next to a primary one.',
						'fair-boilerplate'
					) }
					control={
						<Button variant="minimal" tone="neutral">
							{ __( 'Discard changes', 'fair-boilerplate' ) }
						</Button>
					}
				/>
				<SettingRow
					label={ __( 'Disabled', 'fair-boilerplate' ) }
					description={ __(
						'Say why it is disabled next to it.',
						'fair-boilerplate'
					) }
					control={
						<Button disabled>
							{ __( 'Save changes', 'fair-boilerplate' ) }
						</Button>
					}
				/>
				<SettingRow
					label={ __( 'Destructive', 'fair-boilerplate' ) }
					description={ __(
						'Deletes or resets data; always behind a confirmation.',
						'fair-boilerplate'
					) }
					control={
						<Button className="fair-button-destructive">
							{ __( 'Delete log', 'fair-boilerplate' ) }
						</Button>
					}
				/>
			</SettingsGroup>
			<SettingsGroup
				title={ __( 'Badges', 'fair-boilerplate' ) }
				description={ __(
					'States, at most 2 in the header.',
					'fair-boilerplate'
				) }
			>
				<SettingRow
					label={ __( 'Intents', 'fair-boilerplate' ) }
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
				title={ __( 'Notices', 'fair-boilerplate' ) }
				description={ __(
					'Lasting states; one action per notice.',
					'fair-boilerplate'
				) }
			>
				<Stack direction="column" gap="md">
					<Notice.Root intent="info">
						<Notice.Title>
							{ __( 'Test mode is on.', 'fair-boilerplate' ) }
						</Notice.Title>
					</Notice.Root>
					<Notice.Root intent="success">
						<Notice.Title>
							{ __( 'Import finished.', 'fair-boilerplate' ) }
						</Notice.Title>
					</Notice.Root>
					<Notice.Root intent="warning">
						<Notice.Title>
							{ __(
								'3 items need your attention.',
								'fair-boilerplate'
							) }
						</Notice.Title>
					</Notice.Root>
					<Notice.Root intent="error">
						<Notice.Title>
							{ __(
								'The log could not be saved.',
								'fair-boilerplate'
							) }
						</Notice.Title>
					</Notice.Root>
				</Stack>
			</Panel>
			<SettingsGroup title={ __( 'Form controls', 'fair-boilerplate' ) }>
				<SettingRow
					label={ __( 'Switch', 'fair-boilerplate' ) }
					description={ __(
						'On or off, takes effect after saving.',
						'fair-boilerplate'
					) }
					control={
						<SwitchControl
							label={ __( 'Switch', 'fair-boilerplate' ) }
							hideLabelFromVision
							checked={ on }
							onCheckedChange={ setOn }
						/>
					}
				/>
				<SettingRow
					label={ __( 'Input', 'fair-boilerplate' ) }
					description={ __(
						'Short text or a number.',
						'fair-boilerplate'
					) }
					control={
						<InputControl
							label={ __( 'Input', 'fair-boilerplate' ) }
							hideLabelFromVision
							defaultValue="https://"
						/>
					}
				/>
				<SettingRow
					label={ __( 'Input with error', 'fair-boilerplate' ) }
					description={ __(
						'The row says what is wrong and what to enter.',
						'fair-boilerplate'
					) }
					error={ __(
						'Enter a URL that starts with https://.',
						'fair-boilerplate'
					) }
					control={
						<InputControl
							label={ __(
								'Input with error',
								'fair-boilerplate'
							) }
							hideLabelFromVision
							aria-invalid
							defaultValue="example.com"
						/>
					}
				/>
			</SettingsGroup>
			<SettingsGroup title={ __( 'Links', 'fair-boilerplate' ) }>
				<SettingRow
					label={ __( 'Brand', 'fair-boilerplate' ) }
					description={ __( 'Links in text.', 'fair-boilerplate' ) }
					control={
						<Link href="https://wordpress.org/">WordPress.org</Link>
					}
				/>
				<SettingRow
					label={ __( 'New tab', 'fair-boilerplate' ) }
					description={ __(
						'Shows an arrow and tells screen readers.',
						'fair-boilerplate'
					) }
					control={
						<Link href="https://wordpress.org/" openInNewTab>
							WordPress.org
						</Link>
					}
				/>
			</SettingsGroup>
			<SettingsGroup
				title={ __( 'Menu', 'fair-boilerplate' ) }
				description={ __(
					'Three or more secondary actions of a row or card; one action stays a button.',
					'fair-boilerplate'
				) }
			>
				<SettingRow
					label={ __( 'More actions', 'fair-boilerplate' ) }
					control={
						<Menu.Root>
							<Menu.Trigger
								render={
									<IconButton
										icon={ wpIcons.moreVertical }
										label={ __(
											'More actions',
											'fair-boilerplate'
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
										{ __( 'Edit', 'fair-boilerplate' ) }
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
										{ __(
											'Duplicate',
											'fair-boilerplate'
										) }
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
										{ __( 'Delete', 'fair-boilerplate' ) }
									</Menu.ItemLabel>
								</Menu.Item>
							</Menu.Popup>
						</Menu.Root>
					}
				/>
			</SettingsGroup>
			<SettingsGroup
				title={ __( 'Choices', 'fair-boilerplate' ) }
				description={ __(
					'Checkbox for independent yes or no, radio for 2 to 5 exclusive options, chips for several items from a list.',
					'fair-boilerplate'
				) }
			>
				<SettingRow
					label={ __( 'Checkbox', 'fair-boilerplate' ) }
					control={
						<Stack direction="column" gap="sm">
							<CheckboxControl
								label={ __(
									'Send email notifications',
									'fair-boilerplate'
								) }
								defaultChecked
							/>
							<CheckboxControl
								label={ __( 'Keep a log', 'fair-boilerplate' ) }
							/>
						</Stack>
					}
				/>
				<SettingRow
					label={ __( 'Radio group', 'fair-boilerplate' ) }

					control={
						<RadioGroupControl
							label={ __( 'Frequency', 'fair-boilerplate' ) }
							hideLabelFromVision
							defaultValue="daily"
							items={ [
								{
									value: 'daily',
									label: __( 'Daily', 'fair-boilerplate' ),
								},
								{
									value: 'weekly',
									label: __( 'Weekly', 'fair-boilerplate' ),
									description: __(
										'Every Monday at 8:00.',
										'fair-boilerplate'
									),
								},
								{
									value: 'monthly',
									label: __( 'Monthly', 'fair-boilerplate' ),
								},
							] }
						/>
					}
				/>
				<SettingRow
					label={ __( 'Chip select', 'fair-boilerplate' ) }
					stacked
					control={
						<SearchableChipSelectControl
							label={ __( 'Content types', 'fair-boilerplate' ) }
							items={ CONTENT_TYPES }
							defaultValue={ CONTENT_TYPES.slice( 0, 2 ) }
							searchPlaceholder={ __(
								'Search content types',
								'fair-boilerplate'
							) }
						/>
					}
				/>
			</SettingsGroup>
			<SettingsGroup
				title={ __( 'Overlays', 'fair-boilerplate' ) }
				description={ __(
					'Dialog for short tasks, alert dialog before irreversible actions, drawer for details next to a list, tooltip for optional hints.',
					'fair-boilerplate'
				) }
			>
				<SettingRow
					label={ __( 'Dialog', 'fair-boilerplate' ) }
					control={
						<Dialog.Root>
							<Dialog.Trigger
								render={
									<Button variant="outline">
										{ __(
											'Create item',
											'fair-boilerplate'
										) }
									</Button>
								}
							/>
							<Dialog.Popup size="small">
								<Dialog.Header>
									<Dialog.Title>
										{ __(
											'Create item',
											'fair-boilerplate'
										) }
									</Dialog.Title>
									<Dialog.CloseIconButton />
								</Dialog.Header>
								<Dialog.Content>
									<Stack direction="column" gap="md">
										<Dialog.Description>
											{ __(
												'Adds an item to the list.',
												'fair-boilerplate'
											) }
										</Dialog.Description>
										<InputControl
											label={ __(
												'Name',
												'fair-boilerplate'
											) }
											placeholder=""
										/>
										<InputControl
											label={ __(
												'Description',
												'fair-boilerplate'
											) }
											placeholder=""
										/>
									</Stack>
								</Dialog.Content>
								<Dialog.Footer>
									<Dialog.Action variant="minimal">
										{ __( 'Cancel', 'fair-boilerplate' ) }
									</Dialog.Action>
									<Dialog.Action>
										{ __(
											'Create item',
											'fair-boilerplate'
										) }
									</Dialog.Action>
								</Dialog.Footer>
							</Dialog.Popup>
						</Dialog.Root>
					}
				/>
				<SettingRow
					label={ __( 'Alert dialog', 'fair-boilerplate' ) }
					description={ __(
						'Irreversible: focus starts on Cancel.',
						'fair-boilerplate'
					) }
					control={
						<AlertDialog.Root onConfirm={ () => {} }>
							<AlertDialog.Trigger
								render={
									<Button variant="outline" tone="neutral">
										{ __(
											'Delete 3 items',
											'fair-boilerplate'
										) }
									</Button>
								}
							/>
							<AlertDialog.Popup
								intent="irreversible"
								title={ __(
									'Delete 3 items?',
									'fair-boilerplate'
								) }
								description={ __(
									'This cannot be undone.',
									'fair-boilerplate'
								) }
								confirmButtonText={ __(
									'Delete items',
									'fair-boilerplate'
								) }
							/>
						</AlertDialog.Root>
					}
				/>
				<SettingRow
					label={ __( 'Drawer', 'fair-boilerplate' ) }
					description={ __(
						'Opens from the right, for example to edit a row.',
						'fair-boilerplate'
					) }
					control={
						<Drawer.Root swipeDirection="right">
							<Drawer.Trigger
								render={
									<Button variant="outline">
										{ __(
											'Edit item',
											'fair-boilerplate'
										) }
									</Button>
								}
							/>
							<Drawer.Popup size="small">
								<Drawer.Header>
									<Drawer.Title>
										{ __(
											'Edit item',
											'fair-boilerplate'
										) }
									</Drawer.Title>
									<Drawer.CloseIconButton />
								</Drawer.Header>
								<Drawer.Content>
									<Stack direction="column" gap="md">
										<InputControl
											label={ __(
												'Name',
												'fair-boilerplate'
											) }
											defaultValue={ __(
												'First item',
												'fair-boilerplate'
											) }
										/>
										<InputControl
											label={ __(
												'Description',
												'fair-boilerplate'
											) }
											defaultValue={ __(
												'A short description.',
												'fair-boilerplate'
											) }
										/>
									</Stack>
								</Drawer.Content>
								<Drawer.Footer>
									<Drawer.Action>
										{ __(
											'Save changes',
											'fair-boilerplate'
										) }
									</Drawer.Action>
								</Drawer.Footer>
							</Drawer.Popup>
						</Drawer.Root>
					}
				/>
				<SettingRow
					label={ __( 'Tooltip', 'fair-boilerplate' ) }
					control={
						<Tooltip.Root>
							<Tooltip.Trigger
								render={
									<IconButton
										icon={ wpIcons.help }
										label={ __(
											'What does this mean?',
											'fair-boilerplate'
										) }
										variant="minimal"
										tone="neutral"
									/>
								}
							/>
							<Tooltip.Popup>
								{ __(
									'Explains a setting in one sentence.',
									'fair-boilerplate'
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
			title={ __( 'Feedback', 'fair-boilerplate' ) }
			description={ __(
				'Snackbar for the result of an action, skeleton while content loads, empty state with one action.',
				'fair-boilerplate'
			) }
		>
			<SettingRow
				label={ __( 'Snackbar', 'fair-boilerplate' ) }
				control={
					<Button
						variant="outline"
						onClick={ () =>
							createSuccessNotice(
								__( 'Settings saved.', 'fair-boilerplate' ),
								{ type: 'snackbar' }
							)
						}
					>
						{ __( 'Show snackbar', 'fair-boilerplate' ) }
					</Button>
				}
			/>
			<SettingRow
				label={ __( 'Skeleton', 'fair-boilerplate' ) }
				stacked
				control={
					<Stack direction="column" gap="xs">
						<Skeleton className="fair-dev__skeleton" />
						<Skeleton className="fair-dev__skeleton fair-dev__skeleton--short" />
					</Stack>
				}
			/>
			<SettingRow
				label={ __( 'Empty state', 'fair-boilerplate' ) }
				stacked
				control={
					<div className="fair-dev__center">
						<EmptyState.Root>
							<EmptyState.Icon icon={ wpIcons.arrowRight } />
							<EmptyState.Title>
								{ __( 'No items yet', 'fair-boilerplate' ) }
							</EmptyState.Title>
							<EmptyState.Description>
								{ __(
									'Items you create appear here.',
									'fair-boilerplate'
								) }
							</EmptyState.Description>
							<EmptyState.Actions>
								<Button>
									{ __( 'Create item', 'fair-boilerplate' ) }
								</Button>
							</EmptyState.Actions>
						</EmptyState.Root>
					</div>
				}
			/>
		</SettingsGroup>
	);
}
