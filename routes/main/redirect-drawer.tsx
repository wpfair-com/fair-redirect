/**
 * The drawer that redirects URLs of this site to one target: suggested posts for a single URL, or a target
 * URL. Shared by the 404 log and the broken links (#89), so both lead to the same fix.
 */
import { useEffect, useState } from '@wordpress/element';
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
import { SkeletonBlock } from '../../src/patterns';
import { message } from './api';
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
	/** Creates the redirects; a thrown error stays in the drawer. */
	onRedirect: ( target: string, postId: number ) => Promise< void >;
} ) {
	const [ target, setTarget ] = useState( '' );
	const [ suggestions, setSuggestions ] = useState< Suggestion[] | null >(
		null
	);
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( '' );
	const key = urls.join( '\n' );

	useEffect( () => {
		setTarget( '' );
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

	const redirect = async ( url: string, postId = 0 ) => {
		setSaving( true );
		setError( '' );
		try {
			await onRedirect( url, postId );
		} catch ( e ) {
			setError( message( e ) );
		} finally {
			setSaving( false );
		}
	};

	return (
		<Drawer.Root
			swipeDirection="right"
			open={ urls.length > 0 }
			onOpenChange={ ( next ) => ! next && onClose() }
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
							<Notice.Root intent="error">
								<Notice.Description>
									{ error }
								</Notice.Description>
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
						{ urls.length === 1 && (
							<Stack direction="column" gap="sm">
								<Text variant="heading-sm">
									{ __(
										'Suggested targets',
										'fair-redirect'
									) }
								</Text>
								{ suggestions === null && (
									<SkeletonBlock rows={ 3 } />
								) }
								{ suggestions?.length === 0 && (
									<Text
										variant="body-sm"
										className="fair-muted"
									>
										{ __(
											'No published post has a similar URL. Enter a target below.',
											'fair-redirect'
										) }
									</Text>
								) }
								{ suggestions?.map( ( s ) => (
									<Stack
										key={ s.id }
										direction="row"
										justify="space-between"
										align="center"
										gap="md"
									>
										<Stack direction="column" gap="xs">
											<Text variant="body-md">
												{ s.title ||
													__(
														'(no title)',
														'fair-redirect'
													) }
											</Text>
											<Stack
												direction="row"
												gap="sm"
												align="center"
												wrap="wrap"
											>
												<Text
													variant="body-sm"
													className="fair-muted fair-code"
												>
													{ pathOf( s.url ) }
												</Text>
												<Badge
													className="fair-nowrap"
													intent={
														s.score >= 80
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
														s.score
													) }
												</Badge>
											</Stack>
										</Stack>
										<Button
											variant="outline"
											className="fair-nowrap"
											disabled={ saving }
											onClick={ () =>
												redirect( '', s.id )
											}
										>
											{ __(
												'Redirect here',
												'fair-redirect'
											) }
										</Button>
									</Stack>
								) ) }
							</Stack>
						) }
						<form
							onSubmit={ ( event ) => {
								event.preventDefault();
								redirect( target );
							} }
						>
							<Stack direction="row" gap="sm" align="end">
								<InputControl
									label={ __(
										'Target URL',
										'fair-redirect'
									) }
									placeholder="/new-page"
									value={ target }
									onValueChange={ setTarget }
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
		</Drawer.Root>
	);
}
