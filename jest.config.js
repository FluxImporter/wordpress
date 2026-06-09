const path = require( 'path' );
const wpPreset = require( '@wordpress/jest-preset-default/jest-preset.js' );

module.exports = {
	...wpPreset,
	setupFilesAfterEnv: [
		...( wpPreset.setupFilesAfterEnv || [] ),
		'<rootDir>/jest.setup.js',
	],
	transform: {
		'\\.[jt]sx?$': path.join(
			path.dirname(
				require.resolve( '@wordpress/scripts/package.json' )
			),
			'config',
			'babel-transform.js'
		),
	},
};
