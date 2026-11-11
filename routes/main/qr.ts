/**
 * QR codes for short links (#62), made in the browser: no public endpoint, no external service.
 */
import { encode } from 'uqr';

/** Light margin around the code in modules, as the QR standard asks for. */
const BORDER = 4;

/**
 * Dark modules of the code for a URL, with the margin. Error correction H: the code still reads with
 * up to 30 % damaged, for print that gets scratched or folded. A long URL that does not fit takes the
 * next lower level; one that fits no level throws a RangeError.
 *
 * @param url Short link URL.
 */
export function qrModules( url: string ): boolean[][] {
	for ( const ecc of [ 'H', 'Q', 'M' ] as const ) {
		try {
			return encode( url, { ecc, border: BORDER } ).data;
		} catch {}
	}
	return encode( url, { ecc: 'L', border: BORDER } ).data;
}

/**
 * The code as an SVG document: one path of 1×1 squares, black on white, crisp at any size.
 *
 * @param url Short link URL.
 */
export function qrSvg( url: string ): string {
	const modules = qrModules( url );
	const size = modules.length;
	const path = modules
		.flatMap( ( row, y ) =>
			row.map( ( dark, x ) => ( dark ? `M${ x } ${ y }h1v1h-1z` : '' ) )
		)
		.join( '' );
	return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${ size } ${ size }" width="${
		size * 10
	}" height="${ size * 10 }" shape-rendering="crispEdges"><rect width="${ size }" height="${ size }" fill="#fff"/><path d="${ path }" fill="#000"/></svg>`;
}

/**
 * The code as a PNG or JPEG of about 1,000 pixels, each module a whole number of pixels so it stays sharp;
 * white behind it, so a JPEG has no black background.
 *
 * @param url  Short link URL.
 * @param type image/png or image/jpeg.
 */
export function qrImage(
	url: string,
	type: 'image/png' | 'image/jpeg' = 'image/png'
): Promise< Blob > {
	const modules = qrModules( url );
	const scale = Math.max( 1, Math.floor( 1000 / modules.length ) );
	const canvas = document.createElement( 'canvas' );
	canvas.width = canvas.height = modules.length * scale;
	const context = canvas.getContext( '2d' );
	if ( ! context ) {
		return Promise.reject( new Error( 'No canvas' ) );
	}
	context.fillStyle = '#fff';
	context.fillRect( 0, 0, canvas.width, canvas.height );
	context.fillStyle = '#000';
	modules.forEach( ( row, y ) =>
		row.forEach( ( dark, x ) => {
			if ( dark ) {
				context.fillRect( x * scale, y * scale, scale, scale );
			}
		} )
	);
	return new Promise( ( resolve, reject ) =>
		canvas.toBlob(
			( blob ) =>
				blob ? resolve( blob ) : reject( new Error( 'No image' ) ),
			type,
			// Quality of a JPEG: high, so the edges of the modules stay clean for scanning.
			0.95
		)
	);
}

/**
 * File name for a short link's code: `qr-go-partner.svg` for /go/partner.
 *
 * @param source    Source path of the short link.
 * @param extension svg, png or jpg.
 */
export const qrFilename = (
	source: string,
	extension: 'svg' | 'png' | 'jpg'
) =>
	`qr-${
		source
			.replace( /^\/+|\/+$/g, '' )
			.replace( /[^a-z0-9-]+/gi, '-' )
			.toLowerCase() || 'link'
	}.${ extension }`;
