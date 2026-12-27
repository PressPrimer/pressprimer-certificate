/**
 * Custom fields (Feature 2.2-001 FR-002, FR-003): readable names on the
 * canvas, and the Insert merge field menu's custom fields.
 */
import { test, expect, type Page } from '@playwright/test';
import * as path from 'path';
import { metaLabel } from '../../../src/designer/schema/metaLabels';
import labels from '../../fixtures/meta-field-labels.json';
import { TITLE } from './starter-fixture';

const HARNESS_URL =
	'file://' + path.resolve( __dirname, 'harness', 'index-app.html' );

async function boot( page: Page, triggers: object[] = [] ): Promise< void > {
	await page.goto( HARNESS_URL );
	await page.evaluate( ( rows ) => {
		window.localStorage.removeItem( 'ppcert_harness_template' );
		window.localStorage.setItem(
			'ppcert_harness_triggers',
			JSON.stringify( rows )
		);
	}, triggers );
	await page.reload();
	await page.waitForSelector( '[data-ppcert-canvas-scale]' );
}

const selectTitle = ( page: Page ) =>
	page.locator( `[data-ppcert-el="${ TITLE.id }"]` ).click();

const titleContent = ( page: Page ): Promise< string > =>
	page.evaluate(
		( id ) =>
			( window as any ).ppcert_designer_api
				.getLayout()
				.elements.find( ( el: any ) => el.id === id ).props.content,
		TITLE.id
	);

async function insertRawKey( page: Page, key: string ): Promise< void > {
	await page.fill( 'input[data-ppcert-meta-raw]', key );
	await page.keyboard.press( 'Enter' );
	await expect( page.locator( '.ant-modal' ) ).toBeHidden();
}

test.describe( 'custom fields', () => {
	test( 'names follow the shared rule', () => {
		for ( const [ key, label ] of Object.entries( labels ) ) {
			expect( metaLabel( key ) ).toBe( label );
		}
	} );

	test( 'a custom user field lands at the cursor and shows its name', async ( {
		page,
	} ) => {
		await boot( page );
		await selectTitle( page );

		const content = page.locator( '[data-ppcert-prop="content"]' );
		await content.fill( 'Role:  (staff)' );
		await content.evaluate( ( el: HTMLTextAreaElement ) =>
			el.setSelectionRange( 6, 6 )
		);
		await content.press( 'Shift' );

		await page.click( '[data-ppcert-prop="insert_merge_field"]' );
		await page.click( '[data-ppcert-insert-field="__user_meta"]' );
		await insertRawKey( page, 'job_title' );

		expect( await titleContent( page ) ).toBe(
			'Role: {{recipient.meta.job_title}} (staff)'
		);
		const element = page.locator( `[data-ppcert-el="${ TITLE.id }"]` );
		await expect( element ).toHaveText( 'Role: [Job Title] (staff)' );

		// Typing carries on after the field.
		await expect( content ).toBeFocused();
		await page.keyboard.type( '!' );
		await expect( content ).toHaveValue(
			'Role: {{recipient.meta.job_title}}! (staff)'
		);

		// The Tokens view still shows the token.
		await page.getByText( 'Tokens', { exact: true } ).click();
		await expect( element ).toContainText( '{{recipient.meta.job_title}}' );
	} );

	test( 'closing the picker inserts nothing', async ( { page } ) => {
		await boot( page );
		await selectTitle( page );
		const before = await titleContent( page );

		await page.click( '[data-ppcert-prop="insert_merge_field"]' );
		await page.click( '[data-ppcert-insert-field="__user_meta"]' );
		await page.locator( '.ant-modal-close' ).click();
		await expect( page.locator( '.ant-modal' ) ).toBeHidden();

		expect( await titleContent( page ) ).toBe( before );
	} );

	test( 'custom source fields need an award trigger with a source', async ( {
		page,
	} ) => {
		await boot( page );
		await selectTitle( page );
		await page.click( '[data-ppcert-prop="insert_merge_field"]' );
		await expect(
			page.locator( '[data-ppcert-insert-field="__source_meta"]' )
		).toBeDisabled();

		await boot( page, [
			{ trigger_type: 'double_lms', source_ref: '101', conditions: {} },
		] );
		await selectTitle( page );
		await page.click( '[data-ppcert-prop="insert_merge_field"]' );
		await page.click( '[data-ppcert-insert-field="__source_meta"]' );
		await page.click( '[data-ppcert-meta-key="course_code"]' );
		await expect( page.locator( '.ant-modal' ) ).toBeHidden();

		expect( await titleContent( page ) ).toContain(
			'{{source.meta.course_code}}'
		);
		await expect(
			page.locator( `[data-ppcert-el="${ TITLE.id }"]` )
		).toContainText( '[Course Code]' );
	} );

	test( 'the certificate name takes custom fields too', async ( {
		page,
	} ) => {
		await boot( page );
		await page.getByRole( 'tab', { name: 'Award' } ).click();
		await page.fill( '[data-ppcert-certificate-name]', 'Award ' );
		await page.click( '[data-ppcert-prop="insert_name_field"]' );
		await page.click( '[data-ppcert-insert-field="__user_meta"]' );
		await insertRawKey( page, 'job_title' );

		await expect(
			page.locator( '[data-ppcert-certificate-name]' )
		).toHaveValue( 'Award {{recipient.meta.job_title}}' );
	} );
} );
