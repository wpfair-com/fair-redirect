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
		__( 'Content area under the tab band.', 'wpfair-redirect' ),
	],
	[
		'var(--fair-line)',
		__(
			'Lines of the tab band, card heads and footer.',
			'wpfair-redirect'
		),
	],
	[
		'var(--fair-text-muted)',
		__( 'Descriptions, stat labels, inactive tabs.', 'wpfair-redirect' ),
	],
	[ 'var(--fair-head-bg)', __( 'Page header.', 'wpfair-redirect' ) ],
	[
		'var(--fair-head-text)',
		__( 'Header title and header buttons.', 'wpfair-redirect' ),
	],
	[ 'var(--fair-head-muted)', __( 'Header subtitle.', 'wpfair-redirect' ) ],
	[
		'var(--fair-head-line)',
		__( 'Outline button border in the header.', 'wpfair-redirect' ),
	],
];

const WPDS: [ string, string ][] = [
	[
		'var(--wpds-color-background-interactive-brand-strong)',
		__( 'Primary action, active tab line, selection.', 'wpfair-redirect' ),
	],
	[
		'var(--wpds-color-foreground-content-neutral)',
		__( 'Body text and titles.', 'wpfair-redirect' ),
	],
	[
		'var(--wpds-color-background-surface-neutral-strong)',
		__( 'Cards, tab band, footer.', 'wpfair-redirect' ),
	],
	[
		'var(--wpds-color-background-surface-neutral-weak)',
		__( 'Card heads.', 'wpfair-redirect' ),
	],
	[
		'var(--wpds-color-stroke-interactive-neutral)',
		__( 'Field borders.', 'wpfair-redirect' ),
	],
];

const SIGNALS: [ string, string, string ][] = [
	[
		__( 'Success', 'wpfair-redirect' ),
		'var(--wpds-color-foreground-content-success)',
		'var(--wpds-color-background-surface-success-weak)',
	],
	[
		__( 'Info', 'wpfair-redirect' ),
		'var(--wpds-color-foreground-content-info)',
		'var(--wpds-color-background-surface-info-weak)',
	],
	[
		__( 'Warning', 'wpfair-redirect' ),
		'var(--wpds-color-foreground-content-warning)',
		'var(--wpds-color-background-surface-warning-weak)',
	],
	[
		__( 'Error', 'wpfair-redirect' ),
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
	[ '480 px', __( 'Stats in one column.', 'wpfair-redirect' ) ],
	[
		'782 px',
		__(
			'WordPress switches the admin to its small-screen layout.',
			'wpfair-redirect'
		),
	],
	[
		'1280 px',
		__(
			'Stats in two columns; side panels become drawers.',
			'wpfair-redirect'
		),
	],
];

export const foundation = (
	<>
		<SettingsGroup
			title={ __( 'Plugin tokens', 'wpfair-redirect' ) }
			description={ __(
				'The only values not taken from WordPress. Defined at the top of src/patterns/patterns.scss and explained in docs/DESIGN.md.',
				'wpfair-redirect'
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
				description={ __( 'Cards.', 'wpfair-redirect' ) }
				control={
					<Sample
						style={ { borderRadius: 'var(--fair-radius)' } }
						read="borderRadius"
					/>
				}
			/>
			<SettingRow
				label="--fair-shadow"
				description={ __( 'Cards on the canvas.', 'wpfair-redirect' ) }
				control={
					<Sample
						style={ { boxShadow: 'var(--fair-shadow)' } }
						read="boxShadow"
					/>
				}
			/>
		</SettingsGroup>
		<SettingsGroup
			title={ __( 'WordPress tokens', 'wpfair-redirect' ) }
			description={ __(
				'From @wordpress/theme; the primary color comes from the ThemeProvider in PluginPage.',
				'wpfair-redirect'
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
			title={ __( 'Signal colors', 'wpfair-redirect' ) }
			description={ __(
				'WordPress defaults: text color and weak surface.',
				'wpfair-redirect'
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
			title={ __( 'Error strong', 'wpfair-redirect' ) }
			description={ __(
				'Destructive actions only: delete, reset, clear a log.',
				'wpfair-redirect'
			) }
		>
			<SettingRow
				label={ tokenName(
					'var(--wpds-color-background-interactive-error-strong)'
				) }
				description={ __(
					'Fill of a destructive button.',
					'wpfair-redirect'
				) }
				control={ color(
					'var(--wpds-color-background-interactive-error-strong)'
				) }
			/>
			<SettingRow
				label={ tokenName(
					'var(--wpds-color-foreground-interactive-error-strong)'
				) }
				description={ __( 'Text on that fill.', 'wpfair-redirect' ) }
				control={ color(
					'var(--wpds-color-foreground-interactive-error-strong)'
				) }
			/>
		</SettingsGroup>
		<SettingsGroup
			title={ __( 'Font families', 'wpfair-redirect' ) }
			description={ __(
				'The system fonts WordPress uses; no web fonts.',
				'wpfair-redirect'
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
								'wpfair-redirect'
							) }
						</span>
					}
				/>
			) ) }
		</SettingsGroup>
		<SettingsGroup title={ __( 'Type', 'wpfair-redirect' ) }>
			{ TYPE.map( ( variant ) => (
				<SettingRow
					key={ variant }
					label={ variant }
					control={
						<Text variant={ variant }>
							{ __(
								'Keeps your settings in one place.',
								'wpfair-redirect'
							) }
						</Text>
					}
				/>
			) ) }
		</SettingsGroup>
		<SettingsGroup title={ __( 'Spacing', 'wpfair-redirect' ) }>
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
		<SettingsGroup id="focus" title={ __( 'Focus', 'wpfair-redirect' ) }>
			<SettingRow
				label={ `${ tokenName( 'var(--wpds-color-stroke-focus)' ) }, ${ tokenName( 'var(--wpds-border-width-focus)' ) }` }
				description={ __(
					'Keyboard focus on every control; never remove it.',
					'wpfair-redirect'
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
			title={ __( 'Breakpoints', 'wpfair-redirect' ) }
			description={ __(
				'Widths where the patterns change their layout.',
				'wpfair-redirect'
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
