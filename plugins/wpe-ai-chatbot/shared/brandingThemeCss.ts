export type ThemeMode = 'light' | 'dark' | 'automatic';

/**
 * Wraps pre-formatted CSS declaration blocks in the production theme
 * structure: a single `:host` rule for fixed modes, or a base `:host` plus a
 * `prefers-color-scheme: dark` media query for automatic mode.
 */
export function buildThemedCss(
	lightBlock: string,
	darkBlock: string,
	theme: ThemeMode
): string {
	if ( theme === 'light' ) {
		return lightBlock ? `:host {\n${ lightBlock }\n}` : '';
	}
	if ( theme === 'dark' ) {
		return darkBlock ? `:host {\n${ darkBlock }\n}` : '';
	}
	return [
		lightBlock ? `:host {\n${ lightBlock }\n}` : '',
		darkBlock
			? `@media (prefers-color-scheme: dark) {\n  :host {\n  ${ darkBlock.replaceAll( '\n', '\n  ' ) }\n  }\n}`
			: '',
	]
		.filter( Boolean )
		.join( '\n' );
}
