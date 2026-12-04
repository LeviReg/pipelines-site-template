/**
 * Generates shared/googleFonts.json from react-fontpicker-ts-lite's bundled font data.
 *
 * Run via: npm run gen:fonts
 * Wired as a prebuild step so the JSON stays in sync with the installed package.
 *
 * Output schema: [{ "family": string, "category": CSS-generic-family, "weights": number[] }]
 *
 * Category mapping (lite → CSS generic):
 *   serif      → serif
 *   monospace  → monospace
 *   everything else (sans-serif, display, handwriting) → sans-serif
 *
 * weights contains only non-italic (style "0") weights, sorted ascending.
 * These are used by the PHP downloader to find the closest available weight
 * when building the Google Fonts CSS2 API request.
 */

import { readFileSync, writeFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = dirname( fileURLToPath( import.meta.url ) );

const BUNDLE_PATH = resolve(
	__dirname,
	'../node_modules/react-fontpicker-ts-lite/dist/index.js'
);

const OUTPUT_PATH = resolve( __dirname, '../../shared/googleFonts.json' );

const BRACKET_OPENERS = new Set( [ '[', '{' ] );
const BRACKET_CLOSERS = new Set( [ ']', '}' ] );

/**
 * Maps a lite/Google Fonts category string to a CSS generic font family.
 *
 * @param {string} category The Google Fonts category string.
 */
function toCssGeneric( category ) {
	if ( category === 'serif' ) {
		return 'serif';
	}
	if ( category === 'monospace' ) {
		return 'monospace';
	}
	return 'sans-serif';
}

function updateDepth( c, depth ) {
	if ( BRACKET_OPENERS.has( c ) ) {
		return depth + 1;
	}
	if ( BRACKET_CLOSERS.has( c ) ) {
		return depth - 1;
	}
	return depth;
}

// Find the matching closing bracket via bracket counting — no eval/vm needed.
function findClosingBracket( src, start ) {
	let depth = 0;
	let quoteChar = null;

	let i = start;
	while ( i < src.length ) {
		const c = src[ i ];

		if ( quoteChar ) {
			if ( c === '\\' ) {
				i += 2;
				continue;
			}
			if ( c === quoteChar ) {
				quoteChar = null;
			}
		} else if ( c === '"' || c === "'" ) {
			quoteChar = c;
		} else {
			depth = updateDepth( c, depth );
			if ( depth === 0 ) {
				return i;
			}
		}
		i++;
	}

	return -1;
}

function extractFontInfo( bundleSrc ) {
	const MARKER = 'var fontInfo_default = [';
	const arrayStart = bundleSrc.indexOf( MARKER );
	if ( arrayStart < 0 ) {
		throw new Error(
			'react-fontpicker-ts-lite: could not locate fontInfo_default array in bundle. ' +
				'The package layout may have changed — update gen-font-list.mjs accordingly.'
		);
	}

	const srcStart = arrayStart + MARKER.length - 1; // points to '['
	const end = findClosingBracket( bundleSrc, srcStart );

	if ( end < 0 ) {
		throw new Error(
			'react-fontpicker-ts-lite: fontInfo_default array is not properly closed in bundle.'
		);
	}

	// The bundle uses JS object-literal syntax (bare property names); quote them for JSON.parse.
	const arrayLiteral = bundleSrc.substring( srcStart, end + 1 );
	const asJson = arrayLiteral.replaceAll(
		/([{[,]\s*)([a-z]\w*)\s*:/g,
		'$1"$2":'
	);

	return JSON.parse( asJson );
}

function generate() {
	let bundleSrc;
	try {
		bundleSrc = readFileSync( BUNDLE_PATH, 'utf8' );
	} catch {
		throw new Error(
			`react-fontpicker-ts-lite bundle not found at:\n  ${ BUNDLE_PATH }\n` +
				'Run `npm install` in admin/ first.'
		);
	}

	const rawFonts = extractFontInfo( bundleSrc );

	if ( ! Array.isArray( rawFonts ) || rawFonts.length === 0 ) {
		throw new Error(
			'react-fontpicker-ts-lite: fontInfo_default parsed to an empty or non-array value.'
		);
	}

	const hasCategoryField = rawFonts.every(
		( f ) => typeof f.category === 'string'
	);
	if ( ! hasCategoryField ) {
		process.stderr.write(
			'WARNING: react-fontpicker-ts-lite font entries are missing a "category" field. ' +
				'Defaulting all entries to "sans-serif".\n'
		);
	}

	const output = rawFonts.map( ( font ) => {
		const weights = Array.isArray( font.variants )
			? font.variants
					.filter(
						( v ) => typeof v === 'string' && v.startsWith( '0,' )
					)
					.map( ( v ) => Number.parseInt( v.slice( 2 ), 10 ) )
					.filter( ( w ) => ! Number.isNaN( w ) )
					.sort( ( a, b ) => a - b )
			: [];

		return {
			family: font.name,
			category: hasCategoryField
				? toCssGeneric( font.category )
				: 'sans-serif',
			weights,
		};
	} );

	writeFileSync(
		OUTPUT_PATH,
		JSON.stringify( output, null, '\t' ) + '\n',
		'utf8'
	);

	process.stdout.write(
		`Generated ${ output.length } fonts → shared/googleFonts.json\n`
	);
}

generate();
