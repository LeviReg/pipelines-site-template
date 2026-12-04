import { pxToEm } from './pxToEm';

export interface BrandingVarInput {
	background: string;
	secondaryBackground: string;
	primaryText: string;
	secondaryText: string;
	accent: string;
	icons: string;
	buttonIcon: string;
	fontFamily: string;
	primaryFontSize: string;
	secondaryFontSize: string;
	fabBorderRadius: string;
}

/**
 * CSS custom property emitted for each configurable branding field. Every
 * runtime that paints the widget — loaded app, startup stub, embedded layout,
 * admin preview — reads the emitted entries, so this map is the only place
 * these names are spelled.
 *
 * The keys are the branding fields, not the stored PHP/REST field names, which
 * stay snake_case and are mapped at each call site.
 */
export const BRANDING_VAR_NAMES = {
	background: '--chatbot-color-surface-primary',
	secondaryBackground: '--chatbot-color-surface-secondary',
	primaryText: '--chatbot-color-text-primary',
	secondaryText: '--chatbot-color-text-secondary',
	accent: '--chatbot-color-accent',
	icons: '--chatbot-color-icon',
	buttonIcon: '--chatbot-color-icon-on-filled',
	fontFamily: '--chatbot-font-family',
	primaryFontSize: '--chatbot-font-primary-size',
	secondaryFontSize: '--chatbot-font-secondary-size',
	fabBorderRadius: '--chatbot-radius-fab',
} as const satisfies Record< keyof BrandingVarInput, string >;

export type BrandingVarField = keyof typeof BRANDING_VAR_NAMES;

export type BrandingVarName = ( typeof BRANDING_VAR_NAMES )[ BrandingVarField ];

export function buildBrandingVarEntries(
	branding: BrandingVarInput
): Array< [ BrandingVarName, string ] > {
	return [
		[ BRANDING_VAR_NAMES.background, branding.background ],
		[
			BRANDING_VAR_NAMES.secondaryBackground,
			branding.secondaryBackground,
		],
		[ BRANDING_VAR_NAMES.primaryText, branding.primaryText ],
		[ BRANDING_VAR_NAMES.secondaryText, branding.secondaryText ],
		[ BRANDING_VAR_NAMES.accent, branding.accent ],
		[ BRANDING_VAR_NAMES.icons, branding.icons ],
		[ BRANDING_VAR_NAMES.buttonIcon, branding.buttonIcon ],
		[ BRANDING_VAR_NAMES.fontFamily, branding.fontFamily ],
		[
			BRANDING_VAR_NAMES.primaryFontSize,
			pxToEm( branding.primaryFontSize ),
		],
		[
			BRANDING_VAR_NAMES.secondaryFontSize,
			pxToEm( branding.secondaryFontSize ),
		],
		[ BRANDING_VAR_NAMES.fabBorderRadius, branding.fabBorderRadius ],
	];
}
