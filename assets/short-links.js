/**
 * Block editor: a "Short link" button in the format toolbar (#59). Select text, then search a short link
 * of wpfair Redirect or create one, and the text becomes a link to it. Without selected text the short URL
 * itself is inserted. Plain script without a build step, like assets/editor.js; the texts come translated
 * from PHP (window.wpfairRedirectShortLinks, src/class-editor-links.php).
 *
 * @param {Object} wp     The WordPress globals.
 * @param {Object} config Texts, defaults and the REST path from PHP.
 */
( function ( wp, config ) {
	if ( ! config ) {
		return;
	}
	const h = wp.element.createElement;
	const { useState, useEffect, useRef, Fragment } = wp.element;
	const { registerFormatType, applyFormat, insert, create } = wp.richText;
	const { RichTextToolbarButton } = wp.blockEditor;
	const {
		Modal,
		Button,
		TextControl,
		ToggleControl,
		Spinner,
		Notice,
		__experimentalVStack: VStack,
	} = wp.components;
	const t = config.texts;
	const Stack =
		VStack ||
		function ( props ) {
			return h(
				'div',
				{ className: 'fair-short-links__stack' },
				props.children
			);
		};

	/**
	 * The rel attribute of an inserted link.
	 *
	 * @param {boolean} sponsored Paid or affiliate link.
	 * @param {boolean} nofollow  Hidden from search engines.
	 * @return {string} rel value, or '' for none.
	 */
	function rel( sponsored, nofollow ) {
		return [ nofollow ? 'nofollow' : '', sponsored ? 'sponsored' : '' ]
			.filter( Boolean )
			.join( ' ' );
	}

	/**
	 * The editor value with the selection, or the URL itself when nothing is selected, linked.
	 *
	 * @param {Object} value   Rich text value.
	 * @param {string} url     Short link URL.
	 * @param {Object} options sponsored, nofollow, newTab.
	 * @return {Object} New value.
	 */
	function link( value, url, options ) {
		const attributes = { url };
		const relValue = rel( options.sponsored, options.nofollow );
		if ( relValue ) {
			attributes.rel = relValue;
		}
		if ( options.newTab ) {
			attributes.target = '_blank';
		}
		const format = { type: 'core/link', attributes };
		if ( value.start === value.end ) {
			const text = create( { text: url } );
			const inserted = insert( value, text );
			return applyFormat(
				inserted,
				format,
				value.start,
				value.start + url.length
			);
		}
		return applyFormat( value, format );
	}

	function Dialog( { value, onChange, onClose } ) {
		const [ search, setSearch ] = useState( '' );
		const [ results, setResults ] = useState( [] );
		const [ loading, setLoading ] = useState( false );
		const [ error, setError ] = useState( '' );
		const [ name, setName ] = useState( '' );
		const [ target, setTarget ] = useState( '' );
		const [ saving, setSaving ] = useState( false );
		const [ sponsored, setSponsored ] = useState( !! config.sponsored );
		const [ newTab, setNewTab ] = useState( false );
		// A reply that arrives after the dialog closed must not change the post any more.
		const open = useRef( true );
		useEffect( function () {
			return function () {
				open.current = false;
			};
		}, [] );

		useEffect(
			function () {
				let current = true;
				setLoading( true );
				const timer = setTimeout( function () {
					wp.apiFetch( {
						path: wp.url.addQueryArgs( config.path, {
							kind: 'short',
							// Turned off links answer with a 404; they are not offered.
							enabled: true,
							search,
							per_page: 8,
							orderby: 'hits',
							order: 'desc',
							_fields: 'id,source,source_url,target,nofollow',
						} ),
					} ).then(
						function ( rows ) {
							if ( current ) {
								setResults( rows );
								setLoading( false );
							}
						},
						function ( e ) {
							if ( current ) {
								setError( ( e && e.message ) || t.failed );
								setLoading( false );
							}
						}
					);
				}, 250 );
				return function () {
					current = false;
					clearTimeout( timer );
				};
			},
			[ search ]
		);

		function choose( row ) {
			onChange(
				link( value, row.source_url, {
					sponsored,
					nofollow: !! row.nofollow,
					newTab,
				} )
			);
			onClose();
		}

		function createLink() {
			setSaving( true );
			setError( '' );
			wp.apiFetch( {
				path: config.path,
				method: 'POST',
				data: { kind: 'short', source: name, target },
			} ).then(
				function ( row ) {
					if ( ! open.current ) {
						return;
					}
					setSaving( false );
					choose( row );
				},
				function ( e ) {
					if ( ! open.current ) {
						return;
					}
					setSaving( false );
					// The field message of an invalid input is more useful than the summary.
					const params = ( e && e.data && e.data.params ) || {};
					setError(
						Object.values( params )[ 0 ] ||
							( e && e.message ) ||
							t.failed
					);
				}
			);
		}

		return h(
			Modal,
			{
				title: t.title,
				// Not while a new link is saved: the reply would come back to a closed dialog.
				onRequestClose() {
					if ( ! saving ) {
						onClose();
					}
				},
				className: 'fair-short-links',
			},
			h(
				Stack,
				{ spacing: 4 },
				error &&
					h(
						Notice,
						{ status: 'error', isDismissible: false },
						error
					),
				h( TextControl, {
					label: t.search,
					value: search,
					onChange: setSearch,
					__nextHasNoMarginBottom: true,
					__next40pxDefaultSize: true,
				} ),
				loading
					? h( Spinner )
					: h(
							'ul',
							{
								className: 'fair-short-links__results',
								role: 'list',
							},
							results.length
								? results.map( function ( row ) {
										return h(
											'li',
											{ key: row.id },
											h(
												Button,
												{
													variant: 'tertiary',
													// Not while a new link is saved: that one is inserted when it is ready.
													disabled: saving,
													onClick() {
														choose( row );
													},
												},
												h( 'strong', null, row.source ),
												h( 'span', null, row.target )
											)
										);
									} )
								: h( 'li', null, t.none )
						),
				h( 'h2', { className: 'fair-short-links__heading' }, t.create ),
				h( TextControl, {
					label: t.name,
					help: config.base + ( name || t.namePlaceholder ),
					value: name,
					onChange: setName,
					__nextHasNoMarginBottom: true,
					__next40pxDefaultSize: true,
				} ),
				h( TextControl, {
					label: t.target,
					placeholder: 'https://',
					type: 'url',
					value: target,
					onChange: setTarget,
					__nextHasNoMarginBottom: true,
					__next40pxDefaultSize: true,
				} ),
				h( ToggleControl, {
					label: t.sponsored,
					help: t.sponsoredHelp,
					checked: sponsored,
					onChange: setSponsored,
					__nextHasNoMarginBottom: true,
				} ),
				h( ToggleControl, {
					label: t.newTab,
					checked: newTab,
					onChange: setNewTab,
					__nextHasNoMarginBottom: true,
				} ),
				h(
					'div',
					{ className: 'fair-short-links__actions' },
					h(
						Button,
						{
							variant: 'tertiary',
							disabled: saving,
							onClick: onClose,
						},
						t.cancel
					),
					h(
						Button,
						{
							variant: 'primary',
							isBusy: saving,
							disabled:
								saving || ! name.trim() || ! target.trim(),
							onClick: createLink,
						},
						t.createAndInsert
					)
				)
			)
		);
	}

	/**
	 * The toolbar button and, while open, the dialog.
	 *
	 * @param {Object} props Format edit props: value and onChange of the rich text.
	 */
	function Edit( props ) {
		const [ open, setOpen ] = useState( false );
		return h(
			Fragment,
			null,
			h( RichTextToolbarButton, {
				icon: 'admin-links',
				title: t.button,
				onClick() {
					setOpen( true );
				},
				isActive: open,
			} ),
			open &&
				h( Dialog, {
					value: props.value,
					onChange: props.onChange,
					onClose() {
						setOpen( false );
					},
				} )
		);
	}

	registerFormatType( 'wpfair-redirect/short-link', {
		title: t.button,
		tagName: 'span',
		className: 'fair-short-link',
		// It inserts a link: WordPress leaves it out where links are not allowed (button text, nested links).
		interactive: true,
		edit: Edit,
	} );
} )( window.wp, window.wpfairRedirectShortLinks );
