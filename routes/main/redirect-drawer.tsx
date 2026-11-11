/**
 * The drawer that redirects URLs of this site to one target. Shared by the 404 log and the broken links
 * (#89), so both lead to the same fix. One search field on top (#113): empty, it lists the suggested posts
 * for a single URL; typing searches all posts and pages. Picking one fills the target URL below.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Button,
	Drawer,
	InputControl,
	Notice,
	Stack,
	Text,
	VisuallyHidden,
} from '@wordpress/ui';
import {
	errorMessage,
	SkeletonBlock,
	useDiscardGuard,
	useLeaveWarning,
} from '../../src/patterns';
import { targetFix } from './api';
import type { Suggestion } from './api';
import { usePostSearch, type PostResult } from './post-search';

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
	/** Creates the redirects; a thrown error stays in the drawer. */
	onRedirect: ( target: string, postId: number ) => Promise< void >;
} ) {
	const [ target, setTarget ] = useState( '' );
	// The post picked from the list; the redirect then follows it when its URL changes. Typing clears it.
	const [ postId, setPostId ] = useState( 0 );
	const [ search, setSearch ] = useState( '' );
	const { results, pending } = usePostSearch( search );
	const [ suggestions, setSuggestions ] = useState< Suggestion[] | null >(
		null
	);
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( '' );
	// The corrected target the server offers with the error (#104).
	const [ fix, setFix ] = useState< ReturnType< typeof targetFix > >( null );
	const key = urls.join( '\n' );
	// A typed or picked target is a change: closing asks first, leaving the page warns (#111).
	const dirty = urls.length > 0 && '' !== target.trim();
	const guard = useDiscardGuard( dirty, onClose );
	useLeaveWarning( dirty );
	const single = urls.length === 1 && !! loadSuggestions;
	const searching = search.trim().length >= 2;

	useEffect( () => {
		setTarget( '' );
		setPostId( 0 );
		setSearch( '' );
		setError( '' );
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

	const redirect = async () => {
		setSaving( true );
		setError( '' );
		setFix( null );
		try {
			await onRedirect( target.trim(), postId );
		} catch ( e ) {
			setError( errorMessage( e ) );
			setFix( targetFix( e ) );
		} finally {
			setSaving( false );
		}
	};

	const pick = ( item: PostResult ) => {
		setTarget( pathOf( item.url ) );
		setPostId( item.id );
	};

	const list: ( PostResult & { score?: number } )[] = searching
		? results
		: ( suggestions ?? [] );

	let empty = '';
	if ( searching && ! pending && ! results.length ) {
		empty = __( 'No post or page matches the search.', 'fair-redirect' );
	} else if ( ! searching && single && suggestions?.length === 0 ) {
		empty = __(
			'No post has a similar URL. Search for one or enter a target URL.',
			'fair-redirect'
		);
	}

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
							? __( 'Redirect this URL', 'fair-redirect' )
							: sprintf(
									/* translators: %d: number of URLs */
									__( 'Redirect %d URLs', 'fair-redirect' ),
									urls.length
								) }
					</Drawer.Title>
					<Drawer.CloseIconButton />
				</Drawer.Header>
				<Drawer.Content>
					<Stack direction="column" gap="lg">
						{ error && (
							<Notice.Root intent="error" role="alert">
								<Notice.Description>
									{ error }
								</Notice.Description>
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
												'fair-redirect'
											) }
										</Notice.ActionButton>
									</Notice.Actions>
								) }
							</Notice.Root>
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
										__( 'and %d more', 'fair-redirect' ),
										urls.length - 5
									) }
								</Text>
							) }
						</Stack>
						<Stack direction="column" gap="sm">
							<InputControl
								label={ __(
									'Search posts and pages',
									'fair-redirect'
								) }
								description={
									single
										? __(
												'Without a search, posts with a similar URL are listed.',
												'fair-redirect'
											)
										: undefined
								}
								value={ search }
								onValueChange={ setSearch }
							/>
							{ ! searching && single && suggestions === null && (
								<SkeletonBlock rows={ 3 } />
							) }
							{ /* One live region: the number found while searching, or why the list is empty. */ }
							<div role="status">
								{ searching &&
									! pending &&
									results.length > 0 && (
										<VisuallyHidden>
											{ sprintf(
												/* translators: %d: number of posts and pages found */
												_n(
													'%d post or page found.',
													'%d posts and pages found.',
													results.length,
													'fair-redirect'
												),
												results.length
											) }
										</VisuallyHidden>
									) }
								{ empty && (
									<Text
										variant="body-sm"
										className="fair-muted"
									>
										{ empty }
									</Text>
								) }
							</div>
							{ list.length > 0 && (
								<ul className="fair-pick-list">
									{ list.map( ( item ) => (
										<li key={ item.id }>
											<Button
												variant="unstyled"
												className="fair-pick"
												aria-pressed={
													item.id === postId
												}
												onClick={ () => pick( item ) }
											>
												<span className="fair-pick__text">
													<span className="fair-pick__title">
														{ item.title ||
															__(
																'(no title)',
																'fair-redirect'
															) }
													</span>
													<span className="fair-pick__url fair-code">
														{ pathOf( item.url ) }
													</span>
												</span>
												{ item.score !== undefined && (
													<Badge
														className="fair-nowrap"
														intent={
															item.score >= 80
																? 'stable'
																: 'informational'
														}
													>
														{ sprintf(
															/* translators: %d: how closely the URLs match, in percent */
															__(
																'%d %% similar',
																'fair-redirect'
															),
															item.score
														) }
													</Badge>
												) }
											</Button>
										</li>
									) ) }
								</ul>
							) }
						</Stack>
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
										'fair-redirect'
									) }
									placeholder={
										/* translators: example path in an empty field; translate the words, keep the slash and the hyphens */
										__( '/new-page', 'fair-redirect' )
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
									{ __( 'Create redirect', 'fair-redirect' ) }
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
