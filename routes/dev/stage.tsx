/**
 * Development page: the tokens, components and patterns this boilerplate ships, in one place.
 * Registered only when WP_ENVIRONMENT_TYPE is "local" (wpfair-redirect.php); leaving it out of the release ZIP is #12.
 */
import { __ } from '@wordpress/i18n';
import { PluginPage } from '../../src/patterns';
import { Components } from './components';
import { foundation } from './foundation';
import { Icons } from './icons';
import { Patterns } from './patterns';
import './style.scss';

export const stage = () => (
	<PluginPage
		title={ __( 'Development', 'wpfair-redirect' ) }
		subTitle={ __(
			'Tokens, components and patterns of this boilerplate. Visible only when WP_ENVIRONMENT_TYPE is local.',
			'wpfair-redirect'
		) }
		tabs={ [
			{
				id: 'foundation',
				label: __( 'Foundation', 'wpfair-redirect' ),
				content: foundation,
				width: 'narrow',
			},
			{
				id: 'icons',
				label: __( 'Icons', 'wpfair-redirect' ),
				content: <Icons />,
				width: 'narrow',
			},
			{
				id: 'components',
				label: __( 'Components', 'wpfair-redirect' ),
				content: <Components />,
				width: 'narrow',
			},
			{
				id: 'patterns',
				label: __( 'Patterns', 'wpfair-redirect' ),
				content: <Patterns />,
				width: 'narrow',
			},
		] }
	/>
);
