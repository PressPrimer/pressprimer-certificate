/**
 * Duplicate action (Feature 2.2-001 FR-001), shared by the canvas menu
 * and Cmd/Ctrl+D.
 */

import { __ } from '@wordpress/i18n';
import { message } from 'antd';
import { useDesignerStore } from './useDesignerStore';
import { canDuplicate, duplicateElements } from '../schema/geometry';

/**
 * The element limit message (also the Elements panel's).
 *
 * @return {string} Message.
 */
export function elementLimitMessage() {
	return __(
		'This certificate has reached the 100-element limit.',
		'pressprimer-certificate'
	);
}

/**
 * The hook.
 *
 * @return {Object} { duplicate, allowed }: copies the selection, and
 *                  whether every copy fits.
 */
export function useDuplicate() {
	const { state, dispatch } = useDesignerStore();
	const { layout, selection } = state;

	const allowed = !! layout && canDuplicate( layout, selection );

	const duplicate = () => {
		if ( ! layout || 0 === selection.length ) {
			return;
		}

		if ( ! allowed ) {
			message.warning( elementLimitMessage() );
			return;
		}

		const result = duplicateElements( layout, selection );

		if ( result ) {
			dispatch( {
				type: 'DUPLICATE',
				layout: result.layout,
				to: result.ids,
			} );
		}
	};

	return { duplicate, allowed };
}
