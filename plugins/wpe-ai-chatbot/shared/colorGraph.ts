import { contrastRatio } from './wcagContrast';

export type BrandingColorKey =
	| 'background'
	| 'secondary_background'
	| 'primary_text'
	| 'secondary_text'
	| 'accent'
	| 'icons'
	| 'button_icon';

/**
 * Which configured color paints each checked element, keyed on the stored
 * branding field rather than on the CSS custom property that renders it. The
 * advisory checks report fields back to the admin form, so renaming a CSS
 * token cannot repoint an edge or change which swatch is flagged.
 */
const elementColorFields = {
	panel: 'background',
	headerBar: 'secondary_background',
	privacyBanner: 'secondary_background',
	headerIcons: 'icons',
	userBubble: 'secondary_background',
	userBubbleText: 'secondary_text',
	assistantText: 'primary_text',
	citationLinks: 'accent',
	chipText: 'accent',
	chipHoverBg: 'accent',
	chipHoverText: 'background',
	composer: 'background',
	composerText: 'primary_text',
	placeholderText: 'secondary_text',
	micIcon: 'icons',
	sendButton: 'icons',
	sendButtonIcon: 'button_icon',
	privacyText: 'secondary_text',
	privacyLink: 'accent',
	fab: 'accent',
	fabIcon: 'button_icon',
} as const satisfies Record< string, BrandingColorKey >;

type ElementId = keyof typeof elementColorFields;

interface ContrastEdge {
	surface: ElementId;
	threshold: number;
}

const AA_TEXT = 4.5;
const AA_NON_TEXT = 3;

const CONTRAST_EDGES: Partial< Record< ElementId, ContrastEdge > > = {
	headerIcons: { surface: 'headerBar', threshold: AA_NON_TEXT },
	// userBubbleText, privacyText, and placeholderText render via
	// reduceToContrast-derived vars (always >= AA text contrast against their
	// surface by construction), so checking the raw configured color here
	// would be a false positive.
	assistantText: { surface: 'panel', threshold: AA_TEXT },
	citationLinks: { surface: 'panel', threshold: AA_TEXT },
	chipHoverText: { surface: 'chipHoverBg', threshold: AA_TEXT },
	composerText: { surface: 'composer', threshold: AA_TEXT },
	micIcon: { surface: 'composer', threshold: AA_NON_TEXT },
	sendButtonIcon: { surface: 'sendButton', threshold: AA_NON_TEXT },
	privacyLink: { surface: 'privacyBanner', threshold: AA_TEXT },
	fabIcon: { surface: 'fab', threshold: AA_NON_TEXT },
};

export interface ContrastFailure {
	element: string;
	surface: string;
	elementField: BrandingColorKey;
	surfaceField: BrandingColorKey;
	ratio: number;
}

export function checkContrastFailures(
	colors: Record< BrandingColorKey, string >
): ContrastFailure[] {
	const failures: ContrastFailure[] = [];

	for ( const [ element, edge ] of Object.entries( CONTRAST_EDGES ) as Array<
		[ ElementId, ContrastEdge ]
	> ) {
		const elementField = elementColorFields[ element ];
		const surfaceField = elementColorFields[ edge.surface ];
		if ( elementField === surfaceField ) {
			continue;
		}
		const elHex = colors[ elementField ];
		const sfHex = colors[ surfaceField ];
		if ( ! elHex || ! sfHex ) {
			continue;
		}
		const ratio = contrastRatio( elHex, sfHex );
		if ( ratio < edge.threshold ) {
			failures.push( {
				element,
				surface: edge.surface,
				elementField,
				surfaceField,
				ratio,
			} );
		}
	}
	return failures;
}

export function getFailingFields(
	failures: ContrastFailure[]
): Set< BrandingColorKey > {
	const fields = new Set< BrandingColorKey >();
	for ( const f of failures ) {
		fields.add( f.elementField );
		fields.add( f.surfaceField );
	}
	return fields;
}
