/**
 * SelectControl with a string value: the selects of the UI package take and return the item object.
 */
import { SelectControl } from '@wordpress/ui';

type Item = { value: string; label: string; description?: string };

export function Select( {
	items,
	value,
	onChange,
	...props
}: {
	label: string;
	items: Item[];
	value: string | null;
	onChange: ( value: string ) => void;
	description?: string;
	placeholder?: string;
	hideLabelFromVision?: boolean;
} ) {
	return (
		<SelectControl
			{ ...props }
			items={ items }
			value={ items.find( ( item ) => item.value === value ) ?? null }
			onValueChange={ ( item ) =>
				item && onChange( String( item.value ) )
			}
		/>
	);
}
