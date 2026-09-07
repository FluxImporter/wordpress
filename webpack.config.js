/** @type {import('webpack').Configuration} */
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const path = require( 'path' );

module.exports = {
	...defaultConfig,
	entry: {
		shared: path.resolve( __dirname, 'assets/admin/js/shared/index.js' ),
		main: path.resolve( __dirname, 'assets/admin/js/main/index.js' ),
		'create-import': path.resolve(
			__dirname,
			'assets/admin/js/create-import/index.js'
		),
		'run-import': path.resolve(
			__dirname,
			'assets/admin/js/run-import/index.js'
		),
		settings: path.resolve( __dirname, 'assets/admin/js/settings/index.js' ),
	},
	output: {
		...defaultConfig.output,
		path: path.resolve( __dirname, 'build' ),
	},
};
