/**
 * Block editor, opened from Broken links (#120): selects the block that holds the broken link, scrolls to
 * it and marks the link itself for 2 seconds. Plain script without a build step; the URL and the texts
 * come from Editor_Links::link_jump(). A link the blocks do not hold (a field, a reusable block, a block
 * that loads its content) gets a notice instead.
 *
 * @param {Object} wp     The WordPress globals.
 * @param {Object} config URL of the link and the texts.
 */
( function ( wp, config ) {
	if ( ! config || ! config.url ) {
		return;
	}
	const { select, dispatch } = wp.data;

	// Like the scan (Link_Scan::normalize()): absolute against the post's URL, without the fragment,
	// decoded where possible; //host/path takes the site's scheme on its own host name (any port, like
	// Path::is_local()) and https elsewhere.
	const normal = function ( url, base ) {
		let href;
		try {
			let value = url;
			if ( value.indexOf( '//' ) === 0 ) {
				const site = new URL( base );
				value =
					( new URL( 'https:' + value ).hostname === site.hostname
						? site.protocol
						: 'https:' ) + value;
			}
			const parsed = new URL( value, base );
			parsed.hash = '';
			href = parsed.href;
		} catch {
			href = url;
		}
		try {
			return decodeURI( href );
		} catch {
			return href;
		}
	};

	const isTarget = function ( element, base ) {
		const value =
			element.tagName === 'IMG'
				? element.getAttribute( 'src' )
				: element.getAttribute( 'href' );
		return !! value && normal( value, base ) === normal( config.url, base );
	};

	const holds = function ( html, base ) {
		const doc = new window.DOMParser().parseFromString( html, 'text/html' );
		return Array.prototype.some.call(
			doc.querySelectorAll( 'a[href], img[src]' ),
			function ( element ) {
				return isTarget( element, base );
			}
		);
	};

	// The innermost block that holds the link: a group holds what its children hold.
	const find = function ( blocks, base ) {
		for ( let i = 0; i < blocks.length; i++ ) {
			const inner = find( blocks[ i ].innerBlocks || [], base );
			if ( inner ) {
				return inner;
			}
			if ( holds( wp.blocks.getBlockContent( blocks[ i ] ), base ) ) {
				return blocks[ i ];
			}
		}
		return null;
	};

	const mark = function ( clientId, base ) {
		const frame = document.querySelector( 'iframe[name="editor-canvas"]' );
		const doc = ( frame && frame.contentDocument ) || document;
		const block = doc.querySelector( '[data-block="' + clientId + '"]' );
		if ( ! block ) {
			return;
		}
		const element =
			Array.prototype.find.call(
				block.querySelectorAll( 'a[href], img[src]' ),
				function ( candidate ) {
					return isTarget( candidate, base );
				}
			) || block;
		element.scrollIntoView( { block: 'center' } );
		const before = element.style.outline;
		const offset = element.style.outlineOffset;
		element.style.outline =
			'2px solid var(--wp-admin-theme-color, #3858e9)';
		element.style.outlineOffset = '2px';
		window.setTimeout( function () {
			element.style.outline = before;
			element.style.outlineOffset = offset;
		}, 2000 );
	};

	const run = function () {
		const base =
			select( 'core/editor' ).getPermalink() || window.location.href;
		const block = find( select( 'core/block-editor' ).getBlocks(), base );
		// A reload should not jump again.
		const url = new URL( window.location.href );
		url.searchParams.delete( 'fair-redirect-link' );
		window.history.replaceState( null, '', url.toString() );
		if ( ! block ) {
			dispatch( 'core/notices' ).createNotice(
				'warning',
				config.missing,
				{
					isDismissible: true,
				}
			);
			return;
		}
		dispatch( 'core/block-editor' ).selectBlock( block.clientId );
		// The canvas renders the selection in the next frames.
		window.setTimeout( function () {
			mark( block.clientId, base );
		}, 300 );
		dispatch( 'core/notices' ).createNotice( 'info', config.found, {
			type: 'snackbar',
		} );
	};

	// Once the post and its blocks are loaded and have settled: while the editor sets up it replaces the
	// blocks and clears the selection, which would undo an early jump. An empty post gives up after 5 s.
	const started = Date.now();
	let last = null;
	let steady = 0;
	const timer = window.setInterval( function () {
		const editor = select( 'core/editor' );
		const blocks =
			editor && editor.getCurrentPostId()
				? select( 'core/block-editor' ).getBlocks()
				: null;
		steady = blocks && blocks.length && blocks === last ? steady + 1 : 0;
		last = blocks;
		if ( steady >= 3 || Date.now() - started > 5000 ) {
			window.clearInterval( timer );
			run();
		}
	}, 200 );
} )( window.wp, window.fairRedirectLinkJump );
