/**
 * CSV import without WordPress: parse, check the file, and a dry run that says per row what an import
 * would do. Plugins map the result to their own data; the dry run never writes anything.
 */

export type CsvParse =
	| { ok: true; rows: string[][] }
	/** A quote opened on file line `line` is never closed. */
	| { ok: false; reason: 'quote'; line: number };

/**
 * Parses CSV text: comma separated, double quotes, quotes doubled inside quotes, CRLF or LF, a leading
 * byte order mark (Excel) ignored. Blank lines are dropped; records with empty cells (`,`) are kept so
 * the dry run can report them. An unclosed quote fails instead of swallowing the rest of the file.
 */
export function parseCsv( input: string ): CsvParse {
	const text = input.replace( /^\uFEFF/, '' );
	const rows: string[][] = [];
	let row: string[] = [];
	let cell = '';
	let quoted = false;
	let hadQuote = false;
	let line = 1;
	let quoteLine = 1;
	const endRow = () => {
		row.push( cell );
		if ( row.length > 1 || hadQuote || cell.trim() !== '' ) {
			rows.push( row );
		}
		row = [];
		cell = '';
		hadQuote = false;
	};
	for ( let i = 0; i < text.length; i++ ) {
		const char = text[ i ];
		if ( char === '\n' ) {
			line++;
		}
		if ( quoted ) {
			if ( char === '"' && text[ i + 1 ] === '"' ) {
				cell += '"';
				i++;
			} else if ( char === '"' ) {
				quoted = false;
			} else {
				cell += char;
			}
		} else if ( char === '"' ) {
			quoted = true;
			hadQuote = true;
			quoteLine = line;
		} else if ( char === ',' ) {
			row.push( cell );
			cell = '';
		} else if ( char === '\n' || char === '\r' ) {
			if ( char === '\r' && text[ i + 1 ] === '\n' ) {
				i++;
				line++;
			} else if ( char === '\r' ) {
				line++;
			}
			endRow();
		} else {
			cell += char;
		}
	}
	if ( quoted ) {
		return { ok: false, reason: 'quote', line: quoteLine };
	}
	if ( cell !== '' || row.length || hadQuote ) {
		endRow();
	}
	return { ok: true, rows };
}

export type FileCheck =
	{ ok: true } | { ok: false; reason: 'type' | 'size' | 'empty' };

/** Checks a file before reading it: CSV only, at most `maxBytes`, not empty. */
export function checkCsvFile(
	file: { name: string; size: number; type: string },
	maxBytes = 1024 * 1024
): FileCheck {
	const isCsv =
		file.type === 'text/csv' || file.name.toLowerCase().endsWith( '.csv' );
	if ( ! isCsv ) {
		return { ok: false, reason: 'type' };
	}
	if ( file.size === 0 ) {
		return { ok: false, reason: 'empty' };
	}
	if ( file.size > maxBytes ) {
		return { ok: false, reason: 'size' };
	}
	return { ok: true };
}

export type RowResult = {
	/** 1-based record number below the header, so users can find the row. */
	line: number;
	title: string;
	status: 'import' | 'skip' | 'error';
	reason?: 'duplicate' | 'missing-title';
};

/**
 * Dry run: which rows would be imported, skipped as duplicates (of existing titles or earlier rows)
 * or rejected. `mapping.title` is the column index of the title; -1 means not mapped.
 */
export function dryRun(
	rows: string[][],
	mapping: { title: number },
	existingTitles: string[] = []
): RowResult[] {
	const seen = new Set(
		existingTitles.map( ( t ) => t.trim().toLowerCase() )
	);
	return rows.map( ( row, index ) => {
		const title = (
			mapping.title >= 0 ? ( row[ mapping.title ] ?? '' ) : ''
		).trim();
		const line = index + 1;
		if ( ! title ) {
			return { line, title, status: 'error', reason: 'missing-title' };
		}
		const key = title.toLowerCase();
		if ( seen.has( key ) ) {
			return { line, title, status: 'skip', reason: 'duplicate' };
		}
		seen.add( key );
		return { line, title, status: 'import' };
	} );
}
