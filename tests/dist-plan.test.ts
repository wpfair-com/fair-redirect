import { expect, test } from 'vitest';
import { forbidden, planRelease } from '../bin/dist-plan.mjs';

const files = [
	'.wpfair',
	'.claude',
	'wpfair-redirect.php',
	'routes/main/package.json',
	'routes/main/stage.tsx',
	'routes/dev/package.json',
	'routes/dev/stage.tsx',
	'src/patterns/core.tsx',
];
const routePage = ( file: string ) =>
	( {
		'routes/main/package.json': 'wpfair-redirect',
		'routes/dev/package.json': 'wpfair-redirect-dev',
	} )[ file ];

test( 'planRelease leaves out the rules and the routes and pages of local-only pages', () => {
	expect(
		planRelease(
			files,
			[ 'wpfair-redirect', 'wpfair-redirect-dev' ],
			routePage
		)
	).toEqual( {
		devRoutes: [ 'dev' ],
		pages: [ 'wpfair-redirect' ],
		copy: [
			'wpfair-redirect.php',
			'routes/main/package.json',
			'routes/main/stage.tsx',
			'src/patterns/core.tsx',
		],
	} );
} );

test( 'forbidden finds source, tests, rules and built local-only pages, and keeps the plugin', () => {
	expect(
		forbidden(
			[
				'wpfair-redirect.php',
				'build/routes/main/content.js',
				'build/pages/wpfair-redirect/page.php',
				'build/routes/dev/content.js',
				'build/pages/wpfair-redirect-dev/page.php',
				'src/patterns/core.tsx',
				'tests',
				'.wpfair',
				'.env.local',
			],
			[ 'dev' ]
		)
	).toEqual( [
		'build/routes/dev/content.js',
		'build/pages/wpfair-redirect-dev/page.php',
		'src/patterns/core.tsx',
		'tests',
		'.wpfair',
		'.env.local',
	] );
} );

test( 'forbidden finds hidden files and folders anywhere, such as an agent tool cache (#197)', () => {
	expect(
		forbidden(
			[
				'.impeccable',
				'.impeccable/hook.cache.json',
				'build/.cache/x.json',
				'languages/.DS_Store',
				'src/plugin.php',
				'build/routes/main/content.min.js',
			],
			[]
		)
	).toEqual( [
		'.impeccable',
		'.impeccable/hook.cache.json',
		'build/.cache/x.json',
		'languages/.DS_Store',
	] );
} );
