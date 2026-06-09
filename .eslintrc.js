module.exports = {
	root: true,
	extends: ['plugin:@wordpress/eslint-plugin/recommended'],
	rules: {
		'no-console': 'error',
	},
	overrides: [
		{
			files: ['**/__tests__/**/*.js', '**/*.test.js'],
			env: { jest: true },
		},
	],
};
