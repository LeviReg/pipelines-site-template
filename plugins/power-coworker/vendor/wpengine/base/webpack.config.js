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
const WORDPRESS_DIST = path.resolve(
	__dirname,
	'../../../design/base-wordpress/dist'
);
const WORDPRESS_PACKAGE = path.resolve(
	__dirname,
	'node_modules/@wpengine/bds-wordpress-react'
);

module.exports = {
	...defaultConfig,
	snapshot: {
		...defaultConfig.snapshot,
		unmanagedPaths: [
			...( defaultConfig.snapshot?.unmanagedPaths ?? [] ),
			BDS_DIST,
			BDS_PACKAGE,
			WORDPRESS_DIST,
			WORDPRESS_PACKAGE,
		],
	},
	watchOptions: {
		...defaultConfig.watchOptions,
		followSymlinks: true,
	},
	entry: {
		index: path.resolve( __dirname, 'src-app/index.jsx' ),
	},
	output: {
		...defaultConfig.output,
		path: path.resolve( __dirname, 'build' ),
		filename: '[name].js',
	},
	plugins: [
		...( defaultConfig.plugins ?? [] ),
		new WatchLinkedDistPlugin( [ BDS_DIST, WORDPRESS_DIST ] ),
		new ShareDesignSystemRuntimePlugin( BDS_ROOT ),
	],
	module: {
		...defaultConfig.module,
		rules: withPrebuiltCssRules( defaultConfig.module.rules ),
	},
};
