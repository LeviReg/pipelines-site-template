// Converts a px font-size string to em using a 16px base.
// Non-px values (e.g. "1.5em", "0.875rem") are returned unchanged
// so that values stored before the px-only constraint still render correctly.
const PX_PER_EM = 16;
const PX_RE = /^(\d+(?:\.\d+)?)px$/;

export function pxToEm( value: string ): string {
	const match = PX_RE.exec( value );
	if ( ! match ) return value;
	return `${ Number.parseFloat( match[ 1 ] ) / PX_PER_EM }em`;
}
