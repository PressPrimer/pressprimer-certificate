/**
 * Save / publish / preview client flow (Feature 001 FR-007, Prompt 3.6).
 *
 * Drives the full DesignerApp harness (index-app.html) with a mocked
 * transport persisting to localStorage: edit -> save -> hard reload ->
 * identical layout; the client adopts the server's response verbatim
 * (hostile markers stripped - the real validator rebuild is asserted in
 * PHPUnit); conflict flow; preview popup; unsaved-changes guard.
 */
import { test, expect, type Page } from '@playwright/test';
import * as path from 'path';

const HARNESS_URL =
	'file://' + path.resolve( __dirname, 'harness', 'index-app.html' );

const TITLE_ID = 'el_frmtitle';

async function boot( page: Page ): Promise< void > {
	await page.goto( HARNESS_URL );
	await page.evaluate( () =>
		window.localStorage.removeItem( 'ppcert_harness_template' )
	);
	await page.reload();
	await page.waitForSelector( '[data-ppcert-canvas-scale]' );
}

function getElement( page: Page, id: string ): Promise< any > {
	return page.evaluate( ( eid ) => {
		const state = ( window as any ).__ppcertHarness.getState();
		return state.layout.elements.find( ( el: any ) => el.id === eid );
	}, id );
}

function isDirty( page: Page ): Promise< boolean > {
	return page.evaluate(
		() => ( window as any ).__ppcertHarness.getState().dirty
	);
}

async function selectAndNudge( page: Page, id: string ): Promise< void > {
	const box = await page
		.locator( `[data-ppcert-el="${ id }"]` )
		.boundingBox();
	await page.mouse.click(
		Math.round( box!.x + box!.width / 2 ),
		Math.round( box!.y + box!.height / 2 )
	);
	await page.keyboard.press( 'ArrowRight' );
}

/**
 * Clear AntD overlays whose leave motion the harness's 0s animations
 * never finish (the real screen removes them on its own).
 *
 * @param page
 */
async function clearClosedOverlays( page: Page ): Promise< void > {
	await page.evaluate( () => {
		document
			.querySelectorAll( '.ant-modal-root, .ant-notification' )
			.forEach( ( element ) => element.remove() );
	} );
}

test.describe( 'save flow', () => {
	test( 'edit, save, hard reload: identical layout; dirty lifecycle', async ( {
		page,
	} ) => {
		await boot( page );

		const saveButton = page.locator( '[data-ppcert-action="save"]' );
		await expect( saveButton ).toBeDisabled();

		await selectAndNudge( page, TITLE_ID );
		expect( await isDirty( page ) ).toBe( true );
		await expect( saveButton ).toBeEnabled();

		const editedX = ( await getElement( page, TITLE_ID ) ).x;

		await saveButton.click();
		await expect( page.getByText( 'Template saved.' ) ).toBeVisible();
		expect( await isDirty( page ) ).toBe( false );
		await expect( saveButton ).toBeDisabled();

		// Hard reload: the layout comes back exactly as saved.
		await page.reload();
		await page.waitForSelector( '[data-ppcert-canvas-scale]' );

		expect( ( await getElement( page, TITLE_ID ) ).x ).toBe( editedX );
	} );

	test( 'client adopts the server response verbatim (markers stripped)', async ( {
		page,
	} ) => {
		await boot( page );

		// Inject hostile markers the way a devtools user would.
		await page.evaluate( () => {
			const bridge = ( window as any ).__ppcertHarness;
			const layout = bridge.getState().layout;
			bridge.dispatch( {
				type: 'APPLY_LAYOUT',
				layout: {
					...layout,
					hostile_root: 'nope',
					elements: layout.elements.map( ( el: any, i: number ) =>
						0 === i
							? {
									...el,
									onclick: 'evil()',
									props: {
										...el.props,
										injected: '<script>x</script>',
									},
							  }
							: el
					),
				},
			} );
		} );

		await page.locator( '[data-ppcert-action="save"]' ).click();
		await expect( page.getByText( 'Template saved.' ) ).toBeVisible();

		const layout = await page.evaluate(
			() => ( window as any ).__ppcertHarness.getState().layout
		);

		expect( layout.hostile_root ).toBeUndefined();
		expect( layout.elements[ 0 ].onclick ).toBeUndefined();
		expect( layout.elements[ 0 ].props.injected ).toBeUndefined();
	} );

	test( 'conflict shows the warning with Save anyway', async ( { page } ) => {
		await boot( page );

		await selectAndNudge( page, TITLE_ID );

		// Another window saved meanwhile: stored updated_at moves ahead.
		await page.evaluate( () => {
			const raw = window.localStorage.getItem(
				'ppcert_harness_template'
			);
			const stored = raw
				? JSON.parse( raw )
				: { updated_at: '2026-07-01T00:00:00Z' };
			const bridge = ( window as any ).__ppcertHarness;
			const template = {
				...( stored.layout ? stored : bridge.getState().template ),
				updated_at: '2026-07-20T09:00:00Z',
			};
			window.localStorage.setItem(
				'ppcert_harness_template',
				JSON.stringify( {
					...template,
					layout: template.layout || bridge.getState().layout,
				} )
			);
		} );

		await page.locator( '[data-ppcert-action="save"]' ).click();

		await expect( page.getByText( 'Changed elsewhere' ) ).toBeVisible();
		await expect(
			page.getByText( 'by a cached copy of this page', { exact: false } )
		).toBeVisible();
		await expect(
			page.getByText( 'Last saved elsewhere at', { exact: false } )
		).toBeVisible();
		expect( await isDirty( page ) ).toBe( true );

		await page.getByRole( 'button', { name: 'Save anyway' } ).click();
		await expect( page.getByText( 'Template saved.' ) ).toBeVisible();
		expect( await isDirty( page ) ).toBe( false );
	} );

	test( 'conflict Reload restores the server copy (2.1)', async ( {
		page,
	} ) => {
		await boot( page );

		const original = await getElement( page, TITLE_ID );
		await selectAndNudge( page, TITLE_ID );
		expect( ( await getElement( page, TITLE_ID ) ).x ).not.toBe(
			original.x
		);

		// Another tab saved a different design meanwhile.
		await page.evaluate( ( id ) => {
			const bridge = ( window as any ).__ppcertHarness;
			const state = bridge.getState();
			const layout = JSON.parse( JSON.stringify( state.layout ) );
			const title = layout.elements.find( ( el: any ) => el.id === id );
			title.x = 123;
			title.props.content = 'Saved in another tab';

			window.localStorage.setItem(
				'ppcert_harness_template',
				JSON.stringify( {
					...state.template,
					layout,
					updated_at: '2026-10-19T14:05:00Z',
				} )
			);
		}, TITLE_ID );

		await page.locator( '[data-ppcert-action="save"]' ).click();
		await expect( page.getByText( 'Changed elsewhere' ) ).toBeVisible();

		await page
			.locator( '.ant-notification' )
			.getByRole( 'button', { name: 'Reload' } )
			.click();
		await expect(
			page.getByText(
				'Discard your unsaved changes and reload the template?'
			)
		).toBeVisible();
		await page
			.locator( '.ant-modal-confirm' )
			.getByRole( 'button', { name: 'Reload' } )
			.click();

		await expect( page.getByText( 'Template reloaded.' ) ).toBeVisible();

		// The notice and the dialog close. The harness stops motion at 0s,
		// which usually leaves AntD's closing motion waiting: accept
		// closed or closing (no open notice or dialog remains), then
		// clear the overlays.
		await expect(
			page.locator(
				'.ant-notification-notice-wrapper:not([class*="-leave"])'
			)
		).toHaveCount( 0 );
		await expect(
			page.locator( '.ant-modal-confirm:not([class*="-leave"])' )
		).toHaveCount( 0 );
		await clearClosedOverlays( page );

		const reloaded = await getElement( page, TITLE_ID );
		expect( reloaded.x ).toBe( 123 );
		expect( reloaded.props.content ).toBe( 'Saved in another tab' );
		expect( await isDirty( page ) ).toBe( false );
		expect(
			await page.evaluate(
				() =>
					( window as any ).__ppcertHarness.getState().template
						.updated_at
			)
		).toBe( '2026-10-19T14:05:00Z' );

		// The next save goes through: no stale conflict.
		await selectAndNudge( page, TITLE_ID );
		await page.locator( '[data-ppcert-action="save"]' ).click();
		await expect( page.getByText( 'Template saved.' ) ).toBeVisible();
	} );

	test( 'publish transitions status and updates the toolbar', async ( {
		page,
	} ) => {
		await boot( page );

		await page.locator( '[data-ppcert-action="publish"]' ).click();
		await expect( page.getByText( 'Template published.' ) ).toBeVisible();

		await expect(
			page.locator( '[data-ppcert-action="unpublish"]' )
		).toBeVisible();

		const status = await page.evaluate(
			() => ( window as any ).__ppcertHarness.getState().template.status
		);
		expect( status ).toBe( 'published' );
	} );

	test( 'preview opens a tab pointed at the rendered PDF URL', async ( {
		page,
	} ) => {
		await boot( page );

		const popupPromise = page.waitForEvent( 'popup' );
		await page.locator( '[data-ppcert-action="preview"]' ).click();
		const popup = await popupPromise;

		await popup.waitForURL( /#ppcert-preview/ );
	} );

	test( 'saveLayout says why it runs: save or preview (2.1)', async ( {
		page,
	} ) => {
		await boot( page );

		await page.evaluate( () => {
			const harness = ( window as any ).__ppcertHarness;
			( window as any ).__purposes = [];
			harness.addFilter(
				'ppcert.designer.saveLayout',
				'ppcert-test/purpose',
				( layout: any, context: any ) => {
					( window as any ).__purposes.push(
						context ? context.purpose : null
					);
					return layout;
				}
			);
		} );

		const popupPromise = page.waitForEvent( 'popup' );
		await page.locator( '[data-ppcert-action="preview"]' ).click();
		await ( await popupPromise ).waitForURL( /#ppcert-preview/ );

		await selectAndNudge( page, TITLE_ID );
		await page.locator( '[data-ppcert-action="save"]' ).click();
		await expect(
			page.locator( '[data-ppcert-action="save"]' )
		).toBeDisabled();

		expect(
			await page.evaluate( () => ( window as any ).__purposes )
		).toEqual( [ 'preview', 'save' ] );

		await page.evaluate( () =>
			( window as any ).__ppcertHarness.removeAllFilters(
				'ppcert.designer.saveLayout'
			)
		);
	} );

	test( 'unsaved changes arm the navigation guard; saving disarms it', async ( {
		page,
	} ) => {
		await boot( page );

		const guardArmed = () =>
			page.evaluate( () => {
				const event = new Event( 'beforeunload', {
					cancelable: true,
				} );
				window.dispatchEvent( event );
				return event.defaultPrevented;
			} );

		expect( await guardArmed() ).toBe( false );

		await selectAndNudge( page, TITLE_ID );
		expect( await guardArmed() ).toBe( true );

		await page.locator( '[data-ppcert-action="save"]' ).click();
		await expect( page.getByText( 'Template saved.' ) ).toBeVisible();
		expect( await guardArmed() ).toBe( false );
	} );

	test( 'the save shortcut includes the text being typed and keeps the caret', async ( {
		page,
	} ) => {
		await boot( page );
		await page.locator( `[data-ppcert-el="${ TITLE_ID }"]` ).click();

		const content = page.locator( 'textarea[data-ppcert-prop="content"]' );
		await content.fill( 'Certificate of Merit' );
		await content.evaluate( ( node: any ) =>
			node.setSelectionRange( 11, 11 )
		);
		await page.keyboard.press( 'ControlOrMeta+s' );
		await expect( page.getByText( 'Template saved.' ) ).toBeVisible();

		const saved = await page.evaluate(
			( id ) =>
				JSON.parse(
					window.localStorage.getItem( 'ppcert_harness_template' )!
				).layout.elements.find( ( el: any ) => el.id === id ).props
					.content,
			TITLE_ID
		);
		expect( saved ).toBe( 'Certificate of Merit' );
		expect( await isDirty( page ) ).toBe( false );

		await expect( content ).toBeFocused();
		await page.keyboard.type( 's' );
		await expect( content ).toHaveValue( 'Certificates of Merit' );
	} );

	test( 'typing on after the shortcut survives the save, trailing space included', async ( {
		page,
	} ) => {
		await boot( page );
		await page.locator( `[data-ppcert-el="${ TITLE_ID }"]` ).click();

		const content = page.locator( 'textarea[data-ppcert-prop="content"]' );
		await content.fill( 'Certificate ' );
		await page.keyboard.press( 'ControlOrMeta+s' );
		await expect( page.getByText( 'Template saved.' ) ).toBeVisible();
		await expect( content ).toBeFocused();
		await expect( content ).toHaveValue( 'Certificate ' );

		// Leaving without another change does not count as an edit.
		await content.blur();
		await expect( content ).toHaveValue( 'Certificate' );
		expect( await isDirty( page ) ).toBe( false );

		await content.focus();
		await page.keyboard.press( 'End' );
		await page.keyboard.type( ' of Merit' );
		await content.blur();
		expect( ( await getElement( page, TITLE_ID ) ).props.content ).toBe(
			'Certificate of Merit'
		);
		expect( await isDirty( page ) ).toBe( true );
	} );

	test( 'edits made while a save runs are kept and still unsaved', async ( {
		page,
	} ) => {
		await boot( page );
		await selectAndNudge( page, TITLE_ID );
		await page.evaluate( () => {
			const w = window as any;
			w.__ppcertHoldSave = new Promise( ( resolve ) => {
				w.__release = resolve;
			} );
		} );

		const saveButton = page.locator( '[data-ppcert-action="save"]' );
		await saveButton.click();

		await selectAndNudge( page, TITLE_ID );
		await page.evaluate( () => {
			const { dispatch, getState } = ( window as any ).__ppcertHarness;
			dispatch( { type: 'RENAME_TEMPLATE', title: 'Renamed' } );
			dispatch( {
				type: 'EDIT_SETTINGS',
				settings: {
					...getState().template.settings,
					validity: 'kept',
				},
			} );
		} );
		const x = ( await getElement( page, TITLE_ID ) ).x;

		await page.evaluate( () => {
			( window as any ).__release();
			( window as any ).__ppcertHoldSave = undefined;
		} );
		await expect( page.getByText( 'Template saved.' ) ).toBeVisible();

		const after = await page.evaluate(
			() => ( window as any ).__ppcertHarness.getState().template
		);
		expect( ( await getElement( page, TITLE_ID ) ).x ).toBe( x );
		expect( after.title ).toBe( 'Renamed' );
		expect( after.settings.validity ).toBe( 'kept' );
		expect( await isDirty( page ) ).toBe( true );
		await expect( saveButton ).toBeEnabled();

		// The next save is not a conflict, and stores them.
		await saveButton.click();
		await expect.poll( () => isDirty( page ) ).toBe( false );
		await page.reload();
		await page.waitForSelector( '[data-ppcert-canvas-scale]' );
		expect( ( await getElement( page, TITLE_ID ) ).x ).toBe( x );
	} );

	test( 'trigger edits made while a save runs are kept and still unsaved', async ( {
		page,
	} ) => {
		await boot( page );

		const row = ( source: string ) => ( {
			trigger_type: 'double_lms',
			source_ref: source,
			conditions: {},
			is_active: true,
		} );
		const edit = ( source: string ) =>
			page.evaluate(
				( triggers ) =>
					( window as any ).__ppcertHarness.dispatch( {
						type: 'EDIT_TRIGGERS',
						triggers,
					} ),
				[ row( source ) ]
			);

		await edit( '101' );
		await page.evaluate( () => {
			const w = window as any;
			w.__ppcertHoldTriggers = new Promise( ( resolve ) => {
				w.__release = resolve;
			} );
		} );
		await page.locator( '[data-ppcert-action="save"]' ).click();
		await expect
			.poll( () =>
				page.evaluate(
					() => !! ( window as any ).__ppcertLastTriggersPut
				)
			)
			.toBe( true );
		await edit( '102' );
		await page.evaluate( () => ( window as any ).__release() );
		await expect( page.getByText( 'Template saved.' ) ).toBeVisible();

		const state = await page.evaluate( () => {
			const s = ( window as any ).__ppcertHarness.getState();
			return { ref: s.triggers[ 0 ].source_ref, dirty: s.triggersDirty };
		} );
		expect( state ).toEqual( { ref: '102', dirty: true } );
	} );
} );
