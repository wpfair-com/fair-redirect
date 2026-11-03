import { isValidElement, useDeferredValue, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import * as wpIcons from '@wordpress/icons';
import { Icon, InputControl, Stack, Text } from '@wordpress/ui';
import type { ReactElement, SVGProps } from 'react';
import { Panel } from '../../src/patterns';

// Every icon of @wordpress/icons; the package also exports the Icon component, which is not an element.
const ALL_ICONS = Object.entries( wpIcons ).filter(
	( entry ): entry is [ string, ReactElement< SVGProps< SVGSVGElement > > ] =>
		isValidElement( entry[ 1 ] )
);

export function Icons() {
	const [ query, setQuery ] = useState( '' );
	const search = useDeferredValue( query.trim().toLowerCase() );
	const list = search
		? ALL_ICONS.filter( ( [ name ] ) =>
				name.toLowerCase().includes( search )
			)
		: ALL_ICONS;
	return (
		<Panel
			title={ __( 'Icons', 'fair-boilerplate' ) }
			description={ sprintf(
				/* translators: %d: number of icons */
				__(
					'All %d icons of @wordpress/icons. Search by name; select a name to copy it.',
					'fair-boilerplate'
				),
				ALL_ICONS.length
			) }
		>
			<Stack direction="column" gap="lg">
				<InputControl
					label={ __( 'Search icons', 'fair-boilerplate' ) }
					type="search"
					value={ query }
					onValueChange={ setQuery }
				/>
				{ list.length ? (
					<ul className="fair-dev__icons">
						{ list.map( ( [ name, icon ] ) => (
							<li key={ name } className="fair-dev__icon">
								<Icon icon={ icon } />
								<code>{ name }</code>
							</li>
						) ) }
					</ul>
				) : (
					<Text variant="body-md" className="fair-muted">
						{ __(
							'No icon matches this search. Try another icon name.',
							'fair-boilerplate'
						) }
					</Text>
				) }
			</Stack>
		</Panel>
	);
}
