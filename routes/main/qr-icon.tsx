/**
 * QR code icon (#142): `@wordpress/icons` has none. Drawn like its current icons: 24 px grid, 1.5 px
 * outline, round corners; three finder squares with their centre and a few modules.
 */
export const qrCode = (
	<svg
		xmlns="http://www.w3.org/2000/svg"
		viewBox="0 0 24 24"
		// Inline, as in @wordpress/icons: the row's `svg { fill }` rule would fill the outlines.
		style={ { fill: 'none' } }
		stroke="currentColor"
		strokeWidth="1.5"
		aria-hidden="true"
		focusable="false"
	>
		<rect x="4.75" y="4.75" width="5.5" height="5.5" rx="1" />
		<rect x="13.75" y="4.75" width="5.5" height="5.5" rx="1" />
		<rect x="4.75" y="13.75" width="5.5" height="5.5" rx="1" />
		<path
			d="M6.5 6.5h2v2h-2zM15.5 6.5h2v2h-2zM6.5 15.5h2v2h-2zM13.5 13.5h2v2h-2zM17.5 13.5h2v2h-2zM15.5 15.5h2v2h-2zM13.5 17.5h2v2h-2zM17.5 17.5h2v2h-2z"
			fill="currentColor"
			stroke="none"
		/>
	</svg>
);
