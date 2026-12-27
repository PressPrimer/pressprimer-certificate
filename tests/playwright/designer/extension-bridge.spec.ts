/**
 * Designer extension bridge (2.0, Feature 2.0-006 addon contract).
 *
 * The JS surface addon designer bundles build on:
 * window.ppcert_designer_api (layout in/out through the standard
 * mutation path, selection, subscriptions, boot data), and the
 * extension rail slot that stays invisible until an addon mounts
 * into it.
 */
import { test, expect, type Page } from '@playwright/test';
import * as path from 'path';

const HARNESS_URL =
	'file://' + path.resolve( __dirname, 'harness', 'index-app.html' );

import { ELEMENT_COUNT } from './starter-fixture';

async function boot( page: Page ): Promise< void > {
	await page.goto( HARNESS_URL );
	await page.waitForSelector( '[data-ppcert-canvas-scale]' );
}

test.describe( 'extension bridge', () => {
	test( 'the API publishes with the documented surface', async ( {
		page,
	} ) => {
		await boot( page );

		const surface = await page.evaluate( () => {
			const api = ( window as any ).ppcert_designer_api;
			return api ? Object.keys( api ).sort() : null;
		} );

		expect( surface ).toEqual(
			[
				'applyLayout',
				'attachHistoryState',
				'awardSection',
				'editIssuer',
				'editSettings',
				'getBoot',
				'getLayout',
				'getSelection',
				'getTemplate',
				'isDirty',
				'replaceLayout',
				'resizePage',
				'scaleElements',
				'setSelection',
				'subscribe',
			].sort()
		);
	} );

	test( 'editIssuer sets the template issuer, marks dirty, and notifies subscribers', async ( {
		page,
	} ) => {
		await boot( page );

		const result = await page.evaluate( () => {
			const api = ( window as any ).ppcert_designer_api;
			( window as any ).__issuerEvents = [];
			api.subscribe( ( change: any ) =>
				( window as any ).__issuerEvents.push(
					change.template?.issuer_id
				)
			);

			api.editIssuer( 12 );

			return {
				stored: api.getTemplate().issuer_id,
				dirty: api.isDirty(),
			};
		} );

		expect( result.stored ).toBe( 12 );
		expect( result.dirty ).toBe( true );

		await expect
			.poll( () =>
				page.evaluate( () =>
					( window as any ).__issuerEvents.includes( 12 )
				)
			)
			.toBe( true );
	} );

	test( 'editSettings replaces template settings, marks dirty, and notifies subscribers with the template', async ( {
		page,
	} ) => {
		await boot( page );

		const result = await page.evaluate( () => {
			const api = ( window as any ).ppcert_designer_api;
			( window as any ).__settingsEvents = [];
			api.subscribe( ( change: any ) =>
				( window as any ).__settingsEvents.push(
					change.template?.settings?.reminders_enabled
				)
			);

			const settings = {
				...( api.getTemplate()?.settings || {} ),
				reminders_enabled: true,
				reminder_offsets: [ 30, 7 ],
			};
			api.editSettings( settings );

			return {
				stored: api.getTemplate().settings,
				dirty: api.isDirty(),
			};
		} );

		expect( result.stored.reminders_enabled ).toBe( true );
		expect( result.stored.reminder_offsets ).toEqual( [ 30, 7 ] );
		expect( result.dirty ).toBe( true );

		// Subscriber notifications flush with React's commit.
		await expect
			.poll( () =>
				page.evaluate( () =>
					( window as any ).__settingsEvents.includes( true )
				)
			)
			.toBe( true );
	} );

	test( 'applyLayout mutates through the standard path: canvas, dirty state, and subscribers all see it', async ( {
		page,
	} ) => {
		await boot( page );

		await page.evaluate( () => {
			const api = ( window as any ).ppcert_designer_api;
			( window as any ).__bridgeEvents = [];
			api.subscribe( ( change: any ) =>
				( window as any ).__bridgeEvents.push(
					change.layout.elements.length
				)
			);

			const layout = JSON.parse( JSON.stringify( api.getLayout() ) );
			layout.elements = layout.elements.slice( 0, 3 );
			api.applyLayout( layout );
		} );

		// Subscribers notify on React's effect flush - poll past it.
		await expect
			.poll( () =>
				page.evaluate(
					() => ( window as any ).__bridgeEvents as number[]
				)
			)
			.toContain( 3 );

		const result = await page.evaluate( () => {
			const api = ( window as any ).ppcert_designer_api;
			return {
				after: api.getLayout().elements.length,
				dirty: api.isDirty(),
			};
		} );

		expect( result.after ).toBe( 3 );
		expect( result.dirty ).toBe( true );

		// The canvas re-rendered from the same store.
		expect( await page.locator( '[data-ppcert-el]' ).count() ).toBe( 3 );
	} );

	test( 'setSelection drives the canvas selection', async ( { page } ) => {
		await boot( page );

		const selected = await page.evaluate( () => {
			const api = ( window as any ).ppcert_designer_api;
			const first = api.getLayout().elements[ 0 ].id;
			api.setSelection( [ first ] );
			return api.getSelection();
		} );

		expect( selected ).toHaveLength( 1 );
	} );

	test( 'the extension rail slot exists and stays invisible while empty', async ( {
		page,
	} ) => {
		await boot( page );

		const rail = page.locator( '#ppcert-designer-extension-rail' );
		await expect( rail ).toHaveCount( 1 );
		await expect( rail ).toBeHidden();

		// An addon mounting content makes it visible (the :empty rule).
		await page.evaluate( () => {
			document.getElementById(
				'ppcert-designer-extension-rail'
			)!.innerHTML = '<div>rail</div>';
		} );
		await expect( rail ).toBeVisible();

		// The starter still renders untouched alongside it.
		expect( await page.locator( '[data-ppcert-el]' ).count() ).toBe(
			ELEMENT_COUNT
		);
	} );

	test( 'replaceLayout swaps without history: undo cannot resurrect the old page', async ( {
		page,
	} ) => {
		await boot( page );

		const result = await page.evaluate( () => {
			const api = ( window as any ).ppcert_designer_api;

			// An edit first (history entry exists), then a page-style
			// replace, then undo: history was reset by the replace, so
			// undo has nothing to act on and the new page stays.
			const edited = JSON.parse( JSON.stringify( api.getLayout() ) );
			edited.elements = edited.elements.slice( 0, 4 );
			api.applyLayout( edited );

			const other = JSON.parse( JSON.stringify( api.getLayout() ) );
			other.elements = [];
			api.replaceLayout( other );

			const dirtyAfterReplace = api.isDirty();

			( window as any ).__ppcertHarness.dispatch( { type: 'UNDO' } );

			return {
				after: api.getLayout().elements.length,
				dirtyAfterReplace,
			};
		} );

		expect( result.after ).toBe( 0 );
		expect( result.dirtyAfterReplace ).toBe( true );

		// Explicit dirty override.
		await page.evaluate( () => {
			const api = ( window as any ).ppcert_designer_api;
			api.replaceLayout(
				JSON.parse( JSON.stringify( api.getLayout() ) ),
				false
			);
		} );
		expect(
			await page.evaluate( () =>
				( window as any ).ppcert_designer_api.isDirty()
			)
		).toBe( false );
	} );

	test( 'an addon text field keeps every character and the caret', async ( {
		page,
	} ) => {
		await boot( page );
		await page.evaluate( () =>
			( window as any ).__ppcertMountAddonField()
		);

		const field = page.locator( '#addon-field' );
		await field.fill( 'AC-{NUMBER}' );
		await field.evaluate( ( node: any ) => node.setSelectionRange( 2, 2 ) );
		await page.keyboard.type( 'MEINC' );
		await expect( field ).toHaveValue( 'ACMEINC-{NUMBER}' );

		// Faster than any redraw: several keys in one go.
		await field.evaluate( ( node: any ) => {
			for ( const key of [ '1', '2', '3' ] ) {
				node.setRangeText( key, 7, 7, 'end' );
				node.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			}
		} );
		await expect( field ).toHaveValue( 'ACMEINC321-{NUMBER}' );
		expect(
			await page.evaluate(
				() =>
					( window as any ).__ppcertHarness.getState().template
						.settings.id_format
			)
		).toBe( 'ACMEINC321-{NUMBER}' );
	} );

	test( 'two settings edits in one event both count', async ( { page } ) => {
		await boot( page );
		await page.evaluate( () =>
			( window as any ).__ppcertMountAddonField()
		);

		// Inside an event React handles, redraws wait until it ends.
		await page.evaluate( () => {
			const api = ( window as any ).ppcert_designer_api;
			const editSettings = api.editSettings;

			api.editSettings = ( settings: any ) => {
				editSettings( settings );
				editSettings( { ...api.getTemplate().settings, second: 1 } );
			};
		} );
		await page.locator( '#addon-field' ).fill( 'ACME' );

		const settings = await page.evaluate(
			() => ( window as any ).__ppcertHarness.getState().template.settings
		);
		expect( settings ).toMatchObject( { id_format: 'ACME', second: 1 } );
	} );

	test( 'the first undo after the template reloads reaches subscribers', async ( {
		page,
	} ) => {
		await boot( page );

		const undo = () =>
			page.evaluate( async () => {
				const api = ( window as any ).ppcert_designer_api;
				const { dispatch, getState } = ( window as any )
					.__ppcertHarness;
				const pause = () =>
					new Promise( ( resolve ) => setTimeout( resolve, 50 ) );
				const heard: any[] = [];
				const stop = api.subscribe( ( change: any ) => {
					if ( change.historyDirection ) {
						heard.push( change.historyState );
					}
				} );

				dispatch( {
					type: 'LOAD_TEMPLATE',
					template: getState().template,
					layout: getState().layout,
				} );
				await pause();
				api.applyLayout( { ...api.getLayout() } );
				api.attachHistoryState( 'pages' );
				await pause();
				dispatch( { type: 'UNDO' } );
				await pause();
				stop();

				return heard;
			} );

		expect( await undo() ).toEqual( [ 'pages' ] );
		expect( await undo() ).toEqual( [ 'pages' ] );
	} );
} );
