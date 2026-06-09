module.exports = {
	root: true,
	extends: [ 'plugin:@wordpress/eslint-plugin/recommended' ],
	rules: {
		'no-console': 'error',
	},
	overrides: [
		{
			files: [
				'**/__tests__/**/*.js',
				'**/__tests__/**/*.jsx',
				'**/*.test.js',
				'**/*.test.jsx',
			],
			env: { jest: true },
		},
	],
};
