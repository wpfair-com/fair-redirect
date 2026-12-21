/**
 * The editor, opened from Broken links with `wpfair-redirect-link` (#120, #163), shows where the broken link
 * sits. Block editor: selects the block that holds it, outlines the link and names it by its text (#182).
 * Classic Editor: selects the link in the visual or the text tab. Elementor: selects the widget that holds
 * it, which opens its settings, and outlines the link. The outline stays until the next click or key press.
 * Each scrolls to the link; none changes the content.
 * A link the content does not hold (a field, a reusable block, a template) gets a notice instead. Plain
 * script without a build step; the URL, the editor and the texts come from Editor_Links::link_jump().
 *
 * @param {Object} wp     The WordPress globals.
 * @param {Object} config URL of the link, the editor, the post and the texts.
 */
( function ( wp, config ) {
	if ( ! config || ! config.url ) {
		return;
	}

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

	const first = function ( root, base ) {
		return Array.prototype.find.call(
			root.querySelectorAll( 'a[href], img[src]' ),
			function ( element ) {
				return isTarget( element, base );
			}
		);
	};

	// Scrolls to the element and outlines it until the next click or key press, in the page or the canvas.
	// The outline lives in the editor's view only: it goes before the editor reads the edited text from
	// the page, and the style attribute is restored as it was (also absent), so nothing reaches the content.
	const flash = function ( element ) {
		element.scrollIntoView( { block: 'center' } );
		const before = element.getAttribute( 'style' );
		element.style.outline =
			'2px solid var(--wp-admin-theme-color, #3858e9)';
		element.style.outlineOffset = '2px';
		const docs = [ document, element.ownerDocument ];
		const listen = function ( method ) {
			docs.forEach( function ( doc ) {
				doc[ method ]( 'pointerdown', clear, true );
				doc[ method ]( 'keydown', clear, true );
			} );
		};
		const clear = function () {
			listen( 'removeEventListener' );
			if ( before === null ) {
				element.removeAttribute( 'style' );
			} else {
				element.setAttribute( 'style', before );
			}
		};
		listen( 'addEventListener' );
	};

	// The link's text, or an image's alt, short enough for a snackbar; like the list's text (#166).
	const label = function ( element ) {
		const image =
			element.tagName === 'IMG'
				? element
				: element.querySelector( 'img' );
		const text = (
			element.textContent.trim() ||
			( image && image.getAttribute( 'alt' ) ) ||
			''
		)
			.replace( /\s+/g, ' ' )
			.trim();
		return text.length > 60 ? text.slice( 0, 59 ) + '…' : text;
	};

	// Asks `ready` every 200 ms; once it answers true, or after `limit` ms, removes the parameter from the
	// address (a reload should not jump again) and calls `run`.
	const wait = function ( ready, run, limit = 5000 ) {
		const started = Date.now();
		const timer = window.setInterval( function () {
			if ( ready() || Date.now() - started > limit ) {
				window.clearInterval( timer );
				const url = new URL( window.location.href );
				url.searchParams.delete( 'wpfair-redirect-link' );
				window.history.replaceState( null, '', url.toString() );
				run();
			}
		}, 200 );
	};

	const block = function () {
		const { select, dispatch } = wp.data;

		// The link in the block's saved HTML, or undefined.
		const holds = function ( item, base ) {
			return first(
				new window.DOMParser().parseFromString(
					wp.blocks.getBlockContent( item ),
					'text/html'
				),
				base
			);
		};

		// The innermost block that holds the link: a group holds what its children hold.
		const find = function ( blocks, base ) {
			for ( let i = 0; i < blocks.length; i++ ) {
				const inner = find( blocks[ i ].innerBlocks || [], base );
				if ( inner ) {
					return inner;
				}
				if ( holds( blocks[ i ], base ) ) {
					return blocks[ i ];
				}
			}
			return null;
		};

		const mark = function ( clientId, base ) {
			const frame = document.querySelector(
				'iframe[name="editor-canvas"]'
			);
			const doc = ( frame && frame.contentDocument ) || document;
			const element = doc.querySelector(
				'[data-block="' + clientId + '"]'
			);
			if ( element ) {
				flash( first( element, base ) || element );
			}
		};

		// Once the post and its blocks are loaded and have settled: while the editor sets up it replaces
		// the blocks and clears the selection, which would undo an early jump.
		let last = null;
		let steady = 0;
		wait(
			function () {
				const editor = select( 'core/editor' );
				const blocks =
					editor && editor.getCurrentPostId()
						? select( 'core/block-editor' ).getBlocks()
						: null;
				steady =
					blocks && blocks.length && blocks === last ? steady + 1 : 0;
				last = blocks;
				return steady >= 3;
			},
			function () {
				const base =
					select( 'core/editor' ).getPermalink() ||
					window.location.href;
				const found = find(
					select( 'core/block-editor' ).getBlocks(),
					base
				);
				if ( ! found ) {
					dispatch( 'core/notices' ).createNotice(
						'warning',
						config.missing,
						{ isDismissible: true }
					);
					return;
				}
				dispatch( 'core/block-editor' ).selectBlock( found.clientId );
				// The canvas renders the selection in the next frames.
				window.setTimeout( function () {
					mark( found.clientId, base );
				}, 300 );
				const name = label( holds( found, base ) );
				dispatch( 'core/notices' ).createNotice(
					'info',
					name
						? config.named.replace( '%s', function () {
								return name;
							} )
						: config.found,
					{ type: 'snackbar' }
				);
			}
		);
	};

	// Start and end of the opening tag of the link (or image) in the HTML of the text tab. A `>` inside a
	// quoted attribute does not end the tag; comments (also one left open) are matched to be skipped.
	const tagRange = function ( html, base ) {
		const pattern =
			/<!--[\s\S]*?(?:-->|$)|<(a|img)\b(?:"[^"]*"|'[^']*'|[^'">])*>/gi;
		let match;
		while ( ( match = pattern.exec( html ) ) ) {
			if ( ! match[ 1 ] ) {
				continue;
			}
			const element = new window.DOMParser().parseFromString(
				match[ 0 ],
				'text/html'
			).body.firstElementChild;
			if ( element && isTarget( element, base ) ) {
				return [ match.index, match.index + match[ 0 ].length ];
			}
		}
		return null;
	};

	// The text tab grows with its text, so the page scrolls: a hidden copy of the textarea, as wide and
	// with the same font, holding the text up to the tag, measures how far down the tag is.
	const scrollText = function ( area, position ) {
		const copy = document.createElement( 'textarea' );
		const style = window.getComputedStyle( area );
		[
			'boxSizing',
			'fontFamily',
			'fontSize',
			'lineHeight',
			'letterSpacing',
			'padding',
			'border',
			'whiteSpace',
			'overflowWrap',
		].forEach( function ( name ) {
			copy.style[ name ] = style[ name ];
		} );
		copy.style.position = 'absolute';
		copy.style.visibility = 'hidden';
		copy.style.height = '0';
		copy.style.width = area.offsetWidth + 'px';
		copy.value = area.value.slice( 0, position );
		document.body.appendChild( copy );
		const top = copy.scrollHeight;
		copy.remove();
		area.scrollTop = Math.max( 0, top - area.clientHeight / 2 );
		window.scrollTo(
			0,
			area.getBoundingClientRect().top +
				window.scrollY +
				top -
				area.scrollTop -
				window.innerHeight / 2
		);
	};

	const classic = function () {
		const wrap = document.getElementById( 'wp-content-wrap' );
		wait(
			function () {
				const editor =
					window.tinymce && window.tinymce.get( 'content' );
				return (
					!! ( wrap && wrap.classList.contains( 'html-active' ) ) ||
					!! ( editor && editor.initialized )
				);
			},
			function () {
				const editor =
					window.tinymce && window.tinymce.get( 'content' );
				if ( editor && ! editor.isHidden() ) {
					const element = first( editor.getBody(), config.base );
					if ( element ) {
						editor.focus();
						editor.selection.select( element );
						element.scrollIntoView( { block: 'center' } );
						return;
					}
				} else {
					const area = document.getElementById( 'content' );
					const range = area && tagRange( area.value, config.base );
					if ( range ) {
						area.focus();
						area.setSelectionRange( range[ 0 ], range[ 1 ] );
						scrollText( area, range[ 0 ] );
						return;
					}
				}
				const notice = document.createElement( 'div' );
				notice.className = 'notice notice-warning';
				notice.appendChild(
					document.createElement( 'p' )
				).textContent = config.missing;
				const anchor = document.querySelector( '.wp-header-end' );
				if ( anchor ) {
					anchor.after( notice );
				}
			}
		);
	};

	const elementor = function () {
		// The post's own content in the preview, not the header or footer around it.
		const content = function () {
			const frame = document.getElementById( 'elementor-preview-iframe' );
			return (
				frame &&
				frame.contentDocument &&
				frame.contentDocument.querySelector(
					'[data-elementor-id="' + config.post + '"]'
				)
			);
		};
		wait(
			function () {
				// Elementor has set up the editor (a selection before that is dropped) and rendered the
				// widgets into the preview.
				const root =
					window.elementor && window.elementor.loaded && content();
				return !! ( root && root.querySelector( '[data-id]' ) );
			},
			function () {
				const root = content();
				const element = root && first( root, config.base );
				const widget = element && element.closest( '[data-id]' );
				const container =
					widget &&
					window.elementor.getContainer(
						widget.getAttribute( 'data-id' )
					);
				if ( ! container ) {
					if ( window.elementor && window.elementor.notifications ) {
						window.elementor.notifications.showToast( {
							message: config.missing,
						} );
					}
					return;
				}
				window.$e.run( 'document/elements/select', { container } );
				// Selecting renders the widget again; mark the link once it has.
				window.setTimeout( function () {
					const again = first( content() || root, config.base );
					if ( again ) {
						flash( again );
					}
				}, 300 );
			},
			// Elementor loads its editor and the preview slowly on some sites.
			20000
		);
	};

	if ( config.editor === 'classic' ) {
		classic();
	} else if ( config.editor === 'elementor' ) {
		elementor();
	} else {
		block();
	}
} )( window.wp, window.wpfairRedirectLinkJump );
