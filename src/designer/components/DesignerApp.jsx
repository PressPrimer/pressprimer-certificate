/**
 * Designer app shell (Feature 001 TR-001)
 *
 * Toolbar / left palette / canvas region / right tabs. Routes between
 * the template gallery (no template) and the designer (template loaded).
 *
 * @package
 */

import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { applyFilters } from '@wordpress/hooks';
import {
	Layout,
	Segmented,
	Select,
	Tabs,
	Tag,
	Tooltip,
	Typography,
	Button,
	Input,
	Spin,
	message,
	Modal,
	notification,
	Alert,
} from 'antd';
import {
	ArrowLeftOutlined,
	BorderOuterOutlined,
	CheckOutlined,
	EditOutlined,
	EyeOutlined,
	LockOutlined,
	RedoOutlined,
	SaveOutlined,
	UndoOutlined,
} from '@ant-design/icons';
import { useDesignerStore } from '../hooks/useDesignerStore';
import { useDuplicate } from '../hooks/useDuplicate';
import { DesignerViewContext } from '../view-context';
import { loadMergeFields, getSampleMap } from '../mergeFields';
import { CURRENT_SCHEMA_VERSION } from '../schema/migrations';
import { interpolateTokens } from '../schema/interpolate';
import { metaLabels } from '../schema/metaLabels';
import {
	getTriggers,
	previewTemplate,
	saveTemplate,
	saveTriggers,
} from '../api';
import { SMALL_PAGE_PT } from '../schema/geometry';
import TemplateGallery from './TemplateGallery';
import Canvas from './Canvas';
import ExtensionBridge from './ExtensionBridge';
import AlignToolbar from './AlignToolbar';
import ElementPalette from './ElementPalette';
import PropertiesPanel from './PropertiesPanel';
import TriggerPanel from './TriggerPanel';
import UpsellPrompt from '../../shared/components/UpsellPrompt';

const { Header, Sider, Content } = Layout;
const { Text } = Typography;

const STATUS_COLORS = {
	draft: 'default',
	published: 'green',
	archived: 'orange',
};

const ZOOM_OPTIONS = [
	{ value: 'fit', label: __( 'Fit width', 'pressprimer-certificate' ) },
	{ value: 0.5, label: '50%' },
	{ value: 0.75, label: '75%' },
	{ value: 1, label: '100%' },
	{ value: 1.25, label: '125%' },
	{ value: 1.5, label: '150%' },
	{ value: 2, label: '200%' },
];

// Small pages add 300% and 400% (2.1, Feature 2.1-004 FR-002).
const ZOOM_OPTIONS_SMALL = [
	...ZOOM_OPTIONS,
	{ value: 3, label: '300%' },
	{ value: 4, label: '400%' },
];

const NOT_TEXT_INPUTS = [
	'button',
	'checkbox',
	'color',
	'file',
	'image',
	'radio',
	'range',
	'reset',
	'submit',
];

/**
 * Whether a node takes typed text.
 *
 * @param {Object} node Event target.
 * @return {boolean} True for editable text inputs and editors.
 */
function isTextField( node ) {
	if ( ! node || ! node.tagName ) {
		return false;
	}

	if ( 'INPUT' === node.tagName ) {
		return ! node.readOnly && ! NOT_TEXT_INPUTS.includes( node.type );
	}

	return (
		( 'TEXTAREA' === node.tagName && ! node.readOnly ) ||
		!! node.isContentEditable
	);
}

/**
 * Finish the edit in the text field being typed in, then run a callback.
 *
 * Most fields save what was typed when they lose focus, so the field
 * loses it for a moment and gets it back with the caret where it was.
 *
 * @param {Element}  field    Element with the focus.
 * @param {Function} callback Runs once the edit is in the store.
 */
function commitTyping( field, callback ) {
	// A dropdown's search box holds no value, and would close.
	if (
		! isTextField( field ) ||
		'combobox' === field.getAttribute( 'role' )
	) {
		callback();
		return;
	}

	const caret =
		'number' === typeof field.selectionStart
			? [ field.selectionStart, field.selectionEnd ]
			: null;

	field.blur();

	// After the redraw, so the callback sees the edit.
	setTimeout( () => {
		callback();

		// Gone (the title field closes), or another field has the focus.
		const { activeElement, body } = field.ownerDocument;

		if ( ! field.isConnected || activeElement !== body ) {
			return;
		}

		field.focus( { preventScroll: true } );

		if ( caret ) {
			field.setSelectionRange( ...caret );
		}
	}, 0 );
}

/**
 * The shell.
 *
 * @param {Object} props      Props.
 * @param {Object} props.boot Localized ppcert_designer_data.
 * @return {JSX.Element} App.
 */
export default function DesignerApp( { boot } ) {
	const { state, dispatch } = useDesignerStore();
	// What is on screen when a save's response arrives.
	const latestRef = useRef( state );
	latestRef.current = state;
	// Premium touchpoints for this surface, resolved server-side by the
	// touchpoint registry (empty for non-admins or when the tier is active).
	const touchpoints = ( boot && boot.touchpoints ) || {};
	const [ loading, setLoading ] = useState( boot.template_id > 0 );
	const [ loadError, setLoadError ] = useState( '' );
	const [ zoom, setZoom ] = useState( 'fit' );
	const smallPage = !! (
		state.layout && state.layout.page.width < SMALL_PAGE_PT
	);

	// 300% and 400% exist only for small pages: leaving one returns to
	// fit-to-width rather than showing a zoom the menu does not offer.
	useEffect( () => {
		if ( ! smallPage && 'number' === typeof zoom && zoom > 2 ) {
			setZoom( 'fit' );
		}
	}, [ smallPage, zoom ] );
	const [ tokenView, setTokenView ] = useState( false );
	const [ rawSamples, setRawSamples ] = useState( {} );
	const [ rulers, setRulers ] = useState( true );
	const [ saving, setSaving ] = useState( false );
	const [ renaming, setRenaming ] = useState( false );
	const [ renameValue, setRenameValue ] = useState( '' );

	// Latest save callback for the keyboard shortcut (stable effect).
	const doSaveRef = useRef( null );

	// Likewise the latest duplicate action.
	const { duplicate } = useDuplicate();
	const duplicateRef = useRef( null );
	duplicateRef.current = duplicate;
	const [ previewing, setPreviewing ] = useState( false );

	// Idempotent: Enter, blur, and the check button can all fire for
	// one edit; only the first changed value dispatches.
	const commitRename = () => {
		setRenaming( false );

		const clean = renameValue.trim();

		if ( clean && state.template && clean !== state.template.title ) {
			dispatch( { type: 'RENAME_TEMPLATE', title: clean } );
		}
	};

	const doSave = ( extra = {} ) => {
		if ( ! state.template || saving ) {
			return;
		}

		setSaving( true );

		saveTemplate( state.template.id, {
			// Extensions assemble the full stored document here
			// (Educator reassembles v3 from its pages; free-only
			// installs save the working document unchanged). The
			// third argument says why (2.1): 'save' or 'preview'.
			layout: applyFilters( 'ppcert.designer.saveLayout', state.layout, {
				purpose: 'save',
			} ),
			title: state.template.title,
			settings: state.template.settings || {},
			// The issuer of record for future issues (2.0, School
			// contract): 0 = site template. Unchanged values are a
			// no-op server-side.
			issuer_id: parseInt( state.template.issuer_id, 10 ) || 0,
			expected_updated_at: state.template.updated_at,
			...extra,
		} )
			.then( ( template ) => {
				const latest = latestRef.current;

				if (
					latest.revision === state.revision &&
					latest.layout === state.layout
				) {
					// Adopt the validator's rebuilt document (FR-007);
					// extensions re-project their working page from it.
					dispatch( {
						type: 'ADOPT_SAVED',
						template,
						layout: applyFilters(
							'ppcert.designer.adoptSavedLayout',
							template.layout
						),
					} );
				} else {
					// Edited while the save ran: adopting it would undo
					// those edits (2.2).
					dispatch( {
						type: 'KEEP_EDITS',
						template,
						revision: state.revision,
					} );
				}

				// Triggers persist alongside the layout (FR-007): the
				// replace-set response is the enriched server truth.
				if ( state.triggersDirty ) {
					return saveTriggers( template.id, state.triggers ).then(
						( rows ) => {
							// Changed again meanwhile: keep the change,
							// still unsaved.
							if (
								latestRef.current.triggers === state.triggers
							) {
								dispatch( {
									type: 'SET_TRIGGERS',
									triggers: rows,
								} );
							}
							return template;
						}
					);
				}

				return template;
			} )
			.then( ( template ) => {
				message.success(
					'published' === extra.status
						? __( 'Template published.', 'pressprimer-certificate' )
						: __( 'Template saved.', 'pressprimer-certificate' )
				);

				// Bridge for other bundles (the setup tour's publish
				// stop advances on a published save).
				window.dispatchEvent(
					new CustomEvent( 'ppcert:template-saved', {
						detail: {
							id: template.id,
							status: template.status,
						},
					} )
				);
			} )
			.catch( ( error ) => {
				if ( 'ppcert_template_conflict' === error?.code ) {
					showConflict( error, extra );
					return;
				}

				message.error(
					error?.message ||
						__(
							'The template could not be saved.',
							'pressprimer-certificate'
						)
				);
			} )
			.finally( () => setSaving( false ) );
	};

	doSaveRef.current = doSave;

	/**
	 * The save conflict notice (2.1, Feature 2.1-005 FR-002): names the
	 * real causes, says when the other save happened, and offers Reload
	 * (the safe choice when a cached page served a stale copy) beside
	 * Save anyway.
	 *
	 * @param {Object} error The 409 error (data.updated_at, UTC ISO).
	 * @param {Object} extra The save's extra payload (status on publish).
	 */
	const showConflict = ( error, extra ) => {
		const savedAt = error?.data?.updated_at
			? new Date( error.data.updated_at )
			: null;
		const savedAtText =
			savedAt && ! Number.isNaN( savedAt.getTime() )
				? savedAt.toLocaleString( undefined, {
						dateStyle: 'medium',
						timeStyle: 'short',
				  } )
				: '';

		notification.warning( {
			key: 'ppcert-template-conflict',
			placement: 'topRight',
			message: __( 'Changed elsewhere', 'pressprimer-certificate' ),
			description: (
				<>
					<p className="ppcert-designer__conflict-text">
						{ __(
							'This template was saved somewhere else after you opened it: in another browser tab, by another user, by an action on the Templates list, or by a cached copy of this page. Reload to get the latest version, or save anyway to replace it with yours.',
							'pressprimer-certificate'
						) }
					</p>
					{ savedAtText ? (
						<p className="ppcert-designer__conflict-time">
							{ sprintf(
								/* translators: %s: date and time of the other save. */
								__(
									'Last saved elsewhere at %s.',
									'pressprimer-certificate'
								),
								savedAtText
							) }
						</p>
					) : null }
				</>
			),
			btn: (
				<div className="ppcert-designer__conflict-actions">
					<Button
						size="small"
						danger
						onClick={ () => {
							notification.destroy( 'ppcert-template-conflict' );
							// The latest edits, not those from when the
							// notice opened.
							doSaveRef.current( { ...extra, force: true } );
						} }
					>
						{ __( 'Save anyway', 'pressprimer-certificate' ) }
					</Button>
					<Button
						size="small"
						type="primary"
						onClick={ () =>
							Modal.confirm( {
								title: __(
									'Reload the template?',
									'pressprimer-certificate'
								),
								content: __(
									'Discard your unsaved changes and reload the template?',
									'pressprimer-certificate'
								),
								okText: __(
									'Reload',
									'pressprimer-certificate'
								),
								okButtonProps: { danger: true },
								cancelText: __(
									'Cancel',
									'pressprimer-certificate'
								),
								onOk: () => {
									notification.destroy(
										'ppcert-template-conflict'
									);

									return reloadTemplate();
								},
							} )
						}
					>
						{ __( 'Reload', 'pressprimer-certificate' ) }
					</Button>
				</div>
			),
			duration: 0,
		} );
	};

	/**
	 * Reload the open template from the server: the normal load
	 * (layout through ppcert.designer.loadLayout, settings) plus its
	 * triggers. Unsaved changes and undo history are discarded.
	 *
	 * @return {Promise} Settles when the template and triggers are in.
	 */
	const reloadTemplate = () => {
		const id = state.template && state.template.id;

		if ( ! id ) {
			return Promise.resolve();
		}

		return fetchTemplate( id )
			.then( ( template ) => {
				if ( ! template ) {
					return null;
				}

				return getTriggers( id ).then( ( rows ) => {
					dispatch( { type: 'SET_TRIGGERS', triggers: rows } );
					message.success(
						__( 'Template reloaded.', 'pressprimer-certificate' )
					);
				} );
			} )
			.catch( ( error ) => {
				message.error(
					error?.message ||
						__(
							'The template could not be loaded.',
							'pressprimer-certificate'
						)
				);
			} );
	};

	const doPreview = () => {
		if ( ! state.template || previewing ) {
			return;
		}

		// Open synchronously so popup blockers allow it, then point the
		// tab at the rendered PDF.
		const tab = window.open( 'about:blank', '_blank' );
		setPreviewing( true );

		// A preview may show what is on screen rather than the whole
		// stored document (2.1: Educator previews the wallet card while
		// it is being edited).
		previewTemplate(
			state.template.id,
			applyFilters( 'ppcert.designer.saveLayout', state.layout, {
				purpose: 'preview',
			} )
		)
			.then( ( { url, warnings } ) => {
				if ( tab ) {
					tab.location = url;
				}

				// Feature 2.0-010 FR-004: the preview opens in another
				// tab, so name what it skipped here.
				const skipped = (
					Array.isArray( warnings ) ? warnings : []
				).filter(
					( warning ) =>
						warning &&
						'attachment_format_unsupported' === warning.warning
				).length;

				if ( skipped > 0 ) {
					message.warning(
						sprintf(
							/* translators: %d: number of images */
							_n(
								'%d image was skipped in the PDF because this server cannot render its format.',
								'%d images were skipped in the PDF because this server cannot render their formats.',
								skipped,
								'pressprimer-certificate'
							),
							skipped
						)
					);
				}
			} )
			.catch( ( error ) => {
				if ( tab ) {
					tab.close();
				}

				message.error(
					error?.message ||
						__(
							'The preview could not be rendered.',
							'pressprimer-certificate'
						)
				);
			} )
			.finally( () => setPreviewing( false ) );
	};

	// Registry samples for merge-field canvas rendering (FR-004), scoped
	// to the template's trigger like the palette: a token whose trigger
	// was removed loses its sample and renders as its raw token - visible
	// feedback that it will not resolve.
	const triggerScope = ( state.triggers || [] )
		.map( ( trigger ) => trigger.trigger_type )
		.sort()
		.join( ',' );

	useEffect( () => {
		loadMergeFields(
			'' === triggerScope ? [] : triggerScope.split( ',' )
		).then( ( data ) => setRawSamples( getSampleMap( data ) ) );
	}, [ triggerScope ] );

	// The certificate's own name previews from the template's pattern
	// against the samples (Feature 1.1-006) - live as the pattern or
	// the trigger scope changes; empty pattern = the template title.
	const namePattern = state.template?.settings?.certificate_name || '';
	const templateTitle = state.template?.title || '';

	const samples = useMemo( () => {
		const resolved = namePattern
			? interpolateTokens( namePattern, {
					...metaLabels( namePattern ),
					...rawSamples,
			  } ).trim()
			: '';

		return {
			...rawSamples,
			'certificate.title': resolved || templateTitle,
		};
	}, [ rawSamples, namePattern, templateTitle ] );

	// Undo/redo + save shortcuts (FR-008/FR-007): Cmd/Ctrl+Z,
	// Shift+Cmd/Ctrl+Z or Ctrl+Y, Cmd/Ctrl+S, Cmd/Ctrl+D (2.2). Skipped
	// while typing.
	useEffect( () => {
		const onKeyDown = ( event ) => {
			const target = event.target;
			const typing =
				target &&
				( 'INPUT' === target.tagName ||
					'TEXTAREA' === target.tagName ||
					'SELECT' === target.tagName ||
					target.isContentEditable );

			if ( ! ( event.metaKey || event.ctrlKey ) ) {
				return;
			}

			const key = event.key.toLowerCase();

			if ( 's' === key ) {
				// Save works even from a field: users expect Cmd+S
				// everywhere, including what they are typing (2.2).
				event.preventDefault();

				if ( ! event.repeat ) {
					commitTyping( target, () => doSaveRef.current() );
				}
				return;
			}

			if ( 'd' === key && ! event.shiftKey && ! event.altKey ) {
				// The browser's bookmark shortcut, left alone only while
				// text is being typed (not on a dropdown or checkbox).
				if ( isTextField( target ) ) {
					return;
				}

				event.preventDefault();

				if ( ! event.repeat ) {
					duplicateRef.current();
				}
				return;
			}

			if ( typing ) {
				return;
			}

			if ( 'z' === key ) {
				event.preventDefault();
				dispatch( { type: event.shiftKey ? 'REDO' : 'UNDO' } );
			} else if ( 'y' === key && event.ctrlKey ) {
				event.preventDefault();
				dispatch( { type: 'REDO' } );
			}
		};

		document.addEventListener( 'keydown', onKeyDown );

		return () => document.removeEventListener( 'keydown', onKeyDown );
	}, [ dispatch ] );

	// Triggers load once the template is known (deep link or create).
	useEffect( () => {
		if ( state.template && state.template.id > 0 ) {
			getTriggers( state.template.id ).then( ( rows ) =>
				dispatch( { type: 'SET_TRIGGERS', triggers: rows } )
			);
		}
	}, [ state.template && state.template.id, dispatch ] ); // eslint-disable-line react-hooks/exhaustive-deps -- keyed by the id, not the object.

	// Unsaved-changes navigation guard (FR-007).
	useEffect( () => {
		if ( ! state.dirty && ! state.triggersDirty ) {
			return undefined;
		}

		const onBeforeUnload = ( event ) => {
			event.preventDefault();
			event.returnValue = '';
		};

		window.addEventListener( 'beforeunload', onBeforeUnload );

		return () =>
			window.removeEventListener( 'beforeunload', onBeforeUnload );
	}, [ state.dirty, state.triggersDirty ] );

	/**
	 * Load a template into the designer (the deep link and Reload): the
	 * schema-version gate, then LOAD_TEMPLATE through the extensions'
	 * load projection. Resolves the template, or null when this
	 * designer cannot open it (the load error is set).
	 *
	 * @param {number} id Template id.
	 * @return {Promise<Object|null>} The loaded template.
	 */
	const fetchTemplate = ( id ) =>
		apiFetch( { path: `/ppcert/v1/templates/${ id }` } ).then(
			( template ) => {
				// A newer-version document (v3 multi-page, Educator-
				// authored) never opens here: this designer is
				// single-page and a save would destroy pages[].
				// Issuance and rendering handle it fully regardless.
				const version =
					parseInt( template.layout?.layout_schema_version, 10 ) || 0;

				/**
				 * Extensions declaring they can open a newer schema
				 * version (Educator's page rail opens v3) flip this;
				 * free-only installs keep the decline unchanged.
				 * (Feature 2.0-006 / E-002 extension contract.)
				 */
				const canOpen = applyFilters(
					'ppcert.designer.canOpenVersion',
					version <= CURRENT_SCHEMA_VERSION,
					version
				);

				if ( ! canOpen ) {
					setLoadError(
						__(
							'This design uses multi-page features from PressPrimer Certificate Educator, so it cannot be opened in the single-page designer. Certificates still award and download from it normally.',
							'pressprimer-certificate'
						)
					);
					return null;
				}

				dispatch( {
					type: 'LOAD_TEMPLATE',
					template,
					// Extensions project multi-page documents into
					// the working page here (and keep the full
					// document their own concern).
					layout: applyFilters(
						'ppcert.designer.loadLayout',
						template.layout,
						template
					),
				} );

				return template;
			}
		);

	// Deep link: ?action=edit&template_id=N loads directly.
	useEffect( () => {
		if ( boot.template_id > 0 ) {
			fetchTemplate( boot.template_id )
				.catch( ( error ) => {
					setLoadError(
						error?.message ||
							__(
								'The template could not be loaded.',
								'pressprimer-certificate'
							)
					);
				} )
				.finally( () => setLoading( false ) );
		}
	}, [ boot.template_id, dispatch ] ); // eslint-disable-line react-hooks/exhaustive-deps -- fetchTemplate is recreated each render; the deep link loads once.

	const onCreate = ( template ) => {
		dispatch( {
			type: 'LOAD_TEMPLATE',
			template,
			// Same projection as the load path: extensions (Educator's
			// page rail) initialize from this filter, so a template
			// created in this session must run it too - otherwise the
			// rail only appears after a reload.
			layout: applyFilters(
				'ppcert.designer.loadLayout',
				template.layout,
				template
			),
		} );

		// Reflect the new template in the URL without a reload.
		const url = new URL( window.location.href );
		url.searchParams.set( 'action', 'edit' );
		url.searchParams.set( 'template_id', String( template.id ) );
		window.history.replaceState( {}, '', url.toString() );

		message.success(
			__(
				'Template created - happy designing!',
				'pressprimer-certificate'
			)
		);

		// Bridge for other bundles (the setup tour's pick-design stop
		// advances when the draft exists).
		window.dispatchEvent(
			new CustomEvent( 'ppcert:template-created', {
				detail: {
					id: template.id,
					status: template.status || 'draft',
				},
			} )
		);
	};

	if ( loading ) {
		return (
			<div className="ppcert-designer__loading">
				<Spin size="large" />
			</div>
		);
	}

	if ( loadError ) {
		return (
			<Alert
				type="error"
				showIcon
				message={ __(
					'Cannot open the designer',
					'pressprimer-certificate'
				) }
				description={ loadError }
				action={
					<Button href={ boot.list_url }>
						{ __( 'Back to Templates', 'pressprimer-certificate' ) }
					</Button>
				}
			/>
		);
	}

	if ( ! state.template ) {
		return (
			<TemplateGallery starters={ boot.starters } onCreate={ onCreate } />
		);
	}

	return (
		<DesignerViewContext.Provider value={ { tokenView, samples } }>
			<ExtensionBridge />
			<Layout className="ppcert-designer">
				<Header className="ppcert-designer__toolbar">
					<Button
						type="text"
						icon={ <ArrowLeftOutlined /> }
						onClick={ () => {
							if (
								( state.dirty || state.triggersDirty ) &&
								// eslint-disable-next-line no-alert -- Intentional navigation guard (FR-007); matches core editor behavior.
								! window.confirm(
									__(
										'You have unsaved changes. Leave without saving?',
										'pressprimer-certificate'
									)
								)
							) {
								return;
							}

							window.location.href = boot.list_url;
						} }
					>
						{ __( 'Templates', 'pressprimer-certificate' ) }
					</Button>
					{ /* Rename commits on Enter, on blur (click anywhere),
					     or via the clickable check button (Ryan,
					     2026-07-26: keyboard-only commit was a dead end
					     for mouse users). Escape cancels. */ }
					{ renaming ? (
						<Input
							className="ppcert-designer__title-input"
							size="small"
							// eslint-disable-next-line jsx-a11y/no-autofocus -- Focus moves in direct response to the user's rename click (click-to-edit), never on page load.
							autoFocus
							value={ renameValue }
							maxLength={ 200 }
							aria-label={ __(
								'Template name',
								'pressprimer-certificate'
							) }
							onChange={ ( e ) =>
								setRenameValue( e.target.value )
							}
							onPressEnter={ () => commitRename() }
							onBlur={ () => commitRename() }
							onKeyDown={ ( e ) => {
								if ( 'Escape' === e.key ) {
									// Reset to the current title first so
									// a late blur commit is a no-op.
									setRenameValue( state.template.title );
									setRenaming( false );
								}
							} }
							suffix={
								<Button
									type="text"
									size="small"
									icon={ <CheckOutlined /> }
									aria-label={ __(
										'Save name',
										'pressprimer-certificate'
									) }
									onMouseDown={ ( e ) => {
										// Commit here; preventDefault
										// stops the input's blur from
										// firing first and unmounting
										// this button mid-click.
										e.preventDefault();
										commitRename();
									} }
								/>
							}
						/>
					) : (
						/* Placement bottom: the toolbar sits directly
						   under the WP admin bar, and top-placed floating
						   UI disappears behind it. Nothing may render
						   under the admin bar (CLAUDE.md). */
						<Tooltip
							title={ __(
								'Rename template',
								'pressprimer-certificate'
							) }
							placement="bottom"
						>
							<Button
								type="text"
								className="ppcert-designer__title"
								onClick={ () => {
									setRenameValue( state.template.title );
									setRenaming( true );
								} }
							>
								<Text strong>{ state.template.title }</Text>
								<EditOutlined aria-hidden="true" />
							</Button>
						</Tooltip>
					) }
					<Tag
						color={
							STATUS_COLORS[ state.template.status ] || 'default'
						}
					>
						{ state.template.status }
					</Tag>
					<Button
						type="text"
						icon={ <UndoOutlined /> }
						disabled={ 0 === state.history.past.length }
						title={ __( 'Undo', 'pressprimer-certificate' ) }
						aria-label={ __( 'Undo', 'pressprimer-certificate' ) }
						onClick={ () => dispatch( { type: 'UNDO' } ) }
					/>
					<Button
						type="text"
						icon={ <RedoOutlined /> }
						disabled={ 0 === state.history.future.length }
						title={ __( 'Redo', 'pressprimer-certificate' ) }
						aria-label={ __( 'Redo', 'pressprimer-certificate' ) }
						onClick={ () => dispatch( { type: 'REDO' } ) }
					/>
					<AlignToolbar />
					<span className="ppcert-designer__toolbar-spacer" />
					<Button
						type={ rulers ? 'primary' : 'text' }
						ghost={ rulers }
						icon={ <BorderOuterOutlined /> }
						title={ __(
							'Toggle rulers',
							'pressprimer-certificate'
						) }
						aria-label={ __(
							'Toggle rulers',
							'pressprimer-certificate'
						) }
						onClick={ () => setRulers( ( r ) => ! r ) }
					/>
					<Segmented
						size="small"
						value={ tokenView }
						onChange={ setTokenView }
						aria-label={ __(
							'Merge field display',
							'pressprimer-certificate'
						) }
						options={ [
							{
								value: false,
								label: __(
									'Samples',
									'pressprimer-certificate'
								),
							},
							{
								value: true,
								label: __(
									'Tokens',
									'pressprimer-certificate'
								),
							},
						] }
					/>
					<Select
						size="small"
						value={ zoom }
						onChange={ setZoom }
						options={
							smallPage ? ZOOM_OPTIONS_SMALL : ZOOM_OPTIONS
						}
						popupMatchSelectWidth={ false }
						aria-label={ __( 'Zoom', 'pressprimer-certificate' ) }
						className="ppcert-designer__zoom"
					/>
					<Button
						icon={ <EyeOutlined /> }
						loading={ previewing }
						onClick={ doPreview }
						data-ppcert-action="preview"
					>
						{ __( 'Preview PDF', 'pressprimer-certificate' ) }
					</Button>
					{ 'published' === state.template.status ? (
						<Button
							loading={ saving }
							onClick={ () => doSave( { status: 'draft' } ) }
							data-ppcert-action="unpublish"
						>
							{ __(
								'Switch to draft',
								'pressprimer-certificate'
							) }
						</Button>
					) : (
						<Button
							loading={ saving }
							onClick={ () => doSave( { status: 'published' } ) }
							data-ppcert-action="publish"
						>
							{ __( 'Publish', 'pressprimer-certificate' ) }
						</Button>
					) }
					<Button
						type="primary"
						icon={ <SaveOutlined /> }
						loading={ saving }
						disabled={
							! state.dirty && ! state.triggersDirty && ! saving
						}
						onClick={ () => doSave() }
						data-ppcert-action="save"
					>
						{ __( 'Save', 'pressprimer-certificate' ) }
					</Button>
				</Header>

				<Layout>
					<Sider
						width={ 200 }
						theme="light"
						className="ppcert-designer__palette"
					>
						<ElementPalette />
					</Sider>

					<Content className="ppcert-designer__canvas-region">
						{ /* Multi-page touchpoint (2.0, Feature 2.0-005):
						     renders where Educator's page rail mounts once
						     active. Server-gated; a sibling of the slot,
						     never inside it, so the addon's React root
						     owns the slot. */ }
						{ touchpoints[ 'canvas-rail' ] && (
							<UpsellPrompt
								touchpoint={ touchpoints[ 'canvas-rail' ] }
								compact
								style={ { marginBottom: 16 } }
							/>
						) }
						{ /* Addon extension slot (Feature 2.0-006): the
						     Educator page rail mounts its own React root
						     here; :empty CSS keeps it invisible until an
						     extension does. */ }
						<div
							id="ppcert-designer-extension-rail"
							className="ppcert-designer__extension-rail"
						/>
						<Canvas
							layout={ state.layout }
							zoom={ zoom }
							rulers={ rulers }
						/>
					</Content>

					<Sider
						width={ 300 }
						theme="light"
						className="ppcert-designer__sidebar"
					>
						<Tabs
							defaultActiveKey="design"
							items={ [
								{
									key: 'design',
									label: __(
										'Design',
										'pressprimer-certificate'
									),
									children: <PropertiesPanel />,
								},
								{
									key: 'award',
									label: __(
										'Award',
										'pressprimer-certificate'
									),
									children: <TriggerPanel />,
								},
								// Addon sidebar tabs (2.0 extension
								// surface): each registered tab gets a
								// mount container the addon roots into
								// (School's Organization tab). Panes
								// keep their DOM once activated, so the
								// slot-mount pattern applies unchanged.
								...applyFilters(
									'ppcert.designer.tabs',
									[]
								).map( ( tab ) => ( {
									key: String( tab.key ),
									label: String( tab.label ),
									children: (
										<div
											id={ `ppcert-designer-tab-${ tab.key }` }
											className="ppcert-designer__extension-tab"
										/>
									),
								} ) ),
								// Locked sidebar tab (2.0, Feature 2.0-005):
								// the Organization touchpoint renders as a
								// tab where School's tab appears once
								// active. Server-gated: the payload is
								// absent for non-admins and active tiers.
								...( touchpoints[ 'sidebar-tab' ]
									? [
											{
												key: 'ppcert-touchpoint-sidebar-tab',
												label: (
													<span className="ppcert-designer__locked-tab">
														<LockOutlined aria-hidden="true" />
														{ touchpoints[
															'sidebar-tab'
														].label ||
															touchpoints[
																'sidebar-tab'
															].linkText }
													</span>
												),
												children: (
													<div className="ppcert-designer__extension-tab">
														<UpsellPrompt
															touchpoint={
																touchpoints[
																	'sidebar-tab'
																]
															}
														/>
													</div>
												),
											},
									  ]
									: [] ),
							] }
						/>
					</Sider>
				</Layout>
			</Layout>
		</DesignerViewContext.Provider>
	);
}
