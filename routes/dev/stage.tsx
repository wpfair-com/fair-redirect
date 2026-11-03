/**
 * Development page: the tokens, components and patterns this boilerplate ships, in one place.
 * Registered only when WP_ENVIRONMENT_TYPE is "local" (fair-boilerplate.php); leaving it out of the release ZIP is #12.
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
		title={ __( 'Development', 'fair-boilerplate' ) }
		subTitle={ __(
			'Tokens, components and patterns of this boilerplate. Visible only when WP_ENVIRONMENT_TYPE is local.',
			'fair-boilerplate'
		) }
		tabs={ [
			{
				id: 'foundation',
				label: __( 'Foundation', 'fair-boilerplate' ),
				content: foundation,
				width: 'narrow',
			},
			{
				id: 'icons',
				label: __( 'Icons', 'fair-boilerplate' ),
				content: <Icons />,
				width: 'narrow',
			},
			{
				id: 'components',
				label: __( 'Components', 'fair-boilerplate' ),
				content: <Components />,
				width: 'narrow',
			},
			{
				id: 'patterns',
				label: __( 'Patterns', 'fair-boilerplate' ),
				content: <Patterns />,
				width: 'narrow',
			},
		] }
	/>
);
