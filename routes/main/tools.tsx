/**
 * The Tools tab: one SettingsGroup per tool, so the contents list appears as on Settings (#116). Trace
 * redirects, Test URL, Health check, Import from plugins, Import from file, Export.
 */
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
		<div className="fair-tools">
			<TracePanel trace={ trace } onChange={ onTraceChange } />
			<Tester />
			<Health onChanged={ onChanged } />
			<ImportExport onChanged={ onChanged } />
		</div>
	);
}
