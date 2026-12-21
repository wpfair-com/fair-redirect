/**
 * The drawer that redirects URLs of this site to one target. Shared by the 404 log and the broken links
 * (#89), so both lead to the same fix. The pick list on top (#113, pattern `PickList`): empty, it lists the
 * suggested posts for a single URL; typing searches all posts and pages. Picking one fills the target URL below.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Button,
	Drawer,
	InputControl,
	Notice,
	Stack,
	Text,
} from '@wordpress/ui';
import {
	errorMessage,
	PickList,
	useDiscardGuard,
	useLeaveWarning,
	type PickItem,
} from '../../src/patterns';
import { targetFix } from './api';
import type { Suggestion } from './api';

/** Path of a URL of this site, shorter to read than the full URL. */
const pathOf = ( url: string ): string => {
	try {
		const parsed = new URL( url );
		return parsed.pathname + parsed.search;
	} catch {
		return url;
	}
};

export function RedirectDrawer( {
	urls,
	loadSuggestions,
	onClose,
	onRedirect,
}: {
	/** URLs to redirect; the drawer is open while there are any. */
	urls: string[];
	/** Suggested targets, asked only for a single URL. */
	loadSuggestions?: () => Promise< Suggestion[] >;
	onClose: () => void;
	/**
	 * Creates the redirects; a thrown error stays in the drawer. `anyway` saves a target of this site
	 * that does not exist, after the drawer warned about it (#181).
	 */
	onRedirect: (
		target: string,
		postId: number,
		anyway: boolean
	) => Promise< void >;
} ) {
	const [ target, setTarget ] = useState( '' );
	// The post picked from the list; the redirect then follows it when its URL changes. Typing clears it.
	const [ postId, setPostId ] = useState( 0 );
	const [ suggestions, setSuggestions ] = useState< Suggestion[] | null >(
		null
	);
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( '' );
	// The corrected target the server offers with the error (#104).
	const [ fix, setFix ] = useState< ReturnType< typeof targetFix > >( null );
	// The server found no page at the target (#181): a warning that offers to save exactly that target anyway.
	const [ missing, setMissing ] = useState< {
		target: string;
		postId: number;
	} | null >( null );
	const key = urls.join( '\n' );
	// A typed or picked target is a change: closing asks first, leaving the page warns (#111).
	const dirty = urls.length > 0 && '' !== target.trim();
	const guard = useDiscardGuard( dirty, onClose );
	useLeaveWarning( dirty );
	const single = urls.length === 1 && !! loadSuggestions;

	useEffect( () => {
		setTarget( '' );
		setPostId( 0 );
		setError( '' );
		setMissing( null );
		setSuggestions( null );
		if ( urls.length === 1 && loadSuggestions ) {
			loadSuggestions().then( setSuggestions, () =>
				setSuggestions( [] )
			);
		} else {
			setSuggestions( [] );
		}
		// Only a new set of URLs asks again; the loader changes on every render.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ key ] );

	// A failed save as in the pattern EditDrawer (#184): the message scrolls into view and takes focus, and the
	// next change of the target clears it.
	const notice = useRef< HTMLDivElement >( null );
	useEffect( () => notice.current?.focus(), [ error ] );
	// Counts changes of the target and saves: an answer that arrives after either belongs to an older target.
	const request = useRef( 0 );
	useEffect( () => {
		request.current++;
		setError( '' );
		setFix( null );
		setMissing( null );
	}, [ target, postId ] );

	const redirect = async (
		to = target.trim(),
		id = postId,
		anyway = false
	) => {
		const mine = ++request.current;
		setSaving( true );
		setError( '' );
		setFix( null );
		setMissing( null );
		try {
			await onRedirect( to, id, anyway );
		} catch ( e ) {
			if ( mine !== request.current ) {
				return;
			}
			setError( errorMessage( e ) );
			setFix( targetFix( e ) );
			setMissing(
				( e as { code?: string } )?.code ===
					'wpfair_redirect_target_not_found'
					? { target: to, postId: id }
					: null
			);
		} finally {
			setSaving( false );
		}
	};

	const pick = ( item: PickItem ) => {
		setTarget( pathOf( item.url ) );
		setPostId( item.id );
	};

	return (
		<Drawer.Root
			swipeDirection="right"
			open={ urls.length > 0 }
			onOpenChange={ ( next ) => ! next && ! saving && guard.request() }
		>
			<Drawer.Popup size="medium">
				<Drawer.Header>
					<Drawer.Title>
						{ urls.length === 1
							? __( 'Redirect this URL', 'wpfair-redirect' )
							: sprintf(
									/* translators: %d: number of URLs */
									__( 'Redirect %d URLs', 'wpfair-redirect' ),
									urls.length
								) }
					</Drawer.Title>
					<Drawer.CloseIconButton />
				</Drawer.Header>
				<Drawer.Content>
					<Stack direction="column" gap="lg">
						{ error && (
							<div ref={ notice } tabIndex={ -1 }>
								<Notice.Root
									intent={ missing ? 'warning' : 'error' }
									role="alert"
								>
									<Notice.Description>
										{ error }
									</Notice.Description>
									{ missing && (
										<Notice.Actions>
											<Notice.ActionButton
												onClick={ () =>
													redirect(
														missing.target,
														missing.postId,
														true
													)
												}
											>
												{ __(
													'Create anyway',
													'wpfair-redirect'
												) }
											</Notice.ActionButton>
										</Notice.Actions>
									) }
									{ fix && (
										<Notice.Actions>
											<Notice.ActionButton
												onClick={ () => {
													// Only while the field still holds what was refused.
													if (
														target.trim() ===
														fix.value.replace(
															/^https:\/\//,
															''
														)
													) {
														setTarget( fix.value );
														setPostId( 0 );
													}
													setError( '' );
													setFix( null );
												} }
											>
												{ __(
													'Add https://',
													'wpfair-redirect'
												) }
											</Notice.ActionButton>
										</Notice.Actions>
									) }
								</Notice.Root>
							</div>
						) }
						<Stack direction="column" gap="xs">
							{ urls.slice( 0, 5 ).map( ( url ) => (
								<span key={ url } className="fair-code">
									{ url }
								</span>
							) ) }
							{ urls.length > 5 && (
								<Text variant="body-sm" className="fair-muted">
									{ sprintf(
										/* translators: %d: number of further URLs */
										__( 'and %d more', 'wpfair-redirect' ),
										urls.length - 5
									) }
								</Text>
							) }
						</Stack>
						<PickList
							key={ key }
							picked={ postId }
							onPick={ pick }
							suggestions={
								suggestions?.map( ( item ) => ( {
									...item,
									badge: (
										<Badge
											className="fair-nowrap"
											intent={
												item.score >= 80
													? 'stable'
													: 'informational'
											}
										>
											{ sprintf(
												/* translators: %d: how closely the URLs match, in percent; use the percent format of your language */
												__(
													'%d%% similar',
													'wpfair-redirect'
												),
												item.score
											) }
										</Badge>
									),
								} ) ) ?? null
							}
							noSuggestions={
								single
									? __(
											'No post has a similar URL. Search for one or enter a target URL.',
											'wpfair-redirect'
										)
									: undefined
							}
							description={
								single
									? __(
											'Without a search, posts with a similar URL are listed.',
											'wpfair-redirect'
										)
									: undefined
							}
						/>
						<form
							onSubmit={ ( event ) => {
								event.preventDefault();
								redirect();
							} }
						>
							<Stack direction="row" gap="sm" align="end">
								<InputControl
									label={ __(
										'Target URL',
										'wpfair-redirect'
									) }
									placeholder={
										/* translators: example path in an empty field; translate the words, keep the slash and the hyphens */
										__( '/new-page', 'wpfair-redirect' )
									}
									value={ target }
									onValueChange={ ( value ) => {
										setTarget( value );
										setPostId( 0 );
									} }
								/>
								<Button
									type="submit"
									loading={ saving }
									disabled={ saving || ! target.trim() }
								>
									{ __(
										'Create redirect',
										'wpfair-redirect'
									) }
								</Button>
							</Stack>
						</form>
					</Stack>
				</Drawer.Content>
			</Drawer.Popup>
			{ guard.dialog }
		</Drawer.Root>
	);
}
