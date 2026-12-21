/**
 * Title of a list row (design.md "Lists"): a click runs the row's main action, and a row whose item is a
 * working URL of the site gets a small icon after the text that opens it in a new tab. Every other action
 * sits in the "…" menu of the row. Styles in list-view.scss, as it is used inside `ListView`.
 *
 * Not the clickable title of DataViews (`onClickItem`): that is a role="button" element, and a link inside
 * it would be hidden from screen readers. Here the title and the icon are two controls side by side.
 */
import { __, sprintf } from '@wordpress/i18n';
import { external } from '@wordpress/icons';
import { Button, Icon } from '@wordpress/ui';
import type {
	ComponentProps,
	ReactElement,
	ReactNode,
	SyntheticEvent,
} from 'react';

// A click on a row also selects it in DataViews; the title's own controls keep their click.
const stop = ( event: SyntheticEvent ) => event.stopPropagation();

export function RowTitle( {
	children,
	onOpen,
	href,
	hrefLabel,
	icon,
}: {
	children: ReactNode;
	/** The main action of the row; without it the title is plain text. */
	onOpen?: () => void;
	/** URL the icon opens in a new tab; without it there is no icon. */
	href?: string;
	/** Name of the icon for screen readers; by default "Open <title> in a new tab". */
	hrefLabel?: string;
	/** A further icon that opens something about the row, such as the QR code of a short link. */
	icon?: {
		icon: ReactElement< ComponentProps< 'svg' > >;
		label: string;
		onClick: () => void;
	};
} ) {
	return (
		<span className="fair-row-title">
			{ onOpen ? (
				<Button
					variant="unstyled"
					className="fair-row-title__button"
					onClick={ ( event ) => {
						stop( event );
						onOpen();
					} }
				>
					{ children }
				</Button>
			) : (
				children
			) }
			{ href && (
				// A plain link: Link of @wordpress/ui adds its own arrow to every link that opens a new tab.
				<a
					className="fair-row-title__open"
					href={ href }
					target="_blank"
					rel="noopener noreferrer"
					aria-label={
						hrefLabel ??
						sprintf(
							/* translators: %s: title of the row, or its URL */
							__( 'Open %s in a new tab', 'wpfair-redirect' ),
							typeof children === 'string' ? children : href
						)
					}
					onClick={ stop }
				>
					<Icon icon={ external } size={ 16 } />
				</a>
			) }
			{ icon && (
				<Button
					variant="unstyled"
					className="fair-row-title__open"
					aria-label={ icon.label }
					title={ icon.label }
					onClick={ ( event ) => {
						stop( event );
						icon.onClick();
					} }
				>
					<Icon icon={ icon.icon } size={ 16 } />
				</Button>
			) }
		</span>
	);
}
