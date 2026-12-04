const path = require( 'node:path' );

const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const {
	withPrebuiltCssRules,
} = require( '../../../scripts/js/webpack/ds-prebuilt-css.cjs' );
const {
	ShareDesignSystemRuntimePlugin,
	WatchLinkedDistPlugin,
} = require( '../../../scripts/js/webpack/ds-linked-packages.cjs' );

/** `design/base`, where every linked package's shared runtime resolves from. */
const BDS_ROOT = path.resolve( __dirname, '../../../design/base' );

/** Linked `file:` deps — webpack must not treat dist/ as immutable node_modules. */
const BDS_DIST = path.resolve( __dirname, '../../../design/base/dist' );
const BDS_PACKAGE = path.resolve(
	__dirname,
	'node_modules/@wpengine/bds-react'
);
const COWORKER_LIB_DIST = path.resolve(
	__dirname,
	'../../../design/base-coworker/dist'
);
const COWORKER_LIB_PACKAGE = path.resolve(
	__dirname,
	'node_modules/@wpengine/bds-coworker-react'
);
const COWORKER_UI_DIST = path.resolve(
	__dirname,
	'../../../lib/js/coworker-ui/dist'
);
const COWORKER_UI_PACKAGE = path.resolve(
	__dirname,
	'node_modules/@wpengine/coworker-ui'
);
const AGENT_HARNESS_DIST = path.resolve(
	__dirname,
	'../../../lib/js/agent-harness/dist'
);
const AGENT_HARNESS_PACKAGE = path.resolve(
	__dirname,
	'node_modules/@wpengine/agent-harness'
);

module.exports = {
	...defaultConfig,
	snapshot: {
		...defaultConfig.snapshot,
		unmanagedPaths: [
			...( defaultConfig.snapshot?.unmanagedPaths ?? [] ),
			BDS_DIST,
			BDS_PACKAGE,
			COWORKER_LIB_DIST,
			COWORKER_LIB_PACKAGE,
			COWORKER_UI_DIST,
			COWORKER_UI_PACKAGE,
			AGENT_HARNESS_DIST,
			AGENT_HARNESS_PACKAGE,
		],
	},
	watchOptions: {
		...defaultConfig.watchOptions,
		followSymlinks: true,
	},
	entry: {
		app: path.resolve( __dirname, 'src-app/app.jsx' ),
		popout: path.resolve( __dirname, 'src-app/popout.jsx' ),
		'debug-health': path.resolve( __dirname, 'src-app/debug-health.jsx' ),
		commands: path.resolve( __dirname, 'src-app/commands.jsx' ),
	},
	output: {
		...defaultConfig.output,
		filename: '[name].js',
	},
	plugins: [
		...( defaultConfig.plugins ?? [] ),
		new WatchLinkedDistPlugin( [
			BDS_DIST,
			COWORKER_LIB_DIST,
			COWORKER_UI_DIST,
			AGENT_HARNESS_DIST,
		] ),
		new ShareDesignSystemRuntimePlugin( BDS_ROOT ),
	],
	module: {
		...defaultConfig.module,
		rules: withPrebuiltCssRules( defaultConfig.module.rules ),
	},
};
