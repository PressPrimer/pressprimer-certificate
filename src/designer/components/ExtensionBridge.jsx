/**
 * Designer extension bridge (2.0, Feature 2.0-006 addon contract)
 *
 * The JS surface addon designer bundles build on. Publishes
 * `window.ppcert_designer_api` (store access without store internals),
 * dispatches the `ppcert-designer-ready` CustomEvent once the API is
 * live, and notifies subscribers on every relevant state change.
 * Addon bundles load after the app (they depend on the
 * 'ppcert-designer' handle, enqueued on the ppcert_designer_enqueued
 * PHP action) and either find the API already present or wait for the
 * ready event.
 *
 * The API is deliberately narrow: layout in/out through the same
 * APPLY_LAYOUT path every free tool uses (so history, dirty state, and
 * validation semantics hold), selection, and read-only boot data.
 * Anything more is a contract change, not a workaround. 2.1 adds page
 * resizing, the scale-to-fit geometry, and opaque addon state on undo
 * steps (Feature 2.1-004 FR-002, FR-006).
 */

import { useEffect, useRef } from '@wordpress/element';
import { designerReducer, useDesignerStore } from '../hooks/useDesignerStore';
import { getBoot } from '../boot';
import { scaleElements } from '../schema/geometry';
import { applyPageResize } from '../pageResize';
import { awardSectionHost } from '../awardSections';

/**
 * The bridge. Renders nothing; the extension rail slot lives in
 * DesignerApp so its placement is part of the app layout.
 *
 * @return {null} Nothing.
 */
export default function ExtensionBridge() {
	const { state, dispatch } = useDesignerStore();

	const stateRef = useRef( state );
	stateRef.current = state;

	const listenersRef = useRef( new Set() );

	// The last undo/redo already delivered to subscribers.
	const deliveredRef = useRef( 0 );

	// Tell every subscriber about a state.
	const notify = ( next, event = null ) =>
		listenersRef.current.forEach( ( callback ) =>
			callback( {
				layout: next.layout,
				selection: next.selection,
				dirty: next.dirty,
				template: next.template,
				historyState: event ? event.state : null,
				historyDirection: event ? event.direction : null,
			} )
		);

	useEffect( () => {
		// Settings edits reach getTemplate() and subscribers at once, not
		// after the next redraw: an addon's text field lost characters
		// typed in between (2.2).
		const editNow = ( action ) => {
			stateRef.current = designerReducer( stateRef.current, action );
			dispatch( action );
			notify( stateRef.current );
		};

		window.ppcert_designer_api = {
			/**
			 * Read-only boot data (fonts, element types, presets…).
			 *
			 * @return {Object} Boot data.
			 */
			getBoot,

			/**
			 * The current validator-clean layout document (or null
			 * before load).
			 *
			 * @return {Object|null} Layout.
			 */
			getLayout: () => stateRef.current.layout,

			/**
			 * Selected element ids.
			 *
			 * @return {Array} Ids.
			 */
			getSelection: () => stateRef.current.selection,

			/**
			 * The loaded template summary (or null).
			 *
			 * @return {Object|null} Template.
			 */
			getTemplate: () => stateRef.current.template,

			/**
			 * Whether unsaved layout changes exist.
			 *
			 * @return {boolean} Dirty flag.
			 */
			isDirty: () => stateRef.current.dirty,

			/**
			 * Replace the layout document through the standard mutation
			 * path (undo history and dirty tracking included).
			 *
			 * @param {Object} layout Next layout document.
			 */
			applyLayout: ( layout ) =>
				dispatch( { type: 'APPLY_LAYOUT', layout } ),

			/**
			 * Replace the working document without a history push
			 * (extension page switching - undo stays scoped to the
			 * current page; selection clears).
			 *
			 * @param {Object}  layout Next working document.
			 * @param {boolean} dirty  Optional dirty override; omitted
			 *                         keeps the current flag.
			 */
			replaceLayout: ( layout, dirty ) =>
				dispatch( { type: 'REPLACE_LAYOUT', layout, dirty } ),

			/**
			 * Set the canvas selection.
			 *
			 * @param {Array} ids Element ids.
			 */
			setSelection: ( ids ) => dispatch( { type: 'SET_SELECTION', ids } ),

			/**
			 * Replace the template settings through the standard
			 * EDIT_SETTINGS path (persists with the next save; not an
			 * undoable canvas operation - E-005 addon sections edit
			 * their settings_json keys here).
			 *
			 * @param {Object} settings Next full settings object.
			 */
			editSettings: ( settings ) =>
				editNow( { type: 'EDIT_SETTINGS', settings } ),

			/**
			 * Set the template's issuer assignment (2.0, School
			 * contract). A top-level column, not a settings key: it
			 * persists with the next save, and the server's assignment
			 * filter has the final say.
			 *
			 * @param {number} issuerId Issuer id (0 = site template).
			 */
			editIssuer: ( issuerId ) =>
				editNow( { type: 'EDIT_ISSUER', issuerId } ),

			/**
			 * The host element for an addon's Award-tab section (2.2),
			 * placed by position. Mount a React root in it.
			 *
			 * @param {string} id       Section id, unique per section.
			 * @param {number} position 1 to 49, lowest first.
			 * @return {HTMLElement|null} Host; null until the Award tab
			 *                            has been opened.
			 */
			awardSection: awardSectionHost,

			/**
			 * Resize the page (2.1): a registry size, or `custom` with
			 * width and height in points (72-1728). Runs the Page panel's
			 * scale-to-fit and message as one undo step.
			 *
			 * @param {Object} target { size, orientation, width, height }.
			 * @return {boolean} Whether the page changed.
			 */
			resizePage: ( target ) =>
				applyPageResize( stateRef.current.layout, target, dispatch ),

			/**
			 * The Page panel's scale-to-fit geometry (2.1), for pages an
			 * addon keeps outside the working document.
			 *
			 * @param {Array}  elements Elements.
			 * @param {Object} fromPage { width, height }.
			 * @param {Object} toPage   { width, height }.
			 * @return {Array} Scaled elements.
			 */
			scaleElements,

			/**
			 * Attach opaque state to the most recent undo step (2.1),
			 * including one free just recorded. When that step is undone
			 * or redone, subscribers receive it as `historyState` with
			 * `historyDirection` ('undo' or 'redo').
			 *
			 * @param {*} historyState Addon state.
			 */
			attachHistoryState: ( historyState ) =>
				dispatch( {
					type: 'ATTACH_HISTORY_STATE',
					state: historyState,
				} ),

			/**
			 * Subscribe to state changes
			 * ({ layout, selection, dirty, template, historyState,
			 * historyDirection }). historyDirection is 'undo' or 'redo'
			 * on the notification an undo or redo caused, with that
			 * step's attached state; null otherwise.
			 *
			 * @param {Function} callback Change listener.
			 * @return {Function} Unsubscribe.
			 */
			subscribe: ( callback ) => {
				listenersRef.current.add( callback );
				return () => listenersRef.current.delete( callback );
			},
		};

		window.dispatchEvent( new CustomEvent( 'ppcert-designer-ready' ) );

		return () => {
			delete window.ppcert_designer_api;
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	const { layout, selection, dirty, template, historyEvent: event } = state;

	useEffect( () => {
		const fresh = event && event.seq !== deliveredRef.current;

		if ( fresh ) {
			deliveredRef.current = event.seq;
		}

		notify( { layout, selection, dirty, template }, fresh ? event : null );
	}, [ layout, selection, dirty, template, event ] );

	return null;
}
