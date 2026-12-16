/** @type {import('jest').Config} */
const config = {
	maxWorkers: 2,
	testEnvironment: 'jsdom',
	transform: {
		// The bare name resolves to jest-config's babel-jest, which loads Babel 7.
		'^.+\\.(ts|tsx|js|jsx)$': require.resolve('babel-jest'),
	},
};

module.exports = config;
