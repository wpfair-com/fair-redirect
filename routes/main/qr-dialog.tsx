/**
 * QR code of a short link (#62): preview and download as PNG, JPEG (#142) or SVG.
 */
import { download, Select } from '../../src/patterns';
import { useDispatch } from '@wordpress/data';
import { useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';
import { Button, Dialog, Notice, Stack, Text } from '@wordpress/ui';
import type { Redirect } from './api';
import { qrFilename, qrImage, qrSvg } from './qr';

/** File formats: PNG for screens and most programs, JPEG where only that is taken, SVG for print. */
const FORMATS = [
	{ value: 'png', label: 'PNG' },
	{ value: 'jpg', label: 'JPEG' },
	{ value: 'svg', label: 'SVG' },
] as const;
type Format = ( typeof FORMATS )[ number ][ 'value' ];

export function QrDialog( {
	link,
	onClose,
}: {
	link: Redirect | null;
	onClose: () => void;
} ) {
	const { createErrorNotice } = useDispatch( noticesStore );
	const url = link?.source_url ?? '';
	// The label of the row's QR button, kept for closing, when `link` is already gone.
	const label = useRef( '' );
	if ( url ) {
		label.current = sprintf(
			/* translators: %s: short link URL */
			__( 'QR code for %s', 'wpfair-redirect' ),
			url
		);
	}
	// A URL too long for any QR code (thousands of characters) gets a message instead of a code.
	let svg = '';
	try {
		svg = url ? qrSvg( url ) : '';
	} catch {}
	const [ format, setFormat ] = useState< Format >( 'png' );
	const save = async () => {
		const name = qrFilename( link?.source ?? '', format );
		if ( format === 'svg' ) {
			download( name, 'image/svg+xml', svg );
			return;
		}
		const type = format === 'jpg' ? 'image/jpeg' : 'image/png';
		try {
			download( name, type, await qrImage( url, type ) );
		} catch {
			createErrorNotice(
				__(
					'The browser could not create the image. Download the SVG instead.',
					'wpfair-redirect'
				),
				{ type: 'snackbar' }
			);
		}
	};
	return (
		<Dialog.Root
			open={ !! link }
			onOpenChange={ ( next ) => ! next && onClose() }
		>
			<Dialog.Popup
				size="medium"
				// Back to the row's QR button (#181): the list renders its rows anew while the dialog is open,
				// so the button that opened it is gone; from the "…" menu, its item is gone too.
				finalFocus={ () =>
					Array.from(
						document.querySelectorAll< HTMLElement >(
							'button[aria-label]'
						)
					).find(
						( button ) =>
							button.getAttribute( 'aria-label' ) ===
							label.current
					) ?? true
				}
			>
				<Dialog.Header>
					<Dialog.Title>
						{ __( 'QR code', 'wpfair-redirect' ) }
					</Dialog.Title>
					<Dialog.CloseIconButton />
				</Dialog.Header>
				<Dialog.Content>
					<Stack direction="column" gap="lg" className="fair-qr-body">
						<Stack direction="column" gap="md" align="center">
							{ ! svg && (
								<Notice.Root intent="warning">
									<Notice.Description>
										{ __(
											'This short link is too long for a QR code. Choose a shorter name for it.',
											'wpfair-redirect'
										) }
									</Notice.Description>
								</Notice.Root>
							) }
							{ svg && (
								<img
									className="fair-qr"
									src={ `data:image/svg+xml;charset=utf-8,${ encodeURIComponent(
										svg
									) }` }
									alt={ label.current }
								/>
							) }
							<Text variant="body-md" className="fair-code">
								{ url }
							</Text>
						</Stack>
						<Text variant="body-sm" className="fair-muted">
							{ __(
								'Scanning it opens the short link, so every scan counts as a click. SVG stays sharp at any print size.',
								'wpfair-redirect'
							) }
						</Text>
						<Select
							label={ __( 'File format', 'wpfair-redirect' ) }
							items={ [ ...FORMATS ] }
							value={ format }
							onChange={ ( value ) =>
								setFormat( value as Format )
							}
						/>
					</Stack>
				</Dialog.Content>
				<Dialog.Footer>
					<Button
						variant="minimal"
						tone="neutral"
						onClick={ onClose }
					>
						{ __( 'Close', 'wpfair-redirect' ) }
					</Button>
					<Button disabled={ ! svg } onClick={ save }>
						{ __( 'Download QR code', 'wpfair-redirect' ) }
					</Button>
				</Dialog.Footer>
			</Dialog.Popup>
		</Dialog.Root>
	);
}
