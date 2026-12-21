/**
 * SelectControl with a string value (backport from wpfair Redirect, #104): the selects of `@wordpress/ui`
 * take and return the item object, a settings form keeps strings.
 */
import { SelectControl } from '@wordpress/ui';

export type SelectItem = { value: string; label: string; description?: string };

export function Select( {
	items,
	value,
	onChange,
	...props
}: {
	label: string;
	items: SelectItem[];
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
