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
	{ value: 'post', label: __( 'Posts', 'fair-redirect' ) },
	{ value: 'page', label: __( 'Pages', 'fair-redirect' ) },
	{ value: 'attachment', label: __( 'Media', 'fair-redirect' ) },
	{ value: 'product', label: __( 'Products', 'fair-redirect' ) },
];

export function Components() {
	const [ on, setOn ] = useState( true );
	return (
		<>
			<SettingsGroup
				title={ __( 'Buttons', 'fair-redirect' ) }
				description={ __(
					'At most one primary action per area; buttons say verb plus object.',
					'fair-redirect'
				) }
			>
				<SettingRow
					label={ __( 'Solid', 'fair-redirect' ) }
					description={ __( 'Primary action.', 'fair-redirect' ) }
					control={
						<Button>
							{ __( 'Save changes', 'fair-redirect' ) }
						</Button>
					}
				/>
				<SettingRow
					label={ __( 'Outline', 'fair-redirect' ) }
					description={ __( 'Secondary action.', 'fair-redirect' ) }
					control={
						<Button variant="outline">
							{ __( 'Export log', 'fair-redirect' ) }
						</Button>
					}
				/>
				<SettingRow
					label={ __( 'Minimal', 'fair-redirect' ) }
					description={ __(
						'Quiet action next to a primary one.',
						'fair-redirect'
					) }
					control={
						<Button variant="minimal" tone="neutral">
							{ __( 'Discard changes', 'fair-redirect' ) }
						</Button>
					}
				/>
				<SettingRow
					label={ __( 'Disabled', 'fair-redirect' ) }
					description={ __(
						'Say why it is disabled next to it.',
						'fair-redirect'
					) }
					control={
						<Button disabled>
							{ __( 'Save changes', 'fair-redirect' ) }
						</Button>
					}
				/>
				<SettingRow
					label={ __( 'Destructive', 'fair-redirect' ) }
					description={ __(
						'Deletes or resets data; always behind a confirmation.',
						'fair-redirect'
					) }
					control={
						<Button className="fair-button-destructive">
							{ __( 'Delete log', 'fair-redirect' ) }
						</Button>
					}
				/>
			</SettingsGroup>
			<SettingsGroup
				title={ __( 'Badges', 'fair-redirect' ) }
				description={ __(
					'States, at most 2 in the header.',
					'fair-redirect'
				) }
			>
				<SettingRow
					label={ __( 'Intents', 'fair-redirect' ) }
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
				title={ __( 'Notices', 'fair-redirect' ) }
				description={ __(
					'Lasting states; one action per notice.',
					'fair-redirect'
				) }
			>
				<Stack direction="column" gap="md">
					<Notice.Root intent="info">
						<Notice.Title>
							{ __( 'Test mode is on.', 'fair-redirect' ) }
						</Notice.Title>
					</Notice.Root>
					<Notice.Root intent="success">
						<Notice.Title>
							{ __( 'Import finished.', 'fair-redirect' ) }
						</Notice.Title>
					</Notice.Root>
					<Notice.Root intent="warning">
						<Notice.Title>
							{ __(
								'3 items need your attention.',
								'fair-redirect'
							) }
						</Notice.Title>
					</Notice.Root>
					<Notice.Root intent="error">
						<Notice.Title>
							{ __(
								'The log could not be saved.',
								'fair-redirect'
							) }
						</Notice.Title>
					</Notice.Root>
				</Stack>
			</Panel>
			<SettingsGroup title={ __( 'Form controls', 'fair-redirect' ) }>
				<SettingRow
					label={ __( 'Switch', 'fair-redirect' ) }
					description={ __(
						'On or off, takes effect after saving.',
						'fair-redirect'
					) }
					control={
						<SwitchControl
							label={ __( 'Switch', 'fair-redirect' ) }
							hideLabelFromVision
							checked={ on }
							onCheckedChange={ setOn }
						/>
					}
				/>
				<SettingRow
					label={ __( 'Input', 'fair-redirect' ) }
					description={ __(
						'Short text or a number.',
						'fair-redirect'
					) }
					control={
						<InputControl
							label={ __( 'Input', 'fair-redirect' ) }
							hideLabelFromVision
							defaultValue="https://"
						/>
					}
				/>
				<SettingRow
					label={ __( 'Input with error', 'fair-redirect' ) }
					description={ __(
						'The row says what is wrong and what to enter.',
						'fair-redirect'
					) }
					error={ __(
						'Enter a URL that starts with https://.',
						'fair-redirect'
					) }
					control={
						<InputControl
							label={ __( 'Input with error', 'fair-redirect' ) }
							hideLabelFromVision
							aria-invalid
							defaultValue="example.com"
						/>
					}
				/>
			</SettingsGroup>
			<SettingsGroup title={ __( 'Links', 'fair-redirect' ) }>
				<SettingRow
					label={ __( 'Brand', 'fair-redirect' ) }
					description={ __( 'Links in text.', 'fair-redirect' ) }
					control={
						<Link href="https://wordpress.org/">WordPress.org</Link>
					}
				/>
				<SettingRow
					label={ __( 'New tab', 'fair-redirect' ) }
					description={ __(
						'Shows an arrow and tells screen readers.',
						'fair-redirect'
					) }
					control={
						<Link href="https://wordpress.org/" openInNewTab>
							WordPress.org
						</Link>
					}
				/>
			</SettingsGroup>
			<SettingsGroup
				title={ __( 'Menu', 'fair-redirect' ) }
				description={ __(
					'Three or more secondary actions of a row or card; one action stays a button.',
					'fair-redirect'
				) }
			>
				<SettingRow
					label={ __( 'More actions', 'fair-redirect' ) }
					control={
						<Menu.Root>
							<Menu.Trigger
								render={
									<IconButton
										icon={ wpIcons.moreVertical }
										label={ __(
											'More actions',
											'fair-redirect'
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
										{ __( 'Edit', 'fair-redirect' ) }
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
										{ __( 'Duplicate', 'fair-redirect' ) }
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
										{ __( 'Delete', 'fair-redirect' ) }
									</Menu.ItemLabel>
								</Menu.Item>
							</Menu.Popup>
						</Menu.Root>
					}
				/>
			</SettingsGroup>
			<SettingsGroup
				title={ __( 'Choices', 'fair-redirect' ) }
				description={ __(
					'Checkbox for independent yes or no, radio for 2 to 5 exclusive options, chips for several items from a list.',
					'fair-redirect'
				) }
			>
				<SettingRow
					label={ __( 'Checkbox', 'fair-redirect' ) }
					control={
						<Stack direction="column" gap="sm">
							<CheckboxControl
								label={ __(
									'Send email notifications',
									'fair-redirect'
								) }
								defaultChecked
							/>
							<CheckboxControl
								label={ __( 'Keep a log', 'fair-redirect' ) }
							/>
						</Stack>
					}
				/>
				<SettingRow
					label={ __( 'Radio group', 'fair-redirect' ) }

					control={
						<RadioGroupControl
							label={ __( 'Frequency', 'fair-redirect' ) }
							hideLabelFromVision
							defaultValue="daily"
							items={ [
								{
									value: 'daily',
									label: __( 'Daily', 'fair-redirect' ),
								},
								{
									value: 'weekly',
									label: __( 'Weekly', 'fair-redirect' ),
									description: __(
										'Every Monday at 8:00.',
										'fair-redirect'
									),
								},
								{
									value: 'monthly',
									label: __( 'Monthly', 'fair-redirect' ),
								},
							] }
						/>
					}
				/>
				<SettingRow
					label={ __( 'Chip select', 'fair-redirect' ) }
					stacked
					control={
						<SearchableChipSelectControl
							label={ __( 'Content types', 'fair-redirect' ) }
							items={ CONTENT_TYPES }
							defaultValue={ CONTENT_TYPES.slice( 0, 2 ) }
							searchPlaceholder={ __(
								'Search content types',
								'fair-redirect'
							) }
						/>
					}
				/>
			</SettingsGroup>
			<SettingsGroup
				title={ __( 'Overlays', 'fair-redirect' ) }
				description={ __(
					'Dialog for short tasks, alert dialog before irreversible actions, drawer for details next to a list, tooltip for optional hints.',
					'fair-redirect'
				) }
			>
				<SettingRow
					label={ __( 'Dialog', 'fair-redirect' ) }
					control={
						<Dialog.Root>
							<Dialog.Trigger
								render={
									<Button variant="outline">
										{ __( 'Create item', 'fair-redirect' ) }
									</Button>
								}
							/>
							<Dialog.Popup size="small">
								<Dialog.Header>
									<Dialog.Title>
										{ __( 'Create item', 'fair-redirect' ) }
									</Dialog.Title>
									<Dialog.CloseIconButton />
								</Dialog.Header>
								<Dialog.Content>
									<Stack direction="column" gap="md">
										<Dialog.Description>
											{ __(
												'Adds an item to the list.',
												'fair-redirect'
											) }
										</Dialog.Description>
										<InputControl
											label={ __(
												'Name',
												'fair-redirect'
											) }
											placeholder=""
										/>
										<InputControl
											label={ __(
												'Description',
												'fair-redirect'
											) }
											placeholder=""
										/>
									</Stack>
								</Dialog.Content>
								<Dialog.Footer>
									<Dialog.Action variant="minimal">
										{ __( 'Cancel', 'fair-redirect' ) }
									</Dialog.Action>
									<Dialog.Action>
										{ __( 'Create item', 'fair-redirect' ) }
									</Dialog.Action>
								</Dialog.Footer>
							</Dialog.Popup>
						</Dialog.Root>
					}
				/>
				<SettingRow
					label={ __( 'Alert dialog', 'fair-redirect' ) }
					description={ __(
						'Irreversible: focus starts on Cancel.',
						'fair-redirect'
					) }
					control={
						<AlertDialog.Root onConfirm={ () => {} }>
							<AlertDialog.Trigger
								render={
									<Button variant="outline" tone="neutral">
										{ __(
											'Delete 3 items',
											'fair-redirect'
										) }
									</Button>
								}
							/>
							<AlertDialog.Popup
								intent="irreversible"
								title={ __(
									'Delete 3 items?',
									'fair-redirect'
								) }
								description={ __(
									'This cannot be undone.',
									'fair-redirect'
								) }
								confirmButtonText={ __(
									'Delete items',
									'fair-redirect'
								) }
							/>
						</AlertDialog.Root>
					}
				/>
				<SettingRow
					label={ __( 'Drawer', 'fair-redirect' ) }
					description={ __(
						'Opens from the right, for example to edit a row.',
						'fair-redirect'
					) }
					control={
						<Drawer.Root swipeDirection="right">
							<Drawer.Trigger
								render={
									<Button variant="outline">
										{ __( 'Edit item', 'fair-redirect' ) }
									</Button>
								}
							/>
							<Drawer.Popup size="small">
								<Drawer.Header>
									<Drawer.Title>
										{ __( 'Edit item', 'fair-redirect' ) }
									</Drawer.Title>
									<Drawer.CloseIconButton />
								</Drawer.Header>
								<Drawer.Content>
									<Stack direction="column" gap="md">
										<InputControl
											label={ __(
												'Name',
												'fair-redirect'
											) }
											defaultValue={ __(
												'First item',
												'fair-redirect'
											) }
										/>
										<InputControl
											label={ __(
												'Description',
												'fair-redirect'
											) }
											defaultValue={ __(
												'A short description.',
												'fair-redirect'
											) }
										/>
									</Stack>
								</Drawer.Content>
								<Drawer.Footer>
									<Drawer.Action>
										{ __(
											'Save changes',
											'fair-redirect'
										) }
									</Drawer.Action>
								</Drawer.Footer>
							</Drawer.Popup>
						</Drawer.Root>
					}
				/>
				<SettingRow
					label={ __( 'Tooltip', 'fair-redirect' ) }
					control={
						<Tooltip.Root>
							<Tooltip.Trigger
								render={
									<IconButton
										icon={ wpIcons.help }
										label={ __(
											'What does this mean?',
											'fair-redirect'
										) }
										variant="minimal"
										tone="neutral"
									/>
								}
							/>
							<Tooltip.Popup>
								{ __(
									'Explains a setting in one sentence.',
									'fair-redirect'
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
			title={ __( 'Feedback', 'fair-redirect' ) }
			description={ __(
				'Snackbar for the result of an action, skeleton while content loads, empty state with one action.',
				'fair-redirect'
			) }
		>
			<SettingRow
				label={ __( 'Snackbar', 'fair-redirect' ) }
				control={
					<Button
						variant="outline"
						onClick={ () =>
							createSuccessNotice(
								__( 'Settings saved.', 'fair-redirect' ),
								{ type: 'snackbar' }
							)
						}
					>
						{ __( 'Show snackbar', 'fair-redirect' ) }
					</Button>
				}
			/>
			<SettingRow
				label={ __( 'Skeleton', 'fair-redirect' ) }
				stacked
				control={
					<Stack direction="column" gap="xs">
						<Skeleton className="fair-dev__skeleton" />
						<Skeleton className="fair-dev__skeleton fair-dev__skeleton--short" />
					</Stack>
				}
			/>
			<SettingRow
				label={ __( 'Empty state', 'fair-redirect' ) }
				stacked
				control={
					<div className="fair-dev__center">
						<EmptyState.Root>
							<EmptyState.Icon icon={ wpIcons.arrowRight } />
							<EmptyState.Title>
								{ __( 'No items yet', 'fair-redirect' ) }
							</EmptyState.Title>
							<EmptyState.Description>
								{ __(
									'Items you create appear here.',
									'fair-redirect'
								) }
							</EmptyState.Description>
							<EmptyState.Actions>
								<Button>
									{ __( 'Create item', 'fair-redirect' ) }
								</Button>
							</EmptyState.Actions>
						</EmptyState.Root>
					</div>
				}
			/>
		</SettingsGroup>
	);
}
