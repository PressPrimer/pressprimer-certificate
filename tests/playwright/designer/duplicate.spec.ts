/**
 * Duplicate (Feature 2.2-001 FR-001): the canvas menu and Cmd/Ctrl+D.
 *
 * Runs in the full app, where the keyboard shortcut lives.
 */
import { test, expect, type Page } from '@playwright/test';
import * as path from 'path';
import { TITLE, NAME, ELEMENT_COUNT } from './starter-fixture';

const HARNESS_URL =
	'file://' + path.resolve( __dirname, 'harness', 'index-app.html' );

async function boot( page: Page ): Promise< void > {
	await page.goto( HARNESS_URL );
	await page.evaluate( () => {
		window.localStorage.removeItem( 'ppcert_harness_template' );
		window.localStorage.removeItem( 'ppcert_harness_triggers' );
	} );
	await page.reload();
	await page.waitForSelector( '[data-ppcert-canvas-scale]' );
}

const getState = ( page: Page ): Promise< any > =>
	page.evaluate( () => {
		const { layout, selection, history } = (
			window as any
		 ).__ppcertHarness.getState();
		return { layout, selection, steps: history.past.length };
	} );

const select = ( page: Page, ids: string[] ) =>
	page.evaluate(
		( list ) => ( window as any ).ppcert_designer_api.setSelection( list ),
		ids
	);

/**
 * Replace the layout's elements without a history step.
 *
 * @param page     Page.
 * @param elements Elements.
 */
const setElements = ( page: Page, elements: any[] ) =>
	page.evaluate( ( list ) => {
		const api = ( window as any ).ppcert_designer_api;
		api.replaceLayout( { ...api.getLayout(), elements: list } );
	}, elements );

const shape = ( id: string, box: object, z: number ) => ( {
	id,
	type: 'shape',
	x: 100,
	y: 100,
	w: 20,
	h: 20,
	z,
	props: {
		shape: 'rect',
		stroke_color: '#000000',
		stroke_width: 1,
		fill_color: '',
		radius: 0,
	},
	...box,
} );

test.describe( 'duplicate', () => {
	test( 'the shortcut copies several elements in one undo step', async ( {
		page,
	} ) => {
		await boot( page );
		await select( page, [ NAME.id, TITLE.id ] );
		const before = await getState( page );

		await page.keyboard.press( 'ControlOrMeta+d' );

		const after = await getState( page );
		const copies = after.layout.elements.slice( ELEMENT_COUNT );
		const originals = before.layout.elements.filter( ( el: any ) =>
			[ NAME.id, TITLE.id ].includes( el.id )
		);

		expect( copies ).toHaveLength( 2 );
		expect( after.steps ).toBe( before.steps + 1 );
		expect( after.selection ).toEqual( copies.map( ( el: any ) => el.id ) );
		expect(
			new Set( after.layout.elements.map( ( el: any ) => el.id ) ).size
		).toBe( ELEMENT_COUNT + 2 );

		copies.forEach( ( copy: any, i: number ) => {
			expect( copy ).toEqual( {
				...originals[ i ],
				id: copy.id,
				x: originals[ i ].x + 12,
				y: originals[ i ].y + 12,
				z: ELEMENT_COUNT + 1 + i,
			} );
		} );

		// Undo takes away every copy and selects the originals again;
		// redo brings the copies back, selected.
		await page.keyboard.press( 'ControlOrMeta+z' );
		const undone = await getState( page );
		expect( undone.layout ).toEqual( before.layout );
		expect( undone.selection ).toEqual( [ NAME.id, TITLE.id ] );

		await page.keyboard.press( 'ControlOrMeta+Shift+z' );
		const redone = await getState( page );
		expect( redone.layout ).toEqual( after.layout );
		expect( redone.selection ).toEqual( after.selection );
	} );

	test( 'undoing something else keeps the selection', async ( { page } ) => {
		await boot( page );
		await select( page, [ TITLE.id ] );
		await page.keyboard.press( 'ControlOrMeta+d' );
		const [ copy ] = ( await getState( page ) ).selection;

		await page.locator( '.ppcert-designer__surface' ).focus();
		await page.keyboard.press( 'ArrowRight' );
		await page.keyboard.press( 'ControlOrMeta+z' );

		expect( ( await getState( page ) ).selection ).toEqual( [ copy ] );
	} );

	test( 'the canvas menu copies the element under the pointer', async ( {
		page,
	} ) => {
		await boot( page );
		await page
			.locator( `[data-ppcert-el="${ TITLE.id }"]` )
			.click( { button: 'right' } );
		await page.getByRole( 'menuitem', { name: 'Duplicate' } ).click();

		const { layout, selection } = await getState( page );
		const copy = layout.elements[ ELEMENT_COUNT ];
		expect( layout.elements ).toHaveLength( ELEMENT_COUNT + 1 );
		expect( copy.x ).toBe( TITLE.x + 12 );
		expect( selection ).toEqual( [ copy.id ] );
	} );

	test( 'copies stay on the page and keep unknown properties', async ( {
		page,
	} ) => {
		await boot( page );
		const { width, height } = ( await getState( page ) ).layout.page;

		await setElements( page, [
			shape( 'el_corner01', { x: width - 20, y: height - 20 }, 1 ),
			shape( 'el_fullpage', { x: 0, y: 0, w: width, h: height }, 2 ),
			{
				...shape( 'el_addon001', { x: 40, y: 40 }, 3 ),
				locked: true,
				props: { addon: { nested: [ 1, 2 ] } },
			},
		] );

		for ( const id of [ 'el_corner01', 'el_fullpage', 'el_addon001' ] ) {
			await select( page, [ id ] );
			await page.keyboard.press( 'ControlOrMeta+d' );
		}

		const [ corner, full, addon ] = (
			await getState( page )
		).layout.elements.slice( 3 );
		expect( [ corner.x, corner.y ] ).toEqual( [ width - 32, height - 32 ] );
		expect( [ full.x, full.y ] ).toEqual( [ 0, 0 ] );
		expect( addon.locked ).toBe( true );
		expect( addon.props ).toEqual( { addon: { nested: [ 1, 2 ] } } );
	} );

	test( 'nothing is copied when the copies would pass the limit', async ( {
		page,
	} ) => {
		await boot( page );
		const fill = ( count: number ) =>
			Array.from( { length: count }, ( _, i ) =>
				shape(
					`el_fill${ String( i ).padStart( 4, '0' ) }`,
					{ x: 100 + ( i % 10 ) * 30, y: 100 },
					i + 1
				)
			);

		// 99 elements: two copies do not fit, one does.
		await setElements( page, fill( 99 ) );
		await select( page, [ 'el_fill0000', 'el_fill0001' ] );
		await page.keyboard.press( 'ControlOrMeta+d' );

		await expect(
			page.locator( '.ant-message', { hasText: '100-element limit' } )
		).toBeVisible();
		let state = await getState( page );
		expect( state.layout.elements ).toHaveLength( 99 );
		expect( state.steps ).toBe( 0 );

		// The menu item is off and says why.
		await page
			.locator( '[data-ppcert-el="el_fill0091"]' )
			.click( { button: 'right' } );
		await expect(
			page.getByRole( 'menuitem', { name: 'Duplicate' } )
		).not.toHaveAttribute( 'aria-disabled', 'true' );
		await page.keyboard.press( 'Escape' );

		await setElements( page, fill( 100 ) );
		await page
			.locator( '[data-ppcert-el="el_fill0091"]' )
			.click( { button: 'right' } );
		const item = page.getByRole( 'menuitem', { name: 'Duplicate' } );
		await expect( item ).toHaveAttribute( 'aria-disabled', 'true' );
		await item.getByText( 'Duplicate' ).hover();
		await expect( page.getByRole( 'tooltip' ) ).toContainText(
			'100-element limit'
		);

		state = await getState( page );
		expect( state.layout.elements ).toHaveLength( 100 );
	} );

	test( 'the browser keeps the shortcut only while text is typed', async ( {
		page,
	} ) => {
		await boot( page );
		await page.evaluate( () => {
			( window as any ).__prevented = [];
			window.addEventListener( 'keydown', ( event ) => {
				if ( 'd' === event.key.toLowerCase() ) {
					( window as any ).__prevented.push(
						event.defaultPrevented
					);
				}
			} );
		} );
		const prevented = () =>
			page.evaluate( () => ( window as any ).__prevented );
		const count = async () =>
			( await getState( page ) ).layout.elements.length;

		// In a text field.
		await select( page, [ TITLE.id ] );
		await page.locator( '[data-ppcert-prop="content"]' ).focus();
		await page.keyboard.press( 'ControlOrMeta+d' );
		expect( await prevented() ).toEqual( [ false ] );
		expect( await count() ).toBe( ELEMENT_COUNT );

		// On the canvas.
		await page.locator( '.ppcert-designer__surface' ).focus();
		await page.keyboard.press( 'ControlOrMeta+d' );
		expect( await prevented() ).toEqual( [ false, true ] );
		expect( await count() ).toBe( ELEMENT_COUNT + 1 );

		// Nothing selected: no copy, and no bookmark either.
		await select( page, [] );
		await page.keyboard.press( 'ControlOrMeta+d' );
		expect( await prevented() ).toEqual( [ false, true, true ] );
		expect( await count() ).toBe( ELEMENT_COUNT + 1 );
	} );
} );
