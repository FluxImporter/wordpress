/** @type {import('webpack').Configuration} */
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const path = require( 'path' );

module.exports = {
	...defaultConfig,
	entry: {
		imports: path.resolve( __dirname, 'assets/admin/js/imports/index.js' ),
		settings: path.resolve( __dirname, 'assets/admin/js/settings/index.js' ),
	},
	output: {
		...defaultConfig.output,
		path: path.resolve( __dirname, 'build' ),
	},
};
