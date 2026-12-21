/**
 * Warning that a plugin whose redirects were imported still redirects them (#55). Rank Math, for one,
 * redirects on `wp`, before wpfair Redirect: until its redirects are off, the imported ones do not answer.
 */
import { formatNumber } from '../../src/patterns';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Notice } from '@wordpress/ui';
import type { StillActive } from './api';

export function StillActiveNotice( {
	source,
	onDismiss,
}: {
	source: Pick<
		StillActive,
		'label' | 'redirects' | 'turn_off' | 'turn_off_url'
	>;
	/** Closes the warning for good: the user turned the redirects off where wpfair Redirect cannot see it. */
	onDismiss?: () => void;
} ) {
	return (
		<Notice.Root intent="warning">
			<Notice.Title>
				{ sprintf(
					/* translators: 1: plugin name, 2: number of redirects */
					_n(
						'%1$s still redirects %2$s URL',
						'%1$s still redirects %2$s URLs',
						source.redirects,
						'wpfair-redirect'
					),
					source.label,
					formatNumber( source.redirects )
				) }
			</Notice.Title>
			<Notice.Description>
				{ sprintf(
					/* translators: %s: plugin name */
					__(
						'While %s is on, it can answer these URLs before wpfair Redirect, and the statistics here do not count them.',
						'wpfair-redirect'
					),
					source.label
				) }{ ' ' }
				{ source.turn_off }
			</Notice.Description>
			<Notice.Actions>
				<Notice.ActionLink href={ source.turn_off_url }>
					{ sprintf(
						/* translators: %s: plugin name */
						__( 'Open %s', 'wpfair-redirect' ),
						source.turn_off_url.includes( 'plugins.php' )
							? __( 'Plugins', 'wpfair-redirect' )
							: source.label
					) }
				</Notice.ActionLink>
			</Notice.Actions>
			{ onDismiss && (
				<Notice.CloseIconButton
					label={ __(
						'I turned these redirects off',
						'wpfair-redirect'
					) }
					onClick={ onDismiss }
				/>
			) }
		</Notice.Root>
	);
}
