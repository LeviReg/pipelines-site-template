declare const BRAND: unique symbol;
type Hex = string & { readonly [ BRAND ]?: 'hex' };

export type Rgb = readonly [ number, number, number ];

const HEX_PATTERN = /^#?(?:[0-9a-f]{3}|[0-9a-f]{6})$/i;

const BLACK: Rgb = [ 0, 0, 0 ];
const WHITE: Rgb = [ 255, 255, 255 ];

// Any malformed input resolves to black so a derivation can never emit an
// invalid CSS color. Callers merge branding defaults first, so this is a
// last-resort guard rather than an expected path.
const FALLBACK: Rgb = BLACK;

const CHANNEL_LUMINANCE: readonly number[] = /* @__PURE__ */ Array.from(
	{ length: 256 },
	( _, value ) => {
		const channel = value / 255;
		return channel <= 0.03928
			? channel / 12.92
			: ( ( channel + 0.055 ) / 1.055 ) ** 2.4;
	}
);

// Preserves the historical NaN result for unparseable input: callers such as
// checkContrastFailures() rely on a NaN ratio comparing false rather than
// reporting a spurious failure.
function channelLuminance( value: number ): number {
	return CHANNEL_LUMINANCE[ value ] ?? Number.NaN;
}

function ratio( luminance1: number, luminance2: number ): number {
	const hi = Math.max( luminance1, luminance2 );
	const lo = Math.min( luminance1, luminance2 );
	return ( hi + 0.05 ) / ( lo + 0.05 );
}

export function hexToRelativeLuminance( hex: Hex ): number {
	const raw = hex.replace( /^#/, '' );
	const h =
		raw.length === 3
			? raw
					.split( '' )
					.map( ( d ) => d + d )
					.join( '' )
			: raw;
	return (
		0.2126 * channelLuminance( Number.parseInt( h.slice( 0, 2 ), 16 ) ) +
		0.7152 * channelLuminance( Number.parseInt( h.slice( 2, 4 ), 16 ) ) +
		0.0722 * channelLuminance( Number.parseInt( h.slice( 4, 6 ), 16 ) )
	);
}

export function contrastRatio( hex1: Hex, hex2: Hex ): number {
	return ratio(
		hexToRelativeLuminance( hex1 ),
		hexToRelativeLuminance( hex2 )
	);
}

export function passesAA( hex1: Hex, hex2: Hex ): boolean {
	return contrastRatio( hex1, hex2 ) >= 4.5;
}

/**
 * Accepts `#rgb`, `#rrggbb`, and the same values without the leading `#`.
 * Returns a lowercase six-digit `#rrggbb` string, or null for anything else.
 */
export function normalizeHex( value: string ): string | null {
	if ( typeof value !== 'string' ) {
		return null;
	}
	const trimmed = value.trim();
	if ( ! HEX_PATTERN.test( trimmed ) ) {
		return null;
	}
	const body = trimmed.replace( /^#/, '' ).toLowerCase();
	const full =
		body.length === 3
			? body
					.split( '' )
					.map( ( d ) => d + d )
					.join( '' )
			: body;
	return `#${ full }`;
}

export function hexToRgb( value: string ): Rgb | null {
	const normalized = normalizeHex( value );
	if ( normalized === null ) {
		return null;
	}
	return [
		Number.parseInt( normalized.slice( 1, 3 ), 16 ),
		Number.parseInt( normalized.slice( 3, 5 ), 16 ),
		Number.parseInt( normalized.slice( 5, 7 ), 16 ),
	];
}

export function rgbToHex( rgb: Rgb ): string {
	return `#${ rgb
		.map( ( channel ) =>
			Math.min( 255, Math.max( 0, Math.round( channel ) ) )
				.toString( 16 )
				.padStart( 2, '0' )
		)
		.join( '' ) }`;
}

function toRgb( value: string ): Rgb {
	return hexToRgb( value ) ?? FALLBACK;
}

function toRgbList( value: string | readonly string[] ): Rgb[] {
	return ( typeof value === 'string' ? [ value ] : value ).map( toRgb );
}

function rgbLuminance( rgb: Rgb ): number {
	return (
		0.2126 * CHANNEL_LUMINANCE[ rgb[ 0 ] ] +
		0.7152 * CHANNEL_LUMINANCE[ rgb[ 1 ] ] +
		0.0722 * CHANNEL_LUMINANCE[ rgb[ 2 ] ]
	);
}

export function contrastRatioRgb( a: Rgb, b: Rgb ): number {
	return ratio( rgbLuminance( a ), rgbLuminance( b ) );
}

function squaredDistance( a: Rgb, b: Rgb ): number {
	const dr = a[ 0 ] - b[ 0 ];
	const dg = a[ 1 ] - b[ 1 ];
	const db = a[ 2 ] - b[ 2 ];
	return dr * dr + dg * dg + db * db;
}

function sameRgb( a: Rgb, b: Rgb ): boolean {
	return a[ 0 ] === b[ 0 ] && a[ 1 ] === b[ 1 ] && a[ 2 ] === b[ 2 ];
}

function pointAt( from: Rgb, to: Rgb, t: number ): Rgb {
	return [
		Math.round( from[ 0 ] + ( to[ 0 ] - from[ 0 ] ) * t ),
		Math.round( from[ 1 ] + ( to[ 1 ] - from[ 1 ] ) * t ),
		Math.round( from[ 2 ] + ( to[ 2 ] - from[ 2 ] ) * t ),
	];
}

/**
 * Every distinct rounded color on the segment from `from` to `to`, ordered by
 * distance from `from` and excluding `from` itself.
 *
 * Sampling the segment at a fixed step count is not equivalent: two channels
 * can cross their rounding boundaries between consecutive samples, so a
 * uniform walk silently skips reachable colors and the searches below then
 * settle for a farther one. Enumerating the boundaries themselves and reading
 * the midpoint of each resulting interval visits each rounded color exactly
 * once and never lands on an ambiguous half-value.
 */
function pathToward( from: Rgb, to: Rgb ): Rgb[] {
	const boundaries = new Set< number >( [ 0, 1 ] );
	for ( let channel = 0; channel < 3; channel++ ) {
		const delta = to[ channel ] - from[ channel ];
		if ( delta === 0 ) {
			continue;
		}
		const lowest = Math.min( from[ channel ], to[ channel ] );
		const highest = Math.max( from[ channel ], to[ channel ] );
		for ( let value = lowest; value < highest; value++ ) {
			const t = ( value + 0.5 - from[ channel ] ) / delta;
			if ( t > 0 && t < 1 ) {
				boundaries.add( t );
			}
		}
	}

	const ordered = [ ...boundaries ].sort( ( a, b ) => a - b );
	const out: Rgb[] = [];
	let previous = from;
	for ( let index = 0; index < ordered.length - 1; index++ ) {
		const next = pointAt(
			from,
			to,
			( ordered[ index ] + ordered[ index + 1 ] ) / 2
		);
		if ( sameRgb( next, previous ) ) {
			continue;
		}
		out.push( next );
		previous = next;
	}
	if ( ! sameRgb( previous, to ) ) {
		out.push( to );
	}
	return out;
}

function minRatioAgainst( candidate: Rgb, surfaces: readonly Rgb[] ): number {
	let lowest = Number.POSITIVE_INFINITY;
	for ( const surface of surfaces ) {
		const value = contrastRatioRgb( candidate, surface );
		if ( value < lowest ) {
			lowest = value;
		}
	}
	return lowest;
}

/**
 * Returns the color closest to `seed` that reaches `target` against every
 * surface, searching the discrete sRGB paths from the seed toward black and
 * toward white.
 *
 * A single surface constrains the candidate's luminance to a union of
 * intervals whose extremes are black and white, so the two paths together
 * cover every reachable luminance. When no candidate reaches the target — a
 * surface whose luminance sits in the narrow band where neither black nor
 * white reaches 4.6:1, or mutually exclusive multi-surface constraints — the
 * highest achievable contrast is returned instead of a value that silently
 * claims conformance. Callers that need the guarantee must re-check the
 * returned color.
 */
export function adjustToContrast(
	seed: string,
	surface: string | readonly string[],
	target: number
): string {
	const seedRgb = toRgb( seed );
	const surfaces = toRgbList( surface );
	if (
		surfaces.length === 0 ||
		minRatioAgainst( seedRgb, surfaces ) >= target
	) {
		return rgbToHex( seedRgb );
	}

	const darker = pathToward( seedRgb, BLACK );
	const lighter = pathToward( seedRgb, WHITE );

	const firstPassing = ( path: readonly Rgb[] ): Rgb | null => {
		for ( const candidate of path ) {
			if ( minRatioAgainst( candidate, surfaces ) >= target ) {
				return candidate;
			}
		}
		return null;
	};

	// Distance from the seed grows monotonically along each path, so the first
	// passing entry is also the nearest passing entry on that path.
	const darkest = firstPassing( darker );
	const lightest = firstPassing( lighter );
	if ( darkest && lightest ) {
		// Exact ties resolve toward black so the result is stable across runs.
		return rgbToHex(
			squaredDistance( lightest, seedRgb ) <
				squaredDistance( darkest, seedRgb )
				? lightest
				: darkest
		);
	}
	if ( darkest ) {
		return rgbToHex( darkest );
	}
	if ( lightest ) {
		return rgbToHex( lightest );
	}

	let best = seedRgb;
	let bestRatio = minRatioAgainst( seedRgb, surfaces );
	let bestDistance = 0;
	for ( const candidate of [ ...darker, ...lighter ] ) {
		const candidateRatio = minRatioAgainst( candidate, surfaces );
		const candidateDistance = squaredDistance( candidate, seedRgb );
		if (
			candidateRatio > bestRatio ||
			( candidateRatio === bestRatio && candidateDistance < bestDistance )
		) {
			best = candidate;
			bestRatio = candidateRatio;
			bestDistance = candidateDistance;
		}
	}
	return rgbToHex( best );
}

/**
 * Returns the color nearest `seed` along the path toward black that reaches
 * `target` against every surface, never crossing toward white.
 *
 * Unlike adjustToContrast(), which picks whichever of black/white is nearer,
 * this is for effects that must always read as a darkening (a cast shadow),
 * where a result lighter than the seed would look like a glow instead. When
 * black itself cannot reach `target` — surface is already near-black — black
 * is still returned: a low-contrast dark-on-dark shadow is the correct,
 * barely-there result, not a reason to lighten.
 */
export function darkenToContrast(
	seed: string,
	surface: string | readonly string[],
	target: number
): string {
	const seedRgb = toRgb( seed );
	const surfaces = toRgbList( surface );
	if (
		surfaces.length === 0 ||
		minRatioAgainst( seedRgb, surfaces ) >= target
	) {
		return rgbToHex( seedRgb );
	}

	const darker = pathToward( seedRgb, BLACK );
	for ( const candidate of darker ) {
		if ( minRatioAgainst( candidate, surfaces ) >= target ) {
			return rgbToHex( candidate );
		}
	}
	return rgbToHex( darker[ darker.length - 1 ] ?? BLACK );
}

/**
 * Returns the color nearest the first surface that still reaches `target`
 * against every surface, walking the discrete sRGB path from `seed` toward
 * `surface[0]`.
 *
 * This is the muting counterpart to adjustToContrast(): it is how tertiary,
 * disabled, and status colors land on the minimum safe ratio instead of the
 * maximum available one, which is what preserves visual hierarchy. A seed that
 * already fails the target is widened by adjustToContrast() instead.
 */
export function reduceToContrast(
	seed: string,
	surface: string | readonly string[],
	target: number
): string {
	const seedRgb = toRgb( seed );
	const surfaces = toRgbList( surface );
	if ( surfaces.length === 0 ) {
		return rgbToHex( seedRgb );
	}
	if ( minRatioAgainst( seedRgb, surfaces ) < target ) {
		return adjustToContrast( seed, surface, target );
	}

	let chosen = seedRgb;
	for ( const candidate of pathToward( seedRgb, surfaces[ 0 ] ) ) {
		if ( minRatioAgainst( candidate, surfaces ) >= target ) {
			chosen = candidate;
		}
	}
	return rgbToHex( chosen );
}

/**
 * Opaque sRGB blend of `overlay` into `base`. Used instead of alpha so derived
 * surfaces never depend on what sits behind them.
 */
export function mixHex(
	base: string,
	overlay: string,
	amount: number
): string {
	return rgbToHex(
		pointAt(
			toRgb( base ),
			toRgb( overlay ),
			Math.min( 1, Math.max( 0, amount ) )
		)
	);
}
