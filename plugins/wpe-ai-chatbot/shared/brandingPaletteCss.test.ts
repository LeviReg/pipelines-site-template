import { describe, it, expect } from 'vitest';
import { BRANDING_DEFAULTS, BRANDING_DARK_DEFAULTS } from './brandingDefaults';
import {
	buildCompletePaletteVarEntries,
	buildDerivedPaletteVarEntries,
	formatVarBlock,
} from './brandingPaletteCss';
import type { BrandingVarInput } from './brandingVarEntries';
import { BRANDING_VAR_NAMES } from './brandingVarEntries';
import { DERIVED_COLOR_VARS } from './derivedBrandingColors';

function lightBranding(): BrandingVarInput {
	return {
		background: BRANDING_DEFAULTS.background,
		secondaryBackground: BRANDING_DEFAULTS.secondaryBackground,
		primaryText: BRANDING_DEFAULTS.primaryText,
		secondaryText: BRANDING_DEFAULTS.secondaryText,
		accent: BRANDING_DEFAULTS.accent,
		icons: BRANDING_DEFAULTS.icons,
		buttonIcon: BRANDING_DEFAULTS.buttonIcon,
		fontFamily: BRANDING_DEFAULTS.fontFamily,
		primaryFontSize: BRANDING_DEFAULTS.primaryFontSize,
		secondaryFontSize: BRANDING_DEFAULTS.secondaryFontSize,
		fabBorderRadius: BRANDING_DEFAULTS.fabBorderRadius,
	};
}

describe( 'buildDerivedPaletteVarEntries', () => {
	it( 'includes all derived color variables plus composer shadows', () => {
		const entries = buildDerivedPaletteVarEntries( BRANDING_DEFAULTS );
		const names = entries.map( ( [ name ] ) => name );

		for ( const varName of DERIVED_COLOR_VARS ) {
			expect( names ).toContain( varName );
		}
		expect( names ).toContain(
			'--chatbot-color-composer-shadow-strong'
		);
		expect( names ).toContain( '--chatbot-color-composer-shadow-soft' );
	} );

	it( 'produces non-empty values for all entries', () => {
		const entries = buildDerivedPaletteVarEntries( BRANDING_DEFAULTS );
		for ( const [ , value ] of entries ) {
			expect( value ).toBeTruthy();
		}
	} );

	it( 'produces rgba shadow values', () => {
		const entries = buildDerivedPaletteVarEntries( BRANDING_DEFAULTS );
		const strong = entries.find(
			( [ n ] ) => n === '--chatbot-color-composer-shadow-strong'
		)?.[ 1 ];
		const soft = entries.find(
			( [ n ] ) => n === '--chatbot-color-composer-shadow-soft'
		)?.[ 1 ];
		expect( strong ).toMatch( /^rgba\(/ );
		expect( soft ).toMatch( /^rgba\(/ );
	} );

	it( 'is deterministic', () => {
		const a = buildDerivedPaletteVarEntries( BRANDING_DEFAULTS );
		const b = buildDerivedPaletteVarEntries( BRANDING_DEFAULTS );
		expect( a ).toEqual( b );
	} );
} );

describe( 'buildCompletePaletteVarEntries', () => {
	it( 'includes base branding variables', () => {
		const entries = buildCompletePaletteVarEntries( lightBranding() );
		const names = entries.map( ( [ name ] ) => name );

		for ( const varName of Object.values( BRANDING_VAR_NAMES ) ) {
			expect( names ).toContain( varName );
		}
	} );

	it( 'includes derived color variables and shadows', () => {
		const entries = buildCompletePaletteVarEntries( lightBranding() );
		const names = entries.map( ( [ name ] ) => name );

		for ( const varName of DERIVED_COLOR_VARS ) {
			expect( names ).toContain( varName );
		}
		expect( names ).toContain(
			'--chatbot-color-composer-shadow-strong'
		);
		expect( names ).toContain( '--chatbot-color-composer-shadow-soft' );
	} );

	it( 'places base entries before derived entries', () => {
		const entries = buildCompletePaletteVarEntries( lightBranding() );
		const firstBaseIndex = entries.findIndex(
			( [ n ] ) => n === BRANDING_VAR_NAMES.background
		);
		const firstDerivedIndex = entries.findIndex( ( [ n ] ) =>
			( DERIVED_COLOR_VARS as readonly string[] ).includes( n )
		);
		expect( firstBaseIndex ).toBeLessThan( firstDerivedIndex );
	} );

	it( 'works for dark palette defaults', () => {
		const entries = buildCompletePaletteVarEntries( {
			...lightBranding(),
			background: BRANDING_DARK_DEFAULTS.background,
			secondaryBackground: BRANDING_DARK_DEFAULTS.secondaryBackground,
			primaryText: BRANDING_DARK_DEFAULTS.primaryText,
			secondaryText: BRANDING_DARK_DEFAULTS.secondaryText,
			accent: BRANDING_DARK_DEFAULTS.accent,
			icons: BRANDING_DARK_DEFAULTS.icons,
			buttonIcon: BRANDING_DARK_DEFAULTS.buttonIcon,
		} );
		expect( entries.length ).toBeGreaterThan( 0 );
		expect(
			entries.find(
				( [ n ] ) => n === '--chatbot-color-surface-primary'
			)?.[ 1 ]
		).toBe( BRANDING_DARK_DEFAULTS.background );
	} );
} );

describe( 'formatVarBlock', () => {
	it( 'formats entries as indented CSS declarations', () => {
		const block = formatVarBlock( [
			[ '--a', '#fff' ],
			[ '--b', '#000' ],
		] );
		expect( block ).toBe( '  --a: #fff;\n  --b: #000;' );
	} );

	it( 'filters out empty values', () => {
		const block = formatVarBlock( [
			[ '--a', '#fff' ],
			[ '--b', '' ],
			[ '--c', '#000' ],
		] );
		expect( block ).toBe( '  --a: #fff;\n  --c: #000;' );
	} );

	it( 'returns empty string for all-empty entries', () => {
		expect( formatVarBlock( [ [ '--a', '' ] ] ) ).toBe( '' );
	} );
} );
