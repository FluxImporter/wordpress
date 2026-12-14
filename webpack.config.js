/** @type {import('webpack').Configuration} */
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const path = require( 'path' );

module.exports = {
	...defaultConfig,
	entry: {
		// The Imports page's two views, one bundle each (AssetEnqueuer picks one by `?view=`).
		'imports-home': path.resolve(
			__dirname,
			'assets/admin/js/imports/home.js'
		),
		'imports-wizard': path.resolve(
			__dirname,
			'assets/admin/js/imports/wizard.js'
		),
		settings: path.resolve(
			__dirname,
			'assets/admin/js/settings/index.js'
		),
	},
	output: {
		...defaultConfig.output,
		path: path.resolve( __dirname, 'build' ),
	},
};
