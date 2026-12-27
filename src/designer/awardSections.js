/**
 * Award-tab addon sections, in a fixed order (2.2, Feature 2.2-004
 * FR-009)
 *
 * Addon scripts load in no set order, so a section that cares where it
 * sits gives a position. The elements are placed in that order in the
 * page itself, not with CSS, so keyboards and screen readers follow it.
 * Sections added the 2.0 way (a plain child of the slot) come after.
 *
 * @package
 * @since 2.2.0
 */

const SLOT_ID = 'ppcert-designer-award-extension';
const LAST_POSITION = 49;

/**
 * Get or create a section's host element.
 *
 * @param {string} id       Section id, unique per section.
 * @param {number} position 1 to 49, lowest first.
 * @return {HTMLElement|null} Host; null while the slot isn't on the page.
 */
export function awardSectionHost( id, position ) {
	const slot = document.getElementById( SLOT_ID );

	if ( ! slot || ! id ) {
		return null;
	}

	const hosts = Array.from( slot.children );
	const existing = hosts.find(
		( host ) => host.dataset.ppcertAwardSection === String( id )
	);

	if ( existing ) {
		return existing;
	}

	const place = Math.min(
		LAST_POSITION,
		Math.max( 1, Math.round( Number( position ) ) || LAST_POSITION )
	);
	const host = document.createElement( 'div' );
	host.dataset.ppcertAwardSection = String( id );
	host.dataset.ppcertAwardPosition = String( place );

	const next = hosts.find(
		( other ) =>
			! other.dataset.ppcertAwardPosition ||
			Number( other.dataset.ppcertAwardPosition ) > place
	);

	slot.insertBefore( host, next || null );

	return host;
}
