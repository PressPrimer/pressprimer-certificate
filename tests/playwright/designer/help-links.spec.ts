/**
 * Help links in the designer (2.2, Prompt 3.1).
 *
 * The server sends the article addresses, and none under white-label.
 */
import { test, expect, type Page } from '@playwright/test';
import * as path from 'path';

const HARNESS_URL =
	'file://' + path.resolve( __dirname, 'harness', 'index-app.html' );

async function boot( page: Page, links: Record< string, string > ) {
	await page.addInitScript( ( helpLinks ) => {
		// The harness assigns the boot object; add the links to it.
		let data: object = {};
		Object.defineProperty( window, 'ppcert_designer_data', {
			get: () => data,
			set: ( value ) => {
				data = { ...value, help_links: helpLinks };
			},
		} );
	}, links );
	await page.goto( HARNESS_URL );
	await page.waitForSelector( '[data-ppcert-canvas-scale]' );
}

test.describe( 'help links', () => {
	test( 'the merge field menu and an empty Award tab link to articles', async ( {
		page,
	} ) => {
		await boot( page, {
			triggers: 'https://example.test/triggers/',
			'merge-fields': 'https://example.test/merge-fields/',
		} );

		await page.locator( '[data-ppcert-palette="merge_field"]' ).click();
		const merge = page.locator(
			'[data-ppcert-merge-menu] .ppcert-learn-more'
		);
		await expect( merge ).toHaveAttribute(
			'href',
			'https://example.test/merge-fields/'
		);
		await expect( merge ).toHaveAttribute( 'target', '_blank' );

		await page.keyboard.press( 'Escape' );
		await page.getByRole( 'tab', { name: 'Award' } ).click();
		await expect(
			page.locator( '[data-ppcert-triggers] .ppcert-learn-more' )
		).toHaveAttribute( 'href', 'https://example.test/triggers/' );
	} );

	test( 'no addresses, no links', async ( { page } ) => {
		await boot( page, {} );
		await page.locator( '[data-ppcert-palette="merge_field"]' ).click();
		await expect(
			page.locator( '[data-ppcert-merge-menu]' )
		).toBeVisible();
		await page.getByRole( 'tab', { name: 'Award' } ).click();
		await expect( page.locator( '.ppcert-learn-more' ) ).toHaveCount( 0 );
	} );
} );
