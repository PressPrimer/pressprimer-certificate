/**
 * Readable names for custom fields (Feature 2.2-001 FR-002)
 *
 * A custom field has no sample value, so the designer shows its name:
 * {{recipient.meta.job_title}} reads [Job Title]. The preview PDF does
 * the same through PressPrimer_Certificate_Merge_Field_Registry::
 * meta_label(); tests/fixtures/meta-field-labels.json checks both.
 */

/** Custom field tokens: {{recipient.meta.key}} and {{source.meta.key}}. */
const META_TOKEN_PATTERN =
	/\{\{((?:recipient|source)\.meta\.([a-z0-9_.-]+))\}\}/g;

/**
 * A field key as a readable name.
 *
 * @param {string} key Meta key.
 * @return {string} Name, or the key when nothing readable is left.
 */
export function metaLabel( key ) {
	const words = String( key )
		.split( /[ _-]+/ )
		.filter( Boolean )
		.map( ( word ) => {
			const [ first, ...rest ] = Array.from( word );
			return first.toUpperCase() + rest.join( '' );
		} );

	return words.length ? words.join( ' ' ) : String( key );
}

/**
 * Display values for the custom field tokens in a text.
 *
 * @param {string} text Text that may contain {{tokens}}.
 * @return {Object} Token key => '[Name]'.
 */
export function metaLabels( text ) {
	const labels = {};

	for ( const match of String( text ?? '' ).matchAll( META_TOKEN_PATTERN ) ) {
		labels[ match[ 1 ] ] = `[${ metaLabel( match[ 2 ] ) }]`;
	}

	return labels;
}
