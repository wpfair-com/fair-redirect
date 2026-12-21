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
	useLayoutEffect,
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
import type { CSSProperties, MouseEvent, ReactNode } from 'react';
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
 * A second argument jumps to the SettingsGroup with that `id` on the tab and highlights it: `useGoToTab()( 'settings', 'danger-zone' )`.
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
	/** Unsaved changes: switching to another tab asks first (design.md, #136). */
	dirty?: boolean;
	/** Drops the unsaved changes when the user chooses "Discard changes" on switching. */
	onDiscard?: () => void;
};

/** Help link on the right of the tab bar, e.g. Documentation or Support. Opens in a new tab. */
export type PluginLink = { label: string; href: string };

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
			tabs.map( ( tab ) => tab.id )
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

	// A tab with unsaved changes asks before another tab opens (#136); the target waits here.
	const [ pending, setPending ] = useState< {
		id: string;
		group?: string;
	} | null >( null );

	// Keep the tab in the URL (?tab=…, #group) so reloads and links open the same tab and group.
	const open = ( id: string, group?: string ) => {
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
						title={ __( 'Discard changes?', 'wpfair-redirect' ) }
						description={ __(
							'Your changes are not saved and will be lost.',
							'wpfair-redirect'
						) }
						confirmLabel={ __(
							'Discard changes',
							'wpfair-redirect'
						) }
						cancelLabel={ __( 'Keep editing', 'wpfair-redirect' ) }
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
 * Footer for settings tabs. Counts unsaved changes; both buttons are inactive at 0. While a setting has an
 * error, the bar names it instead of the count and Save waits, so a greyed button is never left unexplained.
 */
export function SaveBar( {
	changes,
	onSave,
	onDiscard,
	saveDisabled = false,
	invalid = '',
	saving = false,
}: {
	changes: number;
	onSave: () => void;
	onDiscard: () => void;
	/** Save waits for a reason the tab already shows, such as a running import. */
	saveDisabled?: boolean;
	/** Label of the first setting with an error, as the form shows it; blocks Save. */
	invalid?: string;
	/** While the request runs: Save shows progress, both buttons wait. */
	saving?: boolean;
} ) {
	let text: string = changes
		? sprintf(
				/* translators: %d: number of unsaved changes */
				_n(
					'%d unsaved change',
					'%d unsaved changes',
					changes,
					'wpfair-redirect'
				),
				changes
			)
		: __( 'No unsaved changes.', 'wpfair-redirect' );
	if ( invalid ) {
		text = sprintf(
			/* translators: %s: label of the setting with an error, such as "Items per page" */
			__( 'Fix “%s” to save your changes.', 'wpfair-redirect' ),
			invalid
		);
	}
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
				className={
					changes || invalid ? 'fair-savebar__dirty' : 'fair-muted'
				}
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
					{ __( 'Discard changes', 'wpfair-redirect' ) }
				</Button>
				<Button
					disabled={
						! changes || saveDisabled || !! invalid || saving
					}
					loading={ saving }
					loadingAnnouncement={ __( 'Saving…', 'wpfair-redirect' ) }
					onClick={ onSave }
				>
					{ __( 'Save changes', 'wpfair-redirect' ) }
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

/**
 * One number with its label and an optional hint. With `tab` the whole card links to that tab (design.md: Overview
 * cards linked to their tab), with `group` also to a SettingsGroup there; the link's name is everything the card
 * says, and a click with a modifier key opens a new browser tab.
 */
export function Stat( {
	label,
	value,
	hint,
	tab,
	group,
}: {
	label: string;
	value: ReactNode;
	hint?: ReactNode;
	tab?: string;
	group?: string;
} ) {
	const goTo = useGoToTab();
	const card = (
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
	if ( ! tab ) {
		return card;
	}
	const url = new URL( window.location.href );
	url.searchParams.set( 'tab', tab );
	url.hash = group ?? '';
	return (
		<Link
			variant="unstyled"
			className="fair-stat-link"
			href={ url.toString() }
			onClick={ ( event: MouseEvent ) => {
				if (
					event.button !== 0 ||
					event.metaKey ||
					event.ctrlKey ||
					event.shiftKey ||
					event.altKey
				) {
					return;
				}
				event.preventDefault();
				goTo( tab, group );
			} }
		>
			{ card }
		</Link>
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

/** A group title as an ASCII slug: `Danger zone` → `danger-zone`; a title without Latin letters or digits → `section`. */
export function toSlug( title: string ) {
	return (
		title
			.normalize( 'NFKD' )
			.replace( /[\u0300-\u036f]/g, '' )
			.toLowerCase()
			.replace( /[^a-z0-9]+/g, '-' )
			.replace( /^-|-$/g, '' ) || 'section'
	);
}

/**
 * The anchors of the groups without a fixed `id`, in page order: the slug, or `-2`, `-3` … when an earlier
 * group or a fixed `id` has it. Read from the page, so groups that mount together agree on the same result.
 */
function slugAnchors() {
	const groups = [
		...document.querySelectorAll< HTMLElement >(
			'[data-fair-settings-group]'
		),
	];
	const used = new Set(
		groups.filter( ( el ) => ! el.dataset.fairSlug ).map( ( el ) => el.id )
	);
	const anchors = new Map< HTMLElement, string >();
	for ( const el of groups ) {
		const slug = el.dataset.fairSlug;
		if ( slug ) {
			let id = slug;
			for ( let n = 2; used.has( id ); n++ ) {
				id = `${ slug }-${ n }`;
			}
			used.add( id );
			anchors.set( el, id );
		}
	}
	return anchors;
}

// Every mounted group: a group that mounts, leaves or changes its title or fixed id re-anchors all of them,
// so an earlier automatic slug gives way to a fixed id or to a same-title group placed in front of it.
const slugGroups = new Set< ( anchors: Map< HTMLElement, string > ) => void >();
function reconcileSlugs() {
	const anchors = slugAnchors();
	slugGroups.forEach( ( update ) => update( anchors ) );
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
	/**
	 * Anchor for links from elsewhere (`?tab=settings#danger-zone`): the English title as a slug, the same in
	 * every language. Without it the group gets a slug of its (translated) title, unique on the page.
	 */
	id?: string;
	title: string;
	description?: ReactNode;
	/** At most one action in the head, as on a Panel. */
	actions?: ReactNode;
	children: ReactNode;
} ) {
	const ref = useRef< HTMLElement >( null );
	const slug = toSlug( title );
	// Empty until the page is read: the contents list then never sees a slug twice.
	const [ unique, setUnique ] = useState( '' );
	// Before paint, so the first frame already has the final anchor.
	useLayoutEffect( () => {
		const update = ( anchors: Map< HTMLElement, string > ) => {
			if ( ! anchor && ref.current ) {
				setUnique( anchors.get( ref.current ) ?? slug );
			}
		};
		slugGroups.add( update );
		reconcileSlugs();
		return () => {
			slugGroups.delete( update );
			// After the commit, when a leaving group is out of the page.
			queueMicrotask( reconcileSlugs );
		};
	}, [ anchor, slug ] );
	return (
		// The anchor SettingsNav finds and jumps to; tabIndex lets the jump move keyboard focus here.
		<section
			ref={ ref }
			id={ anchor ?? ( unique || undefined ) }
			data-fair-settings-group={ title }
			data-fair-slug={ anchor ? undefined : slug }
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
const SETTINGS_NAV_MIN = 5;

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
 * Below 1280 px, where the groups fill the width, the same list sits above them as a wrapping row (patterns.scss).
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
		// The group a link already jumped to: groups that get their anchor later must not repeat the jump.
		let arrived = '';
		const read = () => {
			const found = [
				...body.querySelectorAll< HTMLElement >(
					'[data-fair-settings-group]'
				),
			]
				// Groups still hidden (ViewState while loading) or without their anchor yet can neither be listed nor jumped to.
				.filter( ( el ) => el.id && ! el.closest( '[hidden]' ) )
				.map( ( el ) => ( {
					id: el.id,
					title: el.dataset.fairSettingsGroup ?? '',
				} ) );
			const next = JSON.stringify( found );
			// Rendering the list changes the body too; only a different set of groups updates the state.
			if ( next !== key ) {
				key = next;
				setGroups( found );
				// A link to a group (`#danger-zone`) jumps once its tab shows it, also with fewer than 5 groups.
				// Raw, not decoded: group ids are ASCII slugs, and a malformed `%` must not break the page.
				const hash = window.location.hash.slice( 1 );
				const target = found.find( ( group ) => group.id === hash );
				if ( ! target ) {
					arrived = '';
				} else if ( target.id !== arrived ) {
					arrived = target.id;
					// Arrived from elsewhere (a notice, another tab): show which group the link meant.
					highlight( scrollToGroup( body, target.id ) );
					jumped.current = Date.now();
					setActive( target.id );
				}
			}
		};
		read();
		const observer = new MutationObserver( read );
		// `hidden` too: ViewState shows the loaded groups by dropping it, without adding nodes;
		// `id`: a group without a fixed id gets its slug right after mounting.
		observer.observe( body, {
			childList: true,
			subtree: true,
			attributes: true,
			attributeFilter: [ 'hidden', 'id' ],
		} );
		return () => observer.disconnect();
	}, [] );

	// The group in view is the last one whose top has reached the upper third of the scrolling page body;
	// at the start of the page the first group. At the end, where the last groups may never reach that line,
	// the one that fills most of the view from there on: not simply the last one, which marked a short last
	// group while the result of the group above filled the screen (#183).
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
			const view = body.getBoundingClientRect();
			const line = view.top + body.clientHeight / 3;
			const atEnd =
				body.scrollTop + body.clientHeight >= body.scrollHeight - 1;
			const boxes = groups.map( ( group ) =>
				document.getElementById( group.id )?.getBoundingClientRect()
			);
			let index = 0;
			boxes.forEach( ( box, i ) => {
				if ( box && box.top <= line ) {
					index = i;
				}
			} );
			if ( atEnd ) {
				const shown = ( box?: DOMRect ) =>
					box
						? Math.min( box.bottom, view.top + body.clientHeight ) -
							Math.max( box.top, view.top )
						: 0;
				for ( let i = index + 1; i < boxes.length; i++ ) {
					if ( shown( boxes[ i ] ) > shown( boxes[ index ] ) ) {
						index = i;
					}
				}
			} else if ( body.scrollTop <= 0 ) {
				index = 0;
			}
			setActive( groups[ index ].id );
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
		// The slug goes into the URL, so a reload or a shared link opens the same group; a fixed id that is no slug stays out.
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
			aria-label={ __( 'Sections', 'wpfair-redirect' ) }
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
							{ __( 'Locked', 'wpfair-redirect' ) }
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
			setResult( __( 'Copied.', 'wpfair-redirect' ) );
		} catch {
			setResult(
				__(
					'Copying is not possible here. Select the text and copy it.',
					'wpfair-redirect'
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
						{ __( 'Copy text', 'wpfair-redirect' ) }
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
						__( 'Copy %s', 'wpfair-redirect' ),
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
