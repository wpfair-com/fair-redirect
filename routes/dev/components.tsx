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
	{ value: 'post', label: __( 'Posts', 'wpfair-redirect' ) },
	{ value: 'page', label: __( 'Pages', 'wpfair-redirect' ) },
	{ value: 'attachment', label: __( 'Media', 'wpfair-redirect' ) },
	{ value: 'product', label: __( 'Products', 'wpfair-redirect' ) },
];

export function Components() {
	const [ on, setOn ] = useState( true );
	return (
		<>
			<SettingsGroup
				title={ __( 'Buttons', 'wpfair-redirect' ) }
				description={ __(
					'At most one primary action per area; buttons say verb plus object.',
					'wpfair-redirect'
				) }
			>
				<SettingRow
					label={ __( 'Solid', 'wpfair-redirect' ) }
					description={ __( 'Primary action.', 'wpfair-redirect' ) }
					control={
						<Button>
							{ __( 'Save changes', 'wpfair-redirect' ) }
						</Button>
					}
				/>
				<SettingRow
					label={ __( 'Outline', 'wpfair-redirect' ) }
					description={ __( 'Secondary action.', 'wpfair-redirect' ) }
					control={
						<Button variant="outline">
							{ __( 'Export log', 'wpfair-redirect' ) }
						</Button>
					}
				/>
				<SettingRow
					label={ __( 'Minimal', 'wpfair-redirect' ) }
					description={ __(
						'Quiet action next to a primary one.',
						'wpfair-redirect'
					) }
					control={
						<Button variant="minimal" tone="neutral">
							{ __( 'Discard changes', 'wpfair-redirect' ) }
						</Button>
					}
				/>
				<SettingRow
					label={ __( 'Disabled', 'wpfair-redirect' ) }
					description={ __(
						'Say why it is disabled next to it.',
						'wpfair-redirect'
					) }
					control={
						<Button disabled>
							{ __( 'Save changes', 'wpfair-redirect' ) }
						</Button>
					}
				/>
				<SettingRow
					label={ __( 'Destructive', 'wpfair-redirect' ) }
					description={ __(
						'Deletes or resets data; always behind a confirmation.',
						'wpfair-redirect'
					) }
					control={
						<Button className="fair-button-destructive">
							{ __( 'Delete log', 'wpfair-redirect' ) }
						</Button>
					}
				/>
			</SettingsGroup>
			<SettingsGroup
				title={ __( 'Badges', 'wpfair-redirect' ) }
				description={ __(
					'States, at most 2 in the header.',
					'wpfair-redirect'
				) }
			>
				<SettingRow
					label={ __( 'Intents', 'wpfair-redirect' ) }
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
				title={ __( 'Notices', 'wpfair-redirect' ) }
				description={ __(
					'Lasting states; one action per notice.',
					'wpfair-redirect'
				) }
			>
				<Stack direction="column" gap="md">
					<Notice.Root intent="info">
						<Notice.Title>
							{ __( 'Test mode is on.', 'wpfair-redirect' ) }
						</Notice.Title>
					</Notice.Root>
					<Notice.Root intent="success">
						<Notice.Title>
							{ __( 'Import finished.', 'wpfair-redirect' ) }
						</Notice.Title>
					</Notice.Root>
					<Notice.Root intent="warning">
						<Notice.Title>
							{ __(
								'3 items need your attention.',
								'wpfair-redirect'
							) }
						</Notice.Title>
					</Notice.Root>
					<Notice.Root intent="error">
						<Notice.Title>
							{ __(
								'The log could not be saved.',
								'wpfair-redirect'
							) }
						</Notice.Title>
					</Notice.Root>
				</Stack>
			</Panel>
			<SettingsGroup title={ __( 'Form controls', 'wpfair-redirect' ) }>
				<SettingRow
					label={ __( 'Switch', 'wpfair-redirect' ) }
					description={ __(
						'On or off, takes effect after saving.',
						'wpfair-redirect'
					) }
					control={
						<SwitchControl
							label={ __( 'Switch', 'wpfair-redirect' ) }
							hideLabelFromVision
							checked={ on }
							onCheckedChange={ setOn }
						/>
					}
				/>
				<SettingRow
					label={ __( 'Input', 'wpfair-redirect' ) }
					description={ __(
						'Short text or a number.',
						'wpfair-redirect'
					) }
					control={
						<InputControl
							label={ __( 'Input', 'wpfair-redirect' ) }
							hideLabelFromVision
							defaultValue="https://"
						/>
					}
				/>
				<SettingRow
					label={ __( 'Input with error', 'wpfair-redirect' ) }
					description={ __(
						'The row says what is wrong and what to enter.',
						'wpfair-redirect'
					) }
					error={ __(
						'Enter a URL that starts with https://.',
						'wpfair-redirect'
					) }
					control={
						<InputControl
							label={ __(
								'Input with error',
								'wpfair-redirect'
							) }
							hideLabelFromVision
							aria-invalid
							defaultValue="example.com"
						/>
					}
				/>
			</SettingsGroup>
			<SettingsGroup title={ __( 'Links', 'wpfair-redirect' ) }>
				<SettingRow
					label={ __( 'Brand', 'wpfair-redirect' ) }
					description={ __( 'Links in text.', 'wpfair-redirect' ) }
					control={
						<Link href="https://wordpress.org/">WordPress.org</Link>
					}
				/>
				<SettingRow
					label={ __( 'New tab', 'wpfair-redirect' ) }
					description={ __(
						'Shows an arrow and tells screen readers.',
						'wpfair-redirect'
					) }
					control={
						<Link href="https://wordpress.org/" openInNewTab>
							WordPress.org
						</Link>
					}
				/>
			</SettingsGroup>
			<SettingsGroup
				title={ __( 'Menu', 'wpfair-redirect' ) }
				description={ __(
					'Three or more secondary actions of a row or card; one action stays a button.',
					'wpfair-redirect'
				) }
			>
				<SettingRow
					label={ __( 'More actions', 'wpfair-redirect' ) }
					control={
						<Menu.Root>
							<Menu.Trigger
								render={
									<IconButton
										icon={ wpIcons.moreVertical }
										label={ __(
											'More actions',
											'wpfair-redirect'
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
										{ __( 'Edit', 'wpfair-redirect' ) }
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
										{ __( 'Duplicate', 'wpfair-redirect' ) }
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
										{ __( 'Delete', 'wpfair-redirect' ) }
									</Menu.ItemLabel>
								</Menu.Item>
							</Menu.Popup>
						</Menu.Root>
					}
				/>
			</SettingsGroup>
			<SettingsGroup
				title={ __( 'Choices', 'wpfair-redirect' ) }
				description={ __(
					'Checkbox for independent yes or no, radio for 2 to 5 exclusive options, chips for several items from a list.',
					'wpfair-redirect'
				) }
			>
				<SettingRow
					label={ __( 'Checkbox', 'wpfair-redirect' ) }
					control={
						<Stack direction="column" gap="sm">
							<CheckboxControl
								label={ __(
									'Send email notifications',
									'wpfair-redirect'
								) }
								defaultChecked
							/>
							<CheckboxControl
								label={ __( 'Keep a log', 'wpfair-redirect' ) }
							/>
						</Stack>
					}
				/>
				<SettingRow
					label={ __( 'Radio group', 'wpfair-redirect' ) }

					control={
						<RadioGroupControl
							label={ __( 'Frequency', 'wpfair-redirect' ) }
							hideLabelFromVision
							defaultValue="daily"
							items={ [
								{
									value: 'daily',
									label: __( 'Daily', 'wpfair-redirect' ),
								},
								{
									value: 'weekly',
									label: __( 'Weekly', 'wpfair-redirect' ),
									description: __(
										'Every Monday at 8:00.',
										'wpfair-redirect'
									),
								},
								{
									value: 'monthly',
									label: __( 'Monthly', 'wpfair-redirect' ),
								},
							] }
						/>
					}
				/>
				<SettingRow
					label={ __( 'Chip select', 'wpfair-redirect' ) }
					stacked
					control={
						<SearchableChipSelectControl
							label={ __( 'Content types', 'wpfair-redirect' ) }
							items={ CONTENT_TYPES }
							defaultValue={ CONTENT_TYPES.slice( 0, 2 ) }
							searchPlaceholder={ __(
								'Search content types',
								'wpfair-redirect'
							) }
						/>
					}
				/>
			</SettingsGroup>
			<SettingsGroup
				title={ __( 'Overlays', 'wpfair-redirect' ) }
				description={ __(
					'Dialog for short tasks, alert dialog before irreversible actions, drawer for details next to a list, tooltip for optional hints.',
					'wpfair-redirect'
				) }
			>
				<SettingRow
					label={ __( 'Dialog', 'wpfair-redirect' ) }
					control={
						<Dialog.Root>
							<Dialog.Trigger
								render={
									<Button variant="outline">
										{ __(
											'Create item',
											'wpfair-redirect'
										) }
									</Button>
								}
							/>
							<Dialog.Popup size="small">
								<Dialog.Header>
									<Dialog.Title>
										{ __(
											'Create item',
											'wpfair-redirect'
										) }
									</Dialog.Title>
									<Dialog.CloseIconButton />
								</Dialog.Header>
								<Dialog.Content>
									<Stack direction="column" gap="md">
										<Dialog.Description>
											{ __(
												'Adds an item to the list.',
												'wpfair-redirect'
											) }
										</Dialog.Description>
										<InputControl
											label={ __(
												'Name',
												'wpfair-redirect'
											) }
											placeholder=""
										/>
										<InputControl
											label={ __(
												'Description',
												'wpfair-redirect'
											) }
											placeholder=""
										/>
									</Stack>
								</Dialog.Content>
								<Dialog.Footer>
									<Dialog.Action variant="minimal">
										{ __( 'Cancel', 'wpfair-redirect' ) }
									</Dialog.Action>
									<Dialog.Action>
										{ __(
											'Create item',
											'wpfair-redirect'
										) }
									</Dialog.Action>
								</Dialog.Footer>
							</Dialog.Popup>
						</Dialog.Root>
					}
				/>
				<SettingRow
					label={ __( 'Alert dialog', 'wpfair-redirect' ) }
					description={ __(
						'Irreversible: focus starts on Cancel.',
						'wpfair-redirect'
					) }
					control={
						<AlertDialog.Root onConfirm={ () => {} }>
							<AlertDialog.Trigger
								render={
									<Button variant="outline" tone="neutral">
										{ __(
											'Delete 3 items',
											'wpfair-redirect'
										) }
									</Button>
								}
							/>
							<AlertDialog.Popup
								intent="irreversible"
								title={ __(
									'Delete 3 items?',
									'wpfair-redirect'
								) }
								description={ __(
									'This cannot be undone.',
									'wpfair-redirect'
								) }
								confirmButtonText={ __(
									'Delete items',
									'wpfair-redirect'
								) }
							/>
						</AlertDialog.Root>
					}
				/>
				<SettingRow
					label={ __( 'Drawer', 'wpfair-redirect' ) }
					description={ __(
						'Opens from the right, for example to edit a row.',
						'wpfair-redirect'
					) }
					control={
						<Drawer.Root swipeDirection="right">
							<Drawer.Trigger
								render={
									<Button variant="outline">
										{ __( 'Edit item', 'wpfair-redirect' ) }
									</Button>
								}
							/>
							<Drawer.Popup size="small">
								<Drawer.Header>
									<Drawer.Title>
										{ __( 'Edit item', 'wpfair-redirect' ) }
									</Drawer.Title>
									<Drawer.CloseIconButton />
								</Drawer.Header>
								<Drawer.Content>
									<Stack direction="column" gap="md">
										<InputControl
											label={ __(
												'Name',
												'wpfair-redirect'
											) }
											defaultValue={ __(
												'First item',
												'wpfair-redirect'
											) }
										/>
										<InputControl
											label={ __(
												'Description',
												'wpfair-redirect'
											) }
											defaultValue={ __(
												'A short description.',
												'wpfair-redirect'
											) }
										/>
									</Stack>
								</Drawer.Content>
								<Drawer.Footer>
									<Drawer.Action>
										{ __(
											'Save changes',
											'wpfair-redirect'
										) }
									</Drawer.Action>
								</Drawer.Footer>
							</Drawer.Popup>
						</Drawer.Root>
					}
				/>
				<SettingRow
					label={ __( 'Tooltip', 'wpfair-redirect' ) }
					control={
						<Tooltip.Root>
							<Tooltip.Trigger
								render={
									<IconButton
										icon={ wpIcons.help }
										label={ __(
											'What does this mean?',
											'wpfair-redirect'
										) }
										variant="minimal"
										tone="neutral"
									/>
								}
							/>
							<Tooltip.Popup>
								{ __(
									'Explains a setting in one sentence.',
									'wpfair-redirect'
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
			title={ __( 'Feedback', 'wpfair-redirect' ) }
			description={ __(
				'Snackbar for the result of an action, skeleton while content loads, empty state with one action.',
				'wpfair-redirect'
			) }
		>
			<SettingRow
				label={ __( 'Snackbar', 'wpfair-redirect' ) }
				control={
					<Button
						variant="outline"
						onClick={ () =>
							createSuccessNotice(
								__( 'Settings saved.', 'wpfair-redirect' ),
								{ type: 'snackbar' }
							)
						}
					>
						{ __( 'Show snackbar', 'wpfair-redirect' ) }
					</Button>
				}
			/>
			<SettingRow
				label={ __( 'Skeleton', 'wpfair-redirect' ) }
				stacked
				control={
					<Stack direction="column" gap="xs">
						<Skeleton className="fair-dev__skeleton" />
						<Skeleton className="fair-dev__skeleton fair-dev__skeleton--short" />
					</Stack>
				}
			/>
			<SettingRow
				label={ __( 'Empty state', 'wpfair-redirect' ) }
				stacked
				control={
					<div className="fair-dev__center">
						<EmptyState.Root>
							<EmptyState.Icon icon={ wpIcons.arrowRight } />
							<EmptyState.Title>
								{ __( 'No items yet', 'wpfair-redirect' ) }
							</EmptyState.Title>
							<EmptyState.Description>
								{ __(
									'Items you create appear here.',
									'wpfair-redirect'
								) }
							</EmptyState.Description>
							<EmptyState.Actions>
								<Button>
									{ __( 'Create item', 'wpfair-redirect' ) }
								</Button>
							</EmptyState.Actions>
						</EmptyState.Root>
					</div>
				}
			/>
		</SettingsGroup>
	);
}
