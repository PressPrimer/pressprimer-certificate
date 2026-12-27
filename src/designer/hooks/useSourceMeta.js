/**
 * Where custom source fields come from (Feature 002 FR-004)
 *
 * The source picker needs an award trigger that points at a post-backed
 * source. An 'any' trigger (1.1) qualifies too: previews come from the
 * most recent source of the type. Shared by the Elements panel and the
 * Insert merge field menu (2.2).
 */

import { useEffect, useState } from '@wordpress/element';
import { useDesignerStore } from './useDesignerStore';
import { getTriggerTypes } from '../api';

/**
 * The hook.
 *
 * @return {Object} { available, postId, triggerType }: the last two are
 *                  MetaPickerModal props.
 */
export function useSourceMeta() {
	const { state } = useDesignerStore();
	const [ triggerTypes, setTriggerTypes ] = useState( [] );

	useEffect( () => {
		let active = true;

		getTriggerTypes().then(
			( types ) => active && setTriggerTypes( types )
		);

		return () => {
			active = false;
		};
	}, [] );

	const trigger = ( state.triggers || [] ).find( ( candidate ) => {
		const type = triggerTypes.find(
			( t ) => t.id === candidate.trigger_type
		);

		return (
			type &&
			Array.isArray( type.source_post_types ) &&
			type.source_post_types.length > 0 &&
			candidate.source_ref &&
			( 'any' === String( candidate.source_ref ) ||
				/^\d+$/.test( String( candidate.source_ref ) ) )
		);
	} );

	const isAny = !! trigger && 'any' === String( trigger.source_ref );

	return {
		available: !! trigger,
		postId: trigger && ! isAny ? parseInt( trigger.source_ref, 10 ) : 0,
		triggerType: isAny ? trigger.trigger_type : '',
	};
}
