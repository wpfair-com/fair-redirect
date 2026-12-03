/**
 * The version lives in three places (.wpfair/.claude/rules/releases.md): the plugin header `Version:`,
 * `readme.txt` `Stable tag:` and `package.json`. bin/version-set.mts writes it; no file access here, so it
 * stays testable.
 */

// MAJOR.MINOR.PATCH with an optional pre-release: 1.2.0, 1.2.0-beta.1.
const VERSION =
	/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(-[0-9a-z]+(\.[0-9a-z]+)*)?$/;

export type VersionFiles = { header: string; readme: string; pkg: string };

/** Returns the three files with the new version, or why it refuses. */
export function setVersion(
	files: VersionFiles,
	version: string
): VersionFiles | string {
	if ( ! VERSION.test( version ) ) {
		return `"${ version }" is not a version like 1.2.0 or 1.2.0-beta.1.`;
	}
	const replace = ( text: string, pattern: RegExp, name: string ) => {
		if ( ! pattern.test( text ) ) {
			throw new Error( `${ name } not found.` );
		}
		return text.replace( pattern, `$1${ version }` );
	};
	try {
		return {
			header: replace(
				files.header,
				/^( \* Version:\s+)\S+$/m,
				'Version: in the plugin header'
			),
			readme: replace(
				files.readme,
				/^(Stable tag:\s*)\S+$/m,
				'Stable tag: in readme.txt'
			),
			pkg: replace(
				files.pkg,
				/^(\t"version": ")[^"]+/m,
				'"version" in package.json'
			),
		};
	} catch ( error ) {
		return ( error as Error ).message;
	}
}

/** The version each of the three places holds, `null` where it is missing. */
export function readVersions(
	files: VersionFiles
): Record< keyof VersionFiles, string | null > {
	return {
		header: files.header.match( /^ \* Version:\s+(\S+)$/m )?.[ 1 ] ?? null,
		readme: files.readme.match( /^Stable tag:\s*(\S+)$/m )?.[ 1 ] ?? null,
		pkg: files.pkg.match( /^\t"version": "([^"]+)"/m )?.[ 1 ] ?? null,
	};
}

/** Heading (`<version> – <date>`) and list lines of the readme.txt changelog entry of `version`. */
function changelogParts(
	readme: string,
	version: string
): { heading: string; lines: string[] } | null {
	const parts =
		readme
			.split( /^== Changelog ==$/m )[ 1 ]
			?.split( /^== /m )[ 0 ]
			.split( /^= (.+) =$/m ) ?? [];
	const i = parts.findIndex(
		( part, n ) => n % 2 === 1 && part.split( ' – ' )[ 0 ] === version
	);
	return i < 0
		? null
		: {
				heading: parts[ i ],
				lines: ( parts[ i + 1 ] ?? '' )
					.split( '\n' )
					.filter( ( line ) => /^[*-]\s/.test( line ) ),
			};
}

/**
 * The list lines of the readme.txt changelog entry `= <version> – <date> =` (or `= <version> =`), without
 * the heading or the closing history link; `null` if missing or empty.
 */
export function changelogEntry(
	readme: string,
	version: string
): string | null {
	return changelogParts( readme, version )?.lines.join( '\n' ) || null;
}

/**
 * The two placeholders of the readme.txt template, `<YYYY-MM-DD>` and `<First version: …>`, still in the entry of
 * `version`. Only these: a finished entry may name HTML tags (`<br>`).
 */
export function changelogPlaceholders(
	readme: string,
	version: string
): string[] {
	const entry = changelogParts( readme, version );
	return entry
		? ( [ entry.heading, ...entry.lines ]
				.join( '\n' )
				.match( /<YYYY-MM-DD>|<First version[^<>\n]*>/g ) ?? [] )
		: [];
}
