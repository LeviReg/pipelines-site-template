/**
 * Derives the loaded chatbot app's non-configurable presentation colors from
 * one resolved structured branding palette.
 *
 * Customers configure seven colors. Everything else the loaded app paints —
 * tertiary text, boundaries, focus rings, error presentation, hover and
 * disabled states, Markdown surfaces — is derived here so it stays accessible
 * on light, dark, automatic, and customized palettes alike.
 *
 * The module is pure, DOM-independent, and deterministic: the same palette
 * always yields the same entries in the same order, which is what lets the
 * production bundle and the admin appearance preview share one implementation
 * instead of two that can drift.
 *
 * DERIVED_COLOR_ROLES declares, per variable, which surface each value is
 * measured against and at what ratio. That table is the contract the tests
 * enforce and the audit surface for later review — a new variable without an
 * entry will not compile.
 */
import { BRANDING_DEFAULTS } from './brandingDefaults';
import {
	adjustToContrast,
	contrastRatio,
	darkenToContrast,
	hexToRelativeLuminance,
	hexToRgb,
	mixHex,
	normalizeHex,
	reduceToContrast,
} from './wcagContrast';

/**
 * 4.6 and 3.1 rather than WCAG's 4.5 and 3.0: the extra margin absorbs
 * six-digit hexadecimal rounding and later implementation drift, so a value
 * that is provably compliant here stays compliant after it is written into
 * CSS.
 */
export const DERIVED_TEXT_CONTRAST = 4.6;
export const DERIVED_NON_TEXT_CONTRAST = 3.1;

/** Canonical semantic red. Every error-family color is seeded from it. */
export const CANONICAL_ERROR_RED = '#dc2626';

/**
 * Hover on a link-styled error action has to stay recognizably an error color
 * while reading as a state change. Pushing it to the AAA ratio keeps it well
 * clear of the 4.6 resting requirement without introducing a second hue.
 */
const ERROR_ACTION_HOVER_CONTRAST = 7;

/** Blend amounts for opaque tints, expressed as a fraction of the overlay. */
const ERROR_SURFACE_MIX = 0.05;
const GHOST_HOVER_MIX = 0.05;
const FILLED_CONTROL_HOVER_MIX = 0.12;
const CODE_SURFACE_MIX = 0.07;
const TABLE_HEADER_MIX = 0.05;
const BORDER_SECONDARY_MIX = 0.06;
const BORDER_TERTIARY_MIX = 0.01;

/**
 * Relative luminance of CIE L* 50. Surfaces at or above it are tinted toward
 * black and darker ones toward white, so a tint is always perceivable rather
 * than clipping against the end of the range.
 */
const PERCEPTUAL_MID_LUMINANCE = 0.1842;

export interface StructuredPalette {
	background: string;
	secondaryBackground: string;
	primaryText: string;
	secondaryText: string;
	accent: string;
	icons: string;
	buttonIcon: string;
}

const PALETTE_KEYS = [
	'background',
	'secondaryBackground',
	'primaryText',
	'secondaryText',
	'accent',
	'icons',
	'buttonIcon',
] as const;

export type PaletteKey = ( typeof PALETTE_KEYS )[ number ];

/**
 * Internal variable names. Not a supported Custom CSS API — Custom CSS stays
 * later in the cascade and may override any of these, which is exactly why
 * overriding them is outside the accessibility guarantee.
 */
export const DERIVED_COLOR_VARS = [
	'--chatbot-color-text-tertiary-on-surface-primary',
	'--chatbot-color-text-tertiary-on-surface-secondary',
	'--chatbot-color-composer-placeholder-on-surface-primary',
	'--chatbot-color-status-indicator-on-surface-primary',
	'--chatbot-color-composer-border-on-surface-primary',
	'--chatbot-color-composer-border-locked-on-surface-primary',
	'--chatbot-color-composer-text-locked-on-surface-secondary',
	'--chatbot-color-focus-on-surface-primary',
	'--chatbot-color-focus-on-surface-secondary',
	'--chatbot-color-focus-on-surface-error',
	'--chatbot-color-error-bg-on-surface-primary',
	'--chatbot-color-error-text-on-surface-error',
	'--chatbot-color-error-border-on-surface-primary',
	'--chatbot-color-error-action-fg-on-surface-error',
	'--chatbot-color-error-action-fg-hover-on-surface-error',
	'--chatbot-color-error-action-fg-disabled-on-surface-error',
	'--chatbot-color-error-indicator-on-surface-primary',
	'--chatbot-color-ghost-bg-hover-on-surface-primary',
	'--chatbot-color-ghost-bg-hover-on-surface-secondary',
	'--chatbot-color-control-filled-bg-hover',
	'--chatbot-color-chip-bg-hover',
	'--chatbot-color-chip-fg-hover',
	'--chatbot-color-code-bg-on-surface-primary',
	'--chatbot-color-table-header-bg-on-surface-primary',
	'--chatbot-color-table-border-on-surface-primary',
	'--chatbot-color-border-strong',
	'--chatbot-color-border-subtle',
] as const;

export type DerivedColorVar = ( typeof DERIVED_COLOR_VARS )[ number ];

export type ColorRef =
	| { source: 'palette'; key: PaletteKey }
	| { source: 'derived'; name: DerivedColorVar }
	| { source: 'literal'; value: string };

export interface ContrastClaim {
	/** Colors the value must reach `threshold` against. */
	against: readonly ColorRef[];
	threshold: number;
}

export interface SurfaceClaim {
	/**
	 * The untinted surface this value replaces. A tint is only accepted when
	 * every keeper stays at its threshold — or, where the configured pair
	 * already falls short, no worse than it was against the baseline.
	 */
	baseline: ColorRef;
	keepers: readonly { color: ColorRef; threshold: number }[];
}

export interface DerivedColorRole {
	/** What paints this color, and on what. */
	description: string;
	kind: 'text' | 'non-text' | 'surface';
	contrast?: ContrastClaim;
	surface?: SurfaceClaim;
}

const palette = ( key: PaletteKey ): ColorRef => ( { source: 'palette', key } );
const derived = ( name: DerivedColorVar ): ColorRef => ( {
	source: 'derived',
	name,
} );

export const DERIVED_COLOR_ROLES: Record< DerivedColorVar, DerivedColorRole > =
	{
		'--chatbot-color-text-tertiary-on-surface-primary': {
			description:
				'De-emphasized prose on the panel: credit-exhausted notice and blockquotes.',
			kind: 'text',
			contrast: {
				against: [ palette( 'background' ) ],
				threshold: DERIVED_TEXT_CONTRAST,
			},
		},
		'--chatbot-color-text-tertiary-on-surface-secondary': {
			description:
				'De-emphasized privacy notice copy on the secondary banner surface.',
			kind: 'text',
			contrast: {
				against: [ palette( 'secondaryBackground' ) ],
				threshold: DERIVED_TEXT_CONTRAST,
			},
		},
		'--chatbot-color-composer-placeholder-on-surface-primary': {
			description:
				'Composer input placeholder ("Ask AI Assistant anything…") on the panel.',
			kind: 'text',
			contrast: {
				against: [ palette( 'background' ) ],
				threshold: DERIVED_TEXT_CONTRAST,
			},
		},
		'--chatbot-color-status-indicator-on-surface-primary': {
			description:
				'Response-loading dots. Subtler than tertiary text but still a meaningful indicator.',
			kind: 'non-text',
			contrast: {
				against: [ palette( 'background' ) ],
				threshold: DERIVED_NON_TEXT_CONTRAST,
			},
		},
		'--chatbot-color-composer-border-on-surface-primary': {
			description:
				'Composer border, scrollbar thumb, and suggested-prompts divider against the panel.',
			kind: 'non-text',
			contrast: {
				against: [ palette( 'background' ) ],
				threshold: DERIVED_NON_TEXT_CONTRAST,
			},
		},
		'--chatbot-color-composer-border-locked-on-surface-primary': {
			description:
				'Locked composer outline against the panel. Derived separately from the active boundary so the locked treatment can change without moving the active one.',
			kind: 'non-text',
			contrast: {
				against: [ palette( 'background' ) ],
				threshold: DERIVED_NON_TEXT_CONTRAST,
			},
		},
		'--chatbot-color-composer-text-locked-on-surface-secondary': {
			description:
				'Locked composer input text and placeholder on the secondary fill. Muted but held to the text threshold, because the disabled exemption in SC 1.4.11 is not taken here.',
			kind: 'text',
			contrast: {
				against: [ palette( 'secondaryBackground' ) ],
				threshold: DERIVED_TEXT_CONTRAST,
			},
		},
		'--chatbot-color-focus-on-surface-primary': {
			description:
				'Focus indicator for controls and scroll regions on the panel, including the accent-filled send/stop control. Its ring must stay external (a positive outline-offset) so the panel, not the accent fill, is the color adjacent to it.',
			kind: 'non-text',
			contrast: {
				against: [ palette( 'background' ) ],
				threshold: DERIVED_NON_TEXT_CONTRAST,
			},
		},
		'--chatbot-color-focus-on-surface-secondary': {
			description:
				'Focus indicator for header and privacy-banner controls on the secondary fill.',
			kind: 'non-text',
			contrast: {
				against: [ palette( 'secondaryBackground' ) ],
				threshold: DERIVED_NON_TEXT_CONTRAST,
			},
		},
		'--chatbot-color-focus-on-surface-error': {
			description:
				'Focus indicator for Retry and Reconnect inside an error banner.',
			kind: 'non-text',
			contrast: {
				against: [
					derived( '--chatbot-color-error-bg-on-surface-primary' ),
				],
				threshold: DERIVED_NON_TEXT_CONTRAST,
			},
		},
		'--chatbot-color-error-bg-on-surface-primary': {
			description:
				'Opaque error banner fill. A light wash of canonical red into the panel, kept opaque so nothing behind it can change the ratios derived from it.',
			kind: 'surface',
			surface: {
				baseline: palette( 'background' ),
				keepers: [],
			},
		},
		'--chatbot-color-error-text-on-surface-error': {
			description: 'Error message copy on the error fill.',
			kind: 'text',
			contrast: {
				against: [
					derived( '--chatbot-color-error-bg-on-surface-primary' ),
				],
				threshold: DERIVED_TEXT_CONTRAST,
			},
		},
		'--chatbot-color-error-border-on-surface-primary': {
			description:
				'Error banner border against the panel around it. WCAG does not require a retained border to contrast against its own fill as well, so only the outward relationship is claimed.',
			kind: 'non-text',
			contrast: {
				against: [ palette( 'background' ) ],
				threshold: DERIVED_NON_TEXT_CONTRAST,
			},
		},
		'--chatbot-color-error-action-fg-on-surface-error': {
			description:
				'Retry and Reconnect at rest. Derived independently of the message copy so the action can diverge later.',
			kind: 'text',
			contrast: {
				against: [
					derived( '--chatbot-color-error-bg-on-surface-primary' ),
				],
				threshold: DERIVED_TEXT_CONTRAST,
			},
		},
		'--chatbot-color-error-action-fg-hover-on-surface-error': {
			description:
				'Retry and Reconnect on hover. Stronger than rest and still above the text threshold.',
			kind: 'text',
			contrast: {
				against: [
					derived( '--chatbot-color-error-bg-on-surface-primary' ),
				],
				threshold: ERROR_ACTION_HOVER_CONTRAST,
			},
		},
		'--chatbot-color-error-action-fg-disabled-on-surface-error': {
			description:
				'Retry and Reconnect while in flight. Replaces whole-element opacity and is held to the same text threshold.',
			kind: 'text',
			contrast: {
				against: [
					derived( '--chatbot-color-error-bg-on-surface-primary' ),
				],
				threshold: DERIVED_TEXT_CONTRAST,
			},
		},
		'--chatbot-color-error-indicator-on-surface-primary': {
			description:
				'Recording microphone and its pulsing dot on the composer fill. Opaque throughout the animation, which is scale-only for this reason.',
			kind: 'non-text',
			contrast: {
				against: [ palette( 'background' ) ],
				threshold: DERIVED_NON_TEXT_CONTRAST,
			},
		},
		'--chatbot-color-ghost-bg-hover-on-surface-primary': {
			description:
				'Hover fill for ghost icon buttons on the panel, opaque in place of a translucent wash.',
			kind: 'surface',
			surface: {
				baseline: palette( 'background' ),
				keepers: [
					{
						color: palette( 'icons' ),
						threshold: DERIVED_NON_TEXT_CONTRAST,
					},
				],
			},
		},
		'--chatbot-color-ghost-bg-hover-on-surface-secondary': {
			description:
				'Hover fill for ghost icon buttons on the header and privacy banner.',
			kind: 'surface',
			surface: {
				baseline: palette( 'secondaryBackground' ),
				keepers: [
					{
						color: palette( 'icons' ),
						threshold: DERIVED_NON_TEXT_CONTRAST,
					},
				],
			},
		},
		'--chatbot-color-control-filled-bg-hover': {
			description:
				'Hover fill for the icon-filled send/stop control, replacing a whole-element opacity change.',
			kind: 'surface',
			surface: {
				baseline: palette( 'icons' ),
				keepers: [
					{
						color: palette( 'buttonIcon' ),
						threshold: DERIVED_NON_TEXT_CONTRAST,
					},
				],
			},
		},
		'--chatbot-color-chip-bg-hover': {
			description:
				'Suggested-prompt chip fill on hover. Keeps the configured accent; the paired label is derived against it.',
			kind: 'surface',
			surface: {
				baseline: palette( 'accent' ),
				keepers: [],
			},
		},
		'--chatbot-color-chip-fg-hover': {
			description:
				'Suggested-prompt chip label on hover. The resting label/border pair is customer-configurable and stays governed by the advisory checks.',
			kind: 'text',
			contrast: {
				against: [ derived( '--chatbot-color-chip-bg-hover' ) ],
				threshold: DERIVED_TEXT_CONTRAST,
			},
		},
		'--chatbot-color-code-bg-on-surface-primary': {
			description:
				'Inline and fenced code fill. Typography identifies code, so the fill carries no contrast requirement of its own — it only has to leave the inherited prose readable.',
			kind: 'surface',
			surface: {
				baseline: palette( 'background' ),
				keepers: [
					{
						color: palette( 'primaryText' ),
						threshold: DERIVED_TEXT_CONTRAST,
					},
				],
			},
		},
		'--chatbot-color-table-header-bg-on-surface-primary': {
			description:
				'Table header row fill, under the same readability constraint as the code fill.',
			kind: 'surface',
			surface: {
				baseline: palette( 'background' ),
				keepers: [
					{
						color: palette( 'primaryText' ),
						threshold: DERIVED_TEXT_CONTRAST,
					},
				],
			},
		},
		'--chatbot-color-table-border-on-surface-primary': {
			description:
				'Table gridlines. Meaningful, and they run between body cells and header cells, so both fills are claimed.',
			kind: 'non-text',
			contrast: {
				against: [
					palette( 'background' ),
					derived(
						'--chatbot-color-table-header-bg-on-surface-primary'
					),
				],
				threshold: DERIVED_NON_TEXT_CONTRAST,
			},
		},
		'--chatbot-color-border-strong': {
			description:
				'More prominent decorative border, used for blockquotes, button outlines, and dividers on the secondary background. Intentionally carries no contrast requirement.',
			kind: 'non-text',
		},
		'--chatbot-color-border-subtle': {
			description:
				'Subtle decorative border, used for structural dividers (header, privacy banner) on the secondary background. Intentionally carries no contrast requirement.',
			kind: 'non-text',
		},
	};

export function resolvePalette(
	input: StructuredPalette
): Record< PaletteKey, string > {
	const resolved = {} as Record< PaletteKey, string >;
	for ( const key of PALETTE_KEYS ) {
		resolved[ key ] =
			normalizeHex( input[ key ] ) ?? BRANDING_DEFAULTS[ key ];
	}
	return resolved;
}

interface Keeper {
	color: string;
	threshold: number;
}

/**
 * Tints `surface` just enough to read as a distinct fill while leaving every
 * keeper readable on it.
 *
 * A keeper that already falls short against the untinted surface is a
 * customer-configurable relationship the advisory checks own; the tint only
 * has to avoid making it worse, otherwise a low-contrast palette would lose
 * hover feedback and code surfaces entirely. When neither direction works the
 * untinted surface is returned, which is the documented fallback.
 */
function deriveTintedSurface(
	surface: string,
	keepers: readonly Keeper[],
	amount: number
): string {
	const base = normalizeHex( surface ) ?? BRANDING_DEFAULTS.background;
	const towards =
		hexToRelativeLuminance( base ) >= PERCEPTUAL_MID_LUMINANCE
			? [ '#000000', '#ffffff' ]
			: [ '#ffffff', '#000000' ];

	for ( const overlay of towards ) {
		const candidate = mixHex( base, overlay, amount );
		if ( candidate === base ) {
			continue;
		}
		const keepsAll = keepers.every( ( keeper ) => {
			const floor = Math.min(
				keeper.threshold,
				contrastRatio( keeper.color, base )
			);
			return contrastRatio( keeper.color, candidate ) >= floor;
		} );
		if ( keepsAll ) {
			return candidate;
		}
	}
	return base;
}

/**
 * Contrast ratios the opaque shadow base must clear against the actual panel
 * background — deliberately mild ("barely-there depth cue"), just enough to
 * guarantee the shadow is never lost against its own background regardless
 * of how light, dark, or saturated that background is. A fixed light/dark
 * luminance bucket can't make that guarantee: a saturated, low-luminance
 * background (e.g. a bright red) reads as "dark" by relative luminance while
 * looking nothing like a dark neutral panel, which previously picked the
 * high-alpha bucket and produced a near-black blob instead of a subtle cast.
 */
const COMPOSER_SHADOW_CONTRAST_STRONG = 1.6;
const COMPOSER_SHADOW_CONTRAST_SOFT = 1.25;

/**
 * Alpha applied on top of the contrast-adjusted base so the shadow still
 * reads as a soft cast rather than a hard duplicate outline. Fixed rather
 * than bucketed: the base color above already carries whatever darkening or
 * lightening a given background needs, so one alpha per layer is enough.
 */
const COMPOSER_SHADOW_ALPHA = { strong: 0.5, soft: 0.3 } as const;

export interface ComposerShadowColors {
	strong: string;
	soft: string;
}

/**
 * Kept outside buildDerivedColorVarEntries: that pipeline's contract is
 * opaque six-digit hex colors, but a shadow needs alpha.
 *
 * `borderColor` is the composer's own, WCAG-guaranteed border
 * (`--chatbot-color-composer-border-on-surface-primary`), so the shadow reads
 * as an extension of the same color the eye already sees at the composer's
 * edge rather than an unrelated tone. `darkenToContrast` only ever darkens
 * toward black, and is a deliberate no-op once the border already clears the
 * shadow's (much milder) target — on light palettes that target is already
 * met, so the shadow keeps the border's own hue at low alpha; on very dark
 * palettes, where even the compliant border is forced light to clear its own
 * 3:1 floor, black can't be reached either and the function falls back to
 * black — a low-contrast black-on-dark shadow, matching the plain black
 * shadow dark mode always had.
 */
export function buildComposerShadowColors(
	borderColor: string,
	background: string
): ComposerShadowColors {
	const base = normalizeHex( background ) ?? BRANDING_DEFAULTS.background;
	const border = normalizeHex( borderColor ) ?? base;
	const strongBase = darkenToContrast(
		border,
		base,
		COMPOSER_SHADOW_CONTRAST_STRONG
	);
	const softBase = darkenToContrast(
		border,
		base,
		COMPOSER_SHADOW_CONTRAST_SOFT
	);
	const [ strongR, strongG, strongB ] = hexToRgb( strongBase ) ?? [ 0, 0, 0 ];
	const [ softR, softG, softB ] = hexToRgb( softBase ) ?? [ 0, 0, 0 ];
	return {
		strong: `rgba(${ strongR }, ${ strongG }, ${ strongB }, ${ COMPOSER_SHADOW_ALPHA.strong })`,
		soft: `rgba(${ softR }, ${ softG }, ${ softB }, ${ COMPOSER_SHADOW_ALPHA.soft })`,
	};
}

/**
 * Builds the derived semantic variables for one fully resolved palette.
 *
 * Callers decide whether to run it for the light palette, the dark palette, or
 * both; the function itself knows nothing about presets, because preset names
 * are unreliable — an "inverted" custom palette must be handled on its actual
 * colors.
 */
export function buildDerivedColorVarEntries(
	input: StructuredPalette
): Array< [ DerivedColorVar, string ] > {
	const p = resolvePalette( input );

	const errorSurface = mixHex(
		p.background,
		CANONICAL_ERROR_RED,
		ERROR_SURFACE_MIX
	);
	const errorAction = adjustToContrast(
		CANONICAL_ERROR_RED,
		errorSurface,
		DERIVED_TEXT_CONTRAST
	);
	const chipHoverBackground = p.accent;
	const tableHeaderSurface = deriveTintedSurface(
		p.background,
		[ { color: p.primaryText, threshold: DERIVED_TEXT_CONTRAST } ],
		TABLE_HEADER_MIX
	);

	const values: Record< DerivedColorVar, string > = {
		'--chatbot-color-composer-placeholder-on-surface-primary':
			reduceToContrast( p.secondaryText, p.background, DERIVED_TEXT_CONTRAST ),
		'--chatbot-color-text-tertiary-on-surface-primary': reduceToContrast(
			p.primaryText,
			p.background,
			DERIVED_TEXT_CONTRAST
		),
		'--chatbot-color-text-tertiary-on-surface-secondary': reduceToContrast(
			p.secondaryText,
			p.secondaryBackground,
			DERIVED_TEXT_CONTRAST
		),
		'--chatbot-color-status-indicator-on-surface-primary': reduceToContrast(
			p.primaryText,
			p.background,
			DERIVED_NON_TEXT_CONTRAST
		),
		'--chatbot-color-composer-border-on-surface-primary': reduceToContrast(
			p.primaryText,
			p.background,
			DERIVED_NON_TEXT_CONTRAST
		),
		'--chatbot-color-composer-border-locked-on-surface-primary':
			reduceToContrast(
				p.primaryText,
				p.background,
				DERIVED_NON_TEXT_CONTRAST
			),
		'--chatbot-color-composer-text-locked-on-surface-secondary':
			reduceToContrast(
				p.secondaryText,
				p.secondaryBackground,
				DERIVED_TEXT_CONTRAST
			),
		'--chatbot-color-focus-on-surface-primary': adjustToContrast(
			p.accent,
			p.background,
			DERIVED_NON_TEXT_CONTRAST
		),
		'--chatbot-color-focus-on-surface-secondary': adjustToContrast(
			p.accent,
			p.secondaryBackground,
			DERIVED_NON_TEXT_CONTRAST
		),
		'--chatbot-color-focus-on-surface-error': adjustToContrast(
			p.accent,
			errorSurface,
			DERIVED_NON_TEXT_CONTRAST
		),
		'--chatbot-color-error-bg-on-surface-primary': errorSurface,
		'--chatbot-color-error-text-on-surface-error': adjustToContrast(
			CANONICAL_ERROR_RED,
			errorSurface,
			DERIVED_TEXT_CONTRAST
		),
		'--chatbot-color-error-border-on-surface-primary': adjustToContrast(
			CANONICAL_ERROR_RED,
			p.background,
			DERIVED_NON_TEXT_CONTRAST
		),
		'--chatbot-color-error-action-fg-on-surface-error': errorAction,
		'--chatbot-color-error-action-fg-hover-on-surface-error':
			adjustToContrast(
				errorAction,
				errorSurface,
				ERROR_ACTION_HOVER_CONTRAST
			),
		'--chatbot-color-error-action-fg-disabled-on-surface-error':
			reduceToContrast(
				errorAction,
				errorSurface,
				DERIVED_TEXT_CONTRAST
			),
		'--chatbot-color-error-indicator-on-surface-primary': adjustToContrast(
			CANONICAL_ERROR_RED,
			p.background,
			DERIVED_NON_TEXT_CONTRAST
		),
		'--chatbot-color-ghost-bg-hover-on-surface-primary':
			deriveTintedSurface(
				p.background,
				[ { color: p.icons, threshold: DERIVED_NON_TEXT_CONTRAST } ],
				GHOST_HOVER_MIX
			),
		'--chatbot-color-ghost-bg-hover-on-surface-secondary':
			deriveTintedSurface(
				p.secondaryBackground,
				[ { color: p.icons, threshold: DERIVED_NON_TEXT_CONTRAST } ],
				GHOST_HOVER_MIX
			),
		'--chatbot-color-control-filled-bg-hover': deriveTintedSurface(
			p.icons,
			[ { color: p.buttonIcon, threshold: DERIVED_NON_TEXT_CONTRAST } ],
			FILLED_CONTROL_HOVER_MIX
		),
		'--chatbot-color-chip-bg-hover': chipHoverBackground,
		'--chatbot-color-chip-fg-hover': adjustToContrast(
			p.background,
			chipHoverBackground,
			DERIVED_TEXT_CONTRAST
		),
		'--chatbot-color-code-bg-on-surface-primary': deriveTintedSurface(
			p.background,
			[ { color: p.primaryText, threshold: DERIVED_TEXT_CONTRAST } ],
			CODE_SURFACE_MIX
		),
		'--chatbot-color-table-header-bg-on-surface-primary':
			tableHeaderSurface,
		'--chatbot-color-table-border-on-surface-primary': reduceToContrast(
			p.primaryText,
			[ p.background, tableHeaderSurface ],
			DERIVED_NON_TEXT_CONTRAST
		),
		'--chatbot-color-border-strong': deriveTintedSurface(
			p.secondaryBackground,
			[],
			BORDER_SECONDARY_MIX
		),
		'--chatbot-color-border-subtle': deriveTintedSurface(
			p.secondaryBackground,
			[],
			BORDER_TERTIARY_MIX
		),
	};

	return DERIVED_COLOR_VARS.map( ( name ) => [ name, values[ name ] ] );
}

/**
 * Resolves a role's declared surface reference against a palette and an
 * already-built entry map. Exported so the tests — and any later audit — check
 * each value against the relationship the role table declares rather than
 * against a relationship restated at the call site.
 */
export function resolveColorRef(
	ref: ColorRef,
	resolved: Record< PaletteKey, string >,
	entries: Record< string, string >
): string {
	if ( ref.source === 'palette' ) {
		return resolved[ ref.key ];
	}
	if ( ref.source === 'derived' ) {
		return entries[ ref.name ];
	}
	return ref.value;
}
