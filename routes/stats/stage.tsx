/**
 * The statistics page (#141): short links and redirects are two parts of the plugin, so they are two
 * tabs. Each shows its links in a range of days, all of them or one group or one link; a click on the
 * total of a row in the lists opens it on that link (`&link=<id>`).
 */
import { __ } from '@wordpress/i18n';
import { PluginPage } from '../../src/patterns';
import { StatsView } from './view';
import '../main/style.scss';
import './style.scss';

export const stage = () => (
	<PluginPage
		title={ __( 'Statistics', 'fair-redirect' ) }
		subTitle={ __(
			'How often your short links and redirects were used, counted without IP addresses or cookies.',
			'fair-redirect'
		) }
		tabs={ [
			{
				id: 'links',
				label: __( 'Short links', 'fair-redirect' ),
				content: <StatsView kind="short" />,
			},
			{
				id: 'redirects',
				label: __( 'Redirects', 'fair-redirect' ),
				content: <StatsView kind="redirect" />,
			},
		] }
	/>
);
