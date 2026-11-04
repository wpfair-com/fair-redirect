/**
 * Warning that a plugin whose redirects were imported still redirects them (#55). Rank Math, for one,
 * redirects on `wp`, before Fair Redirect: until its redirects are off, the imported ones do not answer.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { Notice } from '@wordpress/ui';
import type { StillActive } from './api';
import { formatNumber } from './labels';

export function StillActiveNotice( {
	source,
}: {
	source: Pick<
		StillActive,
		'label' | 'redirects' | 'turn_off' | 'turn_off_url'
	>;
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
						'fair-redirect'
					),
					source.label,
					formatNumber( source.redirects )
				) }
			</Notice.Title>
			<Notice.Description>
				{ sprintf(
					/* translators: %s: plugin name */
					__(
						'While %s is on, it can answer these URLs before Fair Redirect, and the statistics here do not count them.',
						'fair-redirect'
					),
					source.label
				) }{ ' ' }
				{ source.turn_off }
			</Notice.Description>
			<Notice.Actions>
				<Notice.ActionLink href={ source.turn_off_url }>
					{ sprintf(
						/* translators: %s: plugin name */
						__( 'Open %s', 'fair-redirect' ),
						source.turn_off_url.includes( 'plugins.php' )
							? __( 'Plugins', 'fair-redirect' )
							: source.label
					) }
				</Notice.ActionLink>
			</Notice.Actions>
		</Notice.Root>
	);
}
