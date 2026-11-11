/**
 * Core patterns for plugin pages: page frame, save bar, stats, settings rows.
 * Built on `@wordpress/ui` and design tokens only. Add new patterns here first, then use them in routes.
 */
import { Page } from '@wordpress/admin-ui';
import {
	Children,
	createContext,
	useContext,
	useEffect,
	useId,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { ThemeProvider } from '@wordpress/theme';
import { copySmall, lock } from '@wordpress/icons';
// Used at render time only, so the import cycle with confirm.tsx (which uses SettingRow) is harmless.

import { ConfirmDialog } from './confirm';
import {
	Badge,
	Button,
	Card,
	Icon,
	IconButton,
	InputControl,
	Link,
	Stack,
	SwitchControl,
	Tabs,
	Text,
	TextareaControl,
} from '@wordpress/ui';
import type { CSSProperties, ReactNode } from 'react';
import { formatNumber } from './format';
import { markSubmenu, readTab, tabTitle } from './tabs';
import './patterns.scss';

/* ------------------------------------------------------------------ Page */

// WordPress 7 blue, the @wordpress/theme default and the admin menu color; set here so one value
// controls hover, active, focus and selection of every page (docs/DESIGN.md).
const PRIMARY = '#3858e9';

// WordPress 7.0 ships @wordpress/theme without a public ThemeProvider (7.1 has it), and the package runs from
// WordPress, so the import is undefined there (#54). Without it the page keeps the default, the same blue.
function NoTheme( {
	children,
}: {
	color: { primary: string };
	children: ReactNode;
} ) {
	return <>{ children }</>;
}

const TabContext = createContext< ( id: string, group?: string ) => void >(
	() => {}
);

/**
 * Switch the tab from inside the content, e.g. an empty state that sends the user to Settings: `useGoToTab()( 'settings' )`.
 * A second argument jumps to the SettingsGroup with that `id` on the tab: `useGoToTab()( 'tools', 'export' )`.
 */
export const useGoToTab = () => useContext( TabContext );

export type PluginTab = {
	id: string;
	label: string;
	content: ReactNode;
	/** Bar fixed at the bottom, e.g. <SaveBar />. Only for tabs with settings to save. */
	footer?: ReactNode;
	/** "narrow" (forms, settings) or "full" (tables, lists). */
	width?: 'narrow' | 'full';
	/**
	 * Another admin page shown as a tab (Statistics): it has no content here, choosing it opens the page.
	 * Unsaved changes of the current tab ask first, as for any tab.
	 */
	href?: string;
	/** Unsaved changes: switching to another tab asks first (design.md, #111). */
	dirty?: boolean;
	/** Drops the unsaved changes when the user chooses "Discard changes" on switching. */
	onDiscard?: () => void;
};

/** Help link on the right of the tab bar, e.g. Documentation or Support. Opens in a new tab. */
export type PluginLink = { label: string; href: string };

/** Leaves the page for a tab with `href`; an object so tests can watch it. */
export const pageNavigation = {
	go: ( url: string ) => window.location.assign( url ),
};

/**
 * Frame of every plugin page: header (title, badges, actions) → tabs → scrolling content → optional footer.
 */
export function PluginPage( {
	title,
	subTitle,
	badges,
	actions,
	tabs,
	links = [],
}: {
	title: string;
	subTitle?: string;
	badges?: ReactNode;
	actions?: ReactNode;
	tabs: PluginTab[];
	links?: PluginLink[];
} ) {
	const [ active, setActive ] = useState( () =>
		readTab(
			window.location.search,
			tabs.filter( ( tab ) => ! tab.href ).map( ( tab ) => tab.id )
		)
	);
	const current = tabs.find( ( tab ) => tab.id === active ) ?? tabs[ 0 ];

	// Browser tab and history name the active tab, not the first submenu entry WordPress rendered; also on
	// load, for a link with ?tab=. A page with one tab has no tab bar and keeps WordPress's title, also when
	// it drops to one (a tab the user may not see).
	const [ wpTitle ] = useState( () => document.title );
	useEffect( () => {
		document.title =
			tabs.length > 1 ? tabTitle( wpTitle, current.label ) : wpTitle;
	}, [ current.label, tabs.length, wpTitle ] );

	// A tab with unsaved changes asks before another tab opens (#111); the target waits here.
	const [ pending, setPending ] = useState< {
		id: string;
		group?: string;
	} | null >( null );

	// Keep the tab in the URL (?tab=…, #group) so reloads and links open the same tab and group.
	const open = ( id: string, group?: string ) => {
		const page = tabs.find( ( tab ) => tab.id === id )?.href;
		if ( page ) {
			pageNavigation.go( page );
			return;
		}
		setActive( id );
		const url = new URL( window.location.href );
		url.searchParams.set( 'tab', id );
		url.hash = group ?? '';
		window.history.replaceState( null, '', url );
		markSubmenu( id, tabs[ 0 ].id );
	};
	const select = ( id: string, group?: string ) => {
		if ( id !== current.id && current.dirty ) {
			setPending( { id, group } );
			return;
		}
		open( id, group );
	};

	const Theme = ThemeProvider ?? NoTheme;

	return (
		<Theme color={ { primary: PRIMARY } }>
			<TabContext.Provider value={ select }>
				<Page
					title={ title }
					subTitle={ subTitle }
					badges={ badges }
					actions={ actions }
					className="fair-plugin"
				>
					<Tabs.Root
						value={ current.id }
						onValueChange={ ( value ) => select( String( value ) ) }
						className="fair-plugin__tabs-root"
					>
						{ ( tabs.length > 1 || links.length > 0 ) && (
							<div className="fair-plugin__tabs">
								{ tabs.length > 1 && (
									<Tabs.List>
										{ tabs.map( ( tab ) => (
											<Tabs.Tab
												key={ tab.id }
												value={ tab.id }
												// A fixed hook per tab, e.g. for a tour step.
												className={ `fair-plugin__tab fair-plugin__tab--${ tab.id }` }
											>
												{ tab.label }
											</Tabs.Tab>
										) ) }
									</Tabs.List>
								) }
								{ links.length > 0 && (
									<Stack
										direction="row"
										gap="lg"
										className="fair-plugin__links"
									>
										{ links.map( ( link ) => (
											<Link
												key={ link.href }
												href={ link.href }
												openInNewTab
											>
												{ link.label }
											</Link>
										) ) }
									</Stack>
								) }
							</div>
						) }
						<div className="fair-plugin__body">
							<SettingsNav />
							{ /* One tab has no tab list, so its content is a plain region, not an orphaned tab panel. */ }
							{ tabs.length > 1 ? (
								// Every tab needs its panel (@wordpress/ui); a tab with `href` gets an empty one,
								// never shown, since choosing it leaves the page.
								tabs.map( ( tab ) => (
									<Tabs.Panel
										key={ tab.id }
										value={ tab.id }
										className={ `fair-plugin__panel fair-plugin__panel--${ tab.width ?? 'full' }` }
									>
										{ tab.content }
									</Tabs.Panel>
								) )
							) : (
								<div
									className={ `fair-plugin__panel fair-plugin__panel--${ current.width ?? 'full' }` }
								>
									{ current.content }
								</div>
							) }
						</div>
						{ current.footer && (
							<div className="fair-plugin__footer">
								{ current.footer }
							</div>
						) }
					</Tabs.Root>
					<ConfirmDialog
						open={ !! pending }
						onOpenChange={ ( next ) =>
							! next && setPending( null )
						}
						title={ __( 'Discard changes?', 'fair-redirect' ) }
						description={ __(
							'Your changes are not saved and will be lost.',
							'fair-redirect'
						) }
						confirmLabel={ __(
							'Discard changes',
							'fair-redirect'
						) }
						cancelLabel={ __( 'Keep editing', 'fair-redirect' ) }
						irreversible
						onConfirm={ () => {
							if ( pending ) {
								current.onDiscard?.();
								open( pending.id, pending.group );
							}
							setPending( null );
						} }
					/>
				</Page>
			</TabContext.Provider>
		</Theme>
	);
}

/**
 * Footer for settings tabs. Counts unsaved changes; both buttons are inactive at 0.
 */
export function SaveBar( {
	changes,
	onSave,
	onDiscard,
	saveDisabled = false,
	saving = false,
}: {
	changes: number;
	onSave: () => void;
	onDiscard: () => void;
	/** For example while a setting has an error. */
	saveDisabled?: boolean;
	/** While the request runs: Save shows progress, both buttons wait. */
	saving?: boolean;
} ) {
	const text = changes
		? sprintf(
				/* translators: %d: number of unsaved changes */
				_n(
					'%d unsaved change',
					'%d unsaved changes',
					changes,
					'fair-redirect'
				),
				changes
			)
		: __( 'No unsaved changes.', 'fair-redirect' );
	return (
		<Stack
			direction="row"
			justify="space-between"
			align="center"
			gap="lg"
			className="fair-savebar"
		>
			<Text
				render={ <span role="status" /> }
				variant="body-sm"
				className={ changes ? 'fair-savebar__dirty' : 'fair-muted' }
			>
				{ text }
			</Text>
			<Stack direction="row" gap="sm">
				<Button
					variant="minimal"
					tone="neutral"
					disabled={ ! changes || saving }
					onClick={ onDiscard }
				>
					{ __( 'Discard changes', 'fair-redirect' ) }
				</Button>
				<Button
					disabled={ ! changes || saveDisabled || saving }
					loading={ saving }
					loadingAnnouncement={ __( 'Saving…', 'fair-redirect' ) }
					onClick={ onSave }
				>
					{ __( 'Save changes', 'fair-redirect' ) }
				</Button>
			</Stack>
		</Stack>
	);
}

/* ------------------------------------------------------------------ Stats */

/**
 * Row of up to 4 stats at the top of the Overview tab.
 */
export function StatGrid( { children }: { children: ReactNode } ) {
	// Column count = number of stats (max. 4), so 3 stats leave no empty fourth column.
	const count = Math.min( Children.toArray( children ).length, 4 );
	return (
		<div
			className="fair-stats"
			style={ { '--fair-stats-count': count } as CSSProperties }
		>
			{ children }
		</div>
	);
}

export function Stat( {
	label,
	value,
	hint,
}: {
	label: string;
	value: ReactNode;
	hint?: ReactNode;
} ) {
	return (
		<Card.Root className="fair-stat">
			<Card.Content>
				<Stack direction="column" gap="xs">
					<Text variant="body-sm" className="fair-muted">
						{ label }
					</Text>
					<Text variant="heading-xl" className="fair-stat__value">
						{ typeof value === 'number'
							? formatNumber( value )
							: value }
					</Text>
					{ hint && (
						<Text variant="body-sm" className="fair-muted">
							{ hint }
						</Text>
					) }
				</Stack>
			</Card.Content>
		</Card.Root>
	);
}

/* ------------------------------------------------------------------ Settings */

/**
 * Card with a classic head (title, one sentence, at most one action) and any content below.
 */
export function Panel( {
	title,
	description,
	actions,
	bodyClassName,
	children,
}: {
	title: string;
	description?: ReactNode;
	actions?: ReactNode;
	bodyClassName?: string;
	children: ReactNode;
} ) {
	return (
		<Card.Root className="fair-panel">
			<Card.Header className="fair-panel__head">
				<Stack
					direction="row"
					justify="space-between"
					align="center"
					gap="md"
				>
					<Stack direction="column" gap="xs">
						<Card.Title>{ title }</Card.Title>
						{ description && (
							<Text variant="body-sm" className="fair-muted">
								{ description }
							</Text>
						) }
					</Stack>
					{ actions }
				</Stack>
			</Card.Header>
			<Card.Content className={ bodyClassName }>
				{ children }
			</Card.Content>
		</Card.Root>
	);
}

/**
 * Panel that holds setting rows.
 */
export function SettingsGroup( {
	id: anchor,
	title,
	description,
	actions,
	children,
}: {
	/** Anchor for links from elsewhere (`?tab=tools#export`); the English title as a slug. */
	id?: string;
	title: string;
	description?: ReactNode;
	/** At most one action in the head, as on a Panel. */
	actions?: ReactNode;
	children: ReactNode;
} ) {
	const autoId = useId();
	const id = anchor ?? autoId;
	return (
		// The anchor SettingsNav finds and jumps to; tabIndex lets the jump move keyboard focus here.
		<section
			id={ id }
			data-fair-settings-group={ title }
			className="fair-settings-group"
			tabIndex={ -1 }
		>
			<Panel
				title={ title }
				description={ description }
				actions={ actions }
				bodyClassName="fair-settings__rows"
			>
				{ children }
			</Panel>
		</section>
	);
}

/** From this many SettingsGroups on one tab, PluginPage shows a contents list next to them. */
export const SETTINGS_NAV_MIN = 5;

type Group = { id: string; title: string };

/** How long a group stays marked after a link from elsewhere jumped to it. */
export const HIGHLIGHT_MS = 2000;

/**
 * Marks an element for a moment with a ring in the primary colour (class `is-highlighted`, patterns.scss),
 * so the user sees where a link from elsewhere led. Without motion the ring comes and goes without a fade.
 */
export function highlight( el: Element | null | undefined ) {
	el?.classList.add( 'is-highlighted' );
	window.setTimeout(
		() => el?.classList.remove( 'is-highlighted' ),
		HIGHLIGHT_MS
	);
}

/** Scrolls a SettingsGroup of the page body to the top and moves keyboard focus there. */
function scrollToGroup( body: Element | null | undefined, id: string ) {
	// Inside the page body only: another element with the same id elsewhere in wp-admin is not ours.
	const el = [
		...( body?.querySelectorAll< HTMLElement >(
			'[data-fair-settings-group]'
		) ?? [] ),
	].find( ( group ) => group.id === id );
	const reduce = window.matchMedia?.(
		'(prefers-reduced-motion: reduce)'
	).matches;
	el?.scrollIntoView?.( {
		behavior: reduce ? 'auto' : 'smooth',
		block: 'start',
	} );
	el?.focus( { preventScroll: true } );
	return el;
}

/**
 * Contents list for long settings tabs: one link per SettingsGroup of the visible tab, the group in view
 * marked. PluginPage renders it; it finds the groups in the page itself, so plugins only use SettingsGroup.
 * Hidden below 1280 px, where the groups fill the width.
 */
function SettingsNav() {
	const ref = useRef< HTMLElement >( null );
	const [ groups, setGroups ] = useState< Group[] >( [] );
	const [ active, setActive ] = useState( '' );
	// Time of the last click: the last groups cannot scroll to the top, so the clicked one stays marked
	// while the jump scrolls past others.
	const jumped = useRef( 0 );

	// Groups appear late (settings load over REST), so watch the page body instead of reading it once.
	useEffect( () => {
		const body = ref.current?.parentElement;
		if ( ! body ) {
			return;
		}
		let key = '';
		const read = () => {
			const found = [
				...body.querySelectorAll< HTMLElement >(
					'[data-fair-settings-group]'
				),
			].map( ( el ) => ( {
				id: el.id,
				title: el.dataset.fairSettingsGroup ?? '',
			} ) );
			const next = JSON.stringify( found );
			// Rendering the list changes the body too; only a different set of groups updates the state.
			if ( next !== key ) {
				key = next;
				setGroups( found );
				// A link to a group (`#export`) jumps once its tab shows it, also with fewer than 5 groups.
				// Raw, not decoded: group ids are ASCII slugs, and a malformed `%` must not break the page.
				const hash = window.location.hash.slice( 1 );
				const target = found.find( ( group ) => group.id === hash );
				if ( target ) {
					// Arrived from elsewhere (a notice, another tab): show which group the link meant.
					highlight( scrollToGroup( body, target.id ) );
					jumped.current = Date.now();
					setActive( target.id );
				}
			}
		};
		read();
		const observer = new MutationObserver( read );
		observer.observe( body, { childList: true, subtree: true } );
		return () => observer.disconnect();
	}, [] );

	// The group in view is the last one whose top has reached the upper third of the scrolling page body;
	// at the start of the page the first group, at the end the last one, which may never reach that line.
	useEffect( () => {
		const body = ref.current?.parentElement;
		if ( ! body || groups.length < SETTINGS_NAV_MIN ) {
			return;
		}
		const update = () => {
			// A click marks its group itself; the smooth scroll that follows must not move the mark.
			if ( Date.now() - jumped.current < 1000 ) {
				return;
			}
			const line =
				body.getBoundingClientRect().top + body.clientHeight / 3;
			const atEnd =
				body.scrollTop + body.clientHeight >= body.scrollHeight - 1;
			let current = groups[ 0 ].id;
			for ( const group of groups ) {
				const top = document
					.getElementById( group.id )
					?.getBoundingClientRect().top;
				if ( top !== undefined && top <= line ) {
					current = group.id;
				}
			}
			if ( body.scrollTop <= 0 ) {
				current = groups[ 0 ].id;
			} else if ( atEnd ) {
				current = groups[ groups.length - 1 ].id;
			}
			setActive( current );
		};
		update();
		body.addEventListener( 'scroll', update, { passive: true } );
		// A resize moves the line without a scroll.
		window.addEventListener( 'resize', update );
		return () => {
			body.removeEventListener( 'scroll', update );
			window.removeEventListener( 'resize', update );
		};
	}, [ groups ] );

	if ( groups.length < SETTINGS_NAV_MIN ) {
		return <span ref={ ref } hidden />;
	}
	const jump = ( id: string ) => {
		scrollToGroup( ref.current?.parentElement, id );
		// A fixed id goes into the URL, so a reload or a shared link opens the same group.
		if ( /^[a-z0-9-]+$/.test( id ) ) {
			window.history.replaceState( null, '', `#${ id }` );
		}
		jumped.current = Date.now();
		setActive( id );
	};
	return (
		<nav
			ref={ ref }
			className="fair-settings-nav"
			aria-label={ __( 'Sections', 'fair-redirect' ) }
		>
			<ul>
				{ groups.map( ( group ) => (
					<li key={ group.id }>
						<a
							href={ `#${ group.id }` }
							// The CSS reserves the bold width of this title, so marking an item never widens the column.
							data-label={ group.title }
							aria-current={
								active === group.id ? 'location' : undefined
							}
							onClick={ ( event ) => {
								event.preventDefault();
								jump( group.id );
							} }
						>
							{ group.title }
						</a>
					</li>
				) ) }
			</ul>
		</nav>
	);
}

/**
 * One setting: label and one-sentence description on the left, control on the right. The control keeps its own label for screen readers.
 */
export function SettingRow( {
	label,
	description,
	control,
	error,
	locked,
	stacked = false,
}: {
	label: string;
	description?: ReactNode;
	control: ReactNode;
	/** What is wrong and what to do; shown under the description. */
	error?: string;
	/** Why the option cannot be changed; shows a Locked badge and this sentence. The caller disables the control. */
	locked?: string;
	/** Control below the text at full width, for wide controls (chip selects). */
	stacked?: boolean;
} ) {
	return (
		<div
			className={ `fair-setting${ stacked ? ' fair-setting--stacked' : '' }` }
		>
			<Stack direction="column" gap="xs">
				<Stack direction="row" gap="sm" align="center">
					<Text variant="body-md" className="fair-setting__label">
						{ label }
					</Text>
					{ locked && (
						<Badge intent="draft">
							{ __( 'Locked', 'fair-redirect' ) }
						</Badge>
					) }
				</Stack>
				{ description && (
					<Text variant="body-sm" className="fair-muted">
						{ description }
					</Text>
				) }
				{ locked && (
					<Text variant="body-sm" className="fair-setting__lock">
						<Icon icon={ lock } size={ 16 } />
						{ locked }
					</Text>
				) }
				{ error && (
					<Text
						render={ <span role="alert" /> }
						variant="body-sm"
						className="fair-setting__error"
					>
						{ error }
					</Text>
				) }
			</Stack>
			<div className="fair-setting__control">{ control }</div>
		</div>
	);
}

/** The common SettingRow: an on/off switch whose label is the row label. */
export function ToggleRow( {
	label,
	description,
	checked,
	onChange,
	locked,
}: {
	label: string;
	description?: ReactNode;
	checked: boolean;
	onChange: ( checked: boolean ) => void;
	/** Why it cannot be changed; disables the switch. */
	locked?: string;
} ) {
	return (
		<SettingRow
			label={ label }
			description={ description }
			locked={ locked }
			control={
				<SwitchControl
					label={ label }
					hideLabelFromVision
					checked={ checked }
					disabled={ !! locked }
					onCheckedChange={ onChange }
				/>
			}
		/>
	);
}

/** Read-only value with a copy button, for URLs, keys and shortcodes. */
export function CopyField( {
	label,
	value,
	description,
	rows,
	hideLabelFromVision,
}: {
	label: string;
	value: string;
	description?: string;
	/**
	 * Several lines (system information, a code block): a read-only text area over the full width with
	 * the Copy button below it on the right.
	 */
	rows?: number;
	/** For a field whose card title already names it. */
	hideLabelFromVision?: boolean;
} ) {
	const [ result, setResult ] = useState( '' );
	useEffect( () => setResult( '' ), [ value ] );
	const copy = async () => {
		try {
			await navigator.clipboard.writeText( value );
			setResult( __( 'Copied.', 'fair-redirect' ) );
		} catch {
			setResult(
				__(
					'Copying is not possible here. Select the text and copy it.',
					'fair-redirect'
				)
			);
		}
	};
	const status = (
		<Text
			render={ <span role="status" /> }
			variant="body-sm"
			className="fair-muted"
		>
			{ result }
		</Text>
	);
	if ( rows ) {
		return (
			<Stack direction="column" gap="sm">
				<TextareaControl
					label={ label }
					hideLabelFromVision={ hideLabelFromVision }
					description={ description }
					value={ value }
					rows={ rows }
					readOnly
					className="fair-code"
				/>
				<Stack
					direction="row"
					gap="md"
					justify="space-between"
					align="center"
				>
					{ status }
					<Button variant="outline" onClick={ copy }>
						<Icon icon={ copySmall } />
						{ __( 'Copy text', 'fair-redirect' ) }
					</Button>
				</Stack>
			</Stack>
		);
	}
	return (
		<Stack direction="column" gap="xs">
			<Stack direction="row" gap="sm" align="end">
				<InputControl
					label={ label }
					hideLabelFromVision={ hideLabelFromVision }
					description={ description }
					value={ value }
					readOnly
					className="fair-copy__input"
				/>
				<IconButton
					icon={ copySmall }
					label={ sprintf(
						/* translators: %s: field label */
						__( 'Copy %s', 'fair-redirect' ),
						label
					) }
					variant="outline"
					tone="neutral"
					onClick={ copy }
				/>
			</Stack>
			{ status }
		</Stack>
	);
}

/** Key and value pairs for details: dates, counts, versions. */
export function FactList( {
	items,
	columns = 2,
}: {
	items: [ string, ReactNode ][];
	columns?: 1 | 2 | 3 | 4;
} ) {
	return (
		<dl
			className="fair-facts"
			style={ { '--fair-facts-columns': columns } as CSSProperties }
		>
			{ items.map( ( [ label, value ] ) => (
				<div key={ label } className="fair-facts__item">
					<dt className="fair-muted">{ label }</dt>
					<dd>{ value }</dd>
				</div>
			) ) }
		</dl>
	);
}
