import type { BrandingVarInput } from './brandingVarEntries';
import { buildBrandingVarEntries } from './brandingVarEntries';
import {
	buildComposerShadowColors,
	buildDerivedColorVarEntries,
	type StructuredPalette,
} from './derivedBrandingColors';

/**
 * Derived semantic color entries plus composer-shadow entries for one resolved
 * palette. The startup stub does not use these — they are injected once the
 * loaded app bundle is available.
 */
export function buildDerivedPaletteVarEntries(
	palette: StructuredPalette
): Array< [ string, string ] > {
	const derivedEntries = buildDerivedColorVarEntries( palette );
	const borderColor =
		derivedEntries.find(
			( [ name ] ) =>
				name === '--chatbot-color-composer-border-on-surface-primary'
		)?.[ 1 ] ?? palette.background;
	const shadow = buildComposerShadowColors( borderColor, palette.background );
	return [
		...derivedEntries,
		[ '--chatbot-color-composer-shadow-strong', shadow.strong ],
		[ '--chatbot-color-composer-shadow-soft', shadow.soft ],
	];
}

/**
 * Every CSS variable for one resolved palette: base branding entries, derived
 * semantic colors, and composer shadows. Used by the admin preview, which
 * flattens both layers into a single override block.
 */
export function buildCompletePaletteVarEntries(
	branding: BrandingVarInput
): Array< [ string, string ] > {
	return [
		...buildBrandingVarEntries( branding ),
		...buildDerivedPaletteVarEntries( branding ),
	];
}

/**
 * Formats CSS variable entries as an indented declaration block suitable for
 * embedding inside a `:host {}` rule.
 */
export function formatVarBlock(
	entries: ReadonlyArray< readonly [ string, string ] >
): string {
	return entries
		.filter( ( [ , v ] ) => v !== '' )
		.map( ( [ k, v ] ) => `  ${ k }: ${ v };` )
		.join( '\n' );
}
