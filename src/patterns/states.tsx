/**
 * Page and content states: loading, empty, error, and modes that change behaviour (test, setup, safe mode).
 */
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { inbox } from '@wordpress/icons';
import {
	Badge,
	Button,
	Collapsible,
	EmptyState,
	Notice,
	Skeleton,
	Text,
} from '@wordpress/ui';
import type { ReactNode } from 'react';

/** Placeholder in the shape of the content while it loads (design.md: skeleton, never a full-page spinner). */
export function SkeletonBlock( {
	rows = 3,
	variant = 'lines',
}: {
	rows?: number;
	variant?: 'lines' | 'tiles';
} ) {
	return (
		<div
			className={ `fair-skeleton fair-skeleton--${ variant }` }
			aria-hidden="true"
		>
			{ Array.from( { length: rows } ).map( ( _, i ) => (
				<Skeleton key={ i } className="fair-skeleton__item" />
			) ) }
		</div>
	);
}

/** Error state: what happened in one sentence, one action to retry, technical details folded away. */
export function ErrorNotice( {
	title = __( 'The data could not be loaded.', 'fair-boilerplate' ),
	message,
	onRetry,
	details,
}: {
	title?: string;
	message: ReactNode;
	onRetry?: () => void;
	details?: string;
} ) {
	const [ open, setOpen ] = useState( false );
	return (
		<Notice.Root intent="error">
			<Notice.Title>{ title }</Notice.Title>
			<Notice.Description>
				{ message }
				{ details && (
					<Collapsible.Root open={ open } onOpenChange={ setOpen }>
						<Collapsible.Trigger
							render={
								<Button variant="minimal" tone="neutral">
									{ open
										? __(
												'Hide details',
												'fair-boilerplate'
											)
										: __(
												'Show details',
												'fair-boilerplate'
											) }
								</Button>
							}
						/>
						<Collapsible.Panel>
							<code>{ details }</code>
						</Collapsible.Panel>
					</Collapsible.Root>
				) }
			</Notice.Description>
			{ onRetry && (
				<Notice.Actions>
					<Notice.ActionButton onClick={ onRetry }>
						{ __( 'Try again', 'fair-boilerplate' ) }
					</Notice.ActionButton>
				</Notice.Actions>
			) }
		</Notice.Root>
	);
}

export type ViewStateKind = 'ready' | 'loading' | 'empty' | 'error';

/**
 * Shows loading, empty or error in place of the content. The content stays mounted while hidden,
 * so input survives a retry.
 */
export function ViewState( {
	state,
	children,
	onRecover,
	emptyTitle = __( 'No items yet', 'fair-boilerplate' ),
	emptyDescription = __(
		'Items you create appear here.',
		'fair-boilerplate'
	),
	emptyActionLabel = __( 'Create item', 'fair-boilerplate' ),
	errorMessage = __(
		'Check your connection and try again. Your input is kept.',
		'fair-boilerplate'
	),
}: {
	state: ViewStateKind;
	children: ReactNode;
	/** Empty: the one action (e.g. create the first item). Error: retry. */
	onRecover: () => void;
	emptyTitle?: string;
	emptyDescription?: string;
	emptyActionLabel?: string;
	errorMessage?: string;
} ) {
	return (
		<>
			<div
				className="fair-view-state__content"
				hidden={ state !== 'ready' }
			>
				{ children }
			</div>
			{ state === 'loading' && (
				<div className="fair-view-state">
					<Text render={ <p role="status" /> } className="fair-muted">
						{ __( 'Loading…', 'fair-boilerplate' ) }
					</Text>
					<SkeletonBlock variant="tiles" />
					<SkeletonBlock rows={ 5 } />
				</div>
			) }
			{ state === 'empty' && (
				<div className="fair-view-state fair-view-state--center">
					<EmptyState.Root>
						<EmptyState.Icon icon={ inbox } />
						<EmptyState.Title>{ emptyTitle }</EmptyState.Title>
						<EmptyState.Description>
							{ emptyDescription }
						</EmptyState.Description>
						<EmptyState.Actions>
							<Button onClick={ onRecover }>
								{ emptyActionLabel }
							</Button>
						</EmptyState.Actions>
					</EmptyState.Root>
				</div>
			) }
			{ state === 'error' && (
				<div className="fair-view-state" role="alert">
					<ErrorNotice
						message={ errorMessage }
						onRetry={ onRecover }
					/>
				</div>
			) }
		</>
	);
}

export type ModeKind = 'test' | 'setup' | 'safe';

const MODES = {
	test: { intent: 'warning', badge: 'medium' },
	setup: { intent: 'info', badge: 'informational' },
	safe: { intent: 'warning', badge: 'medium' },
} as const;

const modeLabel = ( mode: ModeKind ) =>
	( {
		test: __( 'Test mode', 'fair-boilerplate' ),
		setup: __( 'Setup', 'fair-boilerplate' ),
		safe: __( 'Safe mode', 'fair-boilerplate' ),
	} )[ mode ];

/** Header badge for a mode that changes behaviour (put it in PluginPage `badges`). */
export function ModeBadge( { mode }: { mode: ModeKind } ) {
	return <Badge intent={ MODES[ mode ].badge }>{ modeLabel( mode ) }</Badge>;
}

/** Banner on the overview while a mode is on: what applies now, and one action to leave the mode. */
export function ModeBanner( {
	mode,
	description,
	actionLabel,
	onAction,
}: {
	mode: ModeKind;
	description: ReactNode;
	actionLabel: string;
	onAction: () => void;
} ) {
	return (
		<Notice.Root intent={ MODES[ mode ].intent }>
			<Notice.Title>{ modeLabel( mode ) }</Notice.Title>
			<Notice.Description>{ description }</Notice.Description>
			<Notice.Actions>
				<Notice.ActionButton onClick={ onAction }>
					{ actionLabel }
				</Notice.ActionButton>
			</Notice.Actions>
		</Notice.Root>
	);
}
