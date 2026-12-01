// The import dialog runs its batches until done, however many (#207).
import { expect, test } from 'vitest';
import { runBatches } from '../routes/main/api';
import type { BatchResult } from '../routes/main/api';

const batch = ( next: number, done: boolean ): BatchResult => ( {
	processed: 1,
	created: 1,
	exists: 0,
	skipped: 0,
	reasons: {},
	examples: [],
	next,
	done,
	total: 1001,
} );

test( 'runBatches goes on past 1,000 batches until one says done (#207)', async () => {
	const totals = await runBatches(
		async ( offset ) => batch( offset + 1, offset + 1 >= 1001 ),
		() => {}
	);
	expect( totals.created ).toBe( 1001 );
	expect( totals.done ).toBe( true );
} );

test( 'runBatches stops with an error when a batch does not move on', async () => {
	await expect(
		runBatches(
			async () => batch( 0, false ),
			() => {}
		)
	).rejects.toThrow( 'The job did not move on.' );
} );
