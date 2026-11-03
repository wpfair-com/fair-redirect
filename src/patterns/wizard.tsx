/**
 * Step-by-step tasks such as an import: Steps shows where the user is, WizardFooter moves between steps
 * (use it as the tab footer), DropArea takes a file by drag and drop or with a file picker.
 */
import { DropZone, FormFileUpload } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { check, upload } from '@wordpress/icons';
import { Button, Icon, Stack, Text } from '@wordpress/ui';
import type { ReactNode } from 'react';
import './wizard.scss';

export * from './import-model';

/** Step indicator; `current` is 0-based. Done steps show a check, the current one is marked for screen readers. */
export function Steps( {
	steps,
	current,
}: {
	steps: string[];
	current: number;
} ) {
	return (
		<ol className="fair-steps">
			{ steps.map( ( step, i ) => {
				let state = 'todo';
				if ( i < current ) {
					state = 'done';
				} else if ( i === current ) {
					state = 'current';
				}
				return (
					<li
						key={ step }
						className={ `fair-steps__item is-${ state }` }
						aria-current={
							state === 'current' ? 'step' : undefined
						}
					>
						<span className="fair-steps__dot" aria-hidden="true">
							{ state === 'done' ? (
								<Icon icon={ check } size={ 16 } />
							) : (
								i + 1
							) }
						</span>
						<Text variant="body-sm">{ step }</Text>
					</li>
				);
			} ) }
		</ol>
	);
}

/** Footer of a wizard: step count on the left, Back and Next on the right; the last step shows `finalAction`. */
export function WizardFooter( {
	step,
	total,
	onBack,
	onNext,
	nextDisabled = false,
	nextLabel = __( 'Next', 'fair-boilerplate' ),
	finalAction,
	summary,
}: {
	step: number;
	total: number;
	onBack: () => void;
	onNext: () => void;
	nextDisabled?: boolean;
	nextLabel?: string;
	finalAction?: ReactNode;
	/** Short status next to the step count, e.g. "120 rows". */
	summary?: string;
} ) {
	const last = step >= total - 1;
	return (
		<Stack
			direction="row"
			justify="space-between"
			align="center"
			gap="lg"
			className="fair-wizard-footer"
		>
			<Text variant="body-sm" className="fair-muted">
				{ sprintf(
					/* translators: 1: current step, 2: number of steps */
					__( 'Step %1$d of %2$d', 'fair-boilerplate' ),
					step + 1,
					total
				) }
				{ summary ? ` · ${ summary }` : '' }
			</Text>
			<Stack direction="row" gap="sm">
				<Button
					variant="minimal"
					tone="neutral"
					disabled={ step === 0 }
					onClick={ onBack }
				>
					{ __( 'Back', 'fair-boilerplate' ) }
				</Button>
				{ last && finalAction ? (
					finalAction
				) : (
					<Button
						disabled={ last || nextDisabled }
						onClick={ onNext }
					>
						{ nextLabel }
					</Button>
				) }
			</Stack>
		</Stack>
	);
}

/** Upload area: drop a file or pick one; the picker is the keyboard and touch path. */
export function DropArea( {
	label = __( 'Drop a file here', 'fair-boilerplate' ),
	hint,
	accept,
	onFiles,
}: {
	label?: string;
	hint?: string;
	accept?: string;
	onFiles: ( files: File[] ) => void;
} ) {
	return (
		<div className="fair-droparea">
			<Stack direction="column" align="center" gap="sm">
				<Icon icon={ upload } />
				<Text variant="body-md" className="fair-setting__label">
					{ label }
				</Text>
				{ hint && (
					<Text variant="body-sm" className="fair-muted">
						{ hint }
					</Text>
				) }
				<FormFileUpload
					accept={ accept }
					onChange={ ( event ) =>
						onFiles( Array.from( event.currentTarget.files ?? [] ) )
					}
					render={ ( { openFileDialog } ) => (
						<Button variant="outline" onClick={ openFileDialog }>
							{ __( 'Choose file', 'fair-boilerplate' ) }
						</Button>
					) }
				/>
			</Stack>
			<DropZone onFilesDrop={ onFiles } />
		</div>
	);
}
