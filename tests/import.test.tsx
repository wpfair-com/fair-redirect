// @vitest-environment jsdom
import {
	cleanup,
	fireEvent,
	render,
	screen,
	waitFor,
} from '@testing-library/react';
import { afterEach, beforeAll, expect, test } from 'vitest';
import {
	Steps,
	WizardFooter,
	checkCsvFile,
	dryRun,
	parseCsv,
} from '../src/patterns';
import { ImportDemo } from '../routes/dev/import-demo';

beforeAll( () => {
	globalThis.ResizeObserver ??= class {
		observe() {}
		unobserve() {}
		disconnect() {}
	};
} );
afterEach( cleanup );

test( 'parseCsv reads quotes, doubled quotes, commas, both line endings and a byte order mark', () => {
	expect( parseCsv( '﻿a,b\r\n"x, y","say ""hi"""\n\n1,\n' ) ).toEqual( {
		ok: true,
		rows: [
			[ 'a', 'b' ],
			[ 'x, y', 'say "hi"' ],
			[ '1', '' ],
		],
	} );
	expect( parseCsv( '"multi\nline",2' ) ).toEqual( {
		ok: true,
		rows: [ [ 'multi\nline', '2' ] ],
	} );
} );

test( 'parseCsv drops blank lines but keeps empty records for the dry run', () => {
	const result = parseCsv( 'title,status\n,\n\n   \nValid,active\n' );
	expect( result ).toEqual( {
		ok: true,
		rows: [
			[ 'title', 'status' ],
			[ '', '' ],
			[ 'Valid', 'active' ],
		],
	} );
	if ( result.ok ) {
		expect(
			dryRun( result.rows.slice( 1 ), { title: 0 } ).map(
				( r ) => r.status
			)
		).toEqual( [ 'error', 'import' ] );
	}
} );

test( 'parseCsv fails on an unclosed quote and names its line', () => {
	expect( parseCsv( 'title,status\r\n"Alpha,active\nBeta,draft' ) ).toEqual( {
		ok: false,
		reason: 'quote',
		line: 2,
	} );
} );

test( 'checkCsvFile accepts CSV up to the limit and names the problem otherwise', () => {
	expect( checkCsvFile( { name: 'a.csv', size: 10, type: '' } ) ).toEqual( {
		ok: true,
	} );
	expect(
		checkCsvFile( { name: 'a.txt', size: 10, type: 'text/plain' } )
	).toEqual( { ok: false, reason: 'type' } );
	expect(
		checkCsvFile( { name: 'a.csv', size: 0, type: 'text/csv' } )
	).toEqual( { ok: false, reason: 'empty' } );
	expect(
		checkCsvFile( { name: 'a.csv', size: 2048, type: 'text/csv' }, 1024 )
	).toEqual( { ok: false, reason: 'size' } );
} );

test( 'dryRun imports new rows, skips duplicates of existing items and earlier rows, rejects missing titles', () => {
	const rows = [ [ 'Old' ], [ 'New' ], [ '' ], [ 'new ' ] ];
	expect(
		dryRun( rows, { title: 0 }, [ 'old' ] ).map( ( r ) => [
			r.line,
			r.status,
			r.reason,
		] )
	).toEqual( [
		[ 1, 'skip', 'duplicate' ],
		[ 2, 'import', undefined ],
		[ 3, 'error', 'missing-title' ],
		[ 4, 'skip', 'duplicate' ],
	] );
	expect( dryRun( [ [ 'x' ] ], { title: -1 } )[ 0 ].status ).toBe( 'error' );
} );

test( 'Steps marks the current step for screen readers', () => {
	render( <Steps steps={ [ 'One', 'Two', 'Three' ] } current={ 1 } /> );
	expect(
		screen
			.getByText( 'Two' )
			.closest( 'li' )
			?.getAttribute( 'aria-current' )
	).toBe( 'step' );
	expect( screen.getByText( 'One' ).closest( 'li' )?.className ).toContain(
		'is-done'
	);
} );

test( 'WizardFooter shows the final action on the last step and no Back on the first', () => {
	const { rerender } = render(
		<WizardFooter
			step={ 0 }
			total={ 3 }
			onBack={ () => {} }
			onNext={ () => {} }
			finalAction={ <button>Import</button> }
		/>
	);
	expect( screen.getByText( 'Step 1 of 3' ) ).toBeTruthy();
	rerender(
		<WizardFooter
			step={ 2 }
			total={ 3 }
			onBack={ () => {} }
			onNext={ () => {} }
			finalAction={ <button>Import</button> }
		/>
	);
	expect( screen.getByRole( 'button', { name: 'Import' } ) ).toBeTruthy();
	expect( screen.queryByRole( 'button', { name: 'Next' } ) ).toBeNull();
} );

test( 'the demo runs from the sample file to a result per row', () => {
	window.history.replaceState( null, '', '/wp-admin/admin.php?page=x' );
	render( <ImportDemo /> );
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Use the sample file' } )
	);
	fireEvent.click( screen.getByRole( 'button', { name: 'Next' } ) );
	// The title column is preselected from the header.
	expect(
		screen.getByRole( 'radio', { name: 'title', checked: true } )
	).toBeTruthy();
	fireEvent.click( screen.getByRole( 'button', { name: 'Next' } ) );
	fireEvent.click( screen.getByRole( 'button', { name: 'Import 3 items' } ) );
	expect(
		screen.getByText( '3 imported, 2 skipped, 1 with errors.' )
	).toBeTruthy();
} );

const goToReview = () => {
	fireEvent.click( screen.getByRole( 'button', { name: 'Next' } ) );
	fireEvent.click( screen.getByRole( 'button', { name: 'Next' } ) );
};

test( 'a second import of the same file skips what the first one added', () => {
	render( <ImportDemo /> );
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Use the sample file' } )
	);
	goToReview();
	fireEvent.click( screen.getByRole( 'button', { name: 'Import 3 items' } ) );
	fireEvent.click(
		screen
			.getAllByRole( 'button', { name: 'Start a new import' } )
			.at( -1 )!
	);
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Use the sample file' } )
	);
	goToReview();
	expect( screen.getByText( /^Nothing to import/ ) ).toBeTruthy();
	const button = screen.getByRole( 'button', { name: 'Import 0 items' } );
	expect(
		button.hasAttribute( 'disabled' ) ||
			button.getAttribute( 'aria-disabled' ) === 'true'
	).toBe( true );
} );

const choose = ( file: File ) =>
	fireEvent.change(
		document.querySelector( 'input[type="file"]' ) as HTMLInputElement,
		{ target: { files: [ file ] } }
	);

test( 'an unreadable file and an unclosed quote show what to do', async () => {
	render( <ImportDemo /> );
	const broken = new File( [ 'x' ], 'broken.csv', { type: 'text/csv' } );
	broken.text = () => Promise.reject( new Error( 'gone' ) );
	choose( broken );
	expect( ( await screen.findByRole( 'alert' ) ).textContent ).toBe(
		'The file could not be read. Check that it is still there and choose it again.'
	);
	choose(
		new File( [ 'title\n"Alpha\nBeta' ], 'quote.csv', { type: 'text/csv' } )
	);
	await waitFor( () =>
		expect( screen.getByRole( 'alert' ).textContent ).toBe(
			'A quote on line 2 is never closed. Close it in the file and choose the file again.'
		)
	);
} );
