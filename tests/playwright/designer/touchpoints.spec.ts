/**
 * Upgrade prompts in the designer (2.2, Feature 2.2-005 FR-002).
 *
 * The server decides who sees a prompt; these specs check that each
 * payload renders at its own spot, outside the addon mount containers,
 * and that nothing renders without a payload.
 */
import { test, expect, type Page } from '@playwright/test';
import * as path from 'path';

const HARNESS_URL =
	'file://' + path.resolve( __dirname, 'harness', 'index-app.html' );

const SLOTS = {
	'page-panel': 'brand-kit',
	'page-size': 'custom-sizes',
	'award-email': 'email-templates',
};

async function boot( page: Page, slots: Record< string, string > ) {
	await page.addInitScript( ( entries ) => {
		const touchpoints: Record< string, object > = {};

		for ( const [ slot, key ] of Object.entries( entries ) ) {
			touchpoints[ slot ] = {
				key,
				copy: `Prompt for ${ key }.`,
				linkText: 'Upgrade to Educator',
				url: 'https://example.test/',
			};
		}

		// The harness assigns the boot object; add the prompts to it.
		let data: object = {};
		Object.defineProperty( window, 'ppcert_designer_data', {
			get: () => data,
			set: ( value ) => {
				data = { ...value, touchpoints };
			},
		} );
	}, slots );
	await page.goto( HARNESS_URL );
	await page.waitForSelector( '[data-ppcert-canvas-scale]' );
}

test.describe( 'upgrade prompts', () => {
	test( 'each prompt shows at its spot, outside the addon slots', async ( {
		page,
	} ) => {
		await boot( page, SLOTS );

		const brand = page.locator( '[data-touchpoint="brand-kit"]' );
		const sizes = page.locator( '[data-touchpoint="custom-sizes"]' );

		await expect( brand ).toBeVisible();
		await expect( sizes ).toBeVisible();

		// Brand sits above the Page section, sizes under the Size menu.
		const top = async ( selector: string ) =>
			( await page.locator( selector ).boundingBox() )!.y;
		expect( await top( '[data-touchpoint="brand-kit"]' ) ).toBeLessThan(
			await top( '[data-ppcert-prop="page-size"]' )
		);
		expect(
			await top( '[data-touchpoint="custom-sizes"]' )
		).toBeGreaterThan( await top( '[data-ppcert-prop="page-size"]' ) );
		expect( await top( '[data-touchpoint="custom-sizes"]' ) ).toBeLessThan(
			await top( '[data-ppcert-prop="page-orientation"]' )
		);

		await page.getByRole( 'tab', { name: 'Award' } ).click();
		const emails = page.locator( '[data-touchpoint="email-templates"]' );
		await expect( emails ).toBeVisible();
		await expect(
			emails.getByRole( 'link', { name: /Upgrade to Educator/ } )
		).toHaveAttribute( 'target', '_blank' );

		// The addon's React root owns its slot: prompts stay outside.
		await expect(
			page.locator(
				'[id^="ppcert-designer-"][id$="-extension"] [data-touchpoint]'
			)
		).toHaveCount( 0 );
	} );

	test( 'no payload, no prompt', async ( { page } ) => {
		await boot( page, {} );
		await page.getByRole( 'tab', { name: 'Award' } ).click();
		await expect( page.locator( '[data-touchpoint]' ) ).toHaveCount( 0 );
	} );
} );
