import { expect, test } from 'vitest';
import { forbidden, planRelease } from '../bin/dist-plan.mjs';

const files = [
	'.wpfair',
	'.claude',
	'fair-boilerplate.php',
	'routes/main/package.json',
	'routes/main/stage.tsx',
	'routes/dev/package.json',
	'routes/dev/stage.tsx',
	'src/patterns/core.tsx',
];
const routePage = ( file: string ) =>
	( {
		'routes/main/package.json': 'fair-boilerplate',
		'routes/dev/package.json': 'fair-boilerplate-dev',
	} )[ file ];

test( 'planRelease leaves out the rules and the routes and pages of local-only pages', () => {
	expect(
		planRelease(
			files,
			[ 'fair-boilerplate', 'fair-boilerplate-dev' ],
			routePage
		)
	).toEqual( {
		devRoutes: [ 'dev' ],
		pages: [ 'fair-boilerplate' ],
		copy: [
			'fair-boilerplate.php',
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
				'fair-boilerplate.php',
				'build/routes/main/content.js',
				'build/pages/fair-boilerplate/page.php',
				'build/routes/dev/content.js',
				'build/pages/fair-boilerplate-dev/page.php',
				'src/patterns/core.tsx',
				'tests',
				'.wpfair',
				'.env.local',
			],
			[ 'dev' ]
		)
	).toEqual( [
		'build/routes/dev/content.js',
		'build/pages/fair-boilerplate-dev/page.php',
		'src/patterns/core.tsx',
		'tests',
		'.wpfair',
		'.env.local',
	] );
} );
