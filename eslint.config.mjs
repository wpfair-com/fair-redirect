import wordpress from '@wordpress/eslint-plugin';

export default [
	{ ignores: [ 'build/', 'dist/', 'vendor/', '.wpfair/' ] },
	...wordpress.configs.recommended,
	// React comes through @wordpress/element and is not resolvable from the root, so "detect" fails.
	{ settings: { react: { version: '19.3' } } },
	// TypeScript types document the parameters; @param stubs for destructured props add only noise.
	{
		files: [ '**/*.ts', '**/*.mts', '**/*.tsx' ],
		rules: { 'jsdoc/require-param': 'off' },
	},
	// Route folders have their own package.json (route manifest); dependencies live in the root one.
	{
		files: [ 'routes/**' ],
		rules: {
			'import/no-extraneous-dependencies': [
				'error',
				{ packageDir: import.meta.dirname },
			],
		},
	},
	// Every string carries this plugin's text domain; `pnpm rename` changes it here too.
	{
		rules: {
			'@wordpress/i18n-text-domain': [
				'error',
				{ allowedTextDomain: 'fair-boilerplate' },
			],
		},
	},
	// Command line scripts talk to the terminal.
	{ files: [ 'bin/**' ], rules: { 'no-console': 'off' } },
];
