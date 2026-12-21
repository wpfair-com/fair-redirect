/**
 * Export of chosen redirects as rules for the web server (#45): Apache or Nginx, the rules to copy or
 * download, and every redirect the rules leave out with the reason (src/import/class-exporter.php).
 */
import { useDispatch } from '@wordpress/data';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';
import {
	Button,
	Dialog,
	Notice,
	RadioGroupControl,
	Stack,
	Text,
	TextareaControl,
} from '@wordpress/ui';
import {
	download,
	errorMessage,
	formatNumber,
	SkeletonBlock,
} from '../../src/patterns';
import { api } from './api';
import type { ExportFile } from './api';

const FORMATS = [
	{ value: 'htaccess', label: __( 'Apache (.htaccess)', 'wpfair-redirect' ) },
	{ value: 'nginx', label: __( 'Nginx', 'wpfair-redirect' ) },
];

export function ServerExport( {
	ids,
	onClose,
}: {
	/** The chosen redirects; the dialog is open while there are any. */
	ids: number[];
	onClose: () => void;
} ) {
	const { createSuccessNotice, createErrorNotice } =
		useDispatch( noticesStore );
	const [ format, setFormat ] = useState( 'htaccess' );
	const [ file, setFile ] = useState< ExportFile | null >( null );
	const [ error, setError ] = useState( '' );
	const open = ids.length > 0;

	useEffect( () => {
		if ( ! open ) {
			return;
		}
		setFile( null );
		setError( '' );
		// A slower answer for an earlier choice must not replace the current one.
		let current = true;
		api.export( format, ids ).then(
			( result ) => current && setFile( result ),
			( e ) => current && setError( errorMessage( e ) )
		);
		return () => {
			current = false;
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps -- reload when the choice changes.
	}, [ open, format, ids.join( ',' ) ] );

	const copy = async () => {
		try {
			await window.navigator.clipboard.writeText( file?.content ?? '' );
			createSuccessNotice( __( 'Rules copied.', 'wpfair-redirect' ), {
				type: 'snackbar',
			} );
		} catch {
			createErrorNotice(
				__(
					'The browser did not allow copying. Select the rules and copy them by hand.',
					'wpfair-redirect'
				),
				{ type: 'snackbar' }
			);
		}
	};

	return (
		<Dialog.Root
			open={ open }
			onOpenChange={ ( next ) => ! next && onClose() }
		>
			<Dialog.Popup size="large">
				<Dialog.Header>
					<Dialog.Title>
						{ __( 'Export for the web server', 'wpfair-redirect' ) }
					</Dialog.Title>
					<Dialog.CloseIconButton />
				</Dialog.Header>
				<Dialog.Content>
					<Stack direction="column" gap="lg">
						<Text variant="body-md">
							{ __(
								'The web server answers these redirects before WordPress starts. Each rule answers like wpfair Redirect; what a web server cannot answer the same way is left out.',
								'wpfair-redirect'
							) }
						</Text>
						<RadioGroupControl
							label={ __( 'Web server', 'wpfair-redirect' ) }
							value={ format }
							onValueChange={ ( value ) =>
								setFormat( String( value ) )
							}
							items={ FORMATS }
						/>
						{ error && (
							<Notice.Root intent="error">
								<Notice.Description>
									{ error }
								</Notice.Description>
							</Notice.Root>
						) }
						{ ! file && ! error && <SkeletonBlock rows={ 6 } /> }
						{ file && (
							<>
								<Text variant="body-md">
									{ sprintf(
										/* translators: %s: number of rules */
										_n(
											'%s rule.',
											'%s rules.',
											file.count,
											'wpfair-redirect'
										),
										formatNumber( file.count )
									) }{ ' ' }
									{ format === 'nginx'
										? __(
												'Paste them into the server block of the site, above its location blocks, and reload Nginx.',
												'wpfair-redirect'
											)
										: __(
												'Paste them into the .htaccess file in the folder of the site, above "# BEGIN WordPress".',
												'wpfair-redirect'
											) }
								</Text>
								{ file.left_out.length > 0 && (
									<Notice.Root intent="warning">
										<Notice.Title>
											{ sprintf(
												/* translators: %s: number of redirects */
												_n(
													'%s redirect is left out',
													'%s redirects are left out',
													file.left_out.length,
													'wpfair-redirect'
												),
												formatNumber(
													file.left_out.length
												)
											) }
										</Notice.Title>
										<Notice.Description>
											<ul className="fair-left-out">
												{ file.left_out.map(
													( skip ) => (
														<li key={ skip.id }>
															<span className="fair-code">
																{ skip.source }
															</span>{ ' ' }
															{ skip.reason }
														</li>
													)
												) }
											</ul>
										</Notice.Description>
									</Notice.Root>
								) }
								<TextareaControl
									label={ __( 'Rules', 'wpfair-redirect' ) }
									className="fair-rules"
									value={ file.content }
									readOnly
									rows={ 12 }
								/>
							</>
						) }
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
					<Button
						variant="outline"
						disabled={ ! file?.count }
						onClick={ () =>
							file &&
							download( file.filename, file.type, file.content )
						}
					>
						{ __( 'Download file', 'wpfair-redirect' ) }
					</Button>
					<Button disabled={ ! file?.count } onClick={ copy }>
						{ __( 'Copy rules', 'wpfair-redirect' ) }
					</Button>
				</Dialog.Footer>
			</Dialog.Popup>
		</Dialog.Root>
	);
}
