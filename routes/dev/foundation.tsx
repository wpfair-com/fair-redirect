import { useLayoutEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Stack, Text } from '@wordpress/ui';
import type { CSSProperties } from 'react';
import { SettingRow, SettingsGroup } from '../../src/patterns';

/** Square sample of a token with its computed value, e.g. a color or a shadow. */
function Sample( {
	style,
	read,
}: {
	style: CSSProperties;
	read: 'backgroundColor' | 'borderRadius' | 'boxShadow' | 'outline';
} ) {
	const ref = useRef< HTMLDivElement >( null );
	const [ value, setValue ] = useState( '' );
	useLayoutEffect( () => {
		if ( ref.current ) {
			const computed = getComputedStyle( ref.current )[ read ];
			// Opaque colors as hex, the way WordPress documents them.
			const rgb = computed.match( /^rgb\((\d+), (\d+), (\d+)\)$/ );
			setValue(
				rgb
					? '#' +
							rgb
								.slice( 1 )
								.map( ( n ) =>
									Number( n )
										.toString( 16 )
										.padStart( 2, '0' )
								)
								.join( '' )
					: computed
			);
		}
	}, [ read ] );
	return (
		<Stack direction="row" gap="md" align="center">
			<code className="fair-dev__value">{ value }</code>
			<div ref={ ref } className="fair-dev__sample" style={ style } />
		</Stack>
	);
}

// Token values are written out as var(…) so the WordPress lint can verify them; labels show the name inside.
const tokenName = ( value: string ) => value.slice( 4, -1 );

const color = ( value: string ) => (
	<Sample style={ { background: value } } read="backgroundColor" />
);

const TOKENS: [ string, string ][] = [
	[
		'var(--fair-canvas)',
		__( 'Content area under the tab band.', 'fair-boilerplate' ),
	],
	[
		'var(--fair-line)',
		__(
			'Lines of the tab band, card heads and footer.',
			'fair-boilerplate'
		),
	],
	[
		'var(--fair-text-muted)',
		__( 'Descriptions, stat labels, inactive tabs.', 'fair-boilerplate' ),
	],
	[ 'var(--fair-head-bg)', __( 'Page header.', 'fair-boilerplate' ) ],
	[
		'var(--fair-head-text)',
		__( 'Header title and header buttons.', 'fair-boilerplate' ),
	],
	[ 'var(--fair-head-muted)', __( 'Header subtitle.', 'fair-boilerplate' ) ],
	[
		'var(--fair-head-line)',
		__( 'Outline button border in the header.', 'fair-boilerplate' ),
	],
];

const WPDS: [ string, string ][] = [
	[
		'var(--wpds-color-background-interactive-brand-strong)',
		__( 'Primary action, active tab line, selection.', 'fair-boilerplate' ),
	],
	[
		'var(--wpds-color-foreground-content-neutral)',
		__( 'Body text and titles.', 'fair-boilerplate' ),
	],
	[
		'var(--wpds-color-background-surface-neutral-strong)',
		__( 'Cards, tab band, footer.', 'fair-boilerplate' ),
	],
	[
		'var(--wpds-color-background-surface-neutral-weak)',
		__( 'Card heads.', 'fair-boilerplate' ),
	],
	[
		'var(--wpds-color-stroke-interactive-neutral)',
		__( 'Field borders.', 'fair-boilerplate' ),
	],
];

const SIGNALS: [ string, string, string ][] = [
	[
		__( 'Success', 'fair-boilerplate' ),
		'var(--wpds-color-foreground-content-success)',
		'var(--wpds-color-background-surface-success-weak)',
	],
	[
		__( 'Info', 'fair-boilerplate' ),
		'var(--wpds-color-foreground-content-info)',
		'var(--wpds-color-background-surface-info-weak)',
	],
	[
		__( 'Warning', 'fair-boilerplate' ),
		'var(--wpds-color-foreground-content-warning)',
		'var(--wpds-color-background-surface-warning-weak)',
	],
	[
		__( 'Error', 'fair-boilerplate' ),
		'var(--wpds-color-foreground-content-error)',
		'var(--wpds-color-background-surface-error-weak)',
	],
];

const TYPE = [
	'heading-xl',
	'heading-lg',
	'heading-md',
	'body-lg',
	'body-md',
	'body-sm',
] as const;

const GAPS = [
	'var(--wpds-dimension-gap-xs)',
	'var(--wpds-dimension-gap-sm)',
	'var(--wpds-dimension-gap-md)',
	'var(--wpds-dimension-gap-lg)',
	'var(--wpds-dimension-gap-xl)',
	'var(--wpds-dimension-gap-2xl)',
	'var(--wpds-dimension-gap-3xl)',
];

const FONTS = [
	'var(--wpds-typography-font-family-heading)',
	'var(--wpds-typography-font-family-body)',
	'var(--wpds-typography-font-family-mono)',
];

const BREAKPOINTS: [ string, string ][] = [
	[ '480 px', __( 'Stats in one column.', 'fair-boilerplate' ) ],
	[
		'782 px',
		__(
			'WordPress switches the admin to its small-screen layout.',
			'fair-boilerplate'
		),
	],
	[
		'1280 px',
		__(
			'Stats in two columns; side panels become drawers.',
			'fair-boilerplate'
		),
	],
];

export const foundation = (
	<>
		<SettingsGroup
			title={ __( 'Plugin tokens', 'fair-boilerplate' ) }
			description={ __(
				'The only values not taken from WordPress. Defined at the top of src/patterns/patterns.scss and explained in docs/DESIGN.md.',
				'fair-boilerplate'
			) }
		>
			{ TOKENS.map( ( [ token, use ] ) => (
				<SettingRow
					key={ token }
					label={ tokenName( token ) }
					description={ use }
					control={ color( token ) }
				/>
			) ) }
			<SettingRow
				label="--fair-radius"
				description={ __( 'Cards.', 'fair-boilerplate' ) }
				control={
					<Sample
						style={ { borderRadius: 'var(--fair-radius)' } }
						read="borderRadius"
					/>
				}
			/>
			<SettingRow
				label="--fair-shadow"
				description={ __( 'Cards on the canvas.', 'fair-boilerplate' ) }
				control={
					<Sample
						style={ { boxShadow: 'var(--fair-shadow)' } }
						read="boxShadow"
					/>
				}
			/>
		</SettingsGroup>
		<SettingsGroup
			title={ __( 'WordPress tokens', 'fair-boilerplate' ) }
			description={ __(
				'From @wordpress/theme; the primary color comes from the ThemeProvider in PluginPage.',
				'fair-boilerplate'
			) }
		>
			{ WPDS.map( ( [ token, use ] ) => (
				<SettingRow
					key={ token }
					label={ tokenName( token ) }
					description={ use }
					control={ color( token ) }
				/>
			) ) }
		</SettingsGroup>
		<SettingsGroup
			title={ __( 'Signal colors', 'fair-boilerplate' ) }
			description={ __(
				'WordPress defaults: text color and weak surface.',
				'fair-boilerplate'
			) }
		>
			{ SIGNALS.map( ( [ label, text, surface ] ) => (
				<SettingRow
					key={ text }
					label={ label }
					description={ `${ tokenName( text ) }, ${ tokenName( surface ) }` }
					control={
						<Stack direction="row" gap="lg">
							{ color( text ) }
							{ color( surface ) }
						</Stack>
					}
				/>
			) ) }
		</SettingsGroup>
		<SettingsGroup
			title={ __( 'Error strong', 'fair-boilerplate' ) }
			description={ __(
				'Destructive actions only: delete, reset, clear a log.',
				'fair-boilerplate'
			) }
		>
			<SettingRow
				label={ tokenName(
					'var(--wpds-color-background-interactive-error-strong)'
				) }
				description={ __(
					'Fill of a destructive button.',
					'fair-boilerplate'
				) }
				control={ color(
					'var(--wpds-color-background-interactive-error-strong)'
				) }
			/>
			<SettingRow
				label={ tokenName(
					'var(--wpds-color-foreground-interactive-error-strong)'
				) }
				description={ __( 'Text on that fill.', 'fair-boilerplate' ) }
				control={ color(
					'var(--wpds-color-foreground-interactive-error-strong)'
				) }
			/>
		</SettingsGroup>
		<SettingsGroup
			title={ __( 'Font families', 'fair-boilerplate' ) }
			description={ __(
				'The system fonts WordPress uses; no web fonts.',
				'fair-boilerplate'
			) }
		>
			{ FONTS.map( ( font ) => (
				<SettingRow
					key={ font }
					label={ tokenName( font ) }
					control={
						<span style={ { fontFamily: font } }>
							{ __(
								'Keeps your settings in one place.',
								'fair-boilerplate'
							) }
						</span>
					}
				/>
			) ) }
		</SettingsGroup>
		<SettingsGroup title={ __( 'Type', 'fair-boilerplate' ) }>
			{ TYPE.map( ( variant ) => (
				<SettingRow
					key={ variant }
					label={ variant }
					control={
						<Text variant={ variant }>
							{ __(
								'Keeps your settings in one place.',
								'fair-boilerplate'
							) }
						</Text>
					}
				/>
			) ) }
		</SettingsGroup>
		<SettingsGroup title={ __( 'Spacing', 'fair-boilerplate' ) }>
			{ GAPS.map( ( gap ) => (
				<SettingRow
					key={ gap }
					label={ tokenName( gap ) }
					control={
						<div
							className="fair-dev__gap"
							style={ { inlineSize: gap } }
						/>
					}
				/>
			) ) }
		</SettingsGroup>
		<SettingsGroup title={ __( 'Focus', 'fair-boilerplate' ) }>
			<SettingRow
				label={ `${ tokenName( 'var(--wpds-color-stroke-focus)' ) }, ${ tokenName( 'var(--wpds-border-width-focus)' ) }` }
				description={ __(
					'Keyboard focus on every control; never remove it.',
					'fair-boilerplate'
				) }
				control={
					<Sample
						style={ {
							outline:
								'var(--wpds-border-width-focus) solid var(--wpds-color-stroke-focus)',
							outlineOffset: 'var(--wpds-border-width-focus)',
						} }
						read="outline"
					/>
				}
			/>
		</SettingsGroup>
		<SettingsGroup
			title={ __( 'Breakpoints', 'fair-boilerplate' ) }
			description={ __(
				'Widths where the patterns change their layout.',
				'fair-boilerplate'
			) }
		>
			{ BREAKPOINTS.map( ( [ width, change ] ) => (
				<SettingRow
					key={ width }
					label={ width }
					description={ change }
					control={ null }
				/>
			) ) }
		</SettingsGroup>
	</>
);
