/**
 * The Tools tab: find where a redirect comes from, test a URL, check every redirect, import and export.
 */
import { __ } from '@wordpress/i18n';
import { Stack, Text } from '@wordpress/ui';
import type { TraceState } from './api';
import { Health, Tester } from './diagnose';
import { ImportExport } from './import';
import { TracePanel } from './trace';

export function Tools( {
	trace,
	onTraceChange,
	onChanged,
}: {
	trace: {
		data?: TraceState;
		error?: string;
		loading: boolean;
		reload: () => void;
	};
	onTraceChange: ( state: TraceState ) => void;
	onChanged: () => void;
} ) {
	return (
		<Stack direction="column" gap="xl">
			<Text variant="heading-lg" render={ <h2 /> }>
				{ __( 'Troubleshoot', 'fair-redirect' ) }
			</Text>
			<TracePanel trace={ trace } onChange={ onTraceChange } />
			<Tester />
			<Health onChanged={ onChanged } />
			<Text variant="heading-lg" render={ <h2 /> }>
				{ __( 'Import and export', 'fair-redirect' ) }
			</Text>
			<ImportExport onChanged={ onChanged } />
		</Stack>
	);
}
