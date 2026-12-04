import { describe, it, expect } from 'vitest';
import { buildThemedCss } from './brandingThemeCss';

const LIGHT_BLOCK = '  --a: #fff;\n  --b: #000;';
const DARK_BLOCK = '  --a: #111;\n  --b: #eee;';

describe( 'buildThemedCss', () => {
	it( 'emits a single :host rule for light mode', () => {
		const css = buildThemedCss( LIGHT_BLOCK, DARK_BLOCK, 'light' );
		expect( css ).toBe( `:host {\n${ LIGHT_BLOCK }\n}` );
		expect( css ).not.toContain( '@media' );
	} );

	it( 'emits a single :host rule for dark mode', () => {
		const css = buildThemedCss( LIGHT_BLOCK, DARK_BLOCK, 'dark' );
		expect( css ).toBe( `:host {\n${ DARK_BLOCK }\n}` );
		expect( css ).not.toContain( '@media' );
	} );

	it( 'emits light base with dark media query for automatic mode', () => {
		const css = buildThemedCss( LIGHT_BLOCK, DARK_BLOCK, 'automatic' );
		expect( css ).toContain( `:host {\n${ LIGHT_BLOCK }\n}` );
		expect( css ).toContain( '@media (prefers-color-scheme: dark)' );
		expect( css ).toContain( '--a: #111;' );
		expect( css ).toContain( '--b: #eee;' );
	} );

	it( 'returns empty string for light mode with empty block', () => {
		expect( buildThemedCss( '', DARK_BLOCK, 'light' ) ).toBe( '' );
	} );

	it( 'returns empty string for dark mode with empty block', () => {
		expect( buildThemedCss( LIGHT_BLOCK, '', 'dark' ) ).toBe( '' );
	} );

	it( 'omits absent blocks in automatic mode', () => {
		const lightOnly = buildThemedCss( LIGHT_BLOCK, '', 'automatic' );
		expect( lightOnly ).toBe( `:host {\n${ LIGHT_BLOCK }\n}` );
		expect( lightOnly ).not.toContain( '@media' );

		const darkOnly = buildThemedCss( '', DARK_BLOCK, 'automatic' );
		expect( darkOnly ).toContain(
			'@media (prefers-color-scheme: dark)'
		);
		expect( darkOnly ).not.toMatch( /^:host/ );
	} );
} );
