/**
 * Confirmations for destructive actions (design.md): ConfirmDialog, useConfirmAction for DataViews rows,
 * DangerZone and DangerAction. Built on the AlertDialog, which brings focus trap,
 * loading state for async confirms and error display (`@wordpress/ui`).
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { AlertDialog, Button, InputControl } from '@wordpress/ui';
import type { ReactNode } from 'react';
import { SettingRow, SettingsGroup } from './core';

type ConfirmResult = void | { close?: boolean; error?: string };

export type ConfirmDialogProps = {
	open: boolean;
	onOpenChange: ( open: boolean ) => void;
	title: string;
	/** The consequence in one sentence, with counts where possible ("Deletes 1,284 rows."). */
	description?: string;
	confirmLabel: string;
	/** Label of the button that closes without acting; "Cancel" by default. */
	cancelLabel?: string;
	/** Red and focus on Cancel; for everything that deletes or overwrites data. */
	irreversible?: boolean;
	/** Word to type when data is lost (design.md: type-to-confirm). */
	confirmWord?: string;
	/** May be async. Return `{ close: false, error }` to keep the dialog open with a message. */
	onConfirm: () => ConfirmResult | Promise< ConfirmResult >;
	/** Extra content, e.g. a switch "Export first". */
	children?: ReactNode;
};

/** Controlled confirmation dialog; open it from a menu, a row action or a button. */
export function ConfirmDialog( {
	open,
	onOpenChange,
	title,
	description,
	confirmLabel,
	cancelLabel,
	irreversible,
	confirmWord,
	onConfirm,
	children,
}: ConfirmDialogProps ) {
	const [ typed, setTyped ] = useState( '' );
	return (
		<AlertDialog.Root
			open={ open }
			onOpenChange={ ( next: boolean ) => {
				setTyped( '' );
				onOpenChange( next );
			} }
			onConfirm={ async () => {
				// Any case: field labels may show in capitals, and DELETE as read is what the user means.
				// toLowerCase, not toLocaleLowerCase: a Turkish browser would turn ELIMINA into "elımına".
				if (
					confirmWord &&
					typed.trim().toLowerCase() !==
						confirmWord.trim().toLowerCase()
				) {
					return {
						close: false,
						error: sprintf(
							/* translators: %s: word to type */
							__( 'Type %s to confirm.', 'wpfair-redirect' ),
							confirmWord
						),
					};
				}
				try {
					return await onConfirm();
				} catch {
					return {
						close: false,
						error: __(
							'The action could not be completed. Try again.',
							'wpfair-redirect'
						),
					};
				}
			} }
		>
			<AlertDialog.Popup
				intent={ irreversible ? 'irreversible' : 'default' }
				title={ title }
				description={ description }
				confirmButtonText={ confirmLabel }
				cancelButtonText={
					cancelLabel ?? __( 'Cancel', 'wpfair-redirect' )
				}
			>
				{ children && (
					<div className="fair-confirm-extra">{ children }</div>
				) }
				{ confirmWord && (
					<InputControl
						// The word in quotes and as it is typed, not in the capitals of a field label (#135).
						label={ sprintf(
							/* translators: %s: word to type; keep the quotation marks of your language around it */
							__( 'Type “%s” to confirm', 'wpfair-redirect' ),
							confirmWord
						) }
						value={ typed }
						onValueChange={ setTyped }
						autoComplete="off"
						className="fair-confirm-word"
					/>
				) }
			</AlertDialog.Popup>
		</AlertDialog.Root>
	);
}

/**
 * DataViews action with a confirmation. Returns the `action` for DataViews `actions` and the `element`
 * to render somewhere on the page; the action uses `callback`, so no second modal sits inside the dialog.
 */
export function useConfirmAction< Item >(
	action: {
		id: string;
		label: string;
		icon?: unknown;
		isDestructive?: boolean;
		supportsBulk?: boolean;
		isEligible?: ( item: Item ) => boolean;
	},
	dialog: (
		items: Item[]
	) => Omit< ConfirmDialogProps, 'open' | 'onOpenChange' >
) {
	const [ items, setItems ] = useState< Item[] | null >( null );
	const props = items ? dialog( items ) : null;
	return {
		action: {
			...action,
			callback: ( selected: Item[] ) => setItems( selected ),
		},
		element: props && (
			<ConfirmDialog
				{ ...props }
				open
				onOpenChange={ ( open ) => ! open && setItems( null ) }
			/>
		),
	};
}

/** The last block of a settings tab (design.md). Holds DangerAction rows and switches that lead to data loss. */
export function DangerZone( {
	title = __( 'Danger zone', 'wpfair-redirect' ),
	description,
	children,
}: {
	title?: string;
	/** What holds for every action of the block, such as what happens while the plugin is deactivated. */
	description?: string;
	children: ReactNode;
} ) {
	// A fixed anchor, so a link can jump here: `?tab=settings#danger-zone`.
	return (
		<SettingsGroup
			id="danger-zone"
			title={ title }
			description={ description }
		>
			{ children }
		</SettingsGroup>
	);
}

/** One destructive action: what it does, a red button, and a confirmation with its consequence. */
export function DangerAction( {
	title,
	description,
	actionLabel,
	consequence,
	confirmWord,
	onConfirm,
	children,
}: {
	title: string;
	description?: string;
	actionLabel: string;
	/** Shown in the dialog; defaults to "This cannot be undone." */
	consequence?: string;
	confirmWord?: string;
	onConfirm: () => ConfirmResult | Promise< ConfirmResult >;
	/** Extra dialog content, e.g. an export switch. */
	children?: ReactNode;
} ) {
	const [ open, setOpen ] = useState( false );
	return (
		<>
			<SettingRow
				label={ title }
				description={ description }
				control={
					<Button
						className="fair-button-destructive"
						onClick={ () => setOpen( true ) }
					>
						{ actionLabel }
					</Button>
				}
			/>
			<ConfirmDialog
				open={ open }
				onOpenChange={ setOpen }
				irreversible
				title={ sprintf(
					/* translators: %s: action title */
					__( '%s?', 'wpfair-redirect' ),
					title
				) }
				description={
					consequence ??
					__( 'This cannot be undone.', 'wpfair-redirect' )
				}
				confirmLabel={ actionLabel }
				confirmWord={ confirmWord }
				onConfirm={ onConfirm }
			>
				{ children }
			</ConfirmDialog>
		</>
	);
}
