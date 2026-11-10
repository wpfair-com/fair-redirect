/**
 * QR code of a short link (#62): preview and download as SVG or PNG.
 */
import { download } from '../../src/patterns';
import { useDispatch } from '@wordpress/data';
import { __, sprintf } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';
import { Button, Dialog, Notice, Stack, Text } from '@wordpress/ui';
import type { Redirect } from './api';
import { qrFilename, qrPng, qrSvg } from './qr';

export function QrDialog( {
	link,
	onClose,
}: {
	link: Redirect | null;
	onClose: () => void;
} ) {
	const { createErrorNotice } = useDispatch( noticesStore );
	const url = link?.source_url ?? '';
	// A URL too long for any QR code (thousands of characters) gets a message instead of a code.
	let svg = '';
	try {
		svg = url ? qrSvg( url ) : '';
	} catch {}
	const png = async () => {
		try {
			download(
				qrFilename( link?.source ?? '', 'png' ),
				'image/png',
				await qrPng( url )
			);
		} catch {
			createErrorNotice(
				__(
					'The browser could not create the PNG. Download the SVG instead.',
					'fair-redirect'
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
			<Dialog.Popup size="medium">
				<Dialog.Header>
					<Dialog.Title>
						{ __( 'QR code', 'fair-redirect' ) }
					</Dialog.Title>
					<Dialog.CloseIconButton />
				</Dialog.Header>
				<Dialog.Content>
					<Stack direction="column" gap="md" align="center">
						{ ! svg && (
							<Notice.Root intent="warning">
								<Notice.Description>
									{ __(
										'This short link is too long for a QR code. Choose a shorter name for it.',
										'fair-redirect'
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
								alt={ sprintf(
									/* translators: %s: short link URL */
									__( 'QR code for %s', 'fair-redirect' ),
									url
								) }
							/>
						) }
						<Text variant="body-md" className="fair-code">
							{ url }
						</Text>
						<Text variant="body-sm" className="fair-muted">
							{ __(
								'Scanning it opens the short link, so every scan counts as a click. SVG stays sharp at any print size.',
								'fair-redirect'
							) }
						</Text>
					</Stack>
				</Dialog.Content>
				<Dialog.Footer>
					<Button
						variant="minimal"
						tone="neutral"
						onClick={ onClose }
					>
						{ __( 'Close', 'fair-redirect' ) }
					</Button>
					<Button
						variant="outline"
						disabled={ ! svg }
						onClick={ png }
					>
						{ __( 'Download PNG', 'fair-redirect' ) }
					</Button>
					<Button
						disabled={ ! svg }
						onClick={ () =>
							download(
								qrFilename( link?.source ?? '', 'svg' ),
								'image/svg+xml',
								svg
							)
						}
					>
						{ __( 'Download SVG', 'fair-redirect' ) }
					</Button>
				</Dialog.Footer>
			</Dialog.Popup>
		</Dialog.Root>
	);
}
